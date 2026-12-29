<?php

use App\Ai\Agents\StatementLinesAgent;
use App\Enums\StatementParseStatus;
use App\Http\Controllers\StatementController;
use App\Jobs\ParseStatementWithAi;
use App\Models\User;
use App\Services\Statements\StatementService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

use function Pest\Laravel\actingAs;

beforeEach(fn () => Storage::fake('local'));

test('when the parsers find nothing the model reads the text and every line is validated', function () {
    statementEnableAi();
    StatementLinesAgent::fake([[
        'lines' => [
            ['date' => '2024-03-04', 'description' => 'FARMACIA CENTRALE', 'amount' => -23.40],
            ['date' => '2024-03-09', 'description' => 'Accredito rimborso', 'amount' => 150],
            ['date' => '04/03/2024', 'description' => 'Not an ISO date', 'amount' => -23.40],
            ['date' => '2024-02-31', 'description' => 'Impossible date', 'amount' => 150],
            ['date' => '2024-03-05', 'description' => 'Invented amount', 'amount' => 999.99],
            ['date' => '2024-03-05', 'description' => 'Not a number', 'amount' => 'abc'],
            ['date' => '2024-03-05', 'description' => '', 'amount' => 23.40],
        ],
    ]]);

    $user = User::factory()->create();
    statementUploadPdf($user, statementProseText());

    $statement = $user->statements()->firstOrFail();
    $lines = $statement->lines()->orderBy('posted_on')->get();

    expect($statement->parser)->toBe('ai')
        ->and($lines)->toHaveCount(2)
        ->and($lines->pluck('parsed_by')->unique()->all())->toBe(['ai'])
        ->and($lines->map(fn ($line) => [$line->posted_on->toDateString(), $line->description, $line->amount])->all())->toBe([
            ['2024-03-04', 'FARMACIA CENTRALE', '-23.40'],
            ['2024-03-09', 'Accredito rimborso', '150.00'],
        ])
        ->and($statement->period_start->toDateString())->toBe('2024-03-04');

    StatementLinesAgent::assertPromptedTimes(1);
});

test('the model is not asked while AI is off or its statements switch is off', function (bool $enabled) {
    if ($enabled) {
        statementEnableAi(false);
    }

    StatementLinesAgent::fake();

    $user = User::factory()->create();
    statementUploadPdf($user, statementProseText());

    $statement = $user->statements()->firstOrFail();

    expect($statement->parser)->toBe('none')
        ->and($statement->lines()->count())->toBe(0)
        ->and($statement->extracted_text)->toContain('FARMACIA CENTRALE');

    StatementLinesAgent::assertNeverPrompted();
})->with([[false], [true]]);

test('the model is not asked when a deterministic parser already read the lines', function () {
    statementEnableAi();
    StatementLinesAgent::fake();

    $user = User::factory()->create();

    actingAs($user)->post(route('statements.store'), [
        'files' => [UploadedFile::fake()->createWithContent('plain.csv', "Date,Description,Amount\n2024-03-02,Coffee,-3.50\n")],
    ])->assertSessionHasNoErrors();

    expect($user->statements()->firstOrFail()->parser)->toBe('csv');

    StatementLinesAgent::assertNeverPrompted();
});

test('a model that returns nothing usable leaves the statement stored without lines', function () {
    statementEnableAi();
    StatementLinesAgent::fake([['lines' => []]]);

    $user = User::factory()->create();
    statementUploadPdf($user, statementProseText());

    $statement = $user->statements()->firstOrFail();

    expect($statement->parser)->toBe('none')
        ->and($statement->lines()->count())->toBe(0)
        ->and($statement->extracted_text)->not->toBeNull();
});

test('lines read directly while the model was still working are not replaced by its own', function () {
    [$user, $statement] = statementWaitingForAi();

    StatementLinesAgent::fake(function () use ($user, $statement) {
        // The owner reads the file again meanwhile, and now it can be read directly.
        statementFakePdfText('15/03/2024 COOP    -2,00');
        app()->forgetInstance(StatementController::class);
        app('router')->getRoutes()->getByName('statements.reparse')->flushController();
        actingAs($user)->post(route('statements.reparse', $statement))->assertRedirect();

        return ['lines' => [['date' => '2024-03-04', 'description' => 'FARMACIA CENTRALE', 'amount' => -23.40]]];
    });

    (new ParseStatementWithAi($statement->id))->handle(app(StatementService::class));

    expect($statement->refresh()->parse_status)->toBe(StatementParseStatus::Done)
        ->and($statement->parser)->toBe('pdf')
        ->and($statement->lines()->pluck('description')->all())->toBe(['COOP']);
});

test('details typed while the model was working are kept', function () {
    [$user, $statement] = statementWaitingForAi();

    StatementLinesAgent::fake(function () use ($user, $statement) {
        actingAs($user)->patch(route('statements.update', $statement), ['period_start' => '2024-03-01', 'period_end' => '2024-03-31']);

        return ['lines' => [['date' => '2024-03-04', 'description' => 'FARMACIA CENTRALE', 'amount' => -23.40]]];
    });

    (new ParseStatementWithAi($statement->id))->handle(app(StatementService::class));

    expect($statement->refresh()->parser)->toBe('ai')
        ->and($statement->period_start->toDateString())->toBe('2024-03-01')
        ->and($statement->period_end->toDateString())->toBe('2024-03-31');
});
