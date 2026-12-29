<?php

namespace App\Services;

use App\Enums\TransactionType;
use App\Models\Transaction;
use App\Models\TransactionSettlement;
use App\Models\User;
use App\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use stdClass;

/**
 * Matches the money someone paid back (an income) to the advances paid for them
 * (expenses). Amounts are kept in cents while checking, so sums never drift.
 */
class SettlementService
{
    /**
     * How much of each transaction is already settled, in cents. Incomes count what
     * they paid, expenses what was paid towards them.
     *
     * @param  array<int, int>|Builder<Transaction>  $transactionIds  the ids, or a query that selects them
     * @return array<int, int> transaction id => cents
     */
    public function settledCents(array|Builder $transactionIds, TransactionType $side): array
    {
        if ($transactionIds === []) {
            return [];
        }

        $column = $side === TransactionType::Income ? 'income_transaction_id' : 'expense_transaction_id';

        return TransactionSettlement::query()
            ->live()
            ->whereIn($column, $transactionIds)
            ->groupBy($column)
            ->selectRaw("{$column} as transaction_id, sum(amount) as settled")
            ->toBase()
            ->get()
            ->mapWithKeys(fn (stdClass $row) => [(int) $row->transaction_id => Money::cents($row->settled)])
            ->all();
    }

    /**
     * Settle expenses (advances) with an income. One call is all-or-nothing.
     * Settling a pair again adds to what is already allocated between the two.
     *
     * @param  list<array{expense_id: int|string, amount: int|float|string}>  $allocations
     * @return Collection<int, TransactionSettlement>
     */
    public function allocate(User $user, Transaction $income, array $allocations): Collection
    {
        return DB::transaction(function () use ($user, $income, $allocations) {
            $income = Transaction::query()->lockForUpdate()->find($income->id);

            if ($income === null || $income->user_id !== $user->id || $income->type !== TransactionType::Income) {
                $this->fail('income_id', 'Pick one of your incomes to settle with.');
            }

            if ($income->counterparty_id === null) {
                $this->fail('income_id', 'This income is not from anyone yet: choose the person first.');
            }

            $available = Money::cents($income->amount) - ($this->settledCents([$income->id], TransactionType::Income)[$income->id] ?? 0);
            $settlements = new Collection;

            foreach ($allocations as $index => $allocation) {
                $expense = Transaction::query()->lockForUpdate()->find((int) $allocation['expense_id']);

                if ($expense === null || $expense->user_id !== $user->id || $expense->type !== TransactionType::Expense) {
                    $this->fail("allocations.{$index}.expense_id", 'Pick one of your expenses to settle.');
                }

                if (! $expense->is_advance) {
                    $this->fail("allocations.{$index}.expense_id", 'That expense is not an advance paid for someone.');
                }

                if ($expense->counterparty_id !== $income->counterparty_id) {
                    $this->fail("allocations.{$index}.expense_id", 'The expense and the income are for different people.');
                }

                if ($expense->currency !== $income->currency) {
                    $this->fail("allocations.{$index}.expense_id", "Settling between different currencies is not supported yet: the income is in {$income->currency}, the expense in {$expense->currency}.");
                }

                $cents = Money::cents($allocation['amount']);

                if ($cents <= 0) {
                    $this->fail("allocations.{$index}.amount", 'The amount to settle must be greater than zero.');
                }

                $remaining = Money::cents($expense->amount) - ($this->settledCents([$expense->id], TransactionType::Expense)[$expense->id] ?? 0);

                if ($cents > $remaining) {
                    $this->fail("allocations.{$index}.amount", 'Only '.Money::decimal(max($remaining, 0))." is left to settle on that expense ({$expense->currency}).");
                }

                if ($cents > $available) {
                    $this->fail("allocations.{$index}.amount", 'Only '.Money::decimal(max($available, 0))." of this income is left to allocate ({$income->currency}).");
                }

                $available -= $cents;

                $settlement = TransactionSettlement::firstOrNew([
                    'income_transaction_id' => $income->id,
                    'expense_transaction_id' => $expense->id,
                ]);
                $settlement->fill(['amount' => Money::decimal(Money::cents($settlement->amount) + $cents)])->save();
                $settlements->push($settlement);
            }

            return $settlements;
        });
    }

    /**
     * The default split of an income: the oldest unsettled advances first (FIFO), as many
     * as it covers, the last one possibly in part.
     *
     * @param  array<int, array{id: int, remaining: int}>  $advances  oldest first, in cents
     * @return list<array{expense_id: int, amount: string}>
     */
    public static function fifo(array $advances, int $availableCents): array
    {
        $allocations = [];

        foreach ($advances as $advance) {
            if ($availableCents <= 0) {
                break;
            }

            $cents = min($advance['remaining'], $availableCents);

            if ($cents > 0) {
                $allocations[] = ['expense_id' => $advance['id'], 'amount' => Money::decimal($cents)];
                $availableCents -= $cents;
            }
        }

        return $allocations;
    }

    /**
     * After an edit, what is already settled must still make sense: same person and
     * currency on both sides, an expense that is still an advance, and no more settled than the amount.
     */
    public function assertStillConsistent(Transaction $transaction): void
    {
        // Only the settlements the owner can see: one with a deleted transaction could not be removed, so it must not block.
        $asExpense = $transaction->settlementsAsExpense()->live()->with('income')->get();
        $asIncome = $transaction->settlementsAsIncome()->live()->with('expense')->get();

        if ($asExpense->isEmpty() && $asIncome->isEmpty()) {
            return;
        }

        if ($asExpense->isNotEmpty() && ($transaction->type !== TransactionType::Expense || ! $transaction->is_advance)) {
            $this->fail('counterparty_id', 'Incomes already settle this expense: remove those settlements before it stops being an advance.');
        }

        if ($asIncome->isNotEmpty() && $transaction->type !== TransactionType::Income) {
            $this->fail('counterparty_id', 'This income already settles expenses: remove those settlements before changing its type.');
        }

        $settledCents = Money::cents($asExpense->sum('amount') + $asIncome->sum('amount'));

        if ($settledCents > Money::cents($transaction->amount)) {
            $this->fail('amount', 'The amount cannot be less than the '.Money::decimal($settledCents).' already settled.');
        }

        $others = $asExpense->map(fn (TransactionSettlement $settlement) => $settlement->income)
            ->concat($asIncome->map(fn (TransactionSettlement $settlement) => $settlement->expense))
            ->filter();

        foreach ($others as $other) {
            if ($other->counterparty_id !== $transaction->counterparty_id) {
                $this->fail('counterparty_id', 'Settlements link this to transactions of another person: remove them before changing the person.');
            }

            if ($other->currency !== $transaction->currency) {
                $this->fail('account_id', 'Settlements link this to transactions in another currency: remove them before changing the account.');
            }
        }
    }

    /**
     * The settled part (in cents) of a set of expenses or incomes, per category and currency: what the
     * opt-in "net" totals take off. Pass a query already limited to the transactions that count.
     *
     * @param  Builder<Transaction>  $transactions
     * @return list<array{category_id: int|null, currency: string, settled: int}>
     */
    public function settledAmounts(Builder $transactions, TransactionType $side): array
    {
        $settled = $this->settledCents($transactions->clone()->select('id'), $side);

        if ($settled === []) {
            return [];
        }

        $groups = [];

        foreach ($transactions->clone()->whereKey(array_keys($settled))->get(['id', 'category_id', 'currency']) as $transaction) {
            $key = $transaction->category_id.'|'.$transaction->currency;
            $groups[$key] ??= ['category_id' => $transaction->category_id, 'currency' => $transaction->currency, 'settled' => 0];
            $groups[$key]['settled'] += $settled[$transaction->id];
        }

        return array_values($groups);
    }

    /**
     * Refuse the change with a message on one field.
     */
    private function fail(string $key, string $message): never
    {
        throw ValidationException::withMessages([$key => $message]);
    }
}
