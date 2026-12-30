<?php

use App\Enums\StatementLineStatus;
use App\Models\Account;
use App\Models\Statement;
use App\Models\StatementLine;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Statements\StatementMatcher;

test('a line matches a transaction with the same amount within three days', function (string $transactionDate, bool $matches) {
    [, $account, $statement] = statementSetup();
    $line = statementLine($statement, -12.50, ['posted_on' => '2024-03-10']);
    $transaction = statementTransaction($account, $transactionDate, 12.50);

    $result = statementMatch($statement);

    expect($result)->toBe(['matched' => $matches ? 1 : 0, 'unmatched' => $matches ? 0 : 1])
        ->and($line->fresh()->match_status)->toBe($matches ? StatementLineStatus::Matched : StatementLineStatus::Unmatched)
        ->and($line->fresh()->matched_transaction_id)->toBe($matches ? $transaction->id : null);
})->with([
    'same day' => ['2024-03-10', true],
    'three days before' => ['2024-03-07', true],
    'three days after' => ['2024-03-13', true],
    'four days after' => ['2024-03-14', false],
    'a month away' => ['2024-04-10', false],
]);

test('the amount must be the same to the cent', function () {
    [, $account, $statement] = statementSetup();
    statementLine($statement, -12.50, ['posted_on' => '2024-03-10']);
    statementTransaction($account, '2024-03-10', 12.51);

    expect(statementMatch($statement))->toBe(['matched' => 0, 'unmatched' => 1]);
});

test('income and expenses both match on the absolute amount', function () {
    [, $account, $statement] = statementSetup();
    statementLine($statement, 1500.00, ['posted_on' => '2024-03-10']);
    statementTransaction($account, '2024-03-10', 1500.00, ['type' => 'income']);

    expect(statementMatch($statement))->toBe(['matched' => 1, 'unmatched' => 0]);
});

test('deleted transactions and other accounts or users never match', function () {
    [$user, $account, $statement] = statementSetup();
    statementLine($statement, -20.00, ['posted_on' => '2024-03-10']);

    statementTransaction($account, '2024-03-10', 20.00)->delete();
    statementTransaction(Account::factory()->create(['user_id' => $user->id]), '2024-03-10', 20.00);
    statementTransaction(Account::factory()->create(), '2024-03-10', 20.00);

    expect(statementMatch($statement))->toBe(['matched' => 0, 'unmatched' => 1]);
});

test('a transaction matches only one line', function () {
    [, $account, $statement] = statementSetup();
    $first = statementLine($statement, -2.00, ['posted_on' => '2024-03-10', 'description' => 'Coffee']);
    $second = statementLine($statement, -2.00, ['posted_on' => '2024-03-10', 'description' => 'Coffee']);
    $transaction = statementTransaction($account, '2024-03-10', 2.00);

    expect(statementMatch($statement))->toBe(['matched' => 1, 'unmatched' => 1])
        ->and($first->fresh()->matched_transaction_id)->toBe($transaction->id)
        ->and($second->fresh()->matched_transaction_id)->toBeNull();
});

test('overlapping statements of the same account match the same transactions', function () {
    [$user, $account, $statement] = statementSetup();
    $other = Statement::factory()->create(['user_id' => $user->id, 'account_id' => $account->id]);
    $transaction = statementTransaction($account, '2024-03-10', 2.00);

    statementLine($other, -2.00, ['posted_on' => '2024-03-10']);
    statementLine($statement, -2.00, ['posted_on' => '2024-03-10']);

    $matcher = app(StatementMatcher::class);

    expect(statementMatch($other))->toBe(['matched' => 1, 'unmatched' => 0])
        ->and(statementMatch($statement))->toBe(['matched' => 1, 'unmatched' => 0])
        ->and(StatementLine::query()->where('matched_transaction_id', $transaction->id)->count())->toBe(2);
});

test('ambiguous candidates leave the line unmatched and are listed as candidates', function () {
    [, $account, $statement] = statementSetup();
    $line = statementLine($statement, -9.99, ['posted_on' => '2024-03-10', 'description' => 'CARD PAYMENT']);
    $a = statementTransaction($account, '2024-03-10', 9.99, ['description' => 'Lunch']);
    $b = statementTransaction($account, '2024-03-10', 9.99, ['description' => 'Book']);

    $matcher = app(StatementMatcher::class);

    expect(statementMatch($statement))->toBe(['matched' => 0, 'unmatched' => 1]);

    $candidates = $matcher->lookUp($statement, $statement->account_id)['candidates'];

    expect(array_keys($candidates))->toBe([$line->id])
        ->and(collect($candidates[$line->id])->pluck('id')->sort()->values()->all())->toBe(collect([$a->id, $b->id])->sort()->values()->all());
});

test('a similar description or the exact date settles an ambiguity', function () {
    [, $account, $statement] = statementSetup();
    $netflix = statementLine($statement, -12.99, ['posted_on' => '2024-03-10', 'description' => 'NETFLIX.COM 12345']);
    $rent = statementTransaction($account, '2024-03-10', 12.99, ['description' => 'Rent share']);
    $subscription = statementTransaction($account, '2024-03-10', 12.99, ['description' => 'Netflix subscription']);

    $byDate = statementLine($statement, -5.00, ['posted_on' => '2024-03-20', 'description' => 'Unknown']);
    statementTransaction($account, '2024-03-22', 5.00);
    $exact = statementTransaction($account, '2024-03-20', 5.00);

    expect(statementMatch($statement))->toBe(['matched' => 2, 'unmatched' => 0])
        ->and($netflix->fresh()->matched_transaction_id)->toBe($subscription->id)
        ->and($byDate->fresh()->matched_transaction_id)->toBe($exact->id)
        ->and($rent->id)->not->toBe($subscription->id);
});

test('a transfer counts for both of its accounts', function () {
    $user = User::factory()->create();
    $from = Account::factory()->create(['user_id' => $user->id]);
    $to = Account::factory()->create(['user_id' => $user->id]);
    Transaction::factory()->transfer($to, 100)->create([
        'user_id' => $user->id, 'account_id' => $from->id, 'amount' => 100, 'date' => '2024-03-10', 'description' => null,
    ]);

    $outStatement = Statement::factory()->create(['user_id' => $user->id, 'account_id' => $from->id]);
    $inStatement = Statement::factory()->create(['user_id' => $user->id, 'account_id' => $to->id]);
    statementLine($outStatement, -100.00, ['posted_on' => '2024-03-10']);
    statementLine($inStatement, 100.00, ['posted_on' => '2024-03-11']);

    $matcher = app(StatementMatcher::class);

    expect(statementMatch($outStatement))->toBe(['matched' => 1, 'unmatched' => 0])
        ->and(statementMatch($inStatement))->toBe(['matched' => 1, 'unmatched' => 0]);
});

test('a transfer between currencies matches the amount that arrived', function () {
    $user = User::factory()->create();
    $from = Account::factory()->create(['user_id' => $user->id, 'currency' => 'EUR']);
    $to = Account::factory()->create(['user_id' => $user->id, 'currency' => 'RON']);
    Transaction::factory()->transfer($to, 497.50)->create([
        'user_id' => $user->id, 'account_id' => $from->id, 'amount' => 100, 'date' => '2024-03-10', 'description' => null,
    ]);

    $inStatement = Statement::factory()->create(['user_id' => $user->id, 'account_id' => $to->id]);
    statementLine($inStatement, 497.50, ['posted_on' => '2024-03-10'])->update(['currency' => 'RON']);

    expect(statementMatch($inStatement))->toBe(['matched' => 1, 'unmatched' => 0]);
});

test('imported and ignored lines are left alone and a statement without an account matches nothing', function () {
    [, $account, $statement] = statementSetup();
    $imported = statementLine($statement, -7.00, ['posted_on' => '2024-03-10']);
    $importedTransaction = statementTransaction($account, '2024-03-10', 7.00);
    $imported->update(['match_status' => StatementLineStatus::Imported, 'matched_transaction_id' => $importedTransaction->id]);
    $open = statementLine($statement, -8.00, ['posted_on' => '2024-03-10']);
    statementTransaction($account, '2024-03-10', 8.00);

    $matcher = app(StatementMatcher::class);

    expect(statementMatch($statement))->toBe(['matched' => 1, 'unmatched' => 0])
        ->and($imported->fresh()->match_status)->toBe(StatementLineStatus::Imported);

    $statement->update(['account_id' => null]);
    $matcher->forget($statement);

    expect(statementMatch($statement->refresh()))->toBe(['matched' => 0, 'unmatched' => 1])
        ->and($open->fresh()->match_status)->toBe(StatementLineStatus::Unmatched)
        ->and($open->fresh()->matched_transaction_id)->toBeNull();
});

test('matching never changes transactions', function () {
    [, $account, $statement] = statementSetup();
    statementLine($statement, -12.50, ['posted_on' => '2024-03-10']);
    $transaction = statementTransaction($account, '2024-03-10', 12.50);
    $before = $transaction->fresh()->getAttributes();

    app(StatementMatcher::class)->match($statement);

    expect($transaction->fresh()->getAttributes())->toBe($before);
});

test('the show page tells how many lines are matched and what is missing from the app', function () {
    [$user, $account, $statement] = statementSetup();
    statementLine($statement, -12.50, ['posted_on' => '2024-03-10', 'description' => 'Pharmacy']);
    $missing = statementLine($statement, -99.00, ['posted_on' => '2024-03-11', 'description' => 'Fine']);
    statementTransaction($account, '2024-03-10', 12.50);
    app(StatementMatcher::class)->match($statement);

    test()->actingAs($user)->get(route('statements.show', [$statement, 'status' => 'unmatched']))
        ->assertInertia(fn ($page) => $page
            ->where('statement.counts.matched', 1)
            ->where('statement.counts.unmatched', 1)
            ->has('lines.data', 1)
            ->where('lines.data.0.id', $missing->id));
});

test('a transaction rounded up to a whole unit is shown as a look-alike, never matched', function (float $amount, float $typed, bool $isShown) {
    [$user, $account, $statement] = statementSetup();
    $line = statementLine($statement, $amount);
    $transaction = statementTransaction($account, '2024-03-11', $typed, ['type' => $amount < 0 ? 'expense' : 'income']);

    expect(statementMatch($statement))->toBe(['matched' => 0, 'unmatched' => 1]);

    test()->actingAs($user)->get(route('statements.show', $statement))->assertInertia(fn ($page) => $isShown
        ? $page->where("candidates.{$line->id}.0.id", $transaction->id)->where("candidates.{$line->id}.0.amount", number_format($typed, 2, '.', ''))
        : $page->missing("candidates.{$line->id}"));
})->with([
    'expense rounded up' => [-13.70, 14, true],
    'income rounded up' => [13.70, 14, true],
    'rounded down' => [-13.70, 13, false],
    'one unit too many' => [-13.70, 15, false],
    'already whole' => [-13.00, 14, false],
]);

test('an exact match wins over a rounded one', function () {
    [, $account, $statement] = statementSetup();
    $line = statementLine($statement, -13.70);
    statementTransaction($account, '2024-03-10', 14);
    $exact = statementTransaction($account, '2024-03-12', 13.70);

    expect(statementMatch($statement))->toBe(['matched' => 1, 'unmatched' => 0])
        ->and($line->refresh()->matched_transaction_id)->toBe($exact->id);
});

test('a line still matched after its transaction is edited stays matched, and one that lost it finds another', function (string $date, bool $keeps) {
    [$user, $account, $statement] = statementSetup();
    $edited = statementTransaction($account, '2024-03-11', 20);
    $line = statementLine($statement, -20);
    expect(statementMatch($statement))->toBe(['matched' => 1, 'unmatched' => 0]);
    $other = statementTransaction($account, '2024-03-12', 20);

    test()->actingAs($user)->put(route('transactions.update', $edited), ['type' => 'expense', 'account_id' => $account->id, 'amount' => '20.00', 'date' => $date])->assertSessionHasNoErrors();

    expect($line->refresh()->match_status)->toBe(StatementLineStatus::Matched)
        ->and($line->matched_transaction_id)->toBe($keeps ? $edited->id : $other->id);
})->with(['still fits' => ['2024-03-10', true], 'no longer fits' => ['2024-05-10', false]]);

test('editing a transaction opens the line it matched again, unless the change does not matter to it', function (array $change, bool $opens) {
    [$user, $account, $statement] = statementSetup();
    $other = Account::factory()->create(['user_id' => $user->id, 'currency' => 'EUR']);
    $transaction = statementTransaction($account, '2024-03-10', 12.50);
    $matched = statementLine($statement, -12.50, ['match_status' => StatementLineStatus::Matched, 'matched_transaction_id' => $transaction->id]);
    $imported = statementLine($statement, -12.50, ['match_status' => StatementLineStatus::Imported, 'matched_transaction_id' => $transaction->id]);

    test()->actingAs($user)->put(route('transactions.update', $transaction), [
        'type' => 'expense', 'account_id' => $account->id, 'amount' => '12.50', 'date' => '2024-03-10',
        ...$change,
        ...isset($change['account_id']) ? ['account_id' => $other->id] : [],
    ])->assertSessionHasNoErrors();

    expect($matched->refresh()->match_status)->toBe($opens ? StatementLineStatus::Unmatched : StatementLineStatus::Matched)
        ->and($matched->matched_transaction_id)->toBe($opens ? null : $transaction->id)
        ->and($imported->refresh()->match_status)->toBe(StatementLineStatus::Imported)
        ->and($imported->matched_transaction_id)->toBe($transaction->id);
})->with([
    'amount' => [['amount' => '99.00'], true],
    'account' => [['account_id' => 'other'], true],
    'type' => [['type' => 'income'], true],
    'date' => [['date' => '2024-04-10'], true],
    'description' => [['description' => 'Pharmacy'], false],
]);
