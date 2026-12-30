<?php

use App\Models\Statement;
use App\Models\StatementLine;
use App\Models\User;
use App\Services\Statements\CsvReader;
use App\Services\Statements\GenericCsvParser;
use App\Services\Statements\Normalizer;
use App\Services\Statements\ParsedLine;
use App\Services\Statements\PdfLineParser;
use App\Services\Statements\RevolutCsvParser;
use App\Services\Statements\StatementParser;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

use function Pest\Laravel\actingAs;

function statementRevolutCsv(): string
{
    return implode("\n", [
        'Type,Product,Started Date,Completed Date,Description,Amount,Fee,Currency,State,Balance',
        'CARD_PAYMENT,Current,2024-03-01 08:15:22,2024-03-02 10:00:01,Coffee Shop,-3.50,0.00,EUR,COMPLETED,996.50',
        'TOPUP,Current,2024-03-03 09:00:00,2024-03-03 09:00:05,Top-Up by *1234,200.00,0.00,EUR,COMPLETED,1196.50',
        'CARD_PAYMENT,Current,2024-03-04 12:00:00,,Pending Shop,-9.99,0.00,EUR,PENDING,',
        'EXCHANGE,Current,2024-03-05 12:00:00,2024-03-05 12:00:01,Exchanged to RON,-50.00,0.25,EUR,COMPLETED,1146.25',
    ]);
}

function statementItalianCsv(): string
{
    return implode("\r\n", [
        'Conto Corrente;IT00X0000000000000000000000',
        'Estratto del periodo;;;',
        'Data;Valuta;Descrizione;Dare;Avere',
        '05/02/2024;05/02/2024;PAGAMENTO POS FARMACIA ROSSI;12,50;',
        '06/02/2024;06/02/2024;STIPENDIO FEBBRAIO;;1.850,00',
        'non una data;;riga rotta;1,00;',
    ]);
}

function statementPdfText(): string
{
    return implode("\n", [
        'BANCA ESEMPIO S.P.A.            Estratto conto n. 3/2024',
        'Data      Valuta    Descrizione                                   Importo        Saldo',
        'Saldo iniziale al 29/02/2024                                                    1.000,00',
        '01/03/2024  01/03/2024  PAGAMENTO POS SUPERMERCATO ROSSI        -45,30      954,70',
        '05 mar 2024  05/03/2024  ACCREDITO STIPENDIO ACME SRL         1.850,00    2.804,70',
        '2024-03-07  BONIFICO A MARIO BIANCHI AFFITTO               (600.00)',
        'Totale uscite   645,30',
    ]);
}

test('amounts are read in both European and English notation', function (string $input, ?string $expected) {
    expect(Normalizer::amount($input))->toBe($expected);
})->with([
    ['1.234,56', '1234.56'],
    ['1,234.56', '1234.56'],
    ['-12,50', '-12.50'],
    ['+12.5', '12.50'],
    ['(600.00)', '-600.00'],
    ['12.50-', '-12.50'],
    ['12,50 DR', '-12.50'],
    ['12,50 CR', '12.50'],
    ['€ 1 234,56', '1234.56'],
    ['12', '12.00'],
    ['1.234', '1234.00'],
    ['0,00', '0.00'],
    ['abc', null],
    ['', null],
]);

test('dates are read in the formats banks print', function (string $input, bool $dayFirst, ?string $expected) {
    expect(Normalizer::date($input, $dayFirst))->toBe($expected);
})->with([
    ['2024-03-05', true, '2024-03-05'],
    ['2024-03-05 10:11:12', true, '2024-03-05'],
    ['05/03/2024', true, '2024-03-05'],
    ['5.3.24', true, '2024-03-05'],
    ['03/05/2024', false, '2024-03-05'],
    ['05 marzo 2024', true, '2024-03-05'],
    ['15-gen-24', true, '2024-01-15'],
    ['5 settembre 2023', true, '2023-09-05'],
    ['Mar 5, 2024', true, '2024-03-05'],
    ['31/02/2024', true, null],
    ['not a date', true, null],
]);

test('the Revolut parser reads completed rows and turns a fee into its own line', function () {
    $result = app(RevolutCsvParser::class)->parse(statementRevolutCsv());

    expect($result->parser)->toBe('revolut')
        ->and($result->institution)->toBe('Revolut')
        ->and($result->periodStart())->toBe('2024-03-02')
        ->and($result->periodEnd())->toBe('2024-03-05')
        ->and(array_map(fn ($line) => [$line->date, $line->description, $line->amount, $line->currency], $result->lines))->toBe([
            ['2024-03-02', 'Coffee Shop', '-3.50', 'EUR'],
            ['2024-03-03', 'Top-Up by *1234', '200.00', 'EUR'],
            ['2024-03-05', 'Exchanged to RON', '-50.00', 'EUR'],
            ['2024-03-05', 'Fee: Exchanged to RON', '-0.25', 'EUR'],
        ]);
});

test('the Revolut parser leaves other files alone', function () {
    expect(app(RevolutCsvParser::class)->parse("Date,Description,Amount\n2024-01-01,X,1.00"))->toBeNull();
});

test('the generic parser reads a semicolon CSV with debit and credit columns after a preamble', function () {
    $result = app(GenericCsvParser::class)->parse(statementItalianCsv());

    expect($result->parser)->toBe('csv')
        ->and(array_map(fn ($line) => [$line->date, $line->description, $line->amount, $line->currency], $result->lines))->toBe([
            ['2024-02-05', 'PAGAMENTO POS FARMACIA ROSSI', '-12.50', null],
            ['2024-02-06', 'STIPENDIO FEBBRAIO', '1850.00', null],
        ]);
});

test('the generic parser detects month-first dates and quoted fields', function () {
    $csv = "Date,Description,Amount,Balance\n01/31/2024,\"AMAZON, MKTP\",-23.99,1000.00\n02/01/2024,PAYROLL ACME,\"2,500.00\",3476.01\n";

    $result = app(GenericCsvParser::class)->parse($csv);

    expect(array_map(fn ($line) => [$line->date, $line->description, $line->amount], $result->lines))->toBe([
        ['2024-01-31', 'AMAZON, MKTP', '-23.99'],
        ['2024-02-01', 'PAYROLL ACME', '2500.00'],
    ]);
});

test('the generic parser reads Windows-1252 files', function () {
    $csv = mb_convert_encoding("Data;Descrizione;Importo\n05/02/2024;CAFFÈ CORSO;-1,20\n", 'Windows-1252', 'UTF-8');

    expect(app(GenericCsvParser::class)->parse($csv)->lines[0]->description)->toBe('CAFFÈ CORSO');
});

test('the generic parser gives up on a file without a recognisable header', function () {
    expect(app(GenericCsvParser::class)->parse("foo,bar\n1,2\n"))->toBeNull();
});

test('the PDF parser reads dated lines with Italian and English dates and ignores balances', function () {
    $result = app(PdfLineParser::class)->parse(statementPdfText());

    expect($result->parser)->toBe('pdf')
        ->and(array_map(fn ($line) => [$line->date, $line->description, $line->amount], $result->lines))->toBe([
            ['2024-03-01', 'PAGAMENTO POS SUPERMERCATO ROSSI', '-45.30'],
            ['2024-03-05', 'ACCREDITO STIPENDIO ACME SRL', '1850.00'],
            ['2024-03-07', 'BONIFICO A MARIO BIANCHI AFFITTO', '-600.00'],
        ]);
});

test('the PDF parser finds nothing in prose', function () {
    expect(app(PdfLineParser::class)->parse("Gentile cliente,\nla informiamo che le condizioni sono cambiate."))->toBeNull();
});

test('the statement parser tries the deterministic parsers and reports none when nothing reads', function () {
    $parser = app(StatementParser::class);

    expect($parser->parse(statementRevolutCsv(), true)->parser)->toBe('revolut')
        ->and($parser->parse(statementItalianCsv(), true)->parser)->toBe('csv')
        ->and($parser->parse(statementPdfText(), false)->parser)->toBe('pdf')
        ->and($parser->parse('nothing to see here', false)->parser)->toBe('none')
        ->and($parser->parse('nothing to see here', false)->lines)->toBe([]);
});

test('a huge CSV is read only up to the row cap', function () {
    $csv = "Date,Description,Amount\n".str_repeat("2024-01-01,X,1.00\n", CsvReader::MAX_ROWS + 50);

    $rows = CsvReader::rows($csv, $truncated);

    expect($rows)->toHaveCount(CsvReader::MAX_ROWS)
        ->and($truncated)->toBeTrue();

    CsvReader::rows("a,b\n1,2\n", $small);

    expect($small)->toBeFalse();
});

/**
 * The statement a new user gets by uploading the text as a CSV, or as a PDF that holds it.
 */
function statementRead(string $text, bool $isPdf = false): Statement
{
    Storage::fake('local');
    $user = User::factory()->create();

    if ($isPdf) {
        statementUploadPdf($user, $text);
    } else {
        actingAs($user)->post(route('statements.store'), [
            'files' => [UploadedFile::fake()->createWithContent('statement.csv', $text)],
        ])->assertSessionHasNoErrors();
    }

    return $user->statements()->firstOrFail();
}

/**
 * @return list<array{string, string, string, bool}> date, description, amount and whether the sign is uncertain
 */
function statementStoredLines(Statement $statement): array
{
    return $statement->lines()->orderBy('id')->get()
        ->map(fn (StatementLine $line) => [$line->posted_on->toDateString(), $line->description, $line->amount, $line->sign_uncertain])
        ->all();
}

test('a summary line with debit and credit words is not taken for the column header', function () {
    $statement = statementRead(implode("\n", [
        'Totale entrate 2.500,00   Totale uscite 645,30',
        'Data       Descrizione               Importo',
        '05/03/2024 STIPENDIO ACME           1.850,00',
        '16/03/2024 PRELIEVO                  -100,00',
    ]), true);

    expect(statementStoredLines($statement))->toBe([
        ['2024-03-05', 'STIPENDIO ACME', '1850.00', true],
        ['2024-03-16', 'PRELIEVO', '-100.00', false],
    ]);
});

test('a PDF amount with spaces between the thousands is read whole', function (string $line, string $description, string $amount) {
    $statement = statementRead("15/03/2024 {$line}", true);

    expect(statementStoredLines($statement))->toBe([['2024-03-15', $description, $amount, ! str_starts_with($amount, '-')]]);
})->with([
    'space' => ['RENT   1 234,56 RON', 'RENT', '1234.56'],
    'space with a sign and a balance' => ['RENT  -1 234,56 RON   5 000,00 RON', 'RENT', '-1234.56'],
    'space after a currency symbol' => ['RENT   € 1 234,56', 'RENT', '1234.56'],
    'no-break space' => ["RENT -1\u{00A0}234\u{00A0}567,89", 'RENT', '-1234567.89'],
    'narrow no-break space' => ["RENT -1\u{202F}234,56", 'RENT', '-1234.56'],
    'a number at the end of the description' => ['COOP 12 345,00', 'COOP 12', '345.00'],
]);

test('a zero printed in the empty debit or credit column is not the amount', function (string $header, string $line, array $expected) {
    $statement = statementRead("{$header}\n15/03/2024 {$line}", true);

    expect(statementStoredLines($statement))->toBe([['2024-03-15', ...$expected]]);
})->with([
    'debit, zero, balance' => ['', 'COOP    45,30    0,00    954,70', ['COOP', '45.30', true]],
    'zero, credit, balance' => ['', 'STIPENDIO    0,00    1.850,00    2.804,70', ['STIPENDIO', '1850.00', true]],
    'under their columns' => [
        'Data       Descrizione      Dare       Avere       Saldo',
        'STIPENDIO        0,00    1.850,00    2.804,70', ['STIPENDIO', '1850.00', false],
    ],
    'no balance column' => [
        'Data       Descrizione      Dare       Avere',
        'STIPENDIO        0,00    1.850,00', ['STIPENDIO', '1850.00', false],
    ],
    'a movement of zero and the balance' => ['', 'CANONE MENSILE    0,00    954,70', ['CANONE MENSILE', '0.00', false]],
    'an amount in the description' => ['', 'CAMBIO 1 USD 0,92    -45,30    954,70', ['CAMBIO 1 USD 0,92', '-45.30', false]],
]);

test('one signed amount does not switch the debit and credit indicator off for the other rows', function () {
    $statement = statementRead("Date,Description,Amount,Type\n2024-03-01,A,5.00,Debit\n2024-03-02,B reversal,-7.00,Debit\n2024-03-03,C,9.00,Credit\n2024-03-04,D,1.00,Other\n");

    expect(statementStoredLines($statement))->toBe([
        ['2024-03-01', 'A', '-5.00', false],
        ['2024-03-02', 'B reversal', '-7.00', false],
        ['2024-03-03', 'C', '9.00', false],
        ['2024-03-04', 'D', '1.00', false],
    ]);
});

test('a reversal in the credit column stays negative, a debit is money out whatever its sign', function () {
    $statement = statementRead("Date,Description,Debit,Credit\n2024-03-01,Reversal,,-3.00\n2024-03-02,Coffee,2.10,\n2024-03-03,Tea,-1.20,\n2024-03-04,Net,0.10,0.30\n");

    expect(array_column(statementStoredLines($statement), 2))->toBe(['-3.00', '-2.10', '-1.20', '0.20']);
});

test('a Revolut export saved again with other dates keeps every row and the right days', function () {
    $header = 'Type,Product,Started Date,Completed Date,Description,Amount,Fee,Currency,State,Balance';
    $american = statementRead("{$header}\nCARD,Current,3/4/2024 8:15,3/5/2024 8:15,Coffee,-3.50,0,EUR,COMPLETED,1\nCARD,Current,3/14/2024 8:15,3/15/2024 8:15,Tea,-2.50,0,EUR,COMPLETED,1\n");
    $unclear = statementRead("{$header}\nCARD,Current,3/4/2024 8:15,3/5/2024 8:15,Coffee,-3.50,0,EUR,COMPLETED,1\n");

    expect(array_column(statementStoredLines($american), 0))->toBe(['2024-03-05', '2024-03-15'])
        ->and($american->date_order_assumed)->toBeFalse()
        ->and($american->skipped_rows)->toBe(0)
        ->and($unclear->date_order_assumed)->toBeTrue();
});

test('Revolut amounts always have a decimal dot, and a long description is cut', function () {
    $statement = statementRead(implode("\n", [
        'Type,Product,Started Date,Completed Date,Description,Amount,Fee,Currency,State,Balance',
        'EXCHANGE,Current,2024-03-05 12:00:00,2024-03-05 12:00:01,Exchange,-1.234,0.125,EUR,COMPLETED,1',
        'TOPUP,Current,2024-03-06 12:00:00,2024-03-06 12:00:01,'.str_repeat('x', 5000).',"1,234.56",0.00,EUR,COMPLETED,1',
    ]));

    expect(array_column(statementStoredLines($statement), 2))->toBe(['-1.23', '-0.13', '1234.56'])
        ->and($statement->lines()->orderByDesc('id')->firstOrFail()->description)->toBe(str_repeat('x', 500));
});

test('a Revolut export with only pending rows has no lines', function () {
    $statement = statementRead("Type,Product,Started Date,Completed Date,Description,Amount,Fee,Currency,State,Balance\nCARD,Current,2024-03-04 12:00:00,,Pending,-9.99,0.00,EUR,PENDING,\n");

    expect($statement->parser)->toBe('none')
        ->and($statement->lines()->count())->toBe(0)
        ->and($statement->skipped_rows)->toBe(0);
});

test('rows with a date or an amount that cannot be read are counted and shown', function (string $text, bool $isPdf, int $lines, int $skipped) {
    $statement = statementRead($text, $isPdf);

    expect($statement->lines()->count())->toBe($lines)
        ->and($statement->skipped_rows)->toBe($skipped);

    $this->get(route('statements.show', $statement))->assertInertia(fn ($page) => $page->where('statement.skipped_rows', $skipped));
    $this->get(route('statements.index'))->assertInertia(fn ($page) => $page->where('statements.data.0.skipped_rows', $skipped));
})->with([
    'CSV mixing date orders' => ["Date,Description,Amount\n12/31/2024,A,-1.00\n13/01/2024,B,-2.00\n", false, 1, 1],
    'CSV without a readable amount' => ["Date,Description,Amount\n2024-03-01,A,-1.00\n2024-03-02,B,n/a\n", false, 1, 1],
    'CSV with nothing readable' => ["Date,Description,Amount\n31/02/2024,A,-1.00\n", false, 0, 1],
    'CSV with an amount too big for a transaction' => ["Date,Description,Amount\n2024-03-01,A,9999999999.99\n2024-03-02,B,999999999999.99\n", false, 1, 1],
    'CSV with a note at the end' => ["Date,Description,Amount\n2024-03-01,A,-1.00\nEnd of file,,\n", false, 1, 0],
    'CSV with a quote that is never closed' => ["Date,Description,Amount\n2024-03-01,\"A,-1.00\n2024-03-02,B,-2.00\n2024-03-03,C,-3.00\n", false, 2, 1],
    'Revolut' => ["Type,Started Date,Completed Date,Description,Amount,State\nCARD,2024-03-01,soon,A,-1.00,COMPLETED\nCARD,2024-03-01,2024-03-02,B,-1.00,COMPLETED\n", false, 1, 1],
    'PDF' => ["31/02/2024 COOP    -1,00\n15/03/2024 COOP    -2,00", true, 1, 1],
]);

test('a CSV row of millions of cells does not fill the memory, and the rest is read', function (string $cell) {
    $csv = "Date,Description,Amount\n2024-03-01,Coffee,-1.00\n".str_repeat($cell, 1_500_000)."\n2024-03-02,Tea,-2.00\n";
    memory_reset_peak_usage();
    $before = memory_get_usage();

    $statement = statementRead($csv);

    expect(memory_get_peak_usage() - $before)->toBeLessThan(64 * 1024 * 1024)
        ->and(array_column(statementStoredLines($statement), 1))->toBe(['Coffee', 'Tea']);
})->with(['empty cells' => [','], 'cells with text' => ['xy,']]);

test('a PDF line of megabytes is skipped at once, and the rest is read', function () {
    $startedAt = hrtime(true);

    $statement = statementRead(str_repeat('debit credit ', 40_000)."\n15/03/2024 COOP    -2,00", true);

    expect((hrtime(true) - $startedAt) / 1e9)->toBeLessThan(5)
        ->and(array_column(statementStoredLines($statement), 1))->toBe(['COOP']);
});

/**
 * @return list<string>
 */
function statementPdfLines(string $text): array
{
    return array_map(
        fn (ParsedLine $line) => "{$line->date} {$line->amount} {$line->currency} {$line->description}".($line->signUncertain ? ' ?' : ''),
        (new PdfLineParser)->parse($text)->lines ?? [],
    );
}

test('a Romanian Revolut statement knows money out from money in by its columns', function () {
    $text = <<<'TXT'
        Extras EUR
        Revolut Bank UAB Vilnius Sucursala Bucuresti
         Produs                    Sold inițial     Sume retrase     Sume adăugate      Sold final
         Cont (Contul Curent)        100,00€           37,78€            1.015,00€       1.077,22€
        Tranzacții din cont de la 1 noiembrie 2026 până la 30 noiembrie 2026
         Dată                Descriere                      Sume retrase     Sume adăugate          Sold
         1 nov. 2026         Restaurant Exemplu                37,78€                              62,22€
         2 nov. 2026         Transfer de la Ana Pop                            1.015,00€        1.077,22€
        TXT;

    expect(statementPdfLines($text))->toBe([
        '2026-11-01 -37.78 EUR Restaurant Exemplu',
        '2026-11-02 1015.00 EUR Transfer de la Ana Pop',
    ]);
});

test('reverted Revolut payments never moved the balance, and every currency is read', function () {
    $text = <<<'TXT'
        CZK Statement                                                            Revolut Bank UAB
        Account transactions from July 1, 2026 to July 31, 2026
        Date              Description                 Money out         Money in          Balance
        Jul 26, 2026      Exchanged to CZK                              2,380.47 CZK      2,380.47 CZK
        Jul 27, 2026      Example Shop                1,000.00 CZK                        1,380.47 CZK
        Reverted from July 1, 2026 to July 31, 2026
        Start date        Description                 Money out         Money in
        Jul 28, 2026      Example Hotel               500.00 CZK
        SEK Statement
        Account transactions from July 1, 2026 to July 31, 2026
        Date              Description                 Money out         Money in          Balance
        Jul 29, 2026      Example Cafe                45.50 SEK                           10.00 SEK
        TXT;

    expect(statementPdfLines($text))->toBe([
        '2026-07-26 2380.47 CZK Exchanged to CZK',
        '2026-07-27 -1000.00 CZK Example Shop',
        '2026-07-29 -45.50 SEK Example Cafe',
    ]);
});

test('a statement with the date once a day keeps every movement and none of the totals', function () {
    $text = <<<'TXT'
        BANCA TRANSILVANIA S.A.
        EXTRAS CONT                                                 Valuta
        Numarul: 11 din 01/11/2026 - 30/11/2026                     RON
        Data          Descriere                                             Debit            Credit
                      SOLD ANTERIOR                                                          500.00
        02/11/2026    Pachet Exemplu                                        29.00
                      REF: 000AAA0000000001
        02/11/2026    RULAJ ZI                                              29.00              0.00
                      SOLD FINAL ZI                                                          471.00
        12/11/2026    Incasare OP - canal electronic                                         150.00
                      Factura 12;Firma Exemplu SRL;RO49AAAA1B31007593840000;AAAAROBU
                      REF: 000AAA0000000002
                      Plata OP intra - canal electronic                    100.00
                      Servicii noiembrie;Alta Firma SRL
                      REF: 000AAA0000000003
                      RULAJ ZI                                             100.00            150.00
                      SOLD FINAL ZI                                                          521.00
                      RULAJ TOTAL CONT                                     129.00            150.00
        TXT;

    expect(statementPdfLines($text))->toBe([
        '2026-11-02 -29.00 RON Pachet Exemplu',
        '2026-11-12 150.00 RON Incasare OP - canal electronic Factura 12;Firma Exemplu SRL',
        '2026-11-12 -100.00 RON Plata OP intra - canal electronic Servicii noiembrie;Alta Firma SRL',
    ])->and((new PdfLineParser)->parse($text)?->institution)->toBe('Banca Transilvania');
});
