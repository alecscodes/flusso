<?php

namespace App\Services;

use App\Enums\TransactionType;
use App\Models\Account;
use App\Models\Category;
use App\Models\Counterparty;
use App\Models\Transaction;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TransactionService
{
    /**
     * Create a new transaction service instance.
     */
    public function __construct(
        private CurrencyService $currencyService,
        private FileUploadService $fileUploadService,
        private CounterpartyService $counterpartyService,
        private SettlementService $settlementService,
    ) {}

    /**
     * Create an expense, income or transfer.
     *
     * @param  array{account_id: int, type: string|TransactionType, amount: numeric, date?: string|null, description?: string|null, category_id?: int|null, to_account_id?: int|null, to_amount?: numeric|null, recurring_payment_id?: int|null, counterparty_id?: int|null, counterparty_name?: string|null, is_advance?: bool|null, files?: array<int, UploadedFile>|null}  $data
     */
    public function createTransaction(User $user, array $data): Transaction
    {
        // Before the write lock: it may ask an outside service for the exchange rate.
        $attributes = $this->attributes($user, $data);

        return DB::transaction(function () use ($user, $data, $attributes) {
            $transaction = $user->transactions()->create([
                ...$attributes,
                ...$this->counterparty($user, $data),
                'recurring_payment_id' => $data['recurring_payment_id'] ?? null,
            ]);

            if (isset($data['files'])) {
                $this->fileUploadService->handleTransactionFiles($transaction, $data['files']);
            }

            return $transaction->load(['account', 'category', 'toAccount', 'files']);
        });
    }

    /**
     * Replace a transaction's data. Nullable fields that are absent are cleared.
     *
     * @param  array{account_id: int, type: string|TransactionType, amount: numeric, date?: string|null, description?: string|null, category_id?: int|null, to_account_id?: int|null, to_amount?: numeric|null, counterparty_id?: int|null, counterparty_name?: string|null, is_advance?: bool|null, files?: array<int, UploadedFile>|null}  $data
     */
    public function updateTransaction(Transaction $transaction, array $data): Transaction
    {
        // Before the write lock: it may ask an outside service for the exchange rate.
        $attributes = $this->attributes($transaction->user, $data);

        return DB::transaction(function () use ($transaction, $data, $attributes) {
            // The accounts it is on now, not when it was loaded: the observer recalculates those too.
            $transaction->refresh();
            $transaction->update([...$attributes, ...$this->counterparty($transaction->user, $data)]);

            if ($transaction->wasChanged(['type', 'amount', 'account_id', 'counterparty_id', 'is_advance'])) {
                $this->settlementService->assertStillConsistent($transaction);
            }

            if (isset($data['files'])) {
                $this->fileUploadService->handleTransactionFiles($transaction, $data['files']);
            }

            return $transaction->load(['account', 'category', 'toAccount', 'files']);
        });
    }

    /**
     * Give an income without a person to one of the user's people.
     */
    public function assignIncome(User $user, Counterparty $counterparty, int $incomeId): void
    {
        DB::transaction(function () use ($user, $counterparty, $incomeId) {
            $income = $user->transactions()->where('type', TransactionType::Income)->whereNull('counterparty_id')->find($incomeId);

            if ($income === null) {
                throw ValidationException::withMessages(['transaction_id' => 'Pick one of your incomes that has no person yet.']);
            }

            $income->update(['counterparty_id' => $counterparty->id]);
        });
    }

    /**
     * Set only the category, leaving an edit made meanwhile to the rest of the transaction alone.
     */
    public function setCategory(Transaction $transaction, int $categoryId): void
    {
        $transaction->update(['category_id' => $categoryId]);
    }

    /**
     * Delete a transaction; the observer recalculates the affected balances.
     */
    public function deleteTransaction(Transaction $transaction): void
    {
        DB::transaction(function () use ($transaction) {
            $transaction->refresh();
            $transaction->delete();
        });
    }

    /**
     * The writable columns for a validated payload. Currency, category and
     * same-currency destination amounts are normalised by the TransactionObserver;
     * what is left here is looking up the accounts and, between currencies, the amount received.
     *
     * @param  array{account_id: int, type: string|TransactionType, amount: numeric, date?: string|null, description?: string|null, category_id?: int|null, to_account_id?: int|null, to_amount?: numeric|null, is_advance?: bool|null}  $data
     * @return array<string, mixed>
     */
    private function attributes(User $user, array $data): array
    {
        $type = $data['type'] instanceof TransactionType ? $data['type'] : TransactionType::from($data['type']);
        $account = $user->accounts()->withTrashed()->findOrFail($data['account_id']);

        $attributes = [
            'account_id' => $account->id,
            'category_id' => $data['category_id'] ?? null,
            'type' => $type,
            'amount' => $data['amount'],
            'description' => $data['description'] ?? null,
            'date' => $data['date'] ?? now()->toDateString(),
            'to_account_id' => null,
            'to_amount' => null,
        ];

        if ($type === TransactionType::Transfer) {
            $toAccount = $user->accounts()->withTrashed()->findOrFail($data['to_account_id']);

            $attributes['to_account_id'] = $toAccount->id;
            $attributes['to_amount'] = $data['to_amount'] ?? ($account->currency === $toAccount->currency
                ? null
                : $this->receivedAmount($account, $toAccount, (float) $data['amount']));
        }

        if (array_key_exists('is_advance', $data)) {
            $attributes['is_advance'] = (bool) $data['is_advance'];
        }

        return $attributes;
    }

    /**
     * The person a payload names: by id, or by name (created when the user has no one by that name).
     * A payload that says nothing about the person (the MCP tools) leaves it alone.
     *
     * @param  array<string, mixed>  $data
     * @return array{counterparty_id?: int|null}
     */
    private function counterparty(User $user, array $data): array
    {
        return match (true) {
            filled($data['counterparty_id'] ?? null) => ['counterparty_id' => (int) $data['counterparty_id']],
            filled($data['counterparty_name'] ?? null) => ['counterparty_id' => $this->counterpartyService->findOrCreate($user, (string) $data['counterparty_name'])->id],
            array_key_exists('counterparty_id', $data) || array_key_exists('counterparty_name', $data) => ['counterparty_id' => null],
            default => [],
        };
    }

    /**
     * What arrives in another currency when the owner did not say: today's rate
     * (never an old one, it is saved).
     */
    private function receivedAmount(Account $from, Account $to, float $amount): float
    {
        $rate = $this->currencyService->getRate($from->currency, $to->currency, allowStale: false);

        if ($rate === null) {
            throw ValidationException::withMessages([
                'to_amount' => 'Unable to fetch today\'s exchange rate. Enter the amount received.',
            ]);
        }

        $received = round($amount * $rate, 2);

        if ($received < 0.01) {
            throw ValidationException::withMessages([
                'to_amount' => 'At today\'s exchange rate less than 0.01 would arrive. Enter the amount received.',
            ]);
        }

        return $received;
    }

    /**
     * Income, expenses and the number of transactions in a period, in the primary currency.
     *
     * @return array{income: float, expenses: float, net: float, transaction_count: int}
     */
    public function getTransactionSummaryForPeriod(User $user, CarbonInterface $startDate, CarbonInterface $endDate): array
    {
        $rows = $user->transactions()
            ->inPeriod($startDate, $endDate)
            ->selectRaw('type, currency, sum(amount) as total, count(*) as aggregate')
            ->groupBy('type', 'currency')
            ->get();

        // Unless switched off: advances count only until they are settled, and so does the money that settled them.
        if ($user->count_advances_until_settled) {
            foreach ([TransactionType::Income, TransactionType::Expense] as $side) {
                $settledCents = collect($this->settlementService->settledAmounts(
                    Transaction::query()->where('user_id', $user->id)->inPeriod($startDate, $endDate)->where('type', $side),
                    $side,
                ))->groupBy('currency')->map(fn (Collection $group): int => $group->sum('settled'));

                foreach ($rows->where('type', $side) as $row) {
                    $row->setAttribute('total', max(0, SettlementService::cents($row->getAttribute('total')) - ($settledCents[$row->currency] ?? 0)) / 100);
                }
            }
        }

        $inPrimaryCurrency = fn (TransactionType $type): float => $this->currencyService->sumInPrimaryCurrency(
            $rows->where('type', $type),
            'total',
            'currency',
            $user,
        );

        $income = $inPrimaryCurrency(TransactionType::Income);
        $expenses = $inPrimaryCurrency(TransactionType::Expense);

        return [
            'income' => $income,
            'expenses' => $expenses,
            'net' => round($income - $expenses, 2),
            'transaction_count' => (int) $rows->sum('aggregate'),
        ];
    }

    /**
     * Expense totals per category (in the primary currency), biggest first. A null
     * date bound leaves that side open; `$filters` are the list filters (search,
     * account, category), so the totals describe what the list shows.
     *
     * @param  array<string, mixed>  $filters
     * @return Collection<int, array{category: Category|null, total: float, count: int}>
     */
    public function getCategorySpendingForPeriod(User $user, ?CarbonInterface $startDate, ?CarbonInterface $endDate, int $limit = 10, array $filters = []): Collection
    {
        $rows = $user->transactions()
            ->filter($filters)
            ->inPeriod($startDate, $endDate)
            ->where('type', TransactionType::Expense)
            ->whereNotNull('category_id')
            ->selectRaw('category_id, currency, sum(amount) as total, count(*) as aggregate')
            ->groupBy('category_id', 'currency')
            ->get();

        // Unless switched off: advances count only until they are settled, in the period of the expense.
        if ($user->count_advances_until_settled) {
            $settledCents = collect($this->settlementService->settledAmounts(
                Transaction::query()->where('user_id', $user->id)->filter($filters)->inPeriod($startDate, $endDate)
                    ->where('type', TransactionType::Expense)->whereNotNull('category_id'),
                TransactionType::Expense,
            ))->mapWithKeys(fn (array $row) => [$row['category_id'].'|'.$row['currency'] => $row['settled']]);

            foreach ($rows as $row) {
                $row->setAttribute('total', max(0, SettlementService::cents($row->getAttribute('total')) - ($settledCents[$row->category_id.'|'.$row->currency] ?? 0)) / 100);
            }

            $rows = $rows->filter(fn ($row) => $row->getAttribute('total') > 0);
        }

        $categories = $user->categories()->withTrashed()->whereKey($rows->pluck('category_id')->unique())->get()->keyBy('id');
        $primaryCurrency = $this->currencyService->getPrimaryCurrency($user);

        return $rows
            ->groupBy('category_id')
            ->map(fn (Collection $group, int $categoryId) => [
                'category' => $categories->get($categoryId),
                'total' => $this->currencyService->sumInPrimaryCurrency($group, 'total', 'currency', $user),
                'count' => (int) $group->sum('aggregate'),
            ])
            ->sortByDesc('total')
            ->take($limit)
            ->values();
    }
}
