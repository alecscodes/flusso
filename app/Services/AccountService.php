<?php

namespace App\Services;

use App\Models\Account;
use App\Models\RecurringPayment;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class AccountService
{
    /**
     * Create a new account service instance.
     */
    public function __construct(
        private CurrencyService $currencyService,
        private RecurringPaymentService $recurringPaymentService,
    ) {}

    /**
     * Get the user's live accounts, by name.
     *
     * @return Collection<int, Account>
     */
    public function getAccountsForUser(User $user): Collection
    {
        return $user->accounts()
            ->orderBy('name')
            ->get();
    }

    /**
     * Open an account; its opening balance is the start of its ledger.
     *
     * @param  array{name: string, currency: string, balance?: numeric|null, is_savings?: bool|null, alert_threshold?: numeric|null}  $data
     */
    public function createAccount(User $user, array $data): Account
    {
        return DB::transaction(function () use ($user, $data) {
            $account = $user->accounts()->create([
                'name' => $data['name'],
                'currency' => $data['currency'],
                'initial_balance' => $data['balance'] ?? 0,
                'is_savings' => $data['is_savings'] ?? false,
                'alert_threshold' => $data['alert_threshold'] ?? null,
            ]);

            $account->recalculateBalance();

            return $account;
        });
    }

    /**
     * Change an account; whatever is planned on it follows its currency.
     *
     * @param  array{name?: string, currency?: string, is_savings?: bool|null, alert_threshold?: numeric|null}  $data
     */
    public function updateAccount(Account $account, array $data): Account
    {
        return DB::transaction(function () use ($account, $data) {
            $account->update([
                'name' => $data['name'] ?? $account->name,
                'currency' => $data['currency'] ?? $account->currency,
                'is_savings' => $data['is_savings'] ?? $account->is_savings,
                'alert_threshold' => array_key_exists('alert_threshold', $data) ? $data['alert_threshold'] : $account->alert_threshold,
            ]);

            if ($account->wasChanged('currency')) {
                // Whatever is still owed on this account follows its currency, edited by hand or not.
                $account->payments()->unpaid()->update(['currency' => $account->currency]);
                $account->recurringPayments->each(fn (RecurringPayment $rule) => $this->recurringPaymentService->sync($rule));
            }

            return $account;
        });
    }

    /**
     * Archive the account: only the account itself is soft-deleted, so its history
     * and every other account's balance stay untouched. Its rules are paused and
     * its unpaid upcoming occurrences removed (past-due ones stay; paused rules are hidden from the lists).
     */
    public function deleteAccount(Account $account): void
    {
        DB::transaction(function () use ($account) {
            $account->recurringPayments()->update(['is_active' => false]);
            $account->payments()->pending()->where('due_date', '>=', now()->toDateString())->delete();
            $account->delete();
        });
    }

    /**
     * The accounts with their balances in the primary currency (one query for the accounts).
     *
     * @return array{accounts: Collection<int, Account>, availableBalance: float, totalBalance: float, savingsBalance: float, primaryCurrency: string}
     */
    public function getAccountSummary(User $user): array
    {
        $accounts = $this->getAccountsForUser($user);

        return [
            'accounts' => $accounts,
            'availableBalance' => $this->sumBalances($user, $accounts->where('is_savings', false)),
            'totalBalance' => $this->sumBalances($user, $accounts),
            'savingsBalance' => $this->sumBalances($user, $accounts->where('is_savings', true)),
            'primaryCurrency' => $this->currencyService->getPrimaryCurrency($user),
        ];
    }

    /**
     * Sum the balances of the accounts in the primary currency.
     *
     * @param  Collection<int, Account>  $accounts
     */
    private function sumBalances(User $user, Collection $accounts): float
    {
        return $this->currencyService->sumInPrimaryCurrency($accounts, 'balance', 'currency', $user);
    }
}
