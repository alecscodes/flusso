<?php

use App\Ai\Agents\ConnectionCheckAgent;
use App\Models\User;
use App\Services\Ai\AiManager;
use App\Services\Ai\AiSettings;
use App\Services\Ai\AiUsage;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Ai\Files\Base64Image;

use function Pest\Laravel\actingAs;

/**
 * What the program prints (`--output-format stream-json`), as seen with version 2.1.358.
 *
 * @param  array<string, mixed>  $result
 * @param  list<array<string, mixed>>  $before
 */
function claudeCodeOutput(array $result = [], array $before = []): string
{
    return collect([
        ['type' => 'system', 'subtype' => 'init'],
        ...$before,
        ['type' => 'result', 'subtype' => 'success', 'is_error' => false, 'result' => '{"ok":true}', 'structured_output' => ['ok' => true],
            'usage' => ['input_tokens' => 2, 'cache_creation_input_tokens' => 900, 'cache_read_input_tokens' => 8, 'output_tokens' => 52],
            'modelUsage' => ['claude-haiku-5-5' => []], ...$result],
    ])->map(fn (array $event) => json_encode($event))->implode("\n");
}

beforeEach(function () {
    Process::preventStrayProcesses();
    $this->home = sys_get_temp_dir().'/flusso-claude-'.uniqid();
    config(['services.claude_code.home' => $this->home]);
    File::ensureDirectoryExists($this->home.'/.local/bin');
    File::put($this->home.'/.local/bin/claude', '#!/bin/sh');
    chmod($this->home.'/.local/bin/claude', 0700);

    $this->owner = User::factory()->create();
    $this->member = User::factory()->create();
    $settings = app(AiSettings::class);
    $settings->save([...$settings->all(), 'enabled' => true, 'driver' => 'claude-code', 'model' => 'haiku', 'url' => 'https://x.example', 'api_key' => 'k', 'vision' => true]);
});

afterEach(fn () => File::deleteDirectory($this->home));

test('a question goes to the program without tools and its usage is counted', function () {
    Process::fake(['*' => Process::result(claudeCodeOutput())]);
    putenv('FLUSSO_TEST_SECRET=1');
    actingAs($this->owner);

    $response = app(AiManager::class)->prompt(new ConnectionCheckAgent, 'Ping', [new Base64Image('cG5n', 'image/png')]);

    expect($response['ok'])->toBeTrue()
        ->and(app(AiUsage::class)->thisMonth())->toBe(['requests' => 1, 'input_tokens' => 910, 'output_tokens' => 52]);

    Process::assertRan(function (PendingProcess $process) {
        $content = json_decode($process->input, true)['message']['content'];

        return $process->command[0] === $this->home.'/.local/bin/claude'
            && array_diff(['--print', '--tools=', '--model=haiku', '--strict-mcp-config', '--setting-sources=', '--no-session-persistence'], $process->command) === []
            && collect($process->command)->doesntContain(fn (string $argument) => str_contains($argument, 'Ping'))
            && collect($process->command)->contains(fn (string $argument) => str_starts_with($argument, '--json-schema={') && str_contains($argument, '"ok"'))
            && $content[0]['text'] === 'Ping' && $content[1]['source']['data'] === 'cG5n'
            && $process->environment['HOME'] === $this->home
            && $process->environment['FLUSSO_TEST_SECRET'] === false
            && $process->environment['CLAUDE_CODE_DISABLE_ATTACHMENTS'] === '1'
            && ! array_key_exists('PATH', $process->environment);
    });
    putenv('FLUSSO_TEST_SECRET');
});

test('only the owner uses the subscription, and only once the program is installed', function () {
    actingAs($this->owner);
    expect(app(AiManager::class)->isEnabled())->toBeTrue();

    actingAs($this->member);
    expect(app(AiManager::class)->isEnabled())->toBeFalse();

    auth()->forgetUser();
    expect(app(AiManager::class)->isEnabled())->toBeFalse();

    actingAs($this->owner)->get(route('settings.ai.edit'))->assertInertia(fn (Assert $page) => $page
        ->where('claudeCode', ['installed' => true, 'home' => $this->home, 'limit_reached' => false])
        ->where('config.url', null)
        ->where('config.has_api_key', false));

    File::delete($this->home.'/.local/bin/claude');
    expect(app(AiManager::class)->isEnabled())->toBeFalse();
});

test('a failure tells the owner what to do', function (string $output, string $problem) {
    Process::fake(['*' => Process::result($output, exitCode: 1)]);
    actingAs($this->owner);
    $ai = app(AiManager::class);

    expect($ai->prompt(new ConnectionCheckAgent, 'Ping'))->toBeNull()->and($ai->problem())->toContain($problem);
})->with([
    'signed out' => fn () => [claudeCodeOutput(['is_error' => true], [['type' => 'assistant', 'error' => 'authentication_failed']]), 'not signed in'],
    'login refused' => fn () => [claudeCodeOutput(['is_error' => true, 'api_error_status' => 401]), 'not signed in'],
    'a short throttle' => fn () => [claudeCodeOutput(['is_error' => true, 'api_error_status' => 429], [['type' => 'rate_limit_event', 'rate_limit_info' => ['status' => 'rejected']]]), 'too busy'],
    'something else' => fn () => [claudeCodeOutput(['is_error' => true, 'api_error_status' => 404]), 'model name'],
    'no structured answer' => fn () => [claudeCodeOutput(['structured_output' => null]), 'gave no answer'],
    'a crash' => fn () => ['Segmentation fault', 'gave no answer'],
]);

test('a used up subscription is left alone for a while', function () {
    Process::fake(['*' => Process::result(claudeCodeOutput(
        ['is_error' => true, 'api_error_status' => 429],
        [['type' => 'rate_limit_event', 'rate_limit_info' => ['status' => 'rejected', 'resetsAt' => now()->addHour()->timestamp]]],
    ), exitCode: 1)]);
    actingAs($this->owner);
    $ai = app(AiManager::class);

    $ai->prompt(new ConnectionCheckAgent, 'Ping');
    $ai->prompt(new ConnectionCheckAgent, 'Ping');

    expect($ai->problem())->toContain('Claude subscription');
    Process::assertRanTimes(fn () => true, 1);

    actingAs($this->owner)->get(route('settings.ai.edit'))->assertInertia(fn (Assert $page) => $page
        ->where('claudeCode.limit_reached', true)
        ->where('chatgpt.limit_reached', false));

    // Another provider is not held back by it.
    $settings = app(AiSettings::class);
    $settings->save([...$settings->all(), 'driver' => 'ollama']);
    expect($ai->isPlanLimitReached())->toBeFalse();
});
