<?php

use App\Mcp\Servers\FlussoServer;
use App\Mcp\Tools\GetOverview;
use App\Models\Account;
use App\Models\CurrencyExchangeRate;
use App\Models\Transaction;
use App\Models\User;
use App\Services\CurrencyService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Inertia\Testing\AssertableInertia;

use function Pest\Laravel\actingAs;

test('a missing rate is looked up and warned about once per request, not once per conversion', function () {
    Http::fake(['*' => Http::response([], 500)]);
    Log::spy();
    $currency = app(CurrencyService::class);

    expect($currency->getRate('EUR', 'USD'))->toBeNull()
        ->and($currency->convert(10, 'EUR', 'USD'))->toBeNull()
        ->and($currency->getRate('EUR', 'USD'))->toBeNull();

    Log::shouldHaveReceived('warning')->withArgs(fn (string $message) => $message === 'No exchange rate available')->once();
});

test('a stale stored rate may be shown but is never used for a write', function () {
    Http::fake(['*' => Http::response([], 500)]);
    CurrencyExchangeRate::create(['from_currency' => 'eur', 'to_currency' => 'ron', 'rate' => 4.9, 'date' => '2020-01-01']);
    $currency = app(CurrencyService::class);

    expect($currency->getRate('EUR', 'RON'))->toBe(4.9)
        ->and($currency->getRate('EUR', 'RON', allowStale: false))->toBeNull();
});

test('a cross-currency transfer without the amount received is refused when only an old rate exists', function () {
    Http::fake(['*' => Http::response([], 500)]);
    CurrencyExchangeRate::create(['from_currency' => 'eur', 'to_currency' => 'ron', 'rate' => 4.9, 'date' => '2020-01-01']);
    $user = User::factory()->create();
    $eur = Account::factory()->create(['user_id' => $user->id, 'currency' => 'EUR', 'balance' => 100]);
    $ron = Account::factory()->create(['user_id' => $user->id, 'currency' => 'RON', 'balance' => 0]);

    actingAs($user)->post(route('transactions.store'), [
        'type' => 'transfer', 'account_id' => $eur->id, 'to_account_id' => $ron->id, 'amount' => 20, 'date' => now()->toDateString(),
    ])->assertSessionHasErrors('to_amount');

    expect(Transaction::count())->toBe(0);
});

test('the primary currency is resolved per user, not once per request', function () {
    $currency = app(CurrencyService::class);
    $euroUser = User::factory()->create();
    $leuUser = User::factory()->create();
    Account::factory()->create(['user_id' => $euroUser->id, 'currency' => 'EUR']);
    Account::factory()->create(['user_id' => $leuUser->id, 'currency' => 'RON']);

    expect($currency->getPrimaryCurrency($euroUser))->toBe('EUR')
        ->and($currency->getPrimaryCurrency($leuUser))->toBe('RON');
});

test('the currency service lives for one request only', function () {
    $first = app(CurrencyService::class);

    expect(app(CurrencyService::class))->toBe($first);

    app()->forgetScopedInstances();

    expect(app(CurrencyService::class))->not->toBe($first);
});

test('when the rate API is down the latest stored rate is used and the failure is remembered', function () {
    Http::fake(['*' => Http::response([], 500)]);
    $currency = app(CurrencyService::class);

    CurrencyExchangeRate::create(['from_currency' => 'eur', 'to_currency' => 'ron', 'rate' => 4.9, 'date' => '2020-01-01']);
    CurrencyExchangeRate::create(['from_currency' => 'eur', 'to_currency' => 'ron', 'rate' => 5.0, 'date' => '2020-02-01']);

    expect($currency->getRate('EUR', 'RON'))->toBe(5.0);
    $calls = count(Http::recorded());
    expect($calls)->toBe(2)
        ->and($currency->getRate('EUR', 'RON'))->toBe(5.0)
        ->and(count(Http::recorded()))->toBe($calls);

    // Nothing stored either: still only one attempt per outage.
    expect($currency->getRate('EUR', 'USD'))->toBeNull();
    $calls = count(Http::recorded());
    expect($currency->getRate('EUR', 'USD'))->toBeNull()
        ->and(count(Http::recorded()))->toBe($calls);
});

test('an answer that holds no usable rate counts as no rate, never as an error', function (mixed $answer) {
    Http::fake(['*' => Http::response(json_encode($answer))]);

    actingAs(User::factory()->create())->getJson(route('currency.rates', ['from' => 'EUR', 'to' => 'RON']))->assertNotFound();

    expect(CurrencyExchangeRate::count())->toBe(0);
})->with([
    'a text' => ['maintenance'],
    'a text for the currency' => [['eur' => 'maintenance']],
    'a text for the rate' => [['eur' => ['ron' => 'n/a']]],
]);

test('the rate endpoint offers today\'s rate but never an old one, which the form would save', function () {
    $this->travelTo('2026-04-15 12:00:00');
    CurrencyExchangeRate::create(['from_currency' => 'eur', 'to_currency' => 'ron', 'rate' => 4.9, 'date' => '2026-04-14']);
    Http::fakeSequence('*')->push([], 500)->push([], 500)->push(['eur' => ['usd' => 1.12345678]]);
    $user = User::factory()->create();

    actingAs($user)->getJson(route('currency.rates', ['from' => 'EUR', 'to' => 'RON']))->assertNotFound();
    // Rounded as it is stored, so the first conversion of the day equals the later ones.
    actingAs($user)->getJson(route('currency.rates', ['from' => 'EUR', 'to' => 'USD']))
        ->assertExactJson(['rate' => 1.123457]);

    $stored = CurrencyExchangeRate::where('to_currency', 'usd')->sole();
    expect($stored->rate)->toBe('1.123457')
        ->and($stored->from_currency)->toBe('eur')
        ->and($stored->date->toDateString())->toBe('2026-04-15');
});

test('the rate endpoint only looks up three letters and is throttled', function () {
    $user = User::factory()->create();

    foreach (['../', 'a?b', '123'] as $currency) {
        actingAs($user)->getJson(route('currency.rates', ['from' => $currency, 'to' => $currency]))->assertJsonValidationErrors(['from', 'to']);
    }

    foreach (range(4, 60) as $attempt) {
        actingAs($user)->getJson(route('currency.rates', ['from' => 'EUR', 'to' => 'EUR']))->assertSuccessful();
    }

    actingAs($user)->getJson(route('currency.rates', ['from' => 'EUR', 'to' => 'EUR']))->assertTooManyRequests();
});

test('a currency without a rate is left out of the totals and named on the page', function () {
    Http::fake(['*' => Http::response([], 500)]);
    $user = User::factory()->create();
    Account::factory()->create(['user_id' => $user->id, 'currency' => 'EUR', 'balance' => 100]);
    Account::factory()->create(['user_id' => $user->id, 'currency' => 'RON', 'balance' => 500]);

    actingAs($user)->get(route('dashboard'))->assertInertia(fn (AssertableInertia $page) => $page
        ->where('totalBalance', 100)
        ->where('missingRates', ['RON']));

    FlussoServer::actingAs($user)->tool(GetOverview::class)->assertSee(['"total_balance":100', '"missing_rates":["RON"]']);
});

test('no currency is named when every rate is known', function () {
    Http::fake(['*' => Http::response(['ron' => ['eur' => 0.2]])]);
    $user = User::factory()->create();
    Account::factory()->create(['user_id' => $user->id, 'currency' => 'EUR', 'balance' => 100]);
    Account::factory()->create(['user_id' => $user->id, 'currency' => 'RON', 'balance' => 500]);

    actingAs($user)->get(route('dashboard'))->assertInertia(fn (AssertableInertia $page) => $page
        ->where('totalBalance', 200)
        ->where('missingRates', []));
});

test('a transfer that would receive less than a cent asks for the amount received', function () {
    Http::fake(['*' => Http::response(['ron' => ['eur' => 0.2]])]);
    $user = User::factory()->create();
    $ron = Account::factory()->create(['user_id' => $user->id, 'currency' => 'RON', 'balance' => 100]);
    $eur = Account::factory()->create(['user_id' => $user->id, 'currency' => 'EUR', 'balance' => 0]);

    actingAs($user)->post(route('transactions.store'), [
        'type' => 'transfer', 'account_id' => $ron->id, 'to_account_id' => $eur->id, 'amount' => 0.01, 'date' => '2026-03-10',
    ])->assertSessionHasErrors(['to_amount' => 'At today\'s exchange rate less than 0.01 would arrive. Enter the amount received.']);

    expect(Transaction::count())->toBe(0)
        ->and($ron->fresh()->balance)->toBe('100.00');
});

test('the rate is fetched before the database is locked for the write', function () {
    // The test itself runs in one transaction.
    $levels = [];
    Http::fake(function () use (&$levels) {
        $levels[] = DB::transactionLevel();

        return Http::response(['eur' => ['ron' => 5.0, 'usd' => 1.1]]);
    });
    $user = User::factory()->create();
    $eur = Account::factory()->create(['user_id' => $user->id, 'currency' => 'EUR', 'balance' => 100]);
    $ron = Account::factory()->create(['user_id' => $user->id, 'currency' => 'RON', 'balance' => 0]);
    $usd = Account::factory()->create(['user_id' => $user->id, 'currency' => 'USD', 'balance' => 0]);
    $transfer = ['type' => 'transfer', 'account_id' => $eur->id, 'to_account_id' => $ron->id, 'amount' => 20, 'date' => '2026-03-10'];

    actingAs($user)->post(route('transactions.store'), $transfer)->assertSessionHasNoErrors();
    actingAs($user)->put(route('transactions.update', Transaction::sole()), [...$transfer, 'to_account_id' => $usd->id])->assertSessionHasNoErrors();

    expect($levels)->toBe([1, 1])
        ->and($ron->fresh()->balance)->toBe('0.00')
        ->and($usd->fresh()->balance)->toBe('22.00');
});
