<?php

namespace App\Services;

use App\Enums\PaymentType;
use App\Models\Account;
use App\Models\Payment;
use App\Models\User;
use App\Support\Money;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Will an account run dry? Deterministic: every figure is plain arithmetic on the ledger
 * balance and the payments still owed, never a model's guess. Savings accounts are left out
 * (they are not available money), and so are paid, skipped, paused and archived payments.
 *
 * @phpstan-type PaymentLine array{id: int, name: string, due_date: string, amount: float, currency: string, overdue: bool, is_estimate: bool, rate_missing: bool}
 * @phpstan-type AccountForecast array{account_id: int, account_name: string, currency: string, balance: float, balance_after: float, alert_threshold: float|null, below_threshold: bool, due_total: float, shortfall: float, needed_by: string|null, negative_on: string|null, threshold_crossed_on: string|null, is_at_risk: bool, is_estimate: bool, has_unconverted_payments: bool, days: int, payments: list<PaymentLine>}
 */
class LiquidityService
{
    public const DEFAULT_DAYS = 30;

    /**
     * Create a new liquidity service instance.
     */
    public function __construct(private CurrencyService $currencyService) {}

    /**
     * Every non-savings account with what it owes in the next days (overdue included),
     * in the account's own currency. Only expenses count; payments are applied in due order,
     * overdue ones as if due today.
     *
     * @return Collection<int, AccountForecast>
     */
    public function forecast(User $user, int $days = self::DEFAULT_DAYS): Collection
    {
        $today = now()->toDateString();

        $accounts = $user->accounts()->where('is_savings', false)->orderBy('name')->get();

        $payments = $user->payments()->visible()->pending()
            ->where('type', PaymentType::Expense->value)
            ->whereIn('account_id', $accounts->modelKeys())
            ->where('due_date', '<=', now()->addDays($days)->toDateString())
            ->with('recurringPayment')
            ->orderBy('due_date')
            ->orderBy('id')
            ->get()
            ->groupBy('account_id');

        return $accounts
            ->map(fn (Account $account) => $this->forecastAccount($account, $payments->get($account->id, new Collection), $today, $days))
            ->values();
    }

    /**
     * Only the accounts that are short or cross their threshold.
     *
     * @return Collection<int, AccountForecast>
     */
    public function atRisk(User $user, int $days = self::DEFAULT_DAYS): Collection
    {
        $atRisk = array_values(array_filter(
            $this->forecast($user, $days)->all(),
            fn (array $row): bool => $row['is_at_risk'],
        ));

        return new Collection($atRisk);
    }

    /**
     * What is wrong with the account, in a few words: "short 219.26 RON by 2 Dec (has 9.74, needs 229)".
     *
     * @param  AccountForecast  $row
     */
    public function describe(array $row): string
    {
        $currency = $row['currency'];
        $money = fn (float $amount): string => $this->formatAmount($amount).' '.$currency;
        $by = $row['needed_by'] === null ? '' : ' by '.Carbon::parse($row['needed_by'])->format('j M');
        $threshold = "your alert is at {$this->formatAmount($row['alert_threshold'] ?? 0)}";

        $sentence = match (true) {
            $row['due_total'] > 0 && $row['shortfall'] > 0 => "short {$money($row['shortfall'])}{$by} (has {$this->formatAmount($row['balance'])}, needs {$this->formatAmount($row['due_total'])})",
            $row['balance'] < 0 => "overdrawn, {$money($row['balance'])}",
            $row['due_total'] > 0 && $row['threshold_crossed_on'] !== null => "{$money($row['balance_after'])} left{$by}, {$threshold}",
            $row['threshold_crossed_on'] !== null => "{$money($row['balance'])} left, {$threshold}",
            default => "{$money($row['balance'])} left",
        };

        if ($row['is_estimate']) {
            $sentence .= ' (estimate)';
        }

        $unconverted = $this->describeUnconverted($row);

        return $unconverted === null ? $sentence : "{$sentence}, {$unconverted}";
    }

    /**
     * "1 payment in EUR without an exchange rate", or null when every payment was converted.
     *
     * @param  AccountForecast  $row
     */
    private function describeUnconverted(array $row): ?string
    {
        $counts = [];

        foreach ($row['payments'] as $line) {
            if ($line['rate_missing']) {
                $counts[$line['currency']] = ($counts[$line['currency']] ?? 0) + 1;
            }
        }

        if ($counts === []) {
            return null;
        }

        $parts = [];

        foreach ($counts as $currency => $count) {
            $parts[] = $count.' '.Str::plural('payment', $count)." in {$currency}";
        }

        return implode(', ', $parts).' without an exchange rate';
    }

    /**
     * One account's row of the forecast.
     *
     * @param  Collection<int, Payment>  $payments
     * @return AccountForecast
     */
    private function forecastAccount(Account $account, Collection $payments, string $today, int $days): array
    {
        $balance = Money::cents($account->balance);
        $threshold = $account->alert_threshold === null ? null : Money::cents($account->alert_threshold);

        $running = $balance;
        $dueTotal = 0;
        $isEstimate = false;
        $hasUnconverted = false;
        $negativeOn = $balance < 0 ? $today : null;
        $thresholdOn = $threshold !== null && $balance <= $threshold ? $today : null;
        $neededBy = null;
        $lines = [];

        foreach ($payments as $payment) {
            [$amount, $estimated] = $this->inAccountCurrency($payment, $account);
            $dueDate = $payment->due_date->toDateString();
            $effectiveDate = max($dueDate, $today);

            if ($amount === null) {
                $hasUnconverted = true;
                $lines[] = [
                    'id' => $payment->id,
                    'name' => $payment->recurringPayment->name,
                    'due_date' => $dueDate,
                    'amount' => $this->money(Money::cents($payment->amount)),
                    'currency' => (string) $payment->currency,
                    'overdue' => $dueDate < $today,
                    'is_estimate' => false,
                    'rate_missing' => true,
                ];

                continue;
            }

            $running -= $amount;
            $dueTotal += $amount;
            $isEstimate = $isEstimate || $estimated;
            $neededBy = $effectiveDate;

            if ($negativeOn === null && $running < 0) {
                $negativeOn = $effectiveDate;
            }

            if ($threshold !== null && $thresholdOn === null && $running <= $threshold) {
                $thresholdOn = $effectiveDate;
            }

            $lines[] = [
                'id' => $payment->id,
                'name' => $payment->recurringPayment->name,
                'due_date' => $dueDate,
                'amount' => $this->money($amount),
                'currency' => $account->currency,
                'overdue' => $dueDate < $today,
                'is_estimate' => $estimated,
                'rate_missing' => false,
            ];
        }

        $shortfall = max(0, $dueTotal - $balance);

        return [
            'account_id' => $account->id,
            'account_name' => $account->name,
            'currency' => $account->currency,
            'balance' => $this->money($balance),
            'balance_after' => $this->money($running),
            'alert_threshold' => $threshold === null ? null : $this->money($threshold),
            'below_threshold' => $threshold !== null && $balance <= $threshold,
            'due_total' => $this->money($dueTotal),
            'shortfall' => $this->money($shortfall),
            'needed_by' => $neededBy,
            'negative_on' => $negativeOn,
            'threshold_crossed_on' => $thresholdOn,
            'is_at_risk' => $shortfall > 0 || $thresholdOn !== null || $hasUnconverted,
            'is_estimate' => $isEstimate,
            'has_unconverted_payments' => $hasUnconverted,
            'days' => $days,
            'payments' => $lines,
        ];
    }

    /**
     * A payment is normally in its account's currency already; when it is not, the
     * app's conversion path is used and the result is an estimate. Without a rate the
     * amount is null: it is never counted 1:1, which would understate what is owed.
     *
     * @return array{0: int|null, 1: bool} Cents in the account currency (null when it cannot be converted), and whether it is an estimate.
     */
    private function inAccountCurrency(Payment $payment, Account $account): array
    {
        $amount = (float) $payment->amount;

        if (blank($payment->currency) || $payment->currency === $account->currency) {
            return [Money::cents($amount), false];
        }

        $converted = $this->currencyService->convert($amount, $payment->currency, $account->currency);

        return [$converted === null ? null : Money::cents($converted), $converted !== null];
    }

    /**
     * Whole cents as an amount.
     */
    private function money(int $cents): float
    {
        return round($cents / 100, 2);
    }

    /**
     * An amount as the sentences show it: "229" or "9.74".
     */
    private function formatAmount(float $amount): string
    {
        $formatted = number_format($amount, 2, '.', '');

        return str_ends_with($formatted, '.00') ? substr($formatted, 0, -3) : $formatted;
    }
}
