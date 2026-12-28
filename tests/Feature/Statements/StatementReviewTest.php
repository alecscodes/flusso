<?php

use App\Ai\Agents\StatementLinesAgent;
use App\Enums\StatementLineStatus;
use App\Enums\StatementParseStatus;
use App\Enums\TransactionType;
use App\Models\Transaction;
use App\Services\Statements\GenericCsvParser;
use App\Services\Statements\Normalizer;
use App\Services\Statements\ParsedLine;
use App\Services\Statements\PdfLineParser;
use App\Services\Statements\StatementMatcher;
use App\Services\Statements\StatementSearch;
use App\Services\Statements\StatementSearchIndex;
use App\Services\Statements\StatementService;
use App\Services\TransactionService;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

use function Pest\Laravel\actingAs;

beforeEach(fn () => Storage::fake('local'));

test('a line decided while the AI reads ends the waiting instead of leaving it on forever', function () {
    [, $statement] = statementsFinishPendingStatement();
    $line = statementsFinishLine($statement, -5, ['match_status' => StatementLineStatus::Ignored]);
    StatementLinesAgent::fake([['lines' => [['date' => '2024-03-05', 'description' => 'Bakery', 'amount' => '-4.50']]]]);
    $statement->forceFill(['extracted_text' => '5 March 2024 Bakery 4.50'])->save();

    app(StatementService::class)->completeWithAi($statement->refresh());

    expect($statement->refresh()->parse_status)->toBe(StatementParseStatus::Done)
        ->and($statement->lines()->pluck('id')->all())->toBe([$line->id]);
});

test('deleting a transaction opens its imported or matched line again at once', function (bool $force) {
    [$user, $account, $statement] = statementImportSetup();
    $imported = statementImportLine($statement, -6.00);
    actingAs($user)->post(route('statements.import-lines', $statement), statementImportPayload([$imported]));
    $matched = statementImportLine($statement, -8.00);
    $expense = statementImportTransaction($account, '2024-03-10', 8.00);
    app(StatementMatcher::class)->match($statement);

    expect($matched->refresh()->match_status)->toBe(StatementLineStatus::Matched);

    $delete = fn (Transaction $transaction) => $force ? $transaction->forceDelete() : app(TransactionService::class)->deleteTransaction($transaction);
    $delete(Transaction::query()->findOrFail($imported->refresh()->matched_transaction_id));
    $delete($expense);

    foreach ([$imported, $matched] as $line) {
        expect($line->refresh())->match_status->toBe(StatementLineStatus::Unmatched)->matched_transaction_id->toBeNull();
    }

    actingAs($user)->post(route('statements.import-lines', $statement), statementImportPayload([$imported]));

    expect($imported->refresh()->match_status)->toBe(StatementLineStatus::Imported);
})->with(['soft delete' => [false], 'force delete' => [true]]);

test('a PDF amount keeps the currency printed with it', function (string $amounts, string $value, ?string $currency) {
    $line = app(PdfLineParser::class)->parse("12.03.2026 KAUFLAND {$amounts}")->lines[0];

    expect($line)->amount->toBe($value)->currency->toBe($currency)->description->toBe('KAUFLAND');
})->with([
    'code after' => ['-100,00 RON', '-100.00', 'RON'],
    'lei' => ['-100,00 lei', '-100.00', 'RON'],
    'symbol after' => ['-12,50 €', '-12.50', 'EUR'],
    'symbol in front' => ['-€12,50', '-12.50', 'EUR'],
    'with the balance' => ['-100,00 RON 900,00 RON', '-100.00', 'RON'],
    'paid abroad, then booked' => ['-100,00 RON -20,10 EUR', '-20.10', 'EUR'],
    'none' => ['-100,00', '-100.00', null],
]);

test('a line in another currency does not match a transaction of the same number', function () {
    [, $account, $statement] = statementImportSetup();
    $line = statementImportLine($statement, -100, ['currency' => 'RON']);
    statementImportTransaction($account, '2024-03-10', 100);

    app(StatementMatcher::class)->match($statement);

    expect($line->refresh()->match_status)->toBe(StatementLineStatus::Unmatched);
});

/**
 * @return list<array{string, bool}> amount and whether the sign is uncertain
 */
function statementsReviewCsv(string $csv): array
{
    return array_map(fn (ParsedLine $line) => [$line->amount, $line->signUncertain], app(GenericCsvParser::class)->parse($csv)->lines);
}

test('unsigned CSV amounts take their sign from the direction column', function (string $header, string $out, string $in) {
    expect(statementsReviewCsv("Date;Description;Amount;{$header}\n21/02/2026;Rent;500,00;{$out}\n22/02/2026;Salary;900,00;{$in}\n23/02/2026;Odd;1,00;?"))
        ->toBe([['-500.00', false], ['900.00', false], ['1.00', true]]);
})->with([
    ['Debit/Credit', 'Debit', 'Credit'],
    ['Type', 'DR', 'CR'],
    ['Segno', 'D', 'C'],
    ['Dare/Avere', 'Dare', 'Avere'],
]);

test('CSV amounts without any sign or direction are flagged, signed files are taken as printed', function () {
    expect(statementsReviewCsv("Date;Description;Amount\n21/02/2026;Rent;500,00"))->toBe([['500.00', true]])
        ->and(statementsReviewCsv("Date;Description;Amount;Type\n21/02/2026;Rent;-500,00;Debit\n22/02/2026;Refund;5,00;Card refund"))
        ->toBe([['-500.00', false], ['5.00', false]]);
});

test('Romanian CSV headers are understood', function () {
    $lines = app(GenericCsvParser::class)->parse("Data tranzacției;Descriere;Ieșiri;Intrări;Moneda\n21.02.2026;Chirie;500,00;;RON\n22.02.2026;Salariu;;900,00;RON")->lines;

    expect(array_map(fn (ParsedLine $line) => [$line->amount, $line->currency], $lines))->toBe([['-500.00', 'RON'], ['900.00', 'RON']]);
});

test('every Romanian month is read', function () {
    $months = ['ian', 'feb', 'mar', 'apr', 'mai', 'iun', 'iul', 'aug', 'sep', 'oct', 'noi', 'dec'];

    foreach ($months as $index => $month) {
        expect(Normalizer::date("05 {$month} 2026"))->toBe(sprintf('2026-%02d-05', $index + 1));
    }

    expect(Normalizer::date('5 noiembrie 2026'))->toBe('2026-11-05');
});

test('an unlinked statement shows the look-alikes of the chosen account and imports them only when forced', function () {
    [$user, $account, $statement] = statementImportSetup(linked: false);
    $line = statementImportLine($statement, -2.50, ['description' => 'Coffee']);
    $existing = statementImportTransaction($account, '2024-03-10', 2.50);

    actingAs($user)->get(route('statements.show', $statement))
        ->assertInertia(fn (Assert $page) => $page->where('importAccountId', null)->missing("candidates.{$line->id}"));
    actingAs($user)->get(route('statements.show', ['statement' => $statement, 'import_account' => $account->id]))
        ->assertInertia(fn (Assert $page) => $page->where('importAccountId', $account->id)->where("candidates.{$line->id}.0.id", $existing->id));

    actingAs($user)->post(route('statements.import-lines', $statement), [
        'account_id' => $account->id, 'lines' => [['id' => $line->id, 'force' => true]],
    ]);

    expect($line->refresh()->match_status)->toBe(StatementLineStatus::Imported)
        ->and(Transaction::query()->where('type', TransactionType::Expense)->count())->toBe(2);
});

test('another users account is not used to look for look-alikes', function () {
    [$user, , $statement] = statementImportSetup(linked: false);
    [, $foreign] = statementImportSetup();

    actingAs($user)->get(route('statements.show', ['statement' => $statement, 'import_account' => $foreign->id]))
        ->assertInertia(fn (Assert $page) => $page->where('importAccountId', null));
});

test('a shop whose name starts like a total is a payment, real totals are not', function (string $description, bool $kept) {
    expect(app(PdfLineParser::class)->parse("12/05/2026 {$description}    45,00") !== null)->toBe($kept);
})->with([
    ['TOTAL ENERGIES ROMA', true],
    ['BALANCE YOGA STUDIO', true],
    ['Saldo iniziale', false],
    ['SALDO CONTABILE FINALE AL 31/05/2026 EUR', false],
    ['Totale movimenti in uscite', false],
    ['Opening balance', false],
    ['Balance brought forward', false],
    ['Sold final', false],
]);

test('lines recognised in an unlinked statement stay recognised until the account changes', function () {
    [$user, $account, $statement] = statementImportSetup(linked: false);
    $known = statementImportLine($statement, -8);
    $ignored = statementImportLine($statement, -9, ['match_status' => StatementLineStatus::Ignored]);
    statementImportTransaction($account, '2024-03-10', 8);
    actingAs($user)->post(route('statements.import-lines', $statement), ['account_id' => $account->id, 'import_all' => true, 'lines' => []]);

    expect($known->refresh()->match_status)->toBe(StatementLineStatus::Matched);

    app(StatementMatcher::class)->match($statement);
    actingAs($user)->patch(route('statements.update', $statement), ['institution' => 'ING'])->assertSessionHasNoErrors();

    expect($known->refresh()->match_status)->toBe(StatementLineStatus::Matched)
        ->and($ignored->refresh()->match_status)->toBe(StatementLineStatus::Ignored);

    actingAs($user)->patch(route('statements.update', $statement), ['account_id' => $account->id])->assertSessionHasNoErrors();
    expect($known->refresh()->match_status)->toBe(StatementLineStatus::Matched);

    actingAs($user)->patch(route('statements.update', $statement), ['account_id' => null])->assertSessionHasNoErrors();
    expect($known->refresh())->match_status->toBe(StatementLineStatus::Unmatched)->matched_transaction_id->toBeNull();
});

test('search shows a line without a printed currency in the currency of its account', function () {
    [$user, , $statement] = statementImportSetup('RON');
    statementImportLine($statement, -45, ['currency' => null, 'description' => 'Kaufland']);
    app(StatementSearchIndex::class)->index($statement);

    $results = app(StatementSearch::class)->search($user, ['q' => 'Kaufland'])['results'];

    expect($results[0]['lines'][0]['currency'])->toBe('RON');
});

test('balances with a month or a currency in words are not movements', function (string $line) {
    expect(app(PdfLineParser::class)->parse($line))->toBeNull();
})->with([
    '31/03/2024 Saldo finale al 31 marzo 2024     1.234,56',
    '01/03/2024 Saldo iniziale in euro     900,00',
    '31/03/2024 Totale commissioni marzo     2,00',
    '31/03/2024 Balance carried to next page     2,00',
]);

test('of two currencies on a PDF line the one of the statement counts, wherever it is printed', function () {
    $lines = app(PdfLineParser::class)->parse(implode("\n", [
        '10/03/2024 COOP      -10,00 EUR',
        '11/03/2024 ESSELUNGA      -11,00 EUR',
        '12/03/2024 AMAZON US      -18,40 EUR -20,00 USD',
        '13/03/2024 KAUFLAND      -100,00 RON -20,10 EUR',
    ]))->lines;

    expect(array_map(fn (ParsedLine $line) => "{$line->amount} {$line->currency}", $lines))->toBe(['-10.00 EUR', '-11.00 EUR', '-18.40 EUR', '-20.10 EUR']);
});

test('a CSV that prints the currency as lei is in RON', function () {
    expect(app(GenericCsvParser::class)->parse("Data;Descriere;Suma;Moneda\n21.02.2026;Chirie;-500,00;Lei")->lines[0]->currency)->toBe('RON');
});

test('flipping the sign of a recognised line in an unlinked statement opens it again', function () {
    [$user, $account, $statement] = statementImportSetup(linked: false);
    $line = statementImportLine($statement, 50);
    $income = statementImportTransaction($account, '2024-03-10', 50, ['type' => TransactionType::Income]);
    $line->update(['match_status' => StatementLineStatus::Matched, 'matched_transaction_id' => $income->id]);

    actingAs($user)->post(route('statements.flip-line-sign', [$statement, $line]))->assertRedirect();

    expect($line->refresh())->amount->toBe('-50.00')->match_status->toBe(StatementLineStatus::Unmatched)->matched_transaction_id->toBeNull();
});
