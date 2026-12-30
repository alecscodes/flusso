<?php

use App\Mcp\Servers\FlussoServer;
use App\Mcp\Tools;
use App\Models\Account;
use App\Models\Category;
use App\Models\Payment;
use App\Models\RecurringPayment;
use App\Models\Transaction;
use App\Models\User;
use App\Services\PaymentService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;

use function Pest\Laravel\actingAs;

test('marking a payment as paid books the planned amount today through the ledger', function () {
    $this->travelTo('2026-05-10 12:00:00');
    $user = User::factory()->create();
    $rule = plannedPayment($user, ['start_date' => '2026-05-01', 'installments' => 1, 'amount' => 100]);
    $payment = $rule->payments()->first();

    actingAs($user)->patch(route('payments.mark-paid', $payment))->assertRedirect();

    $transaction = Transaction::first();

    expect($payment->fresh()->transaction_id)->toBe($transaction->id)
        ->and($payment->fresh()->isPaid())->toBeTrue()
        ->and($transaction)->type->value->toBe('expense')->amount->toBe('100.00')->recurring_payment_id->toBe($rule->id)
        ->and($transaction->date->toDateString())->toBe('2026-05-10')
        ->and($rule->account->fresh()->balance)->toBe('900.00');
});

test('a payment can be paid with another amount, date and account', function () {
    $this->travelTo('2026-05-10 12:00:00');
    $user = User::factory()->create();
    $rule = plannedPayment($user, ['start_date' => '2026-05-01', 'installments' => 1, 'amount' => 13.70]);
    $cash = Account::factory()->create(['user_id' => $user->id, 'currency' => 'EUR', 'balance' => 50]);
    $payment = $rule->payments()->first();

    actingAs($user)->patch(route('payments.mark-paid', $payment), ['amount' => 14, 'date' => '2026-05-03', 'account_id' => $cash->id])->assertRedirect();

    expect($cash->fresh()->balance)->toBe('36.00')
        ->and($rule->account->fresh()->balance)->toBe('1000.00')
        ->and($payment->fresh()->amount)->toBe('13.70')
        ->and(Transaction::first())->amount->toBe('14.00')->account_id->toBe($cash->id)
        ->and(Transaction::first()->date->toDateString())->toBe('2026-05-03');
});

test('a paid payment is shown with the account it was paid from', function () {
    $this->travelTo('2026-05-10 12:00:00');
    $user = User::factory()->create();
    $rule = plannedPayment($user, ['start_date' => '2026-05-12', 'installments' => 1]);
    $cash = Account::factory()->create(['user_id' => $user->id, 'name' => 'Cash', 'currency' => 'EUR']);

    actingAs($user)->patch(route('payments.mark-paid', $rule->payments()->first()), ['account_id' => $cash->id])->assertRedirect();

    actingAs($user)->get(route('payments.index'))->assertInertia(fn ($page) => $page
        ->where('periodPayments.0.account_id', $rule->account_id)
        ->where('periodPayments.0.transaction.account.name', 'Cash'));
    actingAs($user)->get(route('planned-payments.show', $rule))->assertInertia(fn ($page) => $page
        ->where('recurringPayment.payments.0.transaction.account.name', 'Cash'));
});

test('an income payment books an income', function () {
    $user = User::factory()->create();
    $account = Account::factory()->create(['user_id' => $user->id, 'currency' => 'EUR', 'balance' => 0]);
    $salary = Category::factory()->create(['user_id' => $user->id, 'type' => 'income']);
    $rule = plannedPayment($user, ['category_id' => $salary->id, 'installments' => 1, 'amount' => 2000], $account);

    actingAs($user)->patch(route('payments.mark-paid', $rule->payments()->first()))->assertRedirect();

    expect($account->fresh()->balance)->toBe('2000.00');
});

test('deleting the transaction re-opens the payment', function (string $how) {
    $user = User::factory()->create();
    $rule = plannedPayment($user, ['installments' => 1, 'amount' => 100]);
    $payment = $rule->payments()->first();
    actingAs($user)->patch(route('payments.mark-paid', $payment))->assertRedirect();

    $transaction = Transaction::first();
    match ($how) {
        'list' => actingAs($user)->delete(route('transactions.destroy', $transaction))->assertRedirect(),
        'unpay' => actingAs($user)->patch(route('payments.mark-unpaid', $payment))->assertRedirect(),
        'force' => $transaction->forceDelete(),
    };

    expect($payment->fresh()->transaction_id)->toBeNull()
        ->and($payment->fresh()->isPending())->toBeTrue()
        ->and($rule->account->fresh()->balance)->toBe('1000.00');
})->with(['list', 'unpay', 'force']);

test('a payment can only be paid once and a skipped one cannot be paid', function () {
    $user = User::factory()->create();
    $rule = plannedPayment($user, ['installments' => 2]);
    [$first, $second] = $rule->payments()->orderBy('occurrence')->get()->all();

    actingAs($user)->patch(route('payments.mark-paid', $first))->assertRedirect();
    actingAs($user)->patch(route('payments.mark-paid', $first))->assertSessionHasErrors('payment');
    actingAs($user)->patch(route('payments.skip', $second))->assertRedirect();
    actingAs($user)->patch(route('payments.mark-paid', $second))->assertSessionHasErrors('payment');

    expect(Transaction::count())->toBe(1)
        ->and($rule->account->fresh()->balance)->toBe('990.00');
});

test('an occurrence can be edited and is then marked as overridden', function () {
    $user = User::factory()->create();
    $rule = plannedPayment($user, ['installments' => 2]);
    $payment = $rule->payments()->first();

    actingAs($user)->patch(route('payments.update', $payment), ['amount' => 55.5, 'due_date' => '2027-01-02', 'account_id' => $rule->account_id, 'description' => null])->assertRedirect();

    expect($payment->fresh())->amount->toBe('55.50')->is_overridden->toBeTrue()->description->toBeNull()
        ->and($payment->fresh()->due_date->toDateString())->toBe('2027-01-02');

    actingAs($user)->patch(route('payments.update', $payment), ['amount' => 0, 'due_date' => '2027-01-02', 'account_id' => $rule->account_id])
        ->assertSessionHasErrors('amount');
});

test('a payment that runs once can be deleted with its rule but a repeating one has to be skipped', function () {
    $user = User::factory()->create();
    $once = plannedPayment($user, ['installments' => 1]);
    $repeating = plannedPayment($user, ['installments' => 3]);

    actingAs($user)->delete(route('payments.destroy', $repeating->payments()->first()))->assertSessionHasErrors('payment');
    expect($repeating->payments()->count())->toBe(3);

    actingAs($user)->delete(route('payments.destroy', $once->payments()->first()))->assertRedirect(route('payments.index'));
    expect(RecurringPayment::find($once->id))->toBeNull()
        ->and(Payment::where('recurring_payment_id', $once->id)->count())->toBe(0);
});

test('the payments page splits overdue, this period and later and nothing is generated by viewing it', function () {
    $this->travelTo('2026-04-15 12:00:00');
    $user = User::factory()->create();
    $rule = plannedPayment($user, ['start_date' => '2026-03-10', 'installments' => 4]);
    $bare = RecurringPayment::factory()->create(['user_id' => $user->id, 'account_id' => $rule->account_id, 'category_id' => $rule->category_id]);
    $before = Payment::count();

    actingAs($user)->get(route('payments.index'))->assertInertia(fn ($page) => $page
        ->has('overduePayments', 2)   // 03-10, 04-10
        ->has('periodPayments', 0)    // period is the calendar month: 05-10 falls later
        ->has('laterPayments', 2)
        ->where('totals.overdue_count', 2)
        ->has('monthlyTotals', 2));
    actingAs($user)->get(route('dashboard'))->assertSuccessful();

    expect(Payment::count())->toBe($before)
        ->and($bare->payments()->count())->toBe(0);
});

test('paid and skipped payments of the period stay visible so they can be undone', function () {
    $this->travelTo('2026-04-15 12:00:00');
    $user = User::factory()->create();
    $rule = plannedPayment($user, ['start_date' => '2026-04-20', 'installments' => 3]);
    [$first, $second] = $rule->payments()->orderBy('occurrence')->get()->all();
    actingAs($user)->patch(route('payments.mark-paid', $first))->assertRedirect();
    actingAs($user)->patch(route('payments.skip', $second))->assertRedirect();

    actingAs($user)->get(route('payments.index'))->assertInertia(fn ($page) => $page
        ->has('overduePayments', 0)->has('periodPayments', 1)->has('laterPayments', 2)
        ->where('periodPayments.0.transaction_id', $first->fresh()->transaction_id)
        ->where('laterPayments.0.skipped_at', fn ($skipped) => $skipped !== null));
});

test('another user cannot touch my payments or rules', function () {
    $user = User::factory()->create();
    $stranger = User::factory()->create();
    $rule = plannedPayment($user, ['installments' => 2]);
    $payment = $rule->payments()->first();
    $account = Account::factory()->create(['user_id' => $stranger->id]);

    actingAs($stranger);
    $this->patch(route('payments.update', $payment), ['amount' => 5, 'due_date' => '2027-01-01', 'account_id' => $account->id])->assertForbidden();
    $this->delete(route('payments.destroy', $payment))->assertForbidden();
    $this->patch(route('payments.skip', $payment))->assertForbidden();
    $this->patch(route('payments.unskip', $payment))->assertForbidden();
    $this->patch(route('payments.mark-paid', $payment))->assertForbidden();
    $this->patch(route('payments.mark-unpaid', $payment))->assertForbidden();
    $this->get(route('planned-payments.show', $rule))->assertForbidden();
    $this->put(route('planned-payments.update', $rule), [])->assertForbidden();
    $this->delete(route('planned-payments.destroy', $rule))->assertForbidden();

    // ...and cannot book into someone else's account.
    actingAs($user)->patch(route('payments.mark-paid', $payment), ['account_id' => $account->id])->assertSessionHasErrors('account_id');
    actingAs($user)->patch(route('payments.update', $payment), ['amount' => 5, 'due_date' => '2027-01-01', 'account_id' => $account->id])->assertSessionHasErrors('account_id');

    expect($payment->fresh()->isPending())->toBeTrue();
});

test('the standalone payment creation route is gone', function () {
    expect(Route::has('payments.store'))->toBeFalse();
});

test('an occurrence needs a Y-m-d date and a sane amount to be edited or paid', function () {
    $user = User::factory()->create();
    $payment = plannedPayment($user, ['installments' => 1])->payments()->first();
    $edit = fn (array $overrides) => ['amount' => 12, 'due_date' => now()->addDay()->toDateString(), 'account_id' => $payment->account_id, ...$overrides];

    actingAs($user)->patch(route('payments.update', $payment), $edit(['due_date' => '15/04/2026']))->assertSessionHasErrors('due_date');
    actingAs($user)->patch(route('payments.update', $payment), $edit(['amount' => 10000000000]))->assertSessionHasErrors('amount');
    actingAs($user)->patch(route('payments.mark-paid', $payment), ['date' => '2026-04-15 10:00:00'])->assertSessionHasErrors('date');
    actingAs($user)->patch(route('payments.mark-paid', $payment), ['amount' => 10000000000])->assertSessionHasErrors('amount');

    expect($payment->fresh())->isPending()->toBeTrue()->is_overridden->toBeFalse();
});

test('deleting a one-time planned payment says the payment was deleted', function () {
    $user = User::factory()->create();
    $payment = plannedPayment($user, ['installments' => 1])->payments()->first();

    actingAs($user)->delete(route('payments.destroy', $payment))->assertRedirect(route('payments.index'))
        ->assertSessionHas('inertia.flash_data.toast.message', 'Payment deleted.');
});

test('marking unpaid an occurrence whose transaction is gone fails cleanly', function () {
    $user = User::factory()->create();
    $payment = plannedPayment($user, ['installments' => 1])->payments()->first();
    app(PaymentService::class)->markAsPaid($payment);
    DB::table('transactions')->update(['deleted_at' => now()]); // behind the observer's back

    actingAs($user)->patch(route('payments.mark-unpaid', $payment))->assertSessionHasErrors('payment');
});

test('an occurrence takes the currency of its account without asking for it again', function () {
    $user = User::factory()->create();
    $eur = Account::factory()->create(['user_id' => $user->id, 'currency' => 'EUR']);
    $ron = Account::factory()->create(['user_id' => $user->id, 'currency' => 'RON']);
    $rule = plannedPayment($user, ['installments' => 1], $eur);
    $payment = $rule->payments()->first();

    app(PaymentService::class)->updatePayment($payment, ['amount' => 20, 'due_date' => now()->toDateString(), 'account_id' => $ron->id]);
    expect($payment->fresh()->currency)->toBe('RON');

    DB::enableQueryLog();
    Payment::create([
        'user_id' => $user->id, 'account_id' => $eur->id, 'category_id' => $rule->category_id, 'recurring_payment_id' => $rule->id,
        'occurrence' => 5, 'type' => 'expense', 'amount' => 5, 'currency' => 'EUR', 'due_date' => now()->toDateString(),
    ]);
    $accountReads = collect(DB::getQueryLog())->filter(fn (array $query) => str_starts_with($query['query'], 'select') && str_contains($query['query'], 'from "accounts"'));

    expect($accountReads)->toBeEmpty();
});

test('paying from an account in another currency needs the amount', function () {
    $this->travelTo('2026-05-10 12:00:00');
    $user = User::factory()->create();
    $ron = Account::factory()->create(['user_id' => $user->id, 'currency' => 'RON', 'balance' => 500]);
    $payment = plannedPayment($user, ['installments' => 1, 'start_date' => '2026-05-12', 'amount' => 20])->payments()->first();

    actingAs($user)->patch(route('payments.mark-paid', $payment), ['account_id' => $ron->id])->assertSessionHasErrors('amount');
    FlussoServer::actingAs($user)->tool(Tools\MarkPaymentPaid::class, ['id' => $payment->id, 'account_id' => $ron->id])->assertHasErrors(['Enter the amount in the currency of the account you pay from.']);
    expect(Transaction::count())->toBe(0);

    actingAs($user)->patch(route('payments.mark-paid', $payment), ['account_id' => $ron->id, 'amount' => 100])->assertSessionHasNoErrors();
    expect($ron->fresh()->balance)->toBe('400.00');
});

test('paying, skipping and unskipping the same stale payment twice only works once', function () {
    $user = User::factory()->create();
    $rule = plannedPayment($user, ['installments' => 2]);
    $first = Payment::where('occurrence', 0)->sole();
    $second = Payment::where('occurrence', 1)->sole();
    $service = app(PaymentService::class);

    $staleCopy = Payment::find($first->id);
    $service->markAsPaid($first);

    expect(fn () => $service->markAsPaid($staleCopy))->toThrow(ValidationException::class)
        ->and(Transaction::count())->toBe(1)
        ->and($rule->account->fresh()->balance)->toBe('990.00');

    $staleCopy = Payment::find($second->id);
    $service->skip($second);
    expect(fn () => $service->skip($staleCopy))->toThrow(ValidationException::class);

    $staleCopy = Payment::find($second->id);
    $service->unskip($second);
    expect(fn () => $service->unskip($staleCopy))->toThrow(ValidationException::class)
        ->and($second->fresh()->skipped_at)->toBeNull();
});

test('a skipped payment the schedule no longer has stays skipped when it is restored', function (array $change) {
    $this->travelTo('2026-04-15 12:00:00');
    $user = User::factory()->create();
    $rule = plannedPayment($user, ['start_date' => '2026-05-10', 'installments' => 3]);
    $payment = $rule->payments()->where('occurrence', 2)->first();
    actingAs($user)->patch(route('payments.skip', $payment))->assertRedirect();
    actingAs($user)->put(route('planned-payments.update', $rule), plannedPaymentInput($rule, $change))->assertSessionHasNoErrors();

    $message = 'The planned payment is paused or no longer has this date. Resume or change it first.';
    actingAs($user)->patch(route('payments.unskip', $payment))->assertSessionHasErrors(['payment' => $message]);
    FlussoServer::actingAs($user)->tool(Tools\UnskipPayment::class, ['id' => $payment->id])->assertHasErrors([$message]);

    expect($payment->fresh()->skipped_at)->not->toBeNull();
})->with([
    'paused' => [['is_active' => false]],
    'shortened' => [['installments' => 2]],
]);

test('deleting the payment of a rule shortened to one leaves the others it still owes', function () {
    $this->travelTo('2026-04-15 12:00:00');
    $user = User::factory()->create();
    $rule = plannedPayment($user, ['start_date' => '2026-03-10', 'installments' => 4]);
    actingAs($user)->put(route('planned-payments.update', $rule), plannedPaymentInput($rule, ['installments' => 1]))->assertSessionHasNoErrors();

    actingAs($user)->delete(route('payments.destroy', $rule->payments()->first()))
        ->assertSessionHasErrors(['payment' => 'A repeating payment cannot be deleted. Skip it instead.']);

    expect($rule->payments()->orderBy('due_date')->pluck('due_date')->map->toDateString()->all())->toBe(['2026-03-10', '2026-04-10'])
        ->and(RecurringPayment::find($rule->id))->not->toBeNull();
});

test('a payment planned on an archived account is only paid from an account chosen for it', function () {
    $this->travelTo('2026-04-15 12:00:00');
    $user = User::factory()->create();
    $rule = plannedPayment($user, ['start_date' => '2026-04-10', 'installments' => 1, 'amount' => 30]);
    $payment = $rule->payments()->first();
    $cash = Account::factory()->create(['user_id' => $user->id, 'currency' => 'EUR', 'balance' => 50]);
    actingAs($user)->delete(route('accounts.destroy', $rule->account_id))->assertRedirect();

    $message = 'Choose an account: the planned one is archived.';
    actingAs($user)->patch(route('payments.mark-paid', $payment))->assertSessionHasErrors(['account_id' => $message]);
    FlussoServer::actingAs($user)->tool(Tools\MarkPaymentPaid::class, ['id' => $payment->id])->assertHasErrors([$message]);
    expect(Transaction::count())->toBe(0);

    actingAs($user)->patch(route('payments.mark-paid', $payment), ['account_id' => $cash->id])->assertSessionHasNoErrors();
    expect($cash->fresh()->balance)->toBe('20.00')
        ->and($payment->fresh()->isPaid())->toBeTrue();
});

test('undoing a paid payment of a deleted rule leaves nothing owed behind', function (string $how) {
    $user = User::factory()->create();
    $rule = plannedPayment($user, ['installments' => 1, 'amount' => 100]);
    $payment = $rule->payments()->first();
    actingAs($user)->patch(route('payments.mark-paid', $payment))->assertRedirect();
    actingAs($user)->delete(route('planned-payments.destroy', $rule))->assertRedirect();

    match ($how) {
        'list' => actingAs($user)->delete(route('transactions.destroy', Transaction::first()))->assertRedirect(),
        'unpay' => actingAs($user)->patch(route('payments.mark-unpaid', $payment))->assertSessionHasNoErrors(),
        'tool' => FlussoServer::actingAs($user)->tool(Tools\MarkPaymentUnpaid::class, ['id' => $payment->id])->assertOk()->assertSee('"payment":null'),
    };

    expect(Payment::count())->toBe(0)
        ->and(Transaction::count())->toBe(0)
        ->and($rule->account->fresh()->balance)->toBe('1000.00');
})->with(['list', 'unpay', 'tool']);

test('the dates of a payment stay between 1900 and 2100 and its account is one id', function () {
    $user = User::factory()->create();
    $payment = plannedPayment($user, ['installments' => 1])->payments()->first();
    $edit = fn (string $date) => ['amount' => 12, 'due_date' => $date, 'account_id' => $payment->account_id];

    foreach (['1899-12-31', '2101-01-01'] as $date) {
        actingAs($user)->patch(route('payments.update', $payment), $edit($date))->assertSessionHasErrors('due_date');
        actingAs($user)->patch(route('payments.mark-paid', $payment), ['date' => $date])->assertSessionHasErrors('date');
    }

    actingAs($user)->patch(route('payments.mark-paid', $payment), ['account_id' => [[$payment->account_id]]])->assertSessionHasErrors('account_id');

    expect($payment->fresh())->isPending()->toBeTrue()->is_overridden->toBeFalse();
});

test('what is left after the planned payments is rounded to cents', function () {
    $this->travelTo('2026-04-15 12:00:00');
    $user = User::factory()->create();
    $account = Account::factory()->create(['user_id' => $user->id, 'currency' => 'EUR', 'balance' => 100.30]);

    foreach (['One', 'Two', 'Three'] as $name) {
        plannedPayment($user, ['name' => $name, 'start_date' => '2026-04-20', 'installments' => 1, 'amount' => 13.70], $account);
    }

    actingAs($user)->get(route('payments.index'))->assertInertia(fn ($page) => $page
        ->where('totals.period_amount', 41.1)
        ->where('totals.balance_after_planned', 59.2));
});
