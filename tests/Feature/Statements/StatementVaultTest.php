<?php

use App\Enums\StatementLineStatus;
use App\Enums\StatementParseStatus;
use App\Enums\StatementReadOutcome;
use App\Models\Account;
use App\Models\Statement;
use App\Models\StatementLine;
use App\Models\User;
use App\Services\Statements\CsvReader;
use App\Services\Statements\StatementMatcher;
use App\Services\Statements\StatementSearchIndex;
use App\Services\Statements\StatementService;
use Illuminate\Http\UploadedFile;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Mockery\MockInterface;

use function Pest\Laravel\actingAs;

function statementCsvFile(string $name = 'march.csv', ?string $content = null): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name, $content ?? implode("\n", [
        'Date,Description,Amount',
        '2024-03-02,Coffee Shop,-3.50',
        '2024-03-03,Salary ACME,1500.00',
    ]));
}

function statementPdfFile(string $name = 'april.pdf'): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name, '%PDF-1.4 fake statement');
}

beforeEach(fn () => Storage::fake('local'));

test('guests are sent to the login page', function () {
    $statement = Statement::factory()->create();

    $this->get(route('statements.index'))->assertRedirect(route('login'));
    $this->post(route('statements.store'))->assertRedirect(route('login'));
    $this->get(route('statements.show', $statement))->assertRedirect(route('login'));
    $this->get(route('statements.download', $statement))->assertRedirect(route('login'));
});

test('uploading a CSV keeps the file under a generated name, reads its lines and opens the statement', function () {
    $user = User::factory()->create();

    $response = actingAs($user)->post(route('statements.store'), ['files' => [statementCsvFile()]]);

    $statement = $user->statements()->firstOrFail();

    $response->assertRedirect(route('statements.show', $statement));

    expect($statement->original_filename)->toBe('march.csv')
        ->and($statement->mime_type)->toBe('text/csv')
        ->and($statement->sha256)->toHaveLength(64)
        ->and($statement->path)->toStartWith('statements/'.$user->id.'/')
        ->and($statement->path)->not->toContain('march')
        ->and($statement->parser)->toBe('csv')
        ->and($statement->parsed_at)->not->toBeNull()
        ->and($statement->period_start->toDateString())->toBe('2024-03-02')
        ->and($statement->period_end->toDateString())->toBe('2024-03-03')
        ->and($statement->extracted_text)->toContain('Coffee Shop')
        ->and($statement->lines()->count())->toBe(2);

    Storage::disk('local')->assertExists($statement->path);
});

test('typed details win over detected ones', function () {
    $user = User::factory()->create();
    $account = Account::factory()->create(['user_id' => $user->id]);

    actingAs($user)->post(route('statements.store'), [
        'files' => [statementCsvFile()],
        'institution' => 'Old Bank',
        'account_label' => 'Closed savings',
        'account_id' => $account->id,
        'period_start' => '2024-03-01',
        'period_end' => '2024-03-31',
    ])->assertSessionHasNoErrors();

    $statement = $user->statements()->firstOrFail();

    expect($statement->institution)->toBe('Old Bank')
        ->and($statement->account_label)->toBe('Closed savings')
        ->and($statement->account_id)->toBe($account->id)
        ->and($statement->period_start->toDateString())->toBe('2024-03-01')
        ->and($statement->period_end->toDateString())->toBe('2024-03-31');
});

test('a PDF is read through the extractor and is still kept when no line can be parsed', function () {
    statementFakePdfText("Gentile cliente,\nla informiamo che le condizioni sono cambiate. Codice fiscale RSSMRA80A01H501U");
    $user = User::factory()->create();

    actingAs($user)->post(route('statements.store'), ['files' => [statementPdfFile()]])->assertSessionHasNoErrors();

    $statement = $user->statements()->firstOrFail();

    expect($statement->mime_type)->toBe('application/pdf')
        ->and($statement->path)->toEndWith('.pdf')
        ->and($statement->parser)->toBe('none')
        ->and($statement->lines()->count())->toBe(0)
        ->and($statement->extracted_text)->toContain('RSSMRA80A01H501U');

    Storage::disk('local')->assertExists($statement->path);
});

test('a PDF whose text cannot be extracted is still stored, marked as unreadable', function () {
    statementFakePdfText(null);
    $user = User::factory()->create();

    actingAs($user)->post(route('statements.store'), ['files' => [statementPdfFile()]])->assertSessionHasNoErrors();

    $statement = $user->statements()->firstOrFail();

    expect($statement->extracted_text)->toBeNull()
        ->and($statement->parse_status)->toBe(StatementParseStatus::Failed);

    Storage::disk('local')->assertExists($statement->path);
});

test('uploading the same file again says it is already in the vault and stores nothing', function () {
    $user = User::factory()->create();

    actingAs($user)->post(route('statements.store'), ['files' => [statementCsvFile('march.csv')]]);

    actingAs($user)
        ->post(route('statements.store'), ['files' => [statementCsvFile('copy-of-march.csv')]])
        ->assertSessionHasErrors(['files' => 'This file is already in your vault.']);

    expect($user->statements()->count())->toBe(1)
        ->and(Storage::disk('local')->allFiles('statements'))->toHaveCount(1);
});

test('several files at once skip the duplicates and keep the new ones', function () {
    $user = User::factory()->create();

    actingAs($user)->post(route('statements.store'), ['files' => [statementCsvFile('march.csv')]]);

    actingAs($user)
        ->post(route('statements.store'), ['files' => [
            statementCsvFile('march-again.csv'),
            statementCsvFile('feb.csv', "Date,Description,Amount\n2024-02-02,Bakery,-2.00\n"),
        ]])
        ->assertRedirect(route('statements.index'))
        ->assertSessionHasNoErrors();

    expect($user->statements()->count())->toBe(2);
});

test('the same file can be kept by two different users', function () {
    $first = User::factory()->create();
    $second = User::factory()->create();

    actingAs($first)->post(route('statements.store'), ['files' => [statementCsvFile()]]);
    actingAs($second)->post(route('statements.store'), ['files' => [statementCsvFile()]])->assertSessionHasNoErrors();

    expect(Statement::query()->count())->toBe(2);
});

test('files that are not PDF or CSV statements are rejected', function (UploadedFile $file) {
    $user = User::factory()->create();

    actingAs($user)->post(route('statements.store'), ['files' => [$file]])->assertSessionHasErrors('files.0');

    expect(Statement::query()->count())->toBe(0)
        ->and(Storage::disk('local')->allFiles())->toBe([]);
})->with([
    'a text file' => fn () => UploadedFile::fake()->createWithContent('notes.txt', 'hello'),
    'an image' => fn () => UploadedFile::fake()->create('scan.png', 10, 'image/png'),
    'a spreadsheet' => fn () => UploadedFile::fake()->create('book.xlsx', 10, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'),
    'a PDF with the wrong mime type' => fn () => UploadedFile::fake()->create('statement.pdf', 10, 'text/html'),
    'a PDF that is not a PDF' => fn () => UploadedFile::fake()->createWithContent('statement.pdf', '<html>not a pdf</html>'),
    'a binary CSV' => fn () => UploadedFile::fake()->createWithContent('data.csv', "a,b\0c"),
]);

test('a file over the size cap is rejected', function () {
    $user = User::factory()->create();
    $file = UploadedFile::fake()->create('huge.pdf', StatementService::MAX_SIZE_KB + 1, 'application/pdf');

    actingAs($user)->post(route('statements.store'), ['files' => [$file]])->assertSessionHasErrors('files.0');

    expect(Statement::query()->count())->toBe(0);
});

test('at least one file is required and the account must be the user\'s own', function () {
    $user = User::factory()->create();
    $foreign = Account::factory()->create();

    actingAs($user)->post(route('statements.store'), [])->assertSessionHasErrors('files');
    actingAs($user)->post(route('statements.store'), ['files' => [statementCsvFile()], 'account_id' => $foreign->id])->assertSessionHasErrors('account_id');
});

test('the index lists only the user\'s own statements', function () {
    $user = User::factory()->create();
    $own = statementStoredFor($user);
    statementStoredFor(User::factory()->create());

    actingAs($user)->get(route('statements.index'))
        ->assertSuccessful()
        ->assertInertia(fn ($page) => $page
            ->component('Statements/Index')
            ->has('statements.data', 1)
            ->where('statements.data.0.id', $own->id)
            ->where('search', null));
});

test('the show page lists the lines with their match status and counts', function () {
    $user = User::factory()->create();
    $statement = statementStoredFor($user);
    StatementLine::factory()->create(['statement_id' => $statement->id, 'description' => 'Coffee', 'match_status' => StatementLineStatus::Matched]);
    StatementLine::factory()->count(2)->create(['statement_id' => $statement->id, 'match_status' => StatementLineStatus::Unmatched]);

    actingAs($user)->get(route('statements.show', $statement))
        ->assertSuccessful()
        ->assertInertia(fn ($page) => $page
            ->component('Statements/Show')
            ->where('statement.id', $statement->id)
            ->where('statement.counts.matched', 1)
            ->where('statement.counts.unmatched', 2)
            ->has('lines.data', 3));

    actingAs($user)->get(route('statements.show', [$statement, 'status' => 'unmatched']))
        ->assertInertia(fn ($page) => $page->has('lines.data', 2)->where('status', 'unmatched'));
});

test('the original file downloads only for its owner', function () {
    $owner = User::factory()->create();
    $statement = statementStoredFor($owner);

    actingAs($owner)->get(route('statements.download', $statement))
        ->assertSuccessful()
        ->assertDownload('march.csv');

    actingAs(User::factory()->create())->get(route('statements.download', $statement))->assertForbidden();
});

test('a missing file is a 404, not an error', function () {
    $owner = User::factory()->create();
    $statement = statementStoredFor($owner);
    Storage::disk('local')->delete($statement->path);

    actingAs($owner)->get(route('statements.download', $statement))->assertNotFound();
});

test('other users cannot see, change, read again or delete a statement', function () {
    $owner = User::factory()->create();
    $statement = statementStoredFor($owner);
    $intruder = User::factory()->create();

    actingAs($intruder)->get(route('statements.show', $statement))->assertForbidden();
    actingAs($intruder)->patch(route('statements.update', $statement), ['institution' => 'Hacked'])->assertForbidden();
    actingAs($intruder)->post(route('statements.reparse', $statement))->assertForbidden();
    actingAs($intruder)->delete(route('statements.destroy', $statement))->assertForbidden();

    expect($statement->fresh()->institution)->toBe('Test Bank');
    Storage::disk('local')->assertExists($statement->path);
});

test('the owner can edit the details', function () {
    $user = User::factory()->create();
    $statement = statementStoredFor($user);
    $account = Account::factory()->create(['user_id' => $user->id]);

    actingAs($user)->patch(route('statements.update', $statement), [
        'institution' => 'Revolut',
        'account_label' => 'Main',
        'account_id' => $account->id,
        'period_start' => '2024-03-01',
        'period_end' => '2024-03-31',
    ])->assertSessionHasNoErrors();

    $statement->refresh();

    expect($statement->institution)->toBe('Revolut')
        ->and($statement->account_id)->toBe($account->id)
        ->and($statement->period_end->toDateString())->toBe('2024-03-31');

    actingAs($user)->patch(route('statements.update', $statement), ['period_start' => '2024-04-01', 'period_end' => '2024-03-01'])
        ->assertSessionHasErrors('period_end');
});

test('deleting a statement removes the file, its lines and its search rows', function () {
    $user = User::factory()->create();

    actingAs($user)->post(route('statements.store'), ['files' => [statementCsvFile()]]);
    $statement = $user->statements()->firstOrFail();

    actingAs($user)->delete(route('statements.destroy', $statement))->assertRedirect(route('statements.index'));

    expect(Statement::query()->count())->toBe(0)
        ->and(StatementLine::query()->count())->toBe(0)
        ->and(DB::table('statement_search')->where('statement_id', $statement->id)->count())->toBe(0);

    Storage::disk('local')->assertMissing($statement->path);
});

test('reading a statement again replaces its lines, unless some were already decided', function () {
    $user = User::factory()->create();

    actingAs($user)->post(route('statements.store'), ['files' => [statementCsvFile()]]);
    $statement = $user->statements()->firstOrFail();
    $statement->lines()->first()->update(['description' => 'edited by hand']);

    actingAs($user)->post(route('statements.reparse', $statement))->assertSessionHasNoErrors();

    expect($statement->lines()->where('description', 'edited by hand')->count())->toBe(0)
        ->and($statement->lines()->count())->toBe(2);

    $statement->lines()->first()->update(['match_status' => StatementLineStatus::Ignored]);

    expect(app(StatementService::class)->reprocess($statement))->toBe(StatementReadOutcome::Refused)
        ->and($statement->lines()->count())->toBe(2);
});

test('a CSV with more rows than can be read is flagged, and its full text is still stored and searchable', function () {
    $user = User::factory()->create();
    $rows = str_repeat("2024-01-01,Coffee,-1.00\n", CsvReader::MAX_ROWS + 5);
    $csv = "Date,Description,Amount\n".$rows."2024-01-02,LASTROWMARKER,-1.00\n";

    actingAs($user)->post(route('statements.store'), ['files' => [UploadedFile::fake()->createWithContent('big.csv', $csv)]])
        ->assertSessionHasNoErrors();

    $statement = $user->statements()->firstOrFail();

    expect($statement->lines_truncated)->toBeTrue()
        ->and($statement->text_truncated)->toBeFalse()
        ->and($statement->lines()->count())->toBe(CsvReader::MAX_ROWS - 1)
        ->and($statement->extracted_text)->toContain('LASTROWMARKER');

    actingAs($user)->get(route('statements.show', $statement))
        ->assertInertia(fn ($page) => $page->where('statement.lines_truncated', true)->where('statement.text_truncated', false));

    actingAs($user)->get(route('statements.index', ['q' => 'LASTROWMARKER']))
        ->assertInertia(fn ($page) => $page->where('search.results.0.id', $statement->id));
});

test('a normal statement is not flagged', function () {
    $user = User::factory()->create();

    actingAs($user)->post(route('statements.store'), ['files' => [statementCsvFile()]]);

    expect($user->statements()->firstOrFail()->lines_truncated)->toBeFalse();
});

test('a page of the vault past the last one shows the last page', function () {
    $user = User::factory()->create();
    Statement::factory()->count(26)->create(['user_id' => $user->id]);

    actingAs($user)->get(route('statements.index', ['page' => 2]))
        ->assertSuccessful()
        ->assertInertia(fn ($page) => $page->has('statements.data', 1));

    actingAs($user)->get(route('statements.index', ['page' => 3]))
        ->assertRedirect(route('statements.index', ['page' => 2]));
});

test('ignoring the only line of the last page shows the page before it, with the same status', function () {
    $user = User::factory()->create();
    $statement = Statement::factory()->create(['user_id' => $user->id]);
    StatementLine::factory()->count(100)->create(['statement_id' => $statement->id, 'posted_on' => '2024-03-01']);
    $last = StatementLine::factory()->create(['statement_id' => $statement->id, 'posted_on' => '2024-03-02']);
    $lastPage = route('statements.show', ['statement' => $statement, 'status' => 'unmatched', 'page' => 2]);

    actingAs($user)
        ->from($lastPage)
        ->post(route('statements.ignore-line', ['statement' => $statement, 'line' => $last]))
        ->assertRedirect($lastPage);

    expect($last->fresh()->match_status)->toBe(StatementLineStatus::Ignored);

    actingAs($user)->get($lastPage)
        ->assertRedirect(route('statements.show', ['statement' => $statement, 'status' => 'unmatched', 'page' => 1]));
});

test('a delete that fails keeps the file, the lines and the search rows', function () {
    $user = User::factory()->create();

    actingAs($user)->post(route('statements.store'), ['files' => [statementCsvFile()]]);
    $statement = $user->statements()->firstOrFail();
    DB::statement("create trigger refuse_delete before delete on statements begin select raise(abort, 'locked'); end");

    actingAs($user)->delete(route('statements.destroy', $statement))->assertServerError();

    expect($statement->lines()->count())->toBe(2)
        ->and(DB::table('statement_search')->where('statement_id', $statement->id)->count())->toBe(3);

    Storage::disk('local')->assertExists($statement->path);
});

test('a statement shows as unreadable until its file is read', function () {
    $user = User::factory()->create();
    $whileReading = null;

    Process::fake(function () use (&$whileReading) {
        $whileReading = Statement::query()->firstOrFail()->parse_status;

        return Process::result();
    });

    actingAs($user)->post(route('statements.store'), ['files' => [statementPdfFile()]]);

    expect($whileReading)->toBe(StatementParseStatus::Failed)
        ->and($user->statements()->firstOrFail()->parse_status)->toBe(StatementParseStatus::Done);
});

test('a read that fails after the lines were saved saves none of them', function () {
    $user = User::factory()->create();
    $this->partialMock(StatementSearchIndex::class, fn (MockInterface $mock) => $mock->shouldReceive('index')->andThrow(new RuntimeException('index is broken')));

    actingAs($user)->post(route('statements.store'), ['files' => [statementCsvFile()]])->assertSessionHasNoErrors();

    $statement = $user->statements()->firstOrFail();

    expect($statement->parse_status)->toBe(StatementParseStatus::Failed)
        ->and($statement->lines()->count())->toBe(0);
});

test('a file that cannot be read again keeps its text, lines and search rows', function () {
    $user = User::factory()->create();

    actingAs($user)->post(route('statements.store'), ['files' => [statementCsvFile()]]);
    $statement = $user->statements()->firstOrFail();
    Storage::disk('local')->delete($statement->path);

    actingAs($user)->post(route('statements.reparse', $statement))
        ->assertRedirect()
        ->assertSessionHas('inertia.flash_data.toast.message', 'This file could not be read. It is kept; you can try again.');

    expect($statement->refresh()->parse_status)->toBe(StatementParseStatus::Failed)
        ->and($statement->extracted_text)->toContain('Coffee Shop')
        ->and($statement->lines()->count())->toBe(2)
        ->and(DB::table('statement_search')->where('statement_id', $statement->id)->count())->toBe(3);
});

test('a letter whose text cannot be extracted again keeps the text it had', function () {
    $user = User::factory()->create();
    $letter = Statement::factory()->create(['user_id' => $user->id, 'mime_type' => 'application/pdf', 'extracted_text' => 'Gentile cliente']);
    Process::fake(['*' => Process::result(errorOutput: 'Incorrect password', exitCode: 1)]);

    actingAs($user)->post(route('statements.reparse', $letter))->assertRedirect();

    expect($letter->refresh()->extracted_text)->toBe('Gentile cliente')
        ->and($letter->parse_status)->toBe(StatementParseStatus::Failed);
});

test('the text of a PDF comes from pdftotext, and no more of it than is kept', function () {
    $user = User::factory()->create();
    $output = null;
    Process::fake(function (PendingProcess $process) use (&$output) {
        $output = array_last((array) $process->command);
        file_put_contents($output, "15/03/2024 COOP    -2,00\n".str_repeat("è\n", 2_000_000));

        return Process::result();
    });

    actingAs($user)->post(route('statements.store'), ['files' => [statementPdfFile()]])->assertSessionHasNoErrors();

    $statement = $user->statements()->firstOrFail();

    expect(strlen((string) $statement->extracted_text))->toBeGreaterThan(4_999_990)->toBeLessThanOrEqual(5_000_000)
        ->and($statement->text_truncated)->toBeTrue()
        ->and($statement->lines()->count())->toBe(1)
        ->and(file_exists($output))->toBeFalse();
});

test('a PDF that unpacks to a huge text does not fill the memory', function () {
    $user = User::factory()->create();
    Process::fake(function (PendingProcess $process) {
        $output = fopen(array_last((array) $process->command), 'w');
        fwrite($output, "15/03/2024 COOP    -2,00\n");
        ftruncate($output, 300 * 1024 * 1024);
        fclose($output);

        return Process::result();
    });
    memory_reset_peak_usage();
    $before = memory_get_usage();

    actingAs($user)->post(route('statements.store'), ['files' => [statementPdfFile()]])->assertSessionHasNoErrors();

    $statement = $user->statements()->firstOrFail();

    expect(memory_get_peak_usage() - $before)->toBeLessThan(64 * 1024 * 1024)
        ->and($statement->text_truncated)->toBeTrue()
        ->and($statement->lines()->count())->toBe(1);
});

test('reading again moves a period that was read from the lines, and keeps one that was typed', function () {
    $user = User::factory()->create();
    $read = statementStoredFor($user, ['period_start' => '2024-03-04', 'period_end' => '2024-03-04']);
    $typed = statementStoredFor($user, ['period_start' => '2024-03-01', 'period_end' => '2024-03-20']);

    foreach ([$read, $typed] as $statement) {
        statementLine($statement, -1, ['posted_on' => '2024-03-04']);
        Storage::disk('local')->put($statement->path, "Date,Description,Amount\n2024-03-02,Coffee,-3.50\n2024-03-31,Tea,-1.00\n");
        actingAs($user)->post(route('statements.reparse', $statement));
    }

    expect($read->refresh()->period_start->toDateString())->toBe('2024-03-02')
        ->and($read->period_end->toDateString())->toBe('2024-03-31')
        ->and($typed->refresh()->period_start->toDateString())->toBe('2024-03-01')
        ->and($typed->period_end->toDateString())->toBe('2024-03-20');
});

test('changing the account is undone when the lines cannot be matched again', function () {
    [$user, $account, $statement] = statementSetup();
    $other = Account::factory()->create(['user_id' => $user->id]);
    $transaction = statementTransaction($account, '2024-03-10', 5);
    $line = statementLine($statement, -5, ['match_status' => StatementLineStatus::Matched, 'matched_transaction_id' => $transaction->id]);
    $this->partialMock(StatementMatcher::class, fn (MockInterface $mock) => $mock->shouldReceive('match')->andThrow(new RuntimeException('database is locked')));

    actingAs($user)->patch(route('statements.update', $statement), ['account_id' => $other->id])->assertServerError();

    expect($statement->refresh()->account_id)->toBe($account->id)
        ->and($line->refresh()->matched_transaction_id)->toBe($transaction->id);
});

test('uploads and reads share one limit of twenty a minute', function () {
    $user = User::factory()->create();
    $statement = statementStoredFor($user);

    foreach (range(1, 19) as $attempt) {
        actingAs($user)->post(route('statements.reparse', $statement))->assertRedirect();
    }

    actingAs($user)->post(route('statements.store'), ['files' => [statementCsvFile()]])->assertRedirect();
    actingAs($user)->post(route('statements.store'), ['files' => [statementCsvFile('feb.csv', "Date,Description,Amount\n2024-02-02,Bakery,-2.00\n")]])->assertTooManyRequests();
    actingAs($user)->post(route('statements.reparse', $statement))->assertTooManyRequests();

    expect($user->statements()->count())->toBe(2);
});
