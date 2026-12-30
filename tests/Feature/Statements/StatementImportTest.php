<?php

use App\Enums\CategoryType;
use App\Enums\StatementLineStatus;
use App\Enums\TransactionType;
use App\Models\Account;
use App\Models\Category;
use App\Models\Statement;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Statements\StatementMatcher;
use App\Services\TransactionService;

use function Pest\Laravel\actingAs;

function statementCategory(User $user, CategoryType $type = CategoryType::Expense, string $name = 'Food'): Category
{
    return Category::factory()->create(['user_id' => $user->id, 'type' => $type, 'name' => $name]);
}

test('the sign decides the type and the amount is copied exactly, moving the balance through the ledger', function () {
    [$user, $account, $statement] = statementSetup();
    $out = statementLine($statement, -13.70, ['posted_on' => '2024-03-02', 'description' => 'Coffee']);
    $in = statementLine($statement, 1500.25, ['posted_on' => '2024-03-03', 'description' => 'Salary']);

    actingAs($user)
        ->post(route('statements.import-lines', $statement), statementImportPayload([$out, $in]))
        ->assertSessionHasNoErrors()
        ->assertSessionHas('inertia.flash_data.toast.message', 'Imported 2 lines.');

    $expense = Transaction::query()->where('description', 'Coffee')->firstOrFail();
    $income = Transaction::query()->where('description', 'Salary')->firstOrFail();

    expect($expense->type)->toBe(TransactionType::Expense)
        ->and($expense->amount)->toBe('13.70')
        ->and($expense->date->toDateString())->toBe('2024-03-02')
        ->and($expense->account_id)->toBe($account->id)
        ->and($income->type)->toBe(TransactionType::Income)
        ->and($income->amount)->toBe('1500.25')
        ->and($out->fresh()->match_status)->toBe(StatementLineStatus::Imported)
        ->and($out->fresh()->matched_transaction_id)->toBe($expense->id)
        ->and($in->fresh()->matched_transaction_id)->toBe($income->id)
        ->and($account->fresh()->balance)->toBe('2486.55');
});

test('the owner can change the description and pick a category', function () {
    [$user, , $statement] = statementSetup();
    $category = statementCategory($user);
    $edited = statementLine($statement, -8.00, ['description' => 'CARD PAYMENT 0042']);
    $untouched = statementLine($statement, -9.00, ['description' => 'Original text']);

    actingAs($user)->post(route('statements.import-lines', $statement), [
        'lines' => [
            ['id' => $edited->id, 'description' => 'Lunch', 'category_id' => $category->id],
            ['id' => $untouched->id, 'description' => '', 'category_id' => null],
        ],
    ])->assertSessionHasNoErrors();

    $lunch = Transaction::query()->where('description', 'Lunch')->firstOrFail();

    expect($lunch->category_id)->toBe($category->id)
        ->and(Transaction::query()->where('description', 'Original text')->firstOrFail()->category_id)->toBeNull()
        ->and($edited->fresh()->description)->toBe('CARD PAYMENT 0042');
});

test('a line already in the app is linked at the last moment and not duplicated', function () {
    [$user, $account, $statement] = statementSetup();
    $existing = statementTransaction($account, '2024-03-11', 12.50);
    $line = statementLine($statement, -12.50);

    actingAs($user)
        ->post(route('statements.import-lines', $statement), statementImportPayload([$line]))
        ->assertSessionHas('inertia.flash_data.toast.message', 'Imported 0 lines. 1 already in the app, so not imported again.');

    expect(Transaction::query()->count())->toBe(1)
        ->and($line->fresh()->match_status)->toBe(StatementLineStatus::Matched)
        ->and($line->fresh()->matched_transaction_id)->toBe($existing->id);
});

test('two genuinely identical lines both become transactions, even in separate imports', function () {
    [$user, , $statement] = statementSetup();
    $first = statementLine($statement, -3.50, ['description' => 'Coffee']);
    $second = statementLine($statement, -3.50, ['description' => 'Coffee']);

    actingAs($user)->post(route('statements.import-lines', $statement), statementImportPayload([$first]));
    actingAs($user)->post(route('statements.import-lines', $statement), statementImportPayload([$second]));

    expect(Transaction::query()->count())->toBe(2)
        ->and($second->fresh()->match_status)->toBe(StatementLineStatus::Imported);
});

test('importing the same line twice never creates two transactions', function () {
    [$user, $account, $statement] = statementSetup();
    $line = statementLine($statement, -20.00);
    $payload = statementImportPayload([$line]);

    actingAs($user)->post(route('statements.import-lines', $statement), $payload);
    actingAs($user)->post(route('statements.import-lines', $statement), $payload)
        ->assertSessionHas('inertia.flash_data.toast.message', 'Imported 0 lines. 1 refused: Only lines that are not in Flusso can be imported. (1)');

    expect(Transaction::query()->count())->toBe(1)
        ->and($account->fresh()->balance)->toBe('980.00');
});

test('a line in another currency than the account is refused and nothing is converted', function () {
    [$user, $account, $statement] = statementSetup('RON');
    $euro = statementLine($statement, -10.00, ['currency' => 'EUR']);
    $lei = statementLine($statement, -11.00, ['currency' => 'RON']);

    actingAs($user)->post(route('statements.import-lines', $statement), statementImportPayload([$euro, $lei]));

    expect(Transaction::query()->count())->toBe(1)
        ->and(Transaction::query()->firstOrFail()->amount)->toBe('11.00')
        ->and($euro->fresh()->match_status)->toBe(StatementLineStatus::Unmatched)
        ->and($euro->fresh()->matched_transaction_id)->toBeNull()
        ->and($lei->fresh()->match_status)->toBe(StatementLineStatus::Imported)
        ->and($account->fresh()->balance)->toBe('989.00');
});

test('a line without a currency takes the currency of the account', function () {
    [$user, , $statement] = statementSetup();
    $line = statementLine($statement, -4.00, ['currency' => null]);

    actingAs($user)->post(route('statements.import-lines', $statement), statementImportPayload([$line]));

    expect($line->fresh()->match_status)->toBe(StatementLineStatus::Imported)
        ->and(Transaction::query()->firstOrFail()->currency)->toBe('EUR');
});

test('a zero line is refused while the others go on', function () {
    [$user, , $statement] = statementSetup();
    $zero = statementLine($statement, 0.00);
    $good = statementLine($statement, -5.00);

    actingAs($user)
        ->post(route('statements.import-lines', $statement), statementImportPayload([$zero, $good]))
        ->assertSessionHas('inertia.flash_data.toast.message', 'Imported 1 line. 1 refused: A line of 0.00 is not a transaction. (1)');

    expect(Transaction::query()->count())->toBe(1)
        ->and($zero->fresh()->match_status)->toBe(StatementLineStatus::Unmatched);
});

test('an unexpected error rolls the whole batch back, leaving no half-imported line', function () {
    [$user, $account, $statement] = statementSetup();
    $first = statementLine($statement, -1.00);
    $second = statementLine($statement, -2.00);

    // A real failure in the middle of the batch, after the first transaction was created and its line updated.
    $created = 0;
    Transaction::creating(function () use (&$created) {
        if (++$created === 2) {
            throw new RuntimeException('boom');
        }
    });

    $this->withoutExceptionHandling();

    expect(fn () => actingAs($user)->post(route('statements.import-lines', $statement), statementImportPayload([$first, $second])))
        ->toThrow(RuntimeException::class, 'boom');

    expect(Transaction::query()->count())->toBe(0)
        ->and($first->fresh()->match_status)->toBe(StatementLineStatus::Unmatched)
        ->and($first->fresh()->matched_transaction_id)->toBeNull()
        ->and($second->fresh()->match_status)->toBe(StatementLineStatus::Unmatched)
        ->and($account->fresh()->balance)->toBe('1000.00');
});

test('a statement without an account needs one to be chosen', function () {
    [$user, $account, $statement] = statementSetup(linked: false);
    $line = statementLine($statement, -6.00);

    actingAs($user)
        ->post(route('statements.import-lines', $statement), statementImportPayload([$line]))
        ->assertSessionHasErrors('account_id');

    expect(Transaction::query()->count())->toBe(0);

    actingAs($user)
        ->post(route('statements.import-lines', $statement), statementImportPayload([$line], ['account_id' => $account->id]))
        ->assertSessionHasNoErrors();

    expect(Transaction::query()->firstOrFail()->account_id)->toBe($account->id)
        ->and($statement->fresh()->account_id)->toBeNull();
});

test('a statement without an account still detects what is already in the chosen account', function () {
    [$user, $account, $statement] = statementSetup(linked: false);
    statementTransaction($account, '2024-03-10', 6.00);
    $line = statementLine($statement, -6.00);

    actingAs($user)->post(route('statements.import-lines', $statement), statementImportPayload([$line], ['account_id' => $account->id]));

    expect(Transaction::query()->count())->toBe(1)
        ->and($line->fresh()->match_status)->toBe(StatementLineStatus::Matched);
});

test('the account of a linked statement cannot be overridden', function () {
    [$user, $account, $statement] = statementSetup();
    $other = Account::factory()->create(['user_id' => $user->id, 'currency' => 'EUR']);
    $line = statementLine($statement, -6.00);

    actingAs($user)->post(route('statements.import-lines', $statement), statementImportPayload([$line], ['account_id' => $other->id]));

    expect(Transaction::query()->firstOrFail()->account_id)->toBe($account->id);
});

test('an archived account cannot be imported into', function () {
    [$user, $account, $statement] = statementSetup();
    $line = statementLine($statement, -6.00);
    $account->delete();

    actingAs($user)
        ->post(route('statements.import-lines', $statement), statementImportPayload([$line]))
        ->assertSessionHasErrors('account_id');

    expect(Transaction::query()->count())->toBe(0);
});

test('another users account is rejected', function () {
    [$user, , $statement] = statementSetup(linked: false);
    $foreign = Account::factory()->create(['currency' => 'EUR']);
    $line = statementLine($statement, -6.00);

    actingAs($user)
        ->post(route('statements.import-lines', $statement), statementImportPayload([$line], ['account_id' => $foreign->id]))
        ->assertSessionHasErrors('account_id');

    expect(Transaction::query()->count())->toBe(0);
});

test('categories are whitelisted: own and of the right kind', function () {
    [$user, , $statement] = statementSetup();
    $foreign = Category::factory()->create(['type' => CategoryType::Expense]);
    $line = statementLine($statement, -6.00);

    actingAs($user)
        ->post(route('statements.import-lines', $statement), ['lines' => [['id' => $line->id, 'category_id' => $foreign->id]]])
        ->assertSessionHasErrors('lines.0.category_id');

    expect(Transaction::query()->count())->toBe(0);

    $salary = statementCategory($user, CategoryType::Income, 'Salary');
    $expense = statementLine($statement, -7.00);
    $income = statementLine($statement, 50.00);

    actingAs($user)->post(route('statements.import-lines', $statement), [
        'lines' => [
            ['id' => $expense->id, 'category_id' => $salary->id],
            ['id' => $income->id, 'category_id' => $salary->id],
        ],
    ]);

    expect($expense->fresh()->match_status)->toBe(StatementLineStatus::Unmatched)
        ->and($income->fresh()->match_status)->toBe(StatementLineStatus::Imported)
        ->and(Transaction::query()->firstOrFail()->category_id)->toBe($salary->id);
});

test('lines of another statement or another user cannot be imported', function () {
    [$user, , $statement] = statementSetup();
    [, , $otherStatement] = statementSetup();
    $sameUserOtherStatement = Statement::factory()->create(['user_id' => $user->id]);

    $foreignLine = statementLine($otherStatement, -6.00);
    $siblingLine = statementLine($sameUserOtherStatement, -6.00);

    foreach ([$foreignLine, $siblingLine] as $line) {
        actingAs($user)
            ->post(route('statements.import-lines', $statement), statementImportPayload([$line]))
            ->assertSessionHasErrors('lines.0.id');
    }

    expect(Transaction::query()->count())->toBe(0);
});

test('another users statement cannot be imported from, ignored in or restored in', function () {
    [$user] = statementSetup();
    [, $foreignAccount, $foreignStatement] = statementSetup();
    $line = statementLine($foreignStatement, -6.00);

    actingAs($user)->post(route('statements.import-lines', $foreignStatement), statementImportPayload([$line]))->assertForbidden();
    actingAs($user)->post(route('statements.ignore-line', [$foreignStatement, $line]))->assertForbidden();
    actingAs($user)->post(route('statements.restore-line', [$foreignStatement, $line]))->assertForbidden();

    expect(Transaction::query()->count())->toBe(0)
        ->and($line->fresh()->match_status)->toBe(StatementLineStatus::Unmatched)
        ->and($foreignAccount->fresh()->balance)->toBe('1000.00');
});

test('guests are sent to the login', function () {
    [, , $statement] = statementSetup();
    $line = statementLine($statement, -6.00);

    $this->post(route('statements.import-lines', $statement), statementImportPayload([$line]))->assertRedirect(route('login'));
    $this->post(route('statements.ignore-line', [$statement, $line]))->assertRedirect(route('login'));
    $this->post(route('statements.restore-line', [$statement, $line]))->assertRedirect(route('login'));
});

test('only unmatched lines can be imported', function () {
    [$user, $account, $statement] = statementSetup();
    $existing = statementTransaction($account, '2024-01-01', 1.00);

    $lines = [];

    foreach ([StatementLineStatus::Matched, StatementLineStatus::Imported, StatementLineStatus::Ignored] as $status) {
        $lines[] = statementLine($statement, -9.00, [
            'match_status' => $status,
            'matched_transaction_id' => $status === StatementLineStatus::Ignored ? null : $existing->id,
        ]);
    }

    actingAs($user)
        ->post(route('statements.import-lines', $statement), statementImportPayload($lines))
        ->assertSessionHas('inertia.flash_data.toast.message', 'Imported 0 lines. 3 refused: Only lines that are not in Flusso can be imported. (3)');

    expect(Transaction::query()->count())->toBe(1);
});

test('import all takes every unmatched line, with categories from the history', function () {
    [$user, $account, $statement] = statementSetup();
    $food = statementCategory($user);
    statementTransaction($account, '2023-12-01', 40.00, ['description' => 'Lidl Market', 'category_id' => $food->id]);

    $known = statementLine($statement, -15.00, ['description' => 'Lidl Market']);
    $unknown = statementLine($statement, -16.00, ['description' => 'Something odd']);
    $edited = statementLine($statement, -17.00, ['description' => 'Lidl Market']);
    $ignored = statementLine($statement, -18.00, ['match_status' => StatementLineStatus::Ignored]);

    actingAs($user)
        ->post(route('statements.import-lines', $statement), [
            'import_all' => true,
            'lines' => [['id' => $edited->id, 'description' => 'Shopping', 'category_id' => null]],
        ])
        ->assertSessionHasNoErrors();

    $byAmount = fn (string $amount) => Transaction::query()->get()->firstWhere(fn (Transaction $transaction) => $transaction->amount === $amount);

    expect($byAmount('15.00')->category_id)->toBe($food->id)
        ->and($byAmount('16.00')->category_id)->toBeNull()
        ->and($byAmount('17.00')->category_id)->toBeNull()
        ->and($byAmount('17.00')->description)->toBe('Shopping')
        ->and($known->fresh()->match_status)->toBe(StatementLineStatus::Imported)
        ->and($unknown->fresh()->match_status)->toBe(StatementLineStatus::Imported)
        ->and($ignored->fresh()->match_status)->toBe(StatementLineStatus::Ignored)
        ->and(Transaction::query()->count())->toBe(4);
});

test('selecting nothing is a validation error', function () {
    [$user, , $statement] = statementSetup();

    actingAs($user)
        ->post(route('statements.import-lines', $statement), ['lines' => []])
        ->assertSessionHasErrors('lines');
});

test('a line can be ignored and restored', function () {
    [$user, , $statement] = statementSetup();
    $line = statementLine($statement, -6.00);

    actingAs($user)->post(route('statements.ignore-line', [$statement, $line]))->assertSessionHas('inertia.flash_data.toast.message', 'Line ignored.');
    expect($line->fresh()->match_status)->toBe(StatementLineStatus::Ignored);

    actingAs($user)->post(route('statements.restore-line', [$statement, $line]))->assertSessionHas('inertia.flash_data.toast.message', 'Line restored.');
    expect($line->fresh()->match_status)->toBe(StatementLineStatus::Unmatched);
});

test('only an unmatched line can be ignored and only an ignored one restored', function () {
    [$user, $account, $statement] = statementSetup();
    $transaction = statementTransaction($account, '2024-03-10', 6.00);
    $matched = statementLine($statement, -6.00, ['match_status' => StatementLineStatus::Matched, 'matched_transaction_id' => $transaction->id]);
    $imported = statementLine($statement, -7.00, ['match_status' => StatementLineStatus::Imported, 'matched_transaction_id' => $transaction->id]);

    actingAs($user)->post(route('statements.ignore-line', [$statement, $matched]));
    actingAs($user)->post(route('statements.ignore-line', [$statement, $imported]));
    actingAs($user)->post(route('statements.restore-line', [$statement, $matched]));

    expect($matched->fresh()->match_status)->toBe(StatementLineStatus::Matched)
        ->and($imported->fresh()->match_status)->toBe(StatementLineStatus::Imported);
});

test('a restored line that is already in the app comes back matched', function () {
    [$user, $account, $statement] = statementSetup();
    $transaction = statementTransaction($account, '2024-03-10', 6.00);
    $line = statementLine($statement, -6.00, ['match_status' => StatementLineStatus::Ignored]);

    actingAs($user)->post(route('statements.restore-line', [$statement, $line]));

    expect($line->fresh()->match_status)->toBe(StatementLineStatus::Matched)
        ->and($line->fresh()->matched_transaction_id)->toBe($transaction->id);
});

test('a line of another statement is not found under this one', function () {
    [$user, , $statement] = statementSetup();
    $other = Statement::factory()->create(['user_id' => $user->id]);
    $line = statementLine($other, -6.00);

    actingAs($user)->post(route('statements.ignore-line', [$statement, $line]))->assertNotFound();

    expect($line->fresh()->match_status)->toBe(StatementLineStatus::Unmatched);
});

test('deleting an imported transaction returns its line to unmatched on the next match run', function (bool $forceDelete) {
    [$user, $account, $statement] = statementSetup();
    $line = statementLine($statement, -6.00);

    actingAs($user)->post(route('statements.import-lines', $statement), statementImportPayload([$line]));

    $transaction = Transaction::query()->firstOrFail();
    expect($account->fresh()->balance)->toBe('994.00');

    if ($forceDelete) {
        $transaction->forceDelete();
    } else {
        app(TransactionService::class)->deleteTransaction($transaction);
    }

    app(StatementMatcher::class)->match($statement);

    expect($line->fresh()->match_status)->toBe(StatementLineStatus::Unmatched)
        ->and($line->fresh()->matched_transaction_id)->toBeNull()
        ->and($account->fresh()->balance)->toBe('1000.00');
})->with(['soft delete' => [false], 'force delete' => [true]]);

test('the page offers categories of the owner only and suggests one from the history', function () {
    [$user, $account, $statement] = statementSetup();
    $food = statementCategory($user);
    Category::factory()->create(['type' => CategoryType::Expense, 'name' => 'Foreign']);
    statementTransaction($account, '2023-12-01', 40.00, ['description' => 'Lidl Market', 'category_id' => $food->id]);
    $line = statementLine($statement, -15.00, ['description' => 'Lidl Market']);

    actingAs($user)
        ->get(route('statements.show', $statement))
        ->assertInertia(fn ($page) => $page
            ->component('Statements/Show')
            ->has('categories', 1)
            ->where('categories.0.id', $food->id)
            ->where('lines.data.0.suggested_category_id', $food->id)
            ->where('statement.can_reparse', true));

    actingAs($user)->post(route('statements.import-lines', $statement), statementImportPayload([$line]));

    actingAs($user)
        ->get(route('statements.show', $statement))
        ->assertInertia(fn ($page) => $page
            ->where('statement.counts.imported', 1)
            ->where('statement.can_reparse', false));
});

test('the page tells what importing everything would add, per currency', function () {
    [$user, , $statement] = statementSetup();
    statementLine($statement, -13.70);
    statementLine($statement, 1500.25);
    statementLine($statement, -2.50, ['currency' => 'RON']);
    statementLine($statement, -99.99, ['match_status' => StatementLineStatus::Ignored]);

    actingAs($user)
        ->get(route('statements.show', $statement))
        ->assertInertia(fn ($page) => $page
            ->has('statement.unmatched_totals', 2)
            ->where('statement.unmatched_totals.0.currency', 'EUR')
            ->where('statement.unmatched_totals.0.count', 2)
            ->where('statement.unmatched_totals.0.income', 1500.25)
            ->where('statement.unmatched_totals.0.expense', 13.7)
            ->where('statement.unmatched_totals.1.currency', 'RON')
            ->where('statement.unmatched_totals.1.expense', 2.5));
});

test('a line with an uncertain sign is refused until the owner flips it or confirms it', function () {
    [$user, $account, $statement] = statementSetup();
    $line = statementLine($statement, 40.00, ['description' => 'Unsure', 'sign_uncertain' => true]);

    actingAs($user)->post(route('statements.import-lines', $statement), statementImportPayload([$line]));

    expect(Transaction::query()->where('description', 'Unsure')->exists())->toBeFalse()
        ->and($line->fresh()->match_status)->toBe(StatementLineStatus::Unmatched);

    actingAs($user)->post(route('statements.confirm-line-sign', [$statement, $line]))->assertRedirect();
    expect($line->fresh()->sign_uncertain)->toBeFalse();

    actingAs($user)->post(route('statements.import-lines', $statement), statementImportPayload([$line]));

    expect(Transaction::query()->where('description', 'Unsure')->firstOrFail()->type)->toBe(TransactionType::Income);
});

test('only the owner can confirm a sign', function () {
    [, , $statement] = statementSetup();
    $line = statementLine($statement, 40.00, ['sign_uncertain' => true]);

    actingAs(User::factory()->create())->post(route('statements.confirm-line-sign', [$statement, $line]))->assertForbidden();

    expect($line->fresh()->sign_uncertain)->toBeTrue();
});

test('a line rounded up by hand is not imported a second time unless forced', function () {
    [$user, $account, $statement] = statementSetup();
    statementTransaction($account, '2024-03-10', 14);
    $line = statementLine($statement, -13.70);

    actingAs($user)->post(route('statements.import-lines', $statement), ['import_all' => true, 'lines' => []])
        ->assertSessionHas('inertia.flash_data.toast.message', 'Imported 0 lines. 1 refused: Matches 1 transaction already in the app: ignore it or import it on its own. (1)');

    expect(Transaction::query()->count())->toBe(1)
        ->and($line->refresh()->match_status)->toBe(StatementLineStatus::Unmatched);

    actingAs($user)->post(route('statements.import-lines', $statement), ['lines' => [['id' => $line->id, 'force' => true]]]);

    expect(Transaction::query()->pluck('amount')->all())->toBe(['14.00', '13.70'])
        ->and($line->refresh()->match_status)->toBe(StatementLineStatus::Imported);
});

test('a line with an uncertain sign is not linked to a transaction either', function () {
    [$user, $account, $statement] = statementSetup();
    statementTransaction($account, '2024-03-10', 45.30, ['type' => TransactionType::Income]);
    $line = statementLine($statement, 45.30, ['sign_uncertain' => true]);

    actingAs($user)->post(route('statements.import-lines', $statement), statementImportPayload([$line]));

    expect($line->refresh()->match_status)->toBe(StatementLineStatus::Unmatched)
        ->and($line->matched_transaction_id)->toBeNull();
});

test('a line with an uncertain sign is matched only once the owner confirms it', function (string $route) {
    [$user, $account, $statement] = statementSetup();
    $income = statementTransaction($account, '2024-03-10', 45.30, ['type' => TransactionType::Income]);
    $line = statementLine($statement, 45.30, ['sign_uncertain' => true]);

    actingAs($user)->patch(route('statements.update', $statement), ['account_id' => $account->id])->assertSessionHasNoErrors();
    expect($line->refresh()->match_status)->toBe(StatementLineStatus::Unmatched);

    actingAs($user)->post(route($route, ['statement' => $statement, 'line' => $line]))->assertRedirect();
    expect($line->refresh()->match_status)->toBe(StatementLineStatus::Matched)
        ->and($line->matched_transaction_id)->toBe($income->id);
})->with(['statements.confirm-line-sign', 'statements.confirm-all-signs']);

test('a statement without an account can be imported into two accounts, one line each', function () {
    [$user, $first, $statement] = statementSetup(linked: false);
    $second = Account::factory()->create(['user_id' => $user->id, 'currency' => 'EUR', 'balance' => 500]);
    $toFirst = statementLine($statement, -6.00);
    $toSecond = statementLine($statement, -6.00);

    actingAs($user)->post(route('statements.import-lines', $statement), statementImportPayload([$toFirst], ['account_id' => $first->id]));
    actingAs($user)->post(route('statements.import-lines', $statement), statementImportPayload([$toSecond], ['account_id' => $second->id]));

    expect($toFirst->refresh()->matchedTransaction->account_id)->toBe($first->id)
        ->and($toSecond->refresh()->matchedTransaction->account_id)->toBe($second->id)
        ->and($first->refresh()->balance)->toBe('994.00')
        ->and($second->refresh()->balance)->toBe('494.00');
});

test('every action on a line looks for it in the statement of the address only', function (string $route) {
    [$user, , $statement] = statementSetup();
    $line = statementLine(Statement::factory()->create(['user_id' => $user->id]), 6.00, ['sign_uncertain' => true]);

    actingAs($user)->post(route($route, [$statement, $line]))->assertNotFound();

    expect($line->refresh()->amount)->toBe('6.00')
        ->and($line->sign_uncertain)->toBeTrue()
        ->and($line->match_status)->toBe(StatementLineStatus::Unmatched);
})->with(['statements.ignore-line', 'statements.restore-line', 'statements.flip-line-sign', 'statements.confirm-line-sign']);
