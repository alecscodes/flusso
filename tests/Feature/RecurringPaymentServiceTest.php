<?php

use App\Models\Account;
use App\Models\Category;
use App\Models\Payment;
use App\Models\RecurringPayment;
use App\Models\User;
use App\Services\AccountService;
use App\Services\CategoryService;
use App\Services\PaymentService;
use App\Services\RecurringPaymentService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;

use function Pest\Laravel\actingAs;

function dueDates(RecurringPayment $rule): array
{
    return $rule->payments()->orderBy('occurrence')->get()->map(fn (Payment $payment) => $payment->due_date->toDateString())->all();
}

/**
 * The first occurrences as "number date state".
 *
 * @return list<string>
 */
function scheduleRows(RecurringPayment $rule, int $limit = 50): array
{
    return $rule->payments()->orderBy('occurrence')->limit($limit)->get()->map(fn (Payment $payment) => $payment->occurrence.' '.$payment->due_date->toDateString().' '.match (true) {
        $payment->isPaid() => 'paid',
        $payment->skipped_at !== null => 'skipped',
        $payment->is_overridden => 'edited',
        default => 'due',
    })->all();
}

/**
 * Pays the first occurrences of a rule.
 */
function payFirst(RecurringPayment $rule, int $count): void
{
    foreach ($rule->payments()->orderBy('occurrence')->limit($count)->get() as $payment) {
        actingAs($rule->user)->patch(route('payments.mark-paid', $payment))->assertSessionHasNoErrors();
    }
}

/**
 * Edits a rule through the form.
 *
 * @param  array<string, mixed>  $overrides
 */
function editRule(RecurringPayment $rule, array $overrides): void
{
    actingAs($rule->user)->put(route('planned-payments.update', $rule), plannedPaymentInput($rule->fresh(), $overrides))->assertSessionHasNoErrors();
}

test('an installment plan is generated up front and editing it changes the unpaid payments from today on', function () {
    $this->travelTo('2026-04-15 12:00:00');
    $user = User::factory()->create();

    $rule = plannedPayment($user, ['start_date' => '2026-03-10', 'installments' => 4, 'amount' => 10]);

    expect(dueDates($rule))->toBe(['2026-03-10', '2026-04-10', '2026-05-10', '2026-06-10']);

    app(RecurringPaymentService::class)->updateRecurringPayment($rule, [
        'name' => 'Rent', 'account_id' => $rule->account_id, 'category_id' => $rule->category_id, 'amount' => 12,
        'interval_type' => 'months', 'interval_value' => 1, 'start_date' => '2026-03-10', 'installments' => 3,
    ]);

    // The two past-due ones keep their values; the future one follows the rule; the 4th is gone.
    expect($rule->payments()->orderBy('occurrence')->pluck('amount')->all())->toBe(['10.00', '10.00', '12.00'])
        ->and(dueDates($rule))->toBe(['2026-03-10', '2026-04-10', '2026-05-10']);
});

test('shortening the end date deletes the extra unpaid payments and clearing it restores them', function () {
    $this->travelTo('2026-01-15 12:00:00');
    $user = User::factory()->create();
    $rule = plannedPayment($user, ['start_date' => '2026-01-20']);
    $input = plannedPaymentInput($rule);

    expect($rule->payments()->count())->toBe(12);

    app(RecurringPaymentService::class)->updateRecurringPayment($rule, [...$input, 'end_date' => '2026-03-31']);
    expect(dueDates($rule))->toBe(['2026-01-20', '2026-02-20', '2026-03-20']);

    app(RecurringPaymentService::class)->updateRecurringPayment($rule, $input);
    expect($rule->fresh()->end_date)->toBeNull()
        ->and($rule->payments()->count())->toBe(12);
});

test('a rule without an end is scheduled a year ahead and the daily command extends it', function () {
    $this->travelTo('2026-01-15 12:00:00');
    $user = User::factory()->create();
    $rule = plannedPayment($user, ['start_date' => '2026-01-15']);

    expect($rule->payments()->count())->toBe(13)
        ->and(dueDates($rule)[12])->toBe('2027-01-15');

    $this->travelTo('2026-03-01 08:00:00');
    $this->artisan('payments:sync')->assertSuccessful();

    expect($rule->payments()->count())->toBe(14)
        ->and(dueDates($rule)[13])->toBe('2027-02-15');

    $this->artisan('payments:sync')->assertSuccessful();
    expect($rule->payments()->count())->toBe(14);
});

test('month end dates never drift', function () {
    $this->travelTo('2026-01-01 12:00:00');
    $user = User::factory()->create();

    $rule = plannedPayment($user, ['start_date' => '2026-01-31', 'installments' => 5]);

    expect(dueDates($rule))->toBe(['2026-01-31', '2026-02-28', '2026-03-31', '2026-04-30', '2026-05-31']);

    $yearly = plannedPayment($user, ['start_date' => '2024-02-29', 'interval_type' => 'years', 'installments' => 3]);
    expect(dueDates($yearly))->toBe(['2024-02-29', '2025-02-28', '2026-02-28']);
});

test('days and weeks intervals count from the start date', function () {
    $this->travelTo('2026-01-01 12:00:00');
    $user = User::factory()->create();

    expect(dueDates(plannedPayment($user, ['start_date' => '2026-01-01', 'interval_type' => 'weeks', 'interval_value' => 2, 'installments' => 3])))
        ->toBe(['2026-01-01', '2026-01-15', '2026-01-29'])
        ->and(dueDates(plannedPayment($user, ['start_date' => '2026-01-01', 'interval_type' => 'days', 'interval_value' => 10, 'installments' => 3])))
        ->toBe(['2026-01-01', '2026-01-11', '2026-01-21']);
});

test('an occurrence edited by hand keeps its values when the rule changes', function () {
    $this->travelTo('2026-01-01 12:00:00');
    $user = User::factory()->create();
    $rule = plannedPayment($user, ['start_date' => '2026-02-01', 'installments' => 3, 'amount' => 13.70]);
    $edited = $rule->payments()->where('occurrence', 1)->first();

    actingAs($user)->patch(route('payments.update', $edited), [
        'amount' => 14, 'due_date' => '2026-03-05', 'account_id' => $rule->account_id, 'description' => 'Rounded up',
    ])->assertRedirect();

    $newCategory = Category::factory()->create(['user_id' => $user->id, 'type' => 'income']);
    app(RecurringPaymentService::class)->updateRecurringPayment($rule, [
        'name' => 'Salary', 'account_id' => $rule->account_id, 'category_id' => $newCategory->id, 'amount' => 20,
        'interval_type' => 'months', 'interval_value' => 1, 'start_date' => '2026-02-01', 'installments' => 3,
    ]);

    $payments = $rule->payments()->orderBy('occurrence')->get();

    expect($payments->pluck('amount')->all())->toBe(['20.00', '14.00', '20.00'])
        ->and($payments[1])->is_overridden->toBeTrue()->due_date->toDateString()->toBe('2026-03-05')->description->toBe('Rounded up')
        ->and($payments->pluck('type.value')->unique()->all())->toBe(['income']) // type follows the category
        ->and($payments[0]->description)->toBe('Salary');
});

test('a skipped occurrence is not created again and unskipping restores it', function () {
    $this->travelTo('2026-01-01 12:00:00');
    $user = User::factory()->create();
    $rule = plannedPayment($user, ['start_date' => '2026-02-01', 'installments' => 3]);
    $second = $rule->payments()->where('occurrence', 1)->first();

    actingAs($user)->patch(route('payments.skip', $second))->assertRedirect();
    app(RecurringPaymentService::class)->sync($rule);

    expect($rule->payments()->count())->toBe(3)
        ->and($second->fresh()->skipped_at)->not->toBeNull()
        ->and(Payment::pending()->where('recurring_payment_id', $rule->id)->count())->toBe(2);

    actingAs($user)->patch(route('payments.unskip', $second))->assertRedirect();

    expect($second->fresh()->skipped_at)->toBeNull();
});

test('paying the last installment finishes the rule and it leaves the active list', function () {
    $this->travelTo('2026-01-01 12:00:00');
    $user = User::factory()->create();
    $rule = plannedPayment($user, ['start_date' => '2026-01-01', 'installments' => 2]);
    $other = plannedPayment($user, ['name' => 'Forever', 'start_date' => '2026-01-01']);

    $statuses = fn () => collect(actingAs($user)->get(route('planned-payments.index'))->viewData('page')['props']['recurringPayments'])
        ->pluck('status', 'name')->map->value->all();

    expect($statuses())->toEqual(['Rent' => 'active', 'Forever' => 'active']);

    foreach ($rule->payments()->get() as $payment) {
        actingAs($user)->patch(route('payments.mark-paid', $payment))->assertRedirect();
    }

    expect($statuses())->toEqual(['Rent' => 'finished', 'Forever' => 'active']);
});

test('a skipped last installment also finishes the rule', function () {
    $this->travelTo('2026-01-01 12:00:00');
    $user = User::factory()->create();
    $rule = plannedPayment($user, ['start_date' => '2026-01-01', 'installments' => 1]);

    app(PaymentService::class)->skip($rule->payments()->first());

    expect($rule->fresh(['payments', 'account'])->status->value)->toBe('finished');
});

test('pausing removes only the future unpaid payments and resuming brings them back', function () {
    $this->travelTo('2026-04-15 12:00:00');
    $user = User::factory()->create();
    $rule = plannedPayment($user, ['start_date' => '2026-03-10', 'installments' => 5]);
    $paid = $rule->payments()->where('occurrence', 0)->first();
    actingAs($user)->patch(route('payments.mark-paid', $paid))->assertRedirect();

    $input = plannedPaymentInput($rule);

    app(RecurringPaymentService::class)->updateRecurringPayment($rule, [...$input, 'is_active' => false]);

    // paid (03-10) and past-due unpaid (04-10) stay; 05-10, 06-10, 07-10 are gone.
    expect(dueDates($rule))->toBe(['2026-03-10', '2026-04-10'])
        ->and($rule->fresh(['payments', 'account'])->status->value)->toBe('paused');

    app(RecurringPaymentService::class)->updateRecurringPayment($rule, [...$input, 'is_active' => true]);

    expect(dueDates($rule))->toBe(['2026-03-10', '2026-04-10', '2026-05-10', '2026-06-10', '2026-07-10']);
});

test('a rule on an archived account generates nothing and its leftovers never show as upcoming or overdue', function () {
    $this->travelTo('2026-04-15 12:00:00');
    $user = User::factory()->create();
    $account = Account::factory()->create(['user_id' => $user->id, 'currency' => 'EUR']);
    $rule = plannedPayment($user, ['start_date' => '2026-03-10'], $account);
    $pastDue = $rule->payments()->where('occurrence', 0)->first();

    // Archive without the service so a past-due row and an active rule are left behind.
    $account->delete();
    app(RecurringPaymentService::class)->sync($rule);

    expect($rule->fresh(['payments', 'account'])->status->value)->toBe('paused')
        ->and($rule->payments()->where('due_date', '>=', '2026-04-15')->count())->toBe(0)
        ->and(Payment::visible()->count())->toBe(0);

    actingAs($user)->get(route('dashboard'))->assertInertia(fn ($page) => $page
        ->has('overduePayments', 0)->has('upcomingPayments', 0));
    actingAs($user)->get(route('payments.index'))->assertInertia(fn ($page) => $page
        ->has('overduePayments', 0)->has('periodPayments', 0)->has('laterPayments', 0));

    // Archiving through the service clears what is still owed.
    $other = Account::factory()->create(['user_id' => $user->id, 'currency' => 'EUR']);
    $second = plannedPayment($user, ['start_date' => '2026-03-10'], $other);
    app(AccountService::class)->deleteAccount($other);

    expect($second->fresh()->is_active)->toBeFalse()
        ->and($second->payments()->where('due_date', '>=', '2026-04-15')->count())->toBe(0)
        ->and($second->payments()->count())->toBe(2) // past-due ones stay, hidden with the archived account
        ->and($pastDue->exists)->toBeTrue();
});

test('a deleted rule keeps its paid history and loses what is still owed', function () {
    $this->travelTo('2026-01-01 12:00:00');
    $user = User::factory()->create();
    $rule = plannedPayment($user, ['start_date' => '2026-01-01', 'installments' => 3]);
    actingAs($user)->patch(route('payments.mark-paid', $rule->payments()->where('occurrence', 0)->first()))->assertRedirect();

    actingAs($user)->delete(route('planned-payments.destroy', $rule))->assertRedirect(route('planned-payments.index'))->assertInertiaFlash('toast.message', 'Planned payment deleted.');

    expect(RecurringPayment::find($rule->id))->toBeNull()
        ->and(Payment::where('recurring_payment_id', $rule->id)->count())->toBe(1)
        ->and(Payment::visible()->count())->toBe(0)
        ->and(Payment::first()->recurringPayment->name)->toBe('Rent');

    $this->artisan('payments:sync')->assertSuccessful();
    expect(Payment::where('recurring_payment_id', $rule->id)->count())->toBe(1);
});

test('currency follows the account', function () {
    $user = User::factory()->create();
    $ron = Account::factory()->create(['user_id' => $user->id, 'currency' => 'RON']);

    $rule = plannedPayment($user, ['installments' => 1], $ron);

    expect($rule->currency)->toBe('RON')
        ->and($rule->payments()->first()->currency)->toBe('RON');
});

test('statistics count paid, pending and the next due date', function () {
    $this->travelTo('2026-01-01 12:00:00');
    $user = User::factory()->create();
    $rule = plannedPayment($user, ['start_date' => '2026-01-01', 'installments' => 3, 'amount' => 20]);
    actingAs($user)->patch(route('payments.mark-paid', $rule->payments()->where('occurrence', 0)->first()), ['amount' => 25])->assertRedirect();

    $stats = app(RecurringPaymentService::class)->getStatistics($rule);

    expect($stats)->toMatchArray(['total_payments' => 3, 'paid_payments' => 1, 'unpaid_payments' => 2, 'next_due_date' => '2026-02-01'])
        ->and(round($stats['total_paid_amount'], 2))->toBe(25.0);
});

test('a rule with an end date is only finished when no date is left before it ends', function () {
    $this->travelTo('2026-01-01 12:00:00');
    $user = User::factory()->create();
    $yearly = plannedPayment($user, ['start_date' => '2026-01-01', 'interval_type' => 'years', 'end_date' => '2029-06-01']);
    $short = plannedPayment($user, ['start_date' => '2026-01-01', 'interval_type' => 'years', 'end_date' => '2027-06-01']);

    // Only the first two years are scheduled so far (a year ahead), but 2028 and 2029 are still to come.
    expect($yearly->payments()->count())->toBe(2);

    foreach ([$yearly, $short] as $rule) {
        foreach ($rule->payments()->get() as $payment) {
            actingAs($user)->patch(route('payments.mark-paid', $payment))->assertRedirect();
        }
    }

    expect($yearly->fresh(['payments', 'account'])->status->value)->toBe('active')
        ->and($short->fresh(['payments', 'account'])->status->value)->toBe('finished');
});

test('the daily sync keeps working after the rule category is deleted', function () {
    $this->travelTo('2026-04-15 12:00:00');
    $user = User::factory()->create();
    $rule = plannedPayment($user, ['start_date' => '2026-04-10']);

    $rule->category->delete();
    $this->travelTo('2026-06-15 12:00:00');

    $this->artisan('payments:sync')->assertSuccessful();
    expect(dueDates($rule->fresh()))->toContain('2027-06-10');
});

test('resuming a paused rule does not resurrect the paused months as overdue', function () {
    $this->travelTo('2026-01-15 12:00:00');
    $user = User::factory()->create();
    $rule = plannedPayment($user, ['start_date' => '2026-01-20']);
    $input = plannedPaymentInput($rule);

    app(RecurringPaymentService::class)->updateRecurringPayment($rule, [...$input, 'is_active' => false]);
    expect($rule->payments()->count())->toBe(0);

    $this->travelTo('2026-05-15 12:00:00');
    app(RecurringPaymentService::class)->updateRecurringPayment($rule, [...$input, 'is_active' => true]);

    expect(dueDates($rule)[0])->toBe('2026-05-20');
});

test('a new rule backfills past occurrences so they can be marked paid', function () {
    $this->travelTo('2026-04-15 12:00:00');
    $rule = plannedPayment(User::factory()->create(), ['start_date' => '2026-02-10', 'installments' => 4]);

    expect(dueDates($rule))->toBe(['2026-02-10', '2026-03-10', '2026-04-10', '2026-05-10']);
});

test('unpaid past-due occurrences are never deleted when the schedule shrinks', function () {
    $this->travelTo('2026-04-15 12:00:00');
    $user = User::factory()->create();
    $rule = plannedPayment($user, ['start_date' => '2026-03-10', 'installments' => 4]);

    app(RecurringPaymentService::class)->updateRecurringPayment($rule, [
        'name' => 'Rent', 'account_id' => $rule->account_id, 'category_id' => $rule->category_id, 'amount' => 10,
        'interval_type' => 'months', 'interval_value' => 1, 'start_date' => '2026-03-10', 'installments' => 1,
    ]);

    // 04-10 is outside the new schedule but already due: still owed. The future ones are gone.
    expect(dueDates($rule))->toBe(['2026-03-10', '2026-04-10']);
});

test('an upcoming occurrence is never moved into the past by a sync', function () {
    $this->travelTo('2026-04-15 12:00:00');
    $rule = plannedPayment(User::factory()->create(), ['start_date' => '2026-05-10', 'installments' => 2, 'amount' => 10]);
    // What a rule edited before schedule changes were numbered can look like.
    DB::table('recurring_payments')->where('id', $rule->id)->update(['start_date' => '2026-04-10', 'amount' => 12]);

    app(RecurringPaymentService::class)->sync($rule);

    expect(dueDates($rule))->toBe(['2026-05-10', '2026-05-10'])
        ->and($rule->payments()->pluck('amount')->unique()->all())->toBe(['12.00']);
});

test('pausing keeps the occurrences edited by hand and hides every occurrence of a paused rule', function () {
    $this->travelTo('2026-04-15 12:00:00');
    $user = User::factory()->create();
    $rule = plannedPayment($user, ['start_date' => '2026-03-10', 'installments' => 4]);
    $edited = $rule->payments()->where('occurrence', 2)->first();
    app(PaymentService::class)->updatePayment($edited, ['amount' => 14, 'due_date' => '2026-05-12', 'account_id' => $rule->account_id]);

    app(RecurringPaymentService::class)->updateRecurringPayment($rule, [...plannedPaymentInput($rule), 'is_active' => false]);

    // Past-due 03-10 and 04-10 stay in the table, and so does the edited 05-12; none of them is listed.
    expect(dueDates($rule))->toBe(['2026-03-10', '2026-04-10', '2026-05-12'])
        ->and(Payment::visible()->count())->toBe(0)
        ->and(app(PaymentService::class)->getOverduePayments($user))->toHaveCount(0);
    actingAs($user)->get(route('payments.index'))->assertInertia(fn ($page) => $page
        ->has('overduePayments', 0)->has('periodPayments', 0)->has('laterPayments', 0));

    app(RecurringPaymentService::class)->updateRecurringPayment($rule, [...plannedPaymentInput($rule), 'is_active' => true]);

    expect(dueDates($rule))->toBe(['2026-03-10', '2026-04-10', '2026-05-12', '2026-06-10'])
        ->and($rule->payments()->where('occurrence', 2)->value('amount'))->toBe('14.00')
        ->and(app(PaymentService::class)->getOverduePayments($user))->toHaveCount(2);
});

test('changing a category type changes every unpaid occurrence, past-due ones too, but not paid ones', function () {
    $this->travelTo('2026-04-15 12:00:00');
    $user = User::factory()->create();
    $rule = plannedPayment($user, ['start_date' => '2026-03-10', 'installments' => 4]);
    app(PaymentService::class)->markAsPaid($rule->payments()->where('occurrence', 0)->first());

    app(CategoryService::class)->updateCategory($rule->category, ['name' => 'Salary', 'type' => 'income']);

    expect($rule->payments()->orderBy('occurrence')->get()->map(fn (Payment $payment) => $payment->type->value)->all())
        ->toBe(['expense', 'income', 'income', 'income']);
});

test('an account that changes currency takes every unpaid occurrence with it, edited ones too', function () {
    $this->travelTo('2026-04-15 12:00:00');
    $user = User::factory()->create();
    $account = Account::factory()->create(['user_id' => $user->id, 'currency' => 'EUR', 'is_savings' => false]);
    $rule = plannedPayment($user, ['start_date' => '2026-05-10', 'installments' => 3], $account);
    $edited = $rule->payments()->where('occurrence', 1)->first();
    app(PaymentService::class)->updatePayment($edited, ['amount' => 14, 'due_date' => '2026-06-12', 'account_id' => $account->id]);

    app(AccountService::class)->updateAccount($account, ['currency' => 'RON']);

    expect($rule->payments()->pluck('currency')->unique()->all())->toBe(['RON'])
        ->and($rule->fresh()->currency)->toBe('RON');
});

test('the daily sync reports a rule it cannot sync and carries on with the others', function () {
    Exceptions::fake();
    $user = User::factory()->create();
    $broken = plannedPayment($user, ['name' => 'Broken']);
    plannedPayment($user, ['name' => 'Fine']);
    DB::table('recurring_payments')->where('id', $broken->id)->update(['interval_type' => 'fortnights']);

    expect(app(RecurringPaymentService::class)->syncAll())->toBe(1);

    Exceptions::assertReported(ValueError::class);
});

test('changing a category\'s type changes the type of the pending payments that use it', function () {
    $user = User::factory()->create();
    $rule = plannedPayment($user, ['installments' => 3, 'start_date' => now()->addDay()->toDateString()]);

    app(CategoryService::class)->updateCategory($rule->category, ['type' => 'income']);

    expect($rule->payments()->pluck('type')->map->value->unique()->all())->toBe(['income']);
});

test('a payment still has its category after the category is deleted', function () {
    $user = User::factory()->create();
    $payment = plannedPayment($user, ['installments' => 1])->payments()->first();
    $payment->category->delete();

    expect($payment->fresh()->category)->not->toBeNull();
});

test('the daily sync works from the rules as they are, not as they were when it started', function () {
    $this->travelTo('2026-01-15 12:00:00');
    $user = User::factory()->create();
    plannedPayment($user, ['name' => 'First', 'start_date' => '2026-01-20']);
    $deleted = plannedPayment($user, ['name' => 'Deleted', 'start_date' => '2026-01-20']);
    $edited = plannedPayment($user, ['name' => 'Edited', 'start_date' => '2026-01-20', 'amount' => 10]);
    $this->travelTo('2026-02-25 08:00:00');

    // While the command extends the first rule, the owner deletes the second and edits the third.
    $changed = false;
    Payment::created(function () use (&$changed, $deleted, $edited) {
        if (! $changed) {
            $changed = true;
            app(RecurringPaymentService::class)->deleteRecurringPayment($deleted);
            app(RecurringPaymentService::class)->updateRecurringPayment($edited, plannedPaymentInput($edited, ['amount' => 25]));
        }
    });

    $this->artisan('payments:sync')->assertSuccessful();

    expect($changed)->toBeTrue()
        ->and($deleted->payments()->count())->toBe(0)
        ->and($edited->payments()->where('due_date', '>=', '2026-02-25')->pluck('amount')->unique()->all())->toBe(['25.00']);
});

test('a skipped payment follows the type of its category and the currency of its account', function () {
    $this->travelTo('2026-04-15 12:00:00');
    $user = User::factory()->create();
    $account = Account::factory()->create(['user_id' => $user->id, 'currency' => 'EUR']);
    $payment = plannedPayment($user, ['start_date' => '2026-04-10', 'installments' => 1], $account)->payments()->first();

    actingAs($user)->patch(route('payments.skip', $payment))->assertSessionHasNoErrors();
    actingAs($user)->put(route('categories.update', $payment->category_id), ['name' => 'Salary', 'type' => 'income'])->assertSessionHasNoErrors();
    actingAs($user)->put(route('accounts.update', $account), ['name' => 'Main', 'currency' => 'RON'])->assertSessionHasNoErrors();
    actingAs($user)->patch(route('payments.unskip', $payment))->assertSessionHasNoErrors();

    expect($payment->fresh())->isPending()->toBeTrue()->type->value->toBe('income')->currency->toBe('RON');
});

test('a changed schedule replaces the upcoming payments and leaves the history alone', function (array $rule, int $paid, array $change, int $count, array $rows) {
    $this->travelTo('2026-04-15 12:00:00');
    $rule = plannedPayment(User::factory()->create(), $rule);
    payFirst($rule, $paid);

    editRule($rule, $change);

    expect(scheduleRows($rule, count($rows)))->toBe($rows)
        ->and($rule->payments()->count())->toBe($count);

    $before = scheduleRows($rule);
    $this->artisan('payments:sync')->assertSuccessful();
    editRule($rule, ['amount' => 99]);

    expect(scheduleRows($rule))->toBe($before);
})->with([
    'a later start' => [
        ['start_date' => '2026-01-05'], 4, ['start_date' => '2026-05-20'], 15,
        ['0 2026-01-05 paid', '1 2026-02-05 paid', '2 2026-03-05 paid', '3 2026-04-05 paid', '4 2026-05-20 due', '5 2026-06-20 due'],
    ],
    'another day, this month already paid' => [
        ['start_date' => '2026-01-05'], 4, ['start_date' => '2026-01-20'], 15,
        ['0 2026-01-05 paid', '1 2026-02-05 paid', '2 2026-03-05 paid', '3 2026-04-05 paid', '4 2026-05-20 due', '5 2026-06-20 due'],
    ],
    'another day, paid ahead' => [
        ['start_date' => '2026-03-05'], 3, ['start_date' => '2026-03-20'], 13,
        ['0 2026-03-05 paid', '1 2026-04-05 paid', '2 2026-05-05 paid', '3 2026-06-20 due', '4 2026-07-20 due'],
    ],
    'another day, this month not paid yet' => [
        ['start_date' => '2026-01-18'], 3, ['start_date' => '2026-01-25'], 15,
        ['0 2026-01-18 paid', '1 2026-02-18 paid', '2 2026-03-18 paid', '3 2026-04-25 due', '4 2026-05-25 due'],
    ],
    'a single payment, corrected to a past date' => [
        ['start_date' => '2026-04-20', 'installments' => 1], 0, ['start_date' => '2026-04-10'], 1,
        ['0 2026-04-10 due'],
    ],
    'weekly to monthly, two past due' => [
        ['start_date' => '2026-03-19', 'interval_type' => 'weeks'], 2, ['interval_type' => 'months'], 16,
        ['0 2026-03-19 paid', '1 2026-03-26 paid', '2 2026-04-02 due', '3 2026-04-09 due', '4 2026-04-19 due', '5 2026-05-19 due'],
    ],
    'monthly to weekly' => [
        ['start_date' => '2026-01-01', 'end_date' => '2026-05-01'], 4, ['interval_type' => 'weeks'], 7,
        ['0 2026-01-01 paid', '1 2026-02-01 paid', '2 2026-03-01 paid', '3 2026-04-01 paid', '4 2026-04-16 due', '5 2026-04-23 due', '6 2026-04-30 due'],
    ],
    'installments count what is already there' => [
        ['start_date' => '2026-02-10', 'installments' => 5], 2, ['start_date' => '2026-05-20'], 5,
        ['0 2026-02-10 paid', '1 2026-03-10 paid', '2 2026-04-10 due', '3 2026-05-20 due', '4 2026-06-20 due'],
    ],
    'nothing paid yet, start in the past' => [
        ['start_date' => '2026-05-10', 'installments' => 3], 0, ['start_date' => '2026-03-10'], 3,
        ['0 2026-05-10 due', '1 2026-06-10 due', '2 2026-07-10 due'],
    ],
]);

test('changing the schedule there and back leaves it as it was', function () {
    $this->travelTo('2026-04-15 12:00:00');
    $rule = plannedPayment(User::factory()->create(), ['start_date' => '2026-01-05']);
    payFirst($rule, 4);
    $before = scheduleRows($rule);

    editRule($rule, ['interval_type' => 'weeks', 'start_date' => '2026-04-16']);
    expect(scheduleRows($rule))->not->toBe($before);

    editRule($rule, ['interval_type' => 'months', 'start_date' => '2026-01-05']);
    expect(scheduleRows($rule))->toBe($before);
});

test('a payment edited by hand or skipped before a schedule change survives it', function () {
    $this->travelTo('2026-04-15 12:00:00');
    $rule = plannedPayment(User::factory()->create(), ['start_date' => '2026-04-20', 'installments' => 5]);
    [$skipped, $edited] = $rule->payments()->orderBy('occurrence')->get()->all();
    actingAs($rule->user)->patch(route('payments.skip', $skipped))->assertSessionHasNoErrors();
    actingAs($rule->user)->patch(route('payments.update', $edited), ['amount' => 350, 'due_date' => '2026-06-12', 'account_id' => $rule->account_id])->assertSessionHasNoErrors();

    editRule($rule, ['start_date' => '2026-06-25']);
    actingAs($rule->user)->patch(route('payments.unskip', $skipped))->assertSessionHasNoErrors();
    $this->artisan('payments:sync')->assertSuccessful();

    expect(scheduleRows($rule))->toBe(['0 2026-04-20 due', '1 2026-06-12 edited', '2 2026-06-25 due', '3 2026-07-25 due', '4 2026-08-25 due'])
        ->and($edited->fresh()->amount)->toBe('350.00');
});

test('a payment edited far ahead does not cost any instalment when the schedule changes', function () {
    $this->travelTo('2026-04-15 12:00:00');
    $rule = plannedPayment(User::factory()->create(), ['start_date' => '2026-02-01', 'installments' => 12]);
    $november = $rule->payments()->where('due_date', '2026-11-01')->sole();
    actingAs($rule->user)->patch(route('payments.update', $november), ['amount' => 350, 'due_date' => '2026-11-01', 'account_id' => $rule->account_id])->assertSessionHasNoErrors();

    editRule($rule, ['start_date' => '2026-02-05']);

    expect(scheduleRows($rule))->toBe([
        '0 2026-02-01 due', '1 2026-03-01 due', '2 2026-04-01 due', '3 2026-11-01 edited',
        '4 2026-05-05 due', '5 2026-06-05 due', '6 2026-07-05 due', '7 2026-08-05 due',
        '8 2026-09-05 due', '9 2026-10-05 due', '10 2026-11-05 due', '11 2026-12-05 due',
    ]);
});

test('a schedule changed while the rule is paused applies when it resumes', function () {
    $this->travelTo('2026-04-15 12:00:00');
    $rule = plannedPayment(User::factory()->create(), ['start_date' => '2026-03-05']);
    payFirst($rule, 2);

    editRule($rule, ['start_date' => '2026-05-20', 'is_active' => false]);
    expect(scheduleRows($rule))->toBe(['0 2026-03-05 paid', '1 2026-04-05 paid']);

    $this->travelTo('2026-06-01 12:00:00');
    editRule($rule, ['is_active' => true]);
    expect(scheduleRows($rule, 4))->toBe(['0 2026-03-05 paid', '1 2026-04-05 paid', '3 2026-06-20 due', '4 2026-07-20 due']);
});
