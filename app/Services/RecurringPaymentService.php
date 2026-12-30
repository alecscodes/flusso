<?php

namespace App\Services;

use App\Enums\PaymentType;
use App\Models\Payment;
use App\Models\RecurringPayment;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

class RecurringPaymentService
{
    /** A paid amount this far (as a share) from the rule's amount is worth a notice. */
    public const PRICE_CHANGE_THRESHOLD = 0.10;

    /**
     * Create a new recurring payment service instance.
     */
    public function __construct(
        private CurrencyService $currencyService
    ) {}

    /**
     * All rules of the user with how many occurrences they have and paid, the next one due, a computed
     * `status` and a `price_change` notice.
     *
     * @return Collection<int, RecurringPayment>
     */
    public function getRecurringPaymentsForUser(User $user): Collection
    {
        $rules = $user->recurringPayments()
            ->with(['account', 'category'])
            ->withCount(['payments', 'payments as paid_payments_count' => fn ($query) => $query->whereNotNull('transaction_id')])
            ->withMin(['payments as next_due_date' => fn ($query) => $query->pending()], 'due_date')
            ->withMax('payments', 'occurrence')
            ->orderBy('name')
            ->get()
            ->each->append('status');

        return $this->withPriceChanges($rules);
    }

    /**
     * Sets `price_change` on every rule: null, or what the rule says against what was last paid.
     *
     * @param  Collection<int, RecurringPayment>  $rules
     * @return Collection<int, RecurringPayment>
     */
    public function withPriceChanges(Collection $rules): Collection
    {
        $changes = $this->priceChanges($rules);

        return $rules->each(fn (RecurringPayment $rule) => $rule->setAttribute('price_change', $changes[$rule->id] ?? null));
    }

    /**
     * Active rules whose latest paid occurrence cost more than 10% off the rule's amount (same currency
     * only: a payment may be made from another account). Keyed by rule id; amounts exactly as stored.
     *
     * @param  Collection<int, RecurringPayment>  $rules
     * @return array<int, array{rule_amount: string, last_paid_amount: string}>
     */
    private function priceChanges(Collection $rules): array
    {
        $active = $rules->filter(fn (RecurringPayment $rule) => $rule->is_active)->keyBy('id');

        if ($active->isEmpty()) {
            return [];
        }

        $latestPaid = Transaction::query()
            ->whereIn('recurring_payment_id', $active->keys()->all())
            ->whereIn('id', Payment::query()->whereNotNull('transaction_id')->select('transaction_id'))
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->get(['id', 'recurring_payment_id', 'amount', 'currency', 'date'])
            ->unique('recurring_payment_id');

        $changes = [];

        foreach ($latestPaid as $transaction) {
            $rule = $active[$transaction->recurring_payment_id];
            $ruleAmount = (float) $rule->amount;

            if ($rule->currency === $transaction->currency && $ruleAmount > 0
                && abs((float) $transaction->amount - $ruleAmount) / $ruleAmount > self::PRICE_CHANGE_THRESHOLD) {
                $changes[$rule->id] = ['rule_amount' => (string) $rule->amount, 'last_paid_amount' => (string) $transaction->amount];
            }
        }

        return $changes;
    }

    /**
     * Store a rule and schedule its occurrences, the past ones too.
     *
     * @param  array{account_id: int, category_id: int, name: string, amount: numeric, interval_type: string, interval_value: int, start_date: string, end_date?: string|null, installments?: int|null, is_active?: bool}  $data
     */
    public function createRecurringPayment(User $user, array $data): RecurringPayment
    {
        return DB::transaction(function () use ($user, $data) {
            $rule = $user->recurringPayments()->create($data + ['is_active' => true]);

            $this->sync($rule, backfill: true);

            return $rule;
        });
    }

    /**
     * Replace the rule's settings; an absent end date or installment count means "never ends".
     * A new start date or interval applies from today on.
     *
     * @param  array{account_id: int, category_id: int, name: string, amount: numeric, interval_type: string, interval_value: int, start_date: string, end_date?: string|null, installments?: int|null, is_active?: bool}  $data
     */
    public function updateRecurringPayment(RecurringPayment $rule, array $data): RecurringPayment
    {
        return DB::transaction(function () use ($rule, $data) {
            $rule->fill($data + ['end_date' => null, 'installments' => null]);

            if ($rule->isDirty(['start_date', 'interval_type', 'interval_value'])) {
                $this->reschedule($rule);
            }

            $rule->save();

            // The one date of a rule that runs once may be a past one; other rules only get dates from today on.
            $this->sync($rule, backfill: $rule->installments === 1);

            return $rule;
        });
    }

    /**
     * Make room for a changed schedule: the untouched upcoming occurrences go, the ones that
     * stay (paid, skipped, past-due or edited by hand) are numbered without gaps, so that each
     * counts as one instalment, and the first new date that is still to come takes the number after them.
     */
    private function reschedule(RecurringPayment $rule): void
    {
        $today = now()->toDateString();

        $rule->payments()->pending()->where('is_overridden', false)->where('due_date', '>=', $today)->delete();

        $kept = $rule->payments()->orderBy('occurrence')->get();
        $datesToSkip = $this->datesAlreadyCovered($rule, $kept);
        $kept->each(fn (Payment $payment, int $position) => $payment->update(['occurrence' => $position]));

        $rule->first_occurrence = 0;

        while ($rule->installments !== 1 && $rule->dateFor($datesToSkip)->toDateString() < $today) {
            $datesToSkip++;
        }

        $rule->first_occurrence = $kept->count() - $datesToSkip;
    }

    /**
     * How many dates of the changed schedule the payments that stay already stand for. When the start
     * moves later by less than one interval, or earlier, every date only shifts: April's rent, paid on the 5th, is not
     * due again on the 20th. Any other change starts a new schedule.
     *
     * @param  Collection<int, Payment>  $kept
     */
    private function datesAlreadyCovered(RecurringPayment $rule, Collection $kept): int
    {
        $previous = (new RecurringPayment)->setRawAttributes($rule->getRawOriginal());
        $first = $previous->first_occurrence;

        if ($rule->isDirty(['interval_type', 'interval_value'])
            || $rule->start_date >= $previous->dateFor($first + 1)) {
            return 0;
        }

        $last = $kept->reject(fn (Payment $payment) => $payment->isPending() && $payment->due_date->toDateString() >= now()->toDateString())->max('occurrence');

        return $last === null ? 0 : max(0, $last - $first + 1);
    }

    /**
     * Delete the rule and what it still owes; its paid occurrences stay as history.
     */
    public function deleteRecurringPayment(RecurringPayment $rule): void
    {
        DB::transaction(fn () => $rule->delete());
    }

    /**
     * Bring the rule's occurrences in line with the rule as it is stored now. Idempotent.
     *
     * Paid and skipped occurrences are history and never change. Unpaid ones due
     * today or later follow the rule (an occurrence edited by hand keeps its own
     * amount, date, account and description) and are removed when the schedule no
     * longer has them (not those kept from before a schedule change); past-due unpaid ones are never deleted or moved. Missing
     * occurrences are created from today on (only a new rule backfills past ones,
     * so they can be marked paid). A paused rule loses only its untouched upcoming ones.
     */
    public function sync(RecurringPayment $rule, bool $backfill = false): void
    {
        DB::transaction(function () use ($rule, $backfill) {
            $rule->refresh();

            if ($rule->trashed()) {
                return;
            }

            $rule->load(['account', 'category', 'payments']);
            $today = now()->toDateString();
            $occurrences = $rule->payments->keyBy('occurrence');

            if ($rule->isPaused()) {
                $rule->payments()->pending()->where('is_overridden', false)->where('due_date', '>=', $today)->delete();
                $rule->unsetRelation('payments');

                return;
            }

            if ($rule->currency !== $rule->account->currency) {
                $rule->forceFill(['currency' => $rule->account->currency])->saveQuietly();
            }

            $targets = $rule->targetOccurrences();
            $shared = [
                'category_id' => $rule->category_id,
                'type' => PaymentType::from($rule->category->type->value),
            ];
            $fromRule = [
                ...$shared,
                'account_id' => $rule->account_id,
                'amount' => $rule->amount,
                'currency' => $rule->account->currency,
                'description' => $rule->name,
            ];

            $occurrences->filter(fn (Payment $payment) => $payment->isPending() && $payment->due_date->toDateString() >= $today)
                ->each(function (Payment $payment) use ($rule, $targets, $today, $shared, $fromRule) {
                    if (! isset($targets[$payment->occurrence])) {
                        // A lower number stayed on purpose when the schedule changed.
                        if ($payment->occurrence >= $rule->first_occurrence) {
                            $payment->delete();
                        }

                        return;
                    }

                    if ($payment->is_overridden) {
                        $payment->update($shared);

                        return;
                    }

                    $date = $targets[$payment->occurrence]->toDateString();

                    $payment->update([...$fromRule, 'due_date' => $date >= $today ? $date : $payment->due_date->toDateString()]);
                });

            foreach ($targets as $n => $date) {
                if (! $occurrences->has($n) && ($backfill || $date->toDateString() >= $today)) {
                    $rule->payments()->create([
                        ...$fromRule,
                        'user_id' => $rule->user_id,
                        'occurrence' => $n,
                        'due_date' => $date->toDateString(),
                    ]);
                }
            }

            $rule->unsetRelation('payments');
        });
    }

    /**
     * Daily maintenance: extends open-ended rules and applies rule edits to the schedule.
     * A rule that fails is reported and does not stop the others.
     */
    public function syncAll(): int
    {
        $count = 0;

        RecurringPayment::query()->each(function (RecurringPayment $rule) use (&$count) {
            try {
                $this->sync($rule);
                $count++;
            } catch (Throwable $e) {
                report($e);
            }
        });

        return $count;
    }

    /**
     * Statistics for a rule, in the user's primary currency.
     *
     * @return array{total_payments: int, paid_payments: int, unpaid_payments: int, total_paid_amount: float, total_pending_amount: float, next_due_date: string|null}
     */
    public function getStatistics(RecurringPayment $rule): array
    {
        $payments = $rule->payments()->with('transaction')->get();
        $user = $rule->user;

        $paid = $payments->filter->isPaid();
        $pending = $payments->filter->isPending();

        return [
            'total_payments' => $payments->count(),
            'paid_payments' => $paid->count(),
            'unpaid_payments' => $pending->count(),
            'total_paid_amount' => $this->currencyService->sumInPrimaryCurrency($paid->map(fn (Payment $payment) => $payment->transaction ?? $payment), 'amount', 'currency', $user),
            'total_pending_amount' => $this->currencyService->sumInPrimaryCurrency($pending, 'amount', 'currency', $user),
            'next_due_date' => $pending->sortBy('due_date')->first()?->due_date->toDateString(),
        ];
    }
}
