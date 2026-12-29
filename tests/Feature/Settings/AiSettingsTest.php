<?php

use App\Ai\Agents\ConnectionCheckAgent;
use App\Models\Setting;
use App\Models\User;
use App\Services\Ai\AiManager;
use App\Services\Ai\AiSettings;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;

use function Pest\Laravel\actingAs;

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function aiPayload(array $overrides = []): array
{
    return array_merge([
        'enabled' => true,
        'driver' => 'ollama',
        'url' => 'http://ollama:11434',
        'model' => 'qwen3:4b',
        'api_key' => '',
        'vision' => false,
        'features' => [
            'categorize' => true,
            'receipts' => true,
            'quick_entry' => true,
            'statements' => true,
            'insights' => false,
        ],
    ], $overrides);
}

beforeEach(function () {
    $this->owner = User::factory()->create();
    $this->member = User::factory()->create();
});

test('AI is off until the owner configures it', function () {
    expect(app(AiManager::class)->isEnabled())->toBeFalse();

    actingAs($this->owner)->get(route('settings.ai.edit'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Settings/Ai')
            ->where('config.enabled', false)
            ->where('config.driver', 'ollama')
            ->where('config.has_api_key', false)
            ->where('config.features.categorize', true)
        );
});

test('only the owner manages the AI settings', function () {
    actingAs($this->member)->get(route('settings.ai.edit'))->assertForbidden();
    actingAs($this->member)->patch(route('settings.ai.update'), aiPayload())->assertForbidden();
    actingAs($this->member)->post(route('settings.ai.test'))->assertForbidden();

    expect(Setting::get(AiSettings::KEY))->toBeNull();
});

test('the owner saves a configuration and the API key is encrypted and never sent back', function () {
    actingAs($this->owner)
        ->patch(route('settings.ai.update'), aiPayload(['driver' => 'openai', 'url' => '', 'api_key' => 'sk-secret-123', 'model' => 'gpt-5-mini']))
        ->assertRedirect(route('settings.ai.edit'));

    expect(Setting::get(AiSettings::KEY))->not->toContain('sk-secret-123');

    $config = app(AiSettings::class)->all();
    expect($config['enabled'])->toBeTrue()
        ->and($config['driver'])->toBe('openai')
        ->and($config['url'])->toBeNull()
        ->and($config['model'])->toBe('gpt-5-mini')
        ->and($config['api_key'])->toBe('sk-secret-123')
        ->and($config['features']['insights'])->toBeFalse();

    actingAs($this->owner)->get(route('settings.ai.edit'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('config.has_api_key', true)
            ->missing('config.api_key')
        );
});

test('an empty key keeps the stored one and the clear box removes it', function () {
    app(AiSettings::class)->save(aiPayload(['api_key' => 'sk-keep-me']));

    actingAs($this->owner)->patch(route('settings.ai.update'), aiPayload(['api_key' => '']))->assertRedirect();
    expect(app(AiSettings::class)->all()['api_key'])->toBe('sk-keep-me');

    actingAs($this->owner)->patch(route('settings.ai.update'), aiPayload(['clear_api_key' => true]))->assertRedirect();
    expect(app(AiSettings::class)->all()['api_key'])->toBeNull();
});

test('a new key wins over the remove box when both are sent', function () {
    app(AiSettings::class)->save(aiPayload(['api_key' => 'sk-old']));

    actingAs($this->owner)->patch(route('settings.ai.update'), aiPayload(['api_key' => 'sk-new', 'clear_api_key' => true]))->assertRedirect();

    expect(app(AiSettings::class)->all()['api_key'])->toBe('sk-new');
});

test('the configuration is validated', function () {
    actingAs($this->owner)->patch(route('settings.ai.update'), aiPayload(['driver' => 'skynet']))
        ->assertSessionHasErrors('driver');

    actingAs($this->owner)->patch(route('settings.ai.update'), aiPayload(['driver' => 'openai-compatible', 'url' => '']))
        ->assertSessionHasErrors('url');

    actingAs($this->owner)->patch(route('settings.ai.update'), aiPayload(['url' => 'ftp://example.com']))
        ->assertSessionHasErrors('url');

    actingAs($this->owner)->patch(route('settings.ai.update'), aiPayload(['model' => '']))
        ->assertSessionHasErrors('model');

    expect(Setting::get(AiSettings::KEY))->toBeNull();
});

test('a model is not needed while AI is switched off', function () {
    actingAs($this->owner)->patch(route('settings.ai.update'), aiPayload(['enabled' => false, 'model' => '']))
        ->assertSessionHasNoErrors();

    expect(app(AiManager::class)->isEnabled())->toBeFalse();
});

test('a key that can no longer be decrypted counts as missing', function () {
    Setting::set(AiSettings::KEY, json_encode(['enabled' => true, 'driver' => 'openai', 'model' => 'x', 'api_key' => 'not-a-valid-payload']));

    expect(app(AiSettings::class)->all()['api_key'])->toBeNull();
});

test('testing the connection without a usable configuration says so', function () {
    actingAs($this->owner)->post(route('settings.ai.test'))->assertRedirect(route('settings.ai.edit'));

    expect(app(AiManager::class)->isEnabled())->toBeFalse();
});

test('testing the connection says whether the model answered', function (int $status, string $type, string $message) {
    app(AiSettings::class)->save(aiPayload());
    Http::fake(['ollama:11434/*' => Http::response(['message' => ['role' => 'assistant', 'content' => '{"ok":true}'], 'done' => true], $status)]);

    actingAs($this->owner)->post(route('settings.ai.test'))
        ->assertRedirect(route('settings.ai.edit'))
        ->assertInertiaFlash('toast.type', $type)
        ->assertInertiaFlash('toast.message', $message);
})->with([
    'it does' => [200, 'success', 'The model answered.'],
    'it does not' => [500, 'error', 'The model did not answer. Check the URL, the key and the model name.'],
]);

test('a stored key never follows a change of provider or URL', function (array $change, ?string $kept) {
    $saved = ['driver' => 'openai-compatible', 'url' => 'https://one.example/v1', 'api_key' => 'secret-one'];
    actingAs($this->owner)->patch(route('settings.ai.update'), aiPayload($saved))->assertSessionHasNoErrors();
    actingAs($this->owner)->patch(route('settings.ai.update'), aiPayload([...$saved, 'api_key' => '', ...$change]))->assertSessionHasNoErrors();

    app()->forgetInstance(AiSettings::class);

    expect(app(AiSettings::class)->all()['api_key'])->toBe($kept);
})->with([
    'nothing changed' => [[], 'secret-one'],
    'another model' => [['model' => 'other'], 'secret-one'],
    'another provider' => [['driver' => 'openai', 'url' => null], null],
    'another URL' => [['url' => 'https://two.example/v1'], null],
    'another provider with its own key' => [['driver' => 'openai', 'url' => null, 'api_key' => 'secret-two'], 'secret-two'],
]);

test('the key of the environment is only used with the provider itself, never with a custom URL', function () {
    config(['ai.providers.openai.key' => 'env-key']);
    $settings = app(AiSettings::class);
    $manager = app(AiManager::class);

    $settings->save(aiPayload(['driver' => 'openai', 'url' => null]));
    expect($manager->isEnabled())->toBeTrue();

    $settings->save(aiPayload(['driver' => 'openai', 'url' => 'https://proxy.example/v1']));
    expect($manager->isEnabled())->toBeFalse();

    config(['ai.providers.openai.url' => 'https://api.openai.example/v1']);
    $settings->save(aiPayload(['driver' => 'openai', 'url' => 'https://api.openai.example/v1/']));
    expect($manager->isEnabled())->toBeTrue();

    config(['ai.providers.openai-compatible' => ['driver' => 'openai-compatible', 'url' => null, 'key' => 'gateway-key']]);
    $settings->save(aiPayload(['driver' => 'openai-compatible', 'url' => 'https://gateway.example/v1']));
    Http::fake(['gateway.example/*' => Http::response(['choices' => [['message' => ['content' => '{"ok":true}'], 'finish_reason' => 'stop']]])]);
    $manager->prompt(new ConnectionCheckAgent, 'Ping');
    Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer gateway-key'));
});
