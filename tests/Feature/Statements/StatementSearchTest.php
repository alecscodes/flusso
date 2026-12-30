<?php

use App\Models\Account;
use App\Models\StatementLine;
use App\Models\User;
use App\Services\Statements\StatementSearch;
use App\Services\Statements\StatementSearchIndex;
use Illuminate\Support\Facades\DB;

use function Pest\Laravel\actingAs;

dataset('statementSearchBackends', ['fts' => [false], 'like' => [true]]);

test('a search finds a word in the file text and in line descriptions, with highlights', function (bool $withoutFts) {
    if ($withoutFts) {
        statementWithoutFts();
    }

    $user = User::factory()->create();
    $letter = statementArchive($user, 'Comunicazione: sanzione amministrativa codice della strada verbale 12345');
    $bank = statementArchive($user, 'Estratto conto gennaio', [['2024-01-10', 'PAGAMENTO SANZIONE COMUNE DI ROMA', -42.00]]);
    statementArchive($user, 'Estratto conto febbraio', [['2024-02-10', 'Supermercato', -10.00]]);

    $search = statementSearchResults($user, ['q' => 'sanzione']);

    expect(collect($search['results'])->pluck('id')->sort()->values()->all())->toBe(collect([$letter->id, $bank->id])->sort()->values()->all());

    $fromText = collect($search['results'])->firstWhere('id', $letter->id);
    $fromLine = collect($search['results'])->firstWhere('id', $bank->id);

    expect(collect($fromText['snippet'])->contains(fn ($segment) => $segment['hit'] && strtolower($segment['text']) === 'sanzione'))->toBeTrue()
        ->and($fromLine['snippet'])->toBeNull()
        ->and($fromLine['lines'])->toHaveCount(1)
        ->and($fromLine['lines'][0]['posted_on'])->toBe('2024-01-10')
        ->and((float) $fromLine['lines'][0]['amount'])->toBe(-42.0)
        ->and(collect($fromLine['lines'][0]['description'])->where('hit', true)->pluck('text')->map(fn ($text) => strtolower($text))->all())->toBe(['sanzione']);
})->with('statementSearchBackends');

test('every word must match and a word start is enough', function (bool $withoutFts) {
    if ($withoutFts) {
        statementWithoutFts();
    }

    $user = User::factory()->create();
    $match = statementArchive($user, 'x', [['2024-01-10', 'Netflix subscription January', -12.99]]);
    statementArchive($user, 'x', [['2024-01-11', 'Netflix refund', 12.99]]);

    $results = statementSearchResults($user, ['q' => 'netfl subscr'])['results'];

    expect(collect($results)->pluck('id')->all())->toBe([$match->id]);
})->with('statementSearchBackends');

test('characters with a meaning in the search syntax cannot break a search', function (string $query, bool $withoutFts) {
    if ($withoutFts) {
        statementWithoutFts();
    }

    $user = User::factory()->create();
    statementArchive($user, 'Pagamento C&A "negozio" O\'Brien 50% (rata) AND OR NEAR', [['2024-01-10', 'C&A "sale" 50%', -50.00]]);

    actingAs($user)->get(route('statements.index', ['q' => $query]))->assertSuccessful();
})->with([
    '"', 'AND', 'OR NOT', '*', '(', ')', 'a"b', 'NEAR(', '---', 'col:val', '50%', "O'Brien", '\\', 'C&A', '^start', '{x}',
])->with('statementSearchBackends');

test('quotes and operators are searched as plain words', function (bool $withoutFts) {
    if ($withoutFts) {
        statementWithoutFts();
    }

    $user = User::factory()->create();
    $match = statementArchive($user, 'x', [['2024-01-10', 'Pizza AND beer OR wine', -20.00]]);
    statementArchive($user, 'x', [['2024-01-11', 'Pizza only', -20.00]]);

    expect(collect(statementSearchResults($user, ['q' => 'pizza AND beer'])['results'])->pluck('id')->all())->toBe([$match->id])
        ->and(statementSearchResults($user, ['q' => '"'])['results'])->toBe([])
        ->and(statementSearchResults($user, ['q' => '---'])['results'])->toBe([]);
})->with('statementSearchBackends');

test('a search never returns another user\'s statements', function (bool $withoutFts) {
    if ($withoutFts) {
        statementWithoutFts();
    }

    $user = User::factory()->create();
    $other = User::factory()->create();
    statementArchive($other, 'secret multa', [['2024-01-10', 'MULTA', -80.00]]);
    $own = statementArchive($user, 'multa mia');

    $results = statementSearchResults($user, ['q' => 'multa'])['results'];

    expect(collect($results)->pluck('id')->all())->toBe([$own->id])
        ->and($results[0]['lines'])->toBe([]);
})->with('statementSearchBackends');

test('the filters narrow by institution, account, period and amount', function (bool $withoutFts) {
    if ($withoutFts) {
        statementWithoutFts();
    }

    $user = User::factory()->create();
    $account = Account::factory()->create(['user_id' => $user->id]);

    $old = statementArchive($user, 'x', [['2022-05-05', 'Tassa rifiuti', -300.00]], [
        'institution' => 'Old Bank', 'period_start' => '2022-05-01', 'period_end' => '2022-05-31',
    ]);
    $recent = statementArchive($user, 'x', [['2024-05-05', 'Tassa rifiuti', -30.00]], [
        'institution' => 'Revolut', 'account_id' => $account->id, 'period_start' => '2024-05-01', 'period_end' => '2024-05-31',
    ]);

    $ids = fn (array $query) => collect(statementSearchResults($user, $query)['results'])->pluck('id')->sort()->values()->all();

    expect($ids(['q' => 'tassa']))->toBe([$old->id, $recent->id])
        ->and($ids(['q' => 'tassa', 'institution' => 'revol']))->toBe([$recent->id])
        ->and($ids(['q' => 'tassa', 'account_id' => $account->id]))->toBe([$recent->id])
        ->and($ids(['q' => 'tassa', 'date_from' => '2024-01-01']))->toBe([$recent->id])
        ->and($ids(['q' => 'tassa', 'date_to' => '2023-01-01']))->toBe([$old->id])
        ->and($ids(['q' => 'tassa', 'amount_min' => 100]))->toBe([$old->id])
        ->and($ids(['q' => 'tassa', 'amount_max' => 100]))->toBe([$recent->id])
        ->and($ids(['amount_min' => 25, 'amount_max' => 35]))->toBe([$recent->id])
        ->and($ids(['institution' => 'bank']))->toBe([$old->id])
        ->and($ids(['date_from' => '2024-05-15']))->toBe([$recent->id]);
})->with('statementSearchBackends');

test('an empty search lists no results and a bad date range is rejected', function () {
    $user = User::factory()->create();
    statementArchive($user, 'anything');

    actingAs($user)->get(route('statements.index'))->assertInertia(fn ($page) => $page->where('search', null));
    actingAs($user)->get(route('statements.index', ['date_from' => '2024-05-01', 'date_to' => '2024-01-01']))->assertSessionHasErrors('date_to');
});

test('search words and highlights are built safely', function () {
    expect(StatementSearch::terms('  pizza   "  --  beer  '))->toBe(['pizza', 'beer']);

    $segments = StatementSearch::highlight('Pizza <b>Margherita</b>', ['pizza', 'b']);

    expect(collect($segments)->pluck('text')->implode(''))->toBe('Pizza <b>Margherita</b>')
        ->and($segments[0])->toBe(['text' => 'Pizza', 'hit' => true]);
});

test('the FTS expression quotes every term', function () {
    expect(StatementSearchIndex::matchExpression(['a"b', 'AND']))->toBe('"a""b"* "AND"*');
});

test('results cut by the cap are flagged when texts and lines fill it together', function () {
    $user = User::factory()->create();
    $statement = statementArchive($user, 'Coffee letter');
    statementArchive($user, 'Another coffee letter');
    $now = now();

    foreach (array_chunk(range(1, StatementSearchIndex::MAX_IDS - 1), 500) as $numbers) {
        StatementLine::query()->insert(array_map(fn (int $number) => [
            'statement_id' => $statement->id, 'user_id' => $user->id, 'posted_on' => '2024-04-10', 'amount' => -$number,
            'description' => 'Coffee beans', 'parsed_by' => 'csv', 'match_status' => 'unmatched', 'created_at' => $now, 'updated_at' => $now,
        ], $numbers));
    }

    app(StatementSearchIndex::class)->index($statement);

    expect(statementSearchResults($user, ['q' => 'coffee'])['truncated'])->toBeTrue()
        ->and(statementSearchResults($user, ['q' => 'letter'])['truncated'])->toBeFalse();
});

test('a search shows the newest six matching lines of each statement, with one more query per statement, for its excerpt', function () {
    $user = User::factory()->create();
    $days = array_map(fn (int $day) => ["2024-01-0{$day}", "Coffee {$day}", -$day], range(1, 8));
    $queries = function () use ($user): int {
        DB::enableQueryLog();
        DB::flushQueryLog();
        statementSearchResults($user, ['q' => 'coffee']);

        return count(DB::getQueryLog());
    };

    $first = statementArchive($user, 'Coffee', $days);
    $queries(); // The first request also looks up what later ones remember.
    $withOne = $queries();

    foreach (range(1, 4) as $copy) {
        statementArchive($user, 'Coffee', $days);
    }

    $results = collect(statementSearchResults($user, ['q' => 'coffee'])['results'])->keyBy('id');

    expect($queries())->toBe($withOne + 4)
        ->and($results)->toHaveCount(5)
        ->and(array_column($results[$first->id]['lines'], 'posted_on'))->toBe(['2024-01-08', '2024-01-07', '2024-01-06', '2024-01-05', '2024-01-04', '2024-01-03']);
});
