<?php

namespace App\Observers;

use App\Enums\StatementLineStatus;
use App\Enums\TransactionType;
use App\Models\Account;
use App\Models\Payment;
use App\Models\RecurringPayment;
use App\Models\Statement;
use App\Models\StatementLine;
use App\Models\Transaction;
use App\Models\TransactionSettlement;
use App\Services\Statements\StatementMatcher;
use Illuminate\Database\Eloquent\Builder;
use RuntimeException;

/**
 * Keeps the ledger invariant: every create/update/delete/restore recalculates the
 * balance of each account the transaction touches (now and before the change).
 */
class TransactionObserver
{
    /**
     * Create a new transaction observer instance.
     */
    public function __construct(private StatementMatcher $matcher) {}

    /**
     * Clear the fields that the type cannot have and complete the amount received of a transfer.
     */
    public function saving(Transaction $transaction): void
    {
        $account = Account::withTrashed()->findOrFail($transaction->account_id);
        $transaction->currency = $account->currency;

        // Only an expense can be an advance, only for someone, and a transfer is nobody's.
        if ($transaction->type === TransactionType::Transfer) {
            $transaction->counterparty_id = null;
        }

        if ($transaction->type !== TransactionType::Expense || $transaction->counterparty_id === null) {
            $transaction->is_advance = false;
        }

        if ($transaction->type !== TransactionType::Transfer) {
            $transaction->to_account_id = null;
            $transaction->to_amount = null;

            return;
        }

        $transaction->category_id = null;

        $toAccount = Account::withTrashed()->findOrFail($transaction->to_account_id);

        // Between accounts of one currency exactly what left arrives.
        if ($toAccount->currency === $account->currency) {
            $transaction->to_amount = $transaction->amount;

            return;
        }

        throw_if(
            $transaction->to_amount === null,
            RuntimeException::class,
            'A cross-currency transfer needs the amount received.',
        );
    }

    /**
     * Bring the balances of the accounts up to date with the new transaction.
     */
    public function created(Transaction $transaction): void
    {
        $this->recalculate($transaction);
    }

    /**
     * Only a change to what the ledger sums needs the balances redone, and on the accounts it used to touch as well.
     * A statement line matched to the transaction as it was is matched anew; an imported one keeps the owner's decision.
     */
    public function updated(Transaction $transaction): void
    {
        if ($transaction->wasChanged(['account_id', 'to_account_id', 'type', 'amount', 'to_amount'])) {
            $this->recalculate($transaction, [
                $transaction->getOriginal('account_id'),
                $transaction->getOriginal('to_account_id'),
            ]);
        }

        if ($transaction->wasChanged(['account_id', 'to_account_id', 'type', 'amount', 'to_amount', 'date'])) {
            $statements = Statement::whereHas('lines', fn (Builder $lines) => $lines
                ->where('matched_transaction_id', $transaction->id)
                ->where('match_status', StatementLineStatus::Matched))->get();

            $this->reopenLines($transaction, [StatementLineStatus::Matched]);
            $statements->each(fn (Statement $statement) => $this->matcher->match($statement));
        }
    }

    /**
     * Before the row goes, while the foreign key still says which lines point at it: a statement
     * line that was imported as this transaction or matched to it is open again.
     */
    public function deleting(Transaction $transaction): void
    {
        $this->reopenLines($transaction, [StatementLineStatus::Imported, StatementLineStatus::Matched]);
    }

    /**
     * Fires for soft and force deletes: what it settled is owed again, and a payment whose transaction
     * is gone is open again, or gone as well when its rule was deleted, since nothing is owed any more.
     */
    public function deleted(Transaction $transaction): void
    {
        TransactionSettlement::where('income_transaction_id', $transaction->id)->orWhere('expense_transaction_id', $transaction->id)->delete();
        Payment::where('transaction_id', $transaction->id)->whereIn('recurring_payment_id', RecurringPayment::onlyTrashed()->select('id'))->delete();
        Payment::where('transaction_id', $transaction->id)->update(['transaction_id' => null]);

        $this->recalculate($transaction);
    }

    /**
     * Bring the balances up to date; its settlements went when it was deleted.
     */
    public function restored(Transaction $transaction): void
    {
        $this->recalculate($transaction);
    }

    /**
     * Open again the statement lines with one of the statuses that point at the transaction.
     *
     * @param  list<StatementLineStatus>  $statuses
     */
    private function reopenLines(Transaction $transaction, array $statuses): void
    {
        StatementLine::where('matched_transaction_id', $transaction->id)
            ->whereIn('match_status', $statuses)
            ->update(['match_status' => StatementLineStatus::Unmatched, 'matched_transaction_id' => null]);
    }

    /**
     * @param  array<int, int|null>  $previousAccountIds
     */
    private function recalculate(Transaction $transaction, array $previousAccountIds = []): void
    {
        $ids = array_filter([$transaction->account_id, $transaction->to_account_id, ...$previousAccountIds]);

        Account::withTrashed()->whereKey(array_unique($ids))->get()
            ->each(fn (Account $account) => $account->recalculateBalance());
    }
}
