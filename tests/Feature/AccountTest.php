<?php

use App\Models\Account;
use App\Models\Transaction;
use App\Models\User;
use App\Services\RecurringPaymentService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Mockery\MockInterface;

use function Pest\Laravel\actingAs;

test('user can create an account', function () {
    $user = User::factory()->create();

    actingAs($user)
        ->post(route('accounts.store'), [
            'name' => 'Test Account',
            'currency' => 'EUR',
            'balance' => 1000.00,
        ])
        ->assertRedirect(route('accounts.index'))
        ->assertInertiaFlash('toast.message', 'Account created.');

    expect(Account::where('user_id', $user->id)->count())->toBe(1);
    expect(Account::where('user_id', $user->id)->first())
        ->name->toBe('Test Account')
        ->currency->toBe('EUR')
        ->balance->toBe('1000.00');
});

test('user can update an account', function () {
    $user = User::factory()->create();
    $account = Account::factory()->create(['user_id' => $user->id]);

    actingAs($user)
        ->put(route('accounts.update', $account), [
            'name' => 'Updated Account',
            'currency' => 'USD',
            'balance' => 2000.00,
        ])
        ->assertRedirect(route('accounts.index'))
        ->assertInertiaFlash('toast.message', 'Account updated.');

    $account->refresh();
    expect($account->name)->toBe('Updated Account')
        ->and($account->currency)->toBe('USD');
});

test('user can delete an account', function () {
    $user = User::factory()->create();
    $account = Account::factory()->create(['user_id' => $user->id]);

    actingAs($user)
        ->delete(route('accounts.destroy', $account))
        ->assertRedirect(route('accounts.index'))
        ->assertInertiaFlash('toast.message', 'Account archived.');

    expect(Account::find($account->id))->toBeNull();
});

test('the currency of an account with transactions cannot change', function () {
    $user = User::factory()->create();
    $account = Account::factory()->create(['user_id' => $user->id, 'currency' => 'EUR']);
    $transaction = Transaction::factory()->create(['user_id' => $user->id, 'account_id' => $account->id, 'type' => 'expense']);

    $update = fn (string $currency) => actingAs($user)->put(route('accounts.update', $account), ['name' => 'Same', 'currency' => $currency]);

    $update('USD')->assertSessionHasErrors('currency');
    expect($account->fresh()->currency)->toBe('EUR');

    // Same currency and other fields still save; a deleted transaction still counts (it can be restored).
    $update('EUR')->assertSessionHasNoErrors();
    $transaction->delete();
    $update('USD')->assertSessionHasErrors('currency');
});

test('the currency of an account without transactions can change and its planned payments follow', function () {
    $user = User::factory()->create();
    $account = Account::factory()->create(['user_id' => $user->id, 'currency' => 'EUR']);
    $rule = plannedPayment($user, ['installments' => 2], $account);

    actingAs($user)->put(route('accounts.update', $account), ['name' => 'Switched', 'currency' => 'RON'])->assertRedirect();

    expect($account->fresh()->currency)->toBe('RON')
        ->and($rule->fresh()->currency)->toBe('RON')
        ->and($rule->payments()->pluck('currency')->unique()->all())->toBe(['RON']);
});

test('an account currency must be three letters', function (string $currency) {
    $user = User::factory()->create();
    $account = Account::factory()->create(['user_id' => $user->id, 'currency' => 'EUR']);

    actingAs($user)->post(route('accounts.store'), ['name' => 'New', 'currency' => $currency])->assertSessionHasErrors('currency');
    actingAs($user)->put(route('accounts.update', $account), ['name' => 'Same', 'currency' => $currency])->assertSessionHasErrors('currency');

    expect(Account::pluck('currency')->all())->toBe(['EUR']);
})->with(['123', '€€€', 'EU']);

test('a currency change that fails half-way changes nothing', function () {
    $user = User::factory()->create();
    $account = Account::factory()->create(['user_id' => $user->id, 'currency' => 'EUR']);
    $rule = plannedPayment($user, ['installments' => 2], $account);
    $this->partialMock(RecurringPaymentService::class, fn (MockInterface $mock) => $mock->shouldReceive('sync')->andThrow(new RuntimeException('Sync failed')));

    actingAs($user)->put(route('accounts.update', $account), ['name' => 'Switched', 'currency' => 'RON'])->assertServerError();

    expect($account->fresh()->currency)->toBe('EUR')
        ->and($rule->payments()->pluck('currency')->unique()->all())->toBe(['EUR']);
});

test('an account whose opening balance cannot be stored is not created', function () {
    $user = User::factory()->create();
    DB::listen(fn (QueryExecuted $query) => throw_if(str_starts_with($query->sql, 'update "accounts"'), RuntimeException::class, 'Interrupted'));

    actingAs($user)->post(route('accounts.store'), ['name' => 'Cash', 'currency' => 'EUR', 'balance' => 20])->assertServerError();

    expect(Account::count())->toBe(0);
});
