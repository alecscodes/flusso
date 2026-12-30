<?php

use App\Enums\AiFeature;
use App\Enums\TransactionType;
use App\Models\Account;
use App\Models\Category;
use App\Models\RecurringPayment;
use App\Models\Statement;
use App\Models\StatementLine;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Ai\AiSettings;
use App\Services\RecurringPaymentService;
use App\Services\Statements\PdfTextExtractor;
use App\Services\Statements\StatementMatcher;
use App\Services\Statements\StatementSearchIndex;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

use function Pest\Laravel\actingAs;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind a different classes or traits.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->beforeEach(fn () => Http::preventStrayRequests())
    ->in('Feature');

/**
 * A planned payment (rule) with its occurrences generated, on a fresh EUR account unless given one.
 *
 * @param  array<string, mixed>  $overrides
 */
function plannedPayment(User $user, array $overrides = [], ?Account $account = null): RecurringPayment
{
    $account ??= Account::factory()->create(['user_id' => $user->id, 'currency' => 'EUR', 'balance' => 1000]);

    return app(RecurringPaymentService::class)->createRecurringPayment($user, [
        'name' => 'Rent',
        'account_id' => $account->id,
        'category_id' => Category::factory()->create(['user_id' => $user->id, 'type' => 'expense'])->id,
        'amount' => 10,
        'interval_type' => 'months',
        'interval_value' => 1,
        'start_date' => now()->toDateString(),
        ...$overrides,
    ]);
}

/**
 * The form input of a planned payment: a new rule on a fresh EUR account, or, given a rule,
 * its current settings (to send an edit that changes only the overrides).
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function plannedPaymentInput(User|RecurringPayment $for, array $overrides = []): array
{
    if ($for instanceof RecurringPayment) {
        return [
            'name' => $for->name,
            'account_id' => $for->account_id,
            'category_id' => $for->category_id,
            'amount' => $for->amount,
            'interval_type' => $for->interval_type->value,
            'interval_value' => $for->interval_value,
            'start_date' => $for->start_date->toDateString(),
            ...array_filter(['end_date' => $for->end_date?->toDateString(), 'installments' => $for->installments], fn ($value) => $value !== null),
            ...$overrides,
        ];
    }

    return [
        'name' => 'Netflix',
        'account_id' => Account::factory()->create(['user_id' => $for->id, 'currency' => 'EUR'])->id,
        'category_id' => Category::factory()->create(['user_id' => $for->id, 'type' => 'expense'])->id,
        'amount' => 15.99,
        'interval_type' => 'months',
        'interval_value' => 1,
        'start_date' => now()->addDays(3)->toDateString(),
        ...$overrides,
    ];
}

/**
 * Replaces pdftotext, which tests never run, with fixed text, or with a failure when there is none.
 */
function statementFakePdfText(?string $text): void
{
    app()->instance(PdfTextExtractor::class, new class($text) extends PdfTextExtractor
    {
        public function __construct(private ?string $text) {}

        public function extract(string $path, int $maxBytes): string
        {
            return substr($this->text ?? throw new RuntimeException('pdftotext failed'), 0, $maxBytes);
        }
    });
}

/**
 * A statement of the user with a real file in the fake private disk.
 *
 * @param  array<string, mixed>  $attributes
 */
function statementStoredFor(User $user, array $attributes = []): Statement
{
    $path = 'statements/'.$user->id.'/'.fake()->uuid().'.csv';
    Storage::disk('local')->put($path, "Date,Description,Amount\n2024-03-02,Coffee,-3.50\n");

    return Statement::factory()->create([
        'user_id' => $user->id,
        'path' => $path,
        'original_filename' => 'march.csv',
        ...$attributes,
    ]);
}

/**
 * A PDF with the given text uploaded by the user.
 */
function statementUploadPdf(User $user, ?string $text, string $name = 'statement.pdf'): void
{
    statementFakePdfText($text);

    actingAs($user)->post(route('statements.store'), [
        'files' => [UploadedFile::fake()->createWithContent($name, '%PDF-1.4 '.$name.uniqid())],
    ])->assertSessionHasNoErrors();
}

/**
 * Turns AI on with a local model and every feature, except for what the features and overrides say.
 *
 * @param  array<string, bool>  $features
 * @param  array<string, mixed>  $overrides
 */
function enableAi(array $features = [], array $overrides = []): void
{
    app(AiSettings::class)->save([
        'enabled' => true,
        'driver' => 'ollama',
        'url' => 'http://ollama.test:11434',
        'model' => 'qwen3:4b',
        'vision' => false,
        'features' => [...array_fill_keys(array_column(AiFeature::cases(), 'value'), true), ...$features],
        ...$overrides,
    ]);
}

/**
 * A statement text that only the model can read.
 */
function statementProseText(): string
{
    return implode("\n", [
        'Estratto conto marzo',
        'Operazione del giorno 4 marzo 2024: pagamento carta presso FARMACIA CENTRALE per un importo di 23,40 euro.',
        'Operazione del giorno 9 marzo 2024: accredito rimborso di 150,00 euro.',
    ]);
}

/**
 * A statement whose AI read is queued but has not run.
 *
 * @return array{0: User, 1: Statement}
 */
function statementWaitingForAi(): array
{
    Queue::fake();
    enableAi();

    $user = User::factory()->create();
    statementUploadPdf($user, statementProseText());

    return [$user, $user->statements()->firstOrFail()];
}

/**
 * A user with an account of 1000 and a statement without lines, of that account unless told otherwise.
 *
 * @return array{0: User, 1: Account, 2: Statement}
 */
function statementSetup(string $currency = 'EUR', bool $linked = true): array
{
    $user = User::factory()->create();
    $account = Account::factory()->create(['user_id' => $user->id, 'currency' => $currency, 'balance' => 1000]);
    $statement = Statement::factory()->create(['user_id' => $user->id, 'account_id' => $linked ? $account->id : null]);

    return [$user, $account, $statement];
}

/**
 * An open line of the statement on 10 March 2024.
 *
 * @param  array<string, mixed>  $attributes
 */
function statementLine(Statement $statement, float $amount, array $attributes = []): StatementLine
{
    return StatementLine::factory()->create([
        'statement_id' => $statement->id,
        'user_id' => $statement->user_id,
        'posted_on' => '2024-03-10',
        'amount' => $amount,
        'currency' => 'EUR',
        'description' => 'Some line',
        ...$attributes,
    ]);
}

/**
 * An expense of the account without a description or category.
 *
 * @param  array<string, mixed>  $attributes
 */
function statementTransaction(Account $account, string $date, float $amount, array $attributes = []): Transaction
{
    return Transaction::factory()->create([
        'user_id' => $account->user_id,
        'account_id' => $account->id,
        'date' => $date,
        'amount' => $amount,
        'type' => TransactionType::Expense,
        'description' => null,
        'category_id' => null,
        ...$attributes,
    ]);
}

/**
 * Matches the statement and tells how many of its lines are matched and unmatched in the database.
 *
 * @return array{matched: int, unmatched: int}
 */
function statementMatch(Statement $statement): array
{
    app(StatementMatcher::class)->match($statement);

    return [
        'matched' => $statement->lines()->where('match_status', 'matched')->count(),
        'unmatched' => $statement->lines()->where('match_status', 'unmatched')->count(),
    ];
}

/**
 * The form input that imports the lines as they are.
 *
 * @param  list<StatementLine>  $lines
 * @param  array<string, mixed>  $extra
 * @return array<string, mixed>
 */
function statementImportPayload(array $lines, array $extra = []): array
{
    return [
        'lines' => array_map(fn (StatementLine $line) => ['id' => $line->id], $lines),
        ...$extra,
    ];
}

/**
 * A statement with its full text and lines, put in the search index.
 *
 * @param  list<array{0: string, 1: string, 2: float|int}>  $lines  date, description, amount
 * @param  array<string, mixed>  $attributes
 */
function statementArchive(User $user, string $text, array $lines = [], array $attributes = []): Statement
{
    $statement = Statement::factory()->create([
        'user_id' => $user->id,
        'extracted_text' => $text,
        ...$attributes,
    ]);

    foreach ($lines as [$date, $description, $amount]) {
        StatementLine::factory()->create([
            'statement_id' => $statement->id,
            'user_id' => $user->id,
            'posted_on' => $date,
            'description' => $description,
            'amount' => $amount,
        ]);
    }

    app(StatementSearchIndex::class)->index($statement);

    return $statement;
}

/**
 * Makes the search use LIKE, as on a SQLite without FTS5.
 */
function statementWithoutFts(): void
{
    app()->instance(StatementSearchIndex::class, new class extends StatementSearchIndex
    {
        public function isAvailable(): bool
        {
            return false;
        }
    });
}

/**
 * What the vault page finds for a search.
 *
 * @param  array<string, mixed>  $query
 * @return array<string, mixed>
 */
function statementSearchResults(User $user, array $query): array
{
    $page = actingAs($user)->get(route('statements.index', $query))->assertSuccessful()->viewData('page');

    return $page['props']['search'];
}
