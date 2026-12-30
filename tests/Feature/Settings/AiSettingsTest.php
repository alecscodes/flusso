<?php

use App\Ai\Agents\ConnectionCheckAgent;
use App\Models\Setting;
use App\Models\User;
use App\Services\Ai\AiManager;
use App\Services\Ai\AiSettings;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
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
    'it does not' => [500, 'error', 'The provider answered 500: Internal Server Error'],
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

test('the models come from the provider, without the ones that do something else', function (array $form, string $url, array $header, array $answer, array $models) {
    Http::fake([$url => Http::response($answer)]);

    actingAs($this->owner)->postJson(route('settings.ai.models'), $form)
        ->assertOk()
        ->assertExactJson(['models' => $models, 'problem' => null]);

    Http::assertSent(fn (Request $request) => $request->url() === $url && ($header === [] ? ! $request->hasHeader('Authorization') : $request->hasHeader(...$header)));
})->with([
    'Mistral says what a model can do' => [
        ['driver' => 'mistral', 'api_key' => 'key-1'], 'https://api.mistral.ai/v1/models', ['Authorization', 'Bearer key-1'],
        ['data' => [
            ['id' => 'mistral-small', 'capabilities' => ['completion_chat' => true, 'vision' => true]],
            ['id' => 'codestral', 'capabilities' => ['completion_chat' => true, 'vision' => false]],
            ['id' => 'codestral', 'capabilities' => ['completion_chat' => true, 'vision' => false]],
            ['id' => 'mistral-other', 'capabilities' => ['completion_chat' => false, 'vision' => false]],
        ]],
        [['slug' => 'codestral', 'name' => 'codestral', 'vision' => false], ['slug' => 'mistral-small', 'name' => 'mistral-small', 'vision' => true]],
    ],
    'OpenRouter lists them without a key' => [
        ['driver' => 'openrouter'], 'https://openrouter.ai/api/v1/models', [],
        ['data' => [
            ['id' => 'maker/sees', 'supported_parameters' => ['structured_outputs'], 'architecture' => ['input_modalities' => ['text', 'image'], 'output_modalities' => ['text']]],
            ['id' => 'maker/draws', 'supported_parameters' => ['structured_outputs'], 'architecture' => ['input_modalities' => ['text'], 'output_modalities' => ['image']]],
            ['id' => 'maker/free-text', 'supported_parameters' => ['temperature'], 'architecture' => ['input_modalities' => ['text'], 'output_modalities' => ['text']]],
        ]],
        [['slug' => 'maker/sees', 'name' => 'maker/sees', 'vision' => true]],
    ],
    'another server, with the full address of a request pasted' => [
        ['driver' => 'openai-compatible', 'url' => 'https://gateway.example/v1/chat/completions', 'api_key' => 'key-1'], 'https://gateway.example/v1/models', ['Authorization', 'Bearer key-1'],
        ['data' => [['id' => 'chat-2'], ['id' => 'chat-10'], ['id' => 'text-embedding-3'], ['id' => 'whisper-1'], ['no' => 'id'], 'text']],
        [['slug' => 'chat-2', 'name' => 'chat-2', 'vision' => null], ['slug' => 'chat-10', 'name' => 'chat-10', 'vision' => null]],
    ],
    'Anthropic' => [
        ['driver' => 'anthropic', 'api_key' => 'key-1'], 'https://api.anthropic.com/v1/models?limit=1000', ['x-api-key', 'key-1'],
        ['data' => [['type' => 'model', 'id' => 'claude-small', 'display_name' => 'Claude Small']]],
        [['slug' => 'claude-small', 'name' => 'claude-small', 'vision' => null]],
    ],
    'Gemini' => [
        ['driver' => 'gemini', 'api_key' => 'key-1'], 'https://generativelanguage.googleapis.com/v1beta/models?pageSize=1000', ['x-goog-api-key', 'key-1'],
        ['models' => [['name' => 'models/gemini-small', 'supportedGenerationMethods' => ['generateContent']], ['name' => 'models/gemini-answers', 'supportedGenerationMethods' => ['predict']]]],
        [['slug' => 'gemini-small', 'name' => 'gemini-small', 'vision' => null]],
    ],
    'Ollama' => [
        ['driver' => 'ollama', 'url' => 'http://ollama:11434'], 'http://ollama:11434/api/tags', [],
        ['models' => [['name' => 'qwen3:4b', 'model' => 'qwen3:4b']]],
        [['slug' => 'qwen3:4b', 'name' => 'qwen3:4b', 'vision' => null]],
    ],
]);

test('Claude Code has its own names for the models', function () {
    actingAs($this->owner)->postJson(route('settings.ai.models'), ['driver' => 'claude-code'])
        ->assertOk()->assertJsonPath('models.0.slug', 'haiku')->assertJsonCount(3, 'models');
});

test('the models are listed with the stored key, but only at the server it was entered for', function () {
    app(AiSettings::class)->save(aiPayload(['driver' => 'openai-compatible', 'url' => 'https://one.example/v1', 'api_key' => 'secret-one']));
    Http::fake(['*' => Http::response(['data' => []])]);

    foreach (['https://one.example/v1', 'https://two.example/v1'] as $url) {
        actingAs($this->owner)->postJson(route('settings.ai.models'), ['driver' => 'openai-compatible', 'url' => $url])->assertOk();
    }

    Http::assertSent(fn (Request $request) => $request->url() === 'https://one.example/v1/models' && $request->hasHeader('Authorization', 'Bearer secret-one'));
    Http::assertSent(fn (Request $request) => $request->url() === 'https://two.example/v1/models' && ! $request->hasHeader('Authorization'));
});

test('a list that needs a key or a URL asks for it and sends nothing', function (string $driver, string $problem) {
    actingAs($this->owner)->postJson(route('settings.ai.models'), ['driver' => $driver])
        ->assertOk()->assertExactJson(['models' => [], 'problem' => $problem]);

    Http::assertNothingSent();
})->with([
    ['mistral', 'Enter the API key to see the models.'],
    ['openai-compatible', 'Enter the base URL to see the models.'],
]);

test('only the owner lists the models', function () {
    actingAs($this->member)->postJson(route('settings.ai.models'), ['driver' => 'openrouter'])->assertForbidden();

    Http::assertNothingSent();
});

test('the reason of the provider is shown, never the key, and only the status is logged', function (int $status, array $answer, string $problem) {
    app(AiSettings::class)->save(aiPayload(['driver' => 'mistral', 'url' => '', 'api_key' => 'secret-one']));
    Http::fake(['api.mistral.ai/*' => Http::response($answer, $status)]);
    Log::spy();

    actingAs($this->owner)->post(route('settings.ai.test'))->assertInertiaFlash('toast.message', $problem);
    actingAs($this->owner)->postJson(route('settings.ai.models'), ['driver' => 'mistral'])->assertJsonPath('problem', $problem);

    Log::shouldHaveReceived('warning')->once()->with('AI request failed.', Mockery::on(fn (array $context) => $context['status'] === $status
        && array_keys($context) === ['agent', 'exception', 'status']));
})->with([
    'a wrong key' => [401, ['detail' => 'Invalid API Key'], 'The provider answered 401: Invalid API Key'],
    'a key in the message' => [401, ['error' => ['message' => 'Wrong key: secret-one']], 'The provider answered 401: Wrong key: …'],
    'no credit' => [402, ['error' => 'Add credits'], 'The provider answered 402: Add credits'],
    'an unknown model' => [400, ['object' => 'error', 'message' => 'Invalid model: x'], 'The provider answered 400: Invalid model: x'],
    'a field that is wrong' => [422, ['detail' => [['msg' => 'Field required']]], 'The provider answered 422: Field required'],
    'too many requests' => [429, ['message' => 'Rate limit exceeded'], 'The provider answered 429: Rate limit exceeded'],
    'no words' => [404, [], 'The provider answered 404: Not Found'],
]);

test('a server that cannot be reached is said to be so', function (string $error, string $problem) {
    app(AiSettings::class)->save(aiPayload());
    Http::fake(fn () => throw new ConnectionException($error));

    actingAs($this->owner)->post(route('settings.ai.test'))->assertInertiaFlash('toast.message', $problem);
})->with([
    ['cURL error 7: Failed to connect to ollama port 11434', 'The provider could not be reached. Check the URL, and that this server can open it.'],
    ['cURL error 28: Operation timed out after 60001 milliseconds', 'The provider took too long to answer.'],
]);

test('the end of a request address is taken off the base URL, also of one saved before', function (string $typed, string $saved) {
    actingAs($this->owner)->patch(route('settings.ai.update'), aiPayload(['driver' => 'openai-compatible', 'url' => $typed]))->assertSessionHasNoErrors();
    expect(app(AiSettings::class)->all()['url'])->toBe($saved);

    Setting::set(AiSettings::KEY, json_encode(['driver' => 'openai-compatible', 'url' => $typed]));
    expect((new AiSettings)->all()['url'])->toBe($saved);
})->with([
    ['https://openrouter.ai/api/v1/chat/completions', 'https://openrouter.ai/api/v1'],
    ['https://gateway.example/v1/models/', 'https://gateway.example/v1'],
    ['http://localhost:11434/api/chat', 'http://localhost:11434'],
    ['https://gateway.example/models/v1/', 'https://gateway.example/models/v1'],
]);
