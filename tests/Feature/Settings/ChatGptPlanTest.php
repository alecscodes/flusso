<?php

use App\Ai\Agents\ConnectionCheckAgent;
use App\Enums\StatementParseStatus;
use App\Jobs\ParseStatementWithAi;
use App\Models\Setting;
use App\Models\Statement;
use App\Models\User;
use App\Services\Ai\AiManager;
use App\Services\Ai\AiSettings;
use App\Services\Ai\AiUsage;
use App\Services\Ai\ChatGptConnection;
use App\Services\UserDeletionService;
use Firebase\JWT\JWT;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Ai\Files\Base64Image;

use function Pest\Laravel\actingAs;

const CHATGPT_ALL_SCOPES = 'openid profile email offline_access resource.invoke chatgpt.tokens.use.direct';

/**
 * @return array{private: string, jwks: array<string, mixed>}
 */
function chatGptKeys(): array
{
    static $keys = null;

    if ($keys === null) {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $private);
        $rsa = openssl_pkey_get_details($key)['rsa'];
        $keys = ['private' => $private, 'jwks' => ['keys' => [[
            'kty' => 'RSA', 'kid' => 'k1', 'use' => 'sig', 'alg' => 'RS256',
            'n' => JWT::urlsafeB64Encode($rsa['n']), 'e' => JWT::urlsafeB64Encode($rsa['e']),
        ]]]];
    }

    return $keys;
}

/**
 * @param  array<string, mixed>  $claims
 */
function chatGptIdToken(string $nonce, array $claims = []): string
{
    return JWT::encode([
        'iss' => 'https://auth.openai.com', 'aud' => 'oaiapp_1', 'sub' => 'user-1', 'email' => 'me@example.test',
        'nonce' => $nonce, 'iat' => time(), 'exp' => time() + 600, ...$claims,
    ], chatGptKeys()['private'], 'RS256', 'k1');
}

/**
 * @param  list<array<string, mixed>>  $events
 */
function chatGptStream(array $events): string
{
    return collect($events)->map(fn (array $event) => 'event: '.$event['type']."\ndata: ".json_encode($event)."\n\n")->implode('');
}

function chatGptAnswer(string $text = '{"ok":true}'): string
{
    $message = ['type' => 'message', 'role' => 'assistant', 'content' => [['type' => 'output_text', 'text' => $text]]];

    return chatGptStream([
        ['type' => 'response.created', 'response' => ['id' => 'r1']],
        ['type' => 'response.output_item.done', 'item' => $message],
        ['type' => 'response.completed', 'response' => ['id' => 'r1', 'status' => 'completed', 'model' => 'gpt-small', 'output' => [], 'usage' => ['input_tokens' => 40, 'output_tokens' => 5]]],
    ]);
}

/**
 * Sign in through the pages, with OpenAI faked. Returns the response to the pasted address.
 *
 * @param  array<string, mixed>  $claims
 * @param  array<string, mixed>  $tokens
 * @param  array<string, string>  $query
 */
function chatGptSignIn(User $user, array $claims = [], array $tokens = [], array $query = [], bool $anotherAccount = false)
{
    actingAs($user)->post(route('settings.ai.chatgpt.store'), ['another_account' => $anotherAccount])->assertRedirect(route('settings.ai.edit'));
    $pending = session('chatgpt_sign_in');

    Http::fake([
        'auth.openai.com/api/accounts/oauth/token' => Http::response([
            'access_token' => 'access-1', 'refresh_token' => 'refresh-1', 'id_token' => chatGptIdToken($pending['nonce'], $claims),
            'expires_in' => 3600, 'scope' => CHATGPT_ALL_SCOPES, ...$tokens,
        ]),
        'auth.openai.com/.well-known/jwks.json' => Http::response(chatGptKeys()['jwks']),
        'api.openai.com/v1/models' => Http::response(['models' => [
            ['slug' => 'hidden', 'visibility' => 'hide'],
            ['slug' => 'gpt-small', 'display_name' => 'GPT Small', 'visibility' => 'list', 'input_modalities' => ['text', 'image']],
            ['slug' => 'gpt-text', 'display_name' => 'GPT Text', 'visibility' => 'list', 'input_modalities' => ['text']],
        ]]),
    ]);

    return actingAs($user)->patch(route('settings.ai.chatgpt.update'), ['address' => 'http://127.0.0.1:1455/auth/callback?'.http_build_query([
        'code' => 'code-1', 'state' => $pending['state'], 'client_id' => 'oaiapp_1', ...$query,
    ])]);
}

/**
 * The settings form for another provider than ChatGPT.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function chatGptOtherProvider(array $overrides): array
{
    return [...app(AiSettings::class)->all(), 'enabled' => true, 'url' => null, 'model' => 'm', ...$overrides];
}

/** Replaces every earlier fake: Http::fake() alone keeps the first match. */
function chatGptFake(array $responses): void
{
    Http::swap(new Factory);
    Http::preventStrayRequests();
    Http::fake($responses);
}

function chatGptAsk(array $attachments = [])
{
    return app(AiManager::class)->prompt(new ConnectionCheckAgent, 'Ping', $attachments);
}

beforeEach(function () {
    Http::preventStrayRequests();
    $this->owner = User::factory()->create();
    $this->member = User::factory()->create();
});

test('the sign-in asks OpenAI for the plan with PKCE and a fixed local address', function () {
    actingAs($this->owner)->post(route('settings.ai.chatgpt.store'));
    $pending = session('chatgpt_sign_in');
    parse_str(parse_url($pending['url'], PHP_URL_QUERY), $query);

    expect($pending['url'])->toStartWith('https://auth.openai.com/api/accounts/authorize?')
        ->and($query)->toMatchArray([
            'client_id' => 'dynamic_agent_client',
            'agent_name_hint' => 'Flusso',
            'redirect_uri' => 'http://127.0.0.1:1455/auth/callback',
            'scope' => CHATGPT_ALL_SCOPES,
            'resource' => 'https://api.openai.com/v1',
            'code_challenge_method' => 'S256',
            'code_challenge' => JWT::urlsafeB64Encode(hash('sha256', $pending['verifier'], true)),
        ])
        ->and($query['ext_agent_host_id'])->toStartWith('urn:uuid:');

    actingAs($this->owner)->post(route('settings.ai.chatgpt.store'));
    parse_str(parse_url(session('chatgpt_sign_in')['url'], PHP_URL_QUERY), $second);

    expect($second['ext_agent_host_id'])->toBe($query['ext_agent_host_id'])->and($second['state'])->not->toBe($query['state']);
});

test('pasting the address connects the plan and starts using its first model', function () {
    chatGptSignIn($this->owner)->assertSessionHasNoErrors()->assertRedirect(route('settings.ai.edit'));

    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/oauth/token')
        && $request['client_id'] === 'oaiapp_1' && $request['code'] === 'code-1' && $request['resource'] === 'https://api.openai.com/v1');

    expect(app(AiSettings::class)->all())->toMatchArray(['enabled' => true, 'driver' => 'chatgpt', 'model' => 'gpt-small', 'vision' => true, 'url' => null, 'api_key' => null])
        ->and(app(AiManager::class)->isEnabled())->toBeTrue()
        ->and(session('chatgpt_sign_in'))->toBeNull()
        ->and(Setting::get(ChatGptConnection::KEY))->not->toContain('access-1');

    $response = actingAs($this->owner)->get(route('settings.ai.edit'));
    $response->assertInertia(fn (Assert $page) => $page
        ->where('chatgpt.connected', true)
        ->where('chatgpt.email', 'me@example.test')
        ->where('chatgpt.sign_in_url', null));

    actingAs($this->owner)->postJson(route('settings.ai.models'), ['driver' => 'chatgpt'])
        ->assertOk()->assertJsonCount(2, 'models')->assertJsonPath('models.0', ['slug' => 'gpt-small', 'name' => 'GPT Small', 'vision' => true]);

    expect($response->getContent())->not->toContain('access-1')->not->toContain('refresh-1');
});

test('an answer that does not belong to this sign-in is refused', function (array $claims, array $query) {
    chatGptSignIn($this->owner, $claims, [], $query)->assertSessionHasErrors('address');

    expect(app(ChatGptConnection::class)->isConnected())->toBeFalse();
})->with([
    'another state' => [[], ['state' => 'forged']],
    'another issuer in the address' => [[], ['iss' => 'https://evil.example']],
    'declined' => [[], ['error' => 'access_denied']],
    'no registration' => [[], ['client_id' => 'dynamic_agent_client']],
    'another nonce' => [['nonce' => 'forged'], []],
    'another audience' => [['aud' => 'oaiapp_2'], []],
    'another issuer' => [['iss' => 'https://evil.example'], []],
    'expired' => [['exp' => 1000], []],
]);

test('an ID token signed by somebody else is refused', function () {
    $other = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($other, $private);
    actingAs($this->owner)->post(route('settings.ai.chatgpt.store'));

    chatGptSignIn($this->owner, [], ['id_token' => JWT::encode(['iss' => 'https://auth.openai.com', 'sub' => 'x'], $private, 'RS256', 'k1')])
        ->assertSessionHasErrors('address');

    expect(app(ChatGptConnection::class)->isConnected())->toBeFalse();
});

test('something else than the address, or an old sign-in, is explained', function () {
    actingAs($this->owner)->patch(route('settings.ai.chatgpt.update'), ['address' => 'http://127.0.0.1:1455/x?state=a'])->assertSessionHasErrors('address');

    actingAs($this->owner)->post(route('settings.ai.chatgpt.store'));
    actingAs($this->owner)->patch(route('settings.ai.chatgpt.update'), ['address' => 'hello'])->assertSessionHasErrors('address');

    $state = session('chatgpt_sign_in')['state'];
    $this->travel(16)->minutes();
    actingAs($this->owner)->patch(route('settings.ai.chatgpt.update'), ['address' => "http://127.0.0.1:1455/auth/callback?code=a&client_id=b&state={$state}"])->assertSessionHasErrors('address');

    Http::assertNothingSent();
});

test('signing in without allowing the plan connects nothing and asks again next time', function () {
    chatGptSignIn($this->owner, [], ['scope' => 'openid profile email'])->assertSessionHasErrors('address');

    expect(app(ChatGptConnection::class)->isConnected())->toBeFalse()
        ->and(app(ChatGptConnection::class)->begin()['url'])->toContain('prompt=consent')->toContain('client_id=oaiapp_1');
});

test('a returning account keeps its registration and another one needs its own', function () {
    chatGptSignIn($this->owner);
    Http::swap(new Factory);
    chatGptSignIn($this->owner, ['sub' => 'user-2'])->assertSessionHasErrors('address');
    Http::swap(new Factory);
    chatGptSignIn($this->owner, ['sub' => 'user-2', 'aud' => 'oaiapp_2', 'email' => 'other@example.test'], [], ['client_id' => 'oaiapp_2'], anotherAccount: true)->assertSessionHasNoErrors();

    expect(app(ChatGptConnection::class)->status()['email'])->toBe('other@example.test');
});

test('only the owner connects a plan and only they use it', function () {
    actingAs($this->member)->post(route('settings.ai.chatgpt.store'))->assertForbidden();
    actingAs($this->member)->patch(route('settings.ai.chatgpt.update'), ['address' => 'x'])->assertForbidden();
    actingAs($this->member)->delete(route('settings.ai.chatgpt.destroy'))->assertForbidden();

    chatGptSignIn($this->owner);

    expect(app(AiManager::class)->isEnabled())->toBeTrue();
    actingAs($this->member);
    expect(app(AiManager::class)->isEnabled())->toBeFalse()->and(chatGptAsk())->toBeNull();
});

test('a request is sent the way the plan accepts it and its usage is counted', function () {
    chatGptSignIn($this->owner);
    chatGptFake(['api.openai.com/v1/responses' => Http::response(chatGptAnswer(), 200, ['Content-Type' => 'text/event-stream'])]);

    $response = chatGptAsk([new Base64Image(base64_encode('png'), 'image/png')]);

    expect($response['ok'])->toBeTrue()
        ->and(app(AiUsage::class)->thisMonth())->toBe(['requests' => 1, 'input_tokens' => 40, 'output_tokens' => 5]);

    Http::assertSent(function (Request $request) {
        $body = $request->data();

        return $request->hasHeader('Authorization', 'Bearer access-1')
            && $body['model'] === 'gpt-small' && $body['store'] === false && $body['stream'] === true
            && str_contains($body['instructions'], 'ok set to true')
            && array_column($body['input'], 'role') === ['user']
            && $body['input'][0]['content'][1]['type'] === 'input_image'
            && $body['text']['format']['type'] === 'json_schema'
            && array_diff(array_keys($body), ['model', 'store', 'stream', 'instructions', 'input', 'text']) === [];
    });
});

test('an answer that does not complete counts as no answer', function (string $stream) {
    chatGptSignIn($this->owner);
    chatGptFake(['api.openai.com/v1/responses' => Http::response($stream)]);

    expect(chatGptAsk())->toBeNull();
})->with([
    'cut off' => fn () => chatGptStream([['type' => 'response.output_text.delta', 'delta' => '{"ok":']]),
    'incomplete' => fn () => chatGptStream([['type' => 'response.incomplete', 'response' => []]]),
    'error' => fn () => chatGptStream([['type' => 'error', 'code' => 'server_error']]),
]);

test('a used up plan is left alone for a while and the owner is told', function (Closure $refusal) {
    chatGptSignIn($this->owner);
    chatGptFake(['api.openai.com/v1/responses' => $refusal()]);

    expect(chatGptAsk())->toBeNull()->and(app(AiManager::class)->isPlanLimitReached())->toBeTrue();
    chatGptAsk();
    Http::assertSentCount(1);

    actingAs($this->owner)->get(route('settings.ai.edit'))->assertInertia(fn (Assert $page) => $page->where('chatgpt.limit_reached', true));

    // The test button asks again: the limit may have been raised meanwhile.
    actingAs($this->owner)->post(route('settings.ai.test'));
    Http::assertSentCount(2);

    $this->travel(16)->minutes();
    expect(app(AiManager::class)->isPlanLimitReached())->toBeFalse();
})->with([
    'before the stream' => [fn () => Http::response(['error' => ['code' => 'subscription_sharing_usage_limit_exceeded']], 429)],
    'inside the stream' => [fn () => Http::response(chatGptStream([['type' => 'response.failed', 'response' => ['error' => ['code' => 'subscription_sharing_usage_limit_exceeded']]]]))],
]);

test('the session is renewed before it expires and the new refresh token replaces the old one', function () {
    chatGptSignIn($this->owner);
    $connection = app(ChatGptConnection::class);
    $this->travel(56)->minutes();
    chatGptFake(['auth.openai.com/api/accounts/oauth/token' => Http::sequence()
        ->push(['access_token' => 'access-2', 'refresh_token' => 'refresh-2', 'expires_in' => 3600])
        ->push(['access_token' => 'access-3', 'refresh_token' => 'refresh-3', 'expires_in' => 3600])]);

    expect($connection->accessToken())->toBe('access-2')
        ->and($connection->accessToken())->toBe('access-2')
        // Somebody who still holds the old token gets the renewed one without spending the refresh token.
        ->and($connection->refresh('access-1'))->toBe('access-2');

    $connection->keepAlive();
    Http::assertSentCount(1);

    $this->travel(8)->days();
    $connection->keepAlive();
    Http::assertSent(fn (Request $request) => $request['refresh_token'] === 'refresh-2');
});

test('only an ended session asks for a new sign-in, not a failure that may pass', function () {
    chatGptSignIn($this->owner);
    $connection = app(ChatGptConnection::class);
    $this->travel(2)->hours();

    chatGptFake(['auth.openai.com/*' => Http::response('', 503)]);
    expect($connection->accessToken())->toBeNull()->and($connection->isConnected())->toBeTrue();

    chatGptFake(['auth.openai.com/*' => fn () => throw new ConnectionException('down')]);
    expect(chatGptAsk())->toBeNull()->and($connection->isConnected())->toBeTrue();

    chatGptFake(['auth.openai.com/*' => Http::response(['error' => 'invalid_grant'], 400)]);
    expect($connection->accessToken())->toBeNull()->and($connection->isConnected())->toBeFalse()
        ->and($connection->status()['known'])->toBeTrue();
});

test('a plan disconnected in ChatGPT is noticed at the next request', function () {
    chatGptSignIn($this->owner);
    chatGptFake([
        'api.openai.com/v1/responses' => Http::response(['detail' => 'no'], 401),
        'auth.openai.com/*' => Http::response(['error' => ['code' => 'refresh_token_invalidated']], 401),
    ]);

    $ai = app(AiManager::class);

    expect($ai->prompt(new ConnectionCheckAgent, 'Ping'))->toBeNull()
        ->and(app(ChatGptConnection::class)->isConnected())->toBeFalse()
        ->and($ai->problem())->toContain('session ended');
});

test('a token that still works is used when renewing it fails for now', function () {
    chatGptSignIn($this->owner);
    $this->travel(57)->minutes();
    chatGptFake(['auth.openai.com/*' => Http::response('', 503), 'api.openai.com/v1/responses' => Http::response(chatGptAnswer())]);

    expect(chatGptAsk()['ok'])->toBeTrue();

    $this->travel(10)->minutes();
    $ai = app(AiManager::class);
    expect($ai->prompt(new ConnectionCheckAgent, 'Ping'))->toBeNull()->and($ai->problem())->toContain('right now');
});

test('a token that still works is used while another request is busy with the connection', function () {
    chatGptSignIn($this->owner);
    $this->travel(57)->minutes();
    chatGptFake(['api.openai.com/v1/responses' => Http::response(chatGptAnswer())]);
    Sleep::fake(syncWithCarbon: true);
    Cache::lock('chatgpt_connection', 300)->get();

    expect(chatGptAsk()['ok'])->toBeTrue();
});

test('a server clock that is a little behind does not stop the sign-in', function () {
    chatGptSignIn($this->owner, ['iat' => time() + 30])->assertSessionHasNoErrors();

    expect(JWT::$leeway)->toBe(0);
});

test('signing in again keeps the chosen model even when the models cannot be listed', function () {
    chatGptSignIn($this->owner);
    $settings = app(AiSettings::class);
    $settings->save(chatGptOtherProvider(['driver' => 'chatgpt', 'model' => 'gpt-text', 'vision' => false]));

    $settings->useChatGpt([]);
    expect($settings->all())->toMatchArray(['enabled' => true, 'model' => 'gpt-text', 'vision' => false]);

    $settings->useChatGpt([['slug' => 'gpt-new', 'name' => 'New', 'vision' => true]]);
    expect($settings->all())->toMatchArray(['enabled' => true, 'model' => 'gpt-new', 'vision' => true]);
});

test('connecting says that the key of the previous provider is gone', function () {
    app(AiSettings::class)->save(chatGptOtherProvider(['driver' => 'anthropic', 'api_key' => 'sk-old']));

    chatGptSignIn($this->owner)->assertInertiaFlash('toast.type', 'warning');
});

test('connecting again asks the plan again, also when another provider was used in between', function () {
    Cache::put('ai_plan_limit_reached_chatgpt', true, 900);
    app(AiSettings::class)->save(chatGptOtherProvider(['driver' => 'ollama']));

    chatGptSignIn($this->owner);

    expect(app(AiManager::class)->isPlanLimitReached())->toBeFalse();
});

test('a queued statement of another user never uses the plan', function () {
    chatGptSignIn($this->owner);
    chatGptFake(['*' => Http::response(chatGptAnswer('{"lines":[]}'))]);
    auth()->forgetUser();

    $statement = Statement::factory()->create(['user_id' => $this->member->id, 'parse_status' => StatementParseStatus::PendingAi, 'extracted_text' => 'text']);
    app()->call([new ParseStatementWithAi($statement->id), 'handle']);

    Http::assertNothingSent();
    expect($statement->refresh()->parse_status)->toBe(StatementParseStatus::AiFailed)->and(auth()->user())->toBeNull();

    $own = Statement::factory()->create(['user_id' => $this->owner->id, 'parse_status' => StatementParseStatus::PendingAi, 'extracted_text' => 'text']);
    app()->call([new ParseStatementWithAi($own->id), 'handle']);

    Http::assertSentCount(1);
});

test('disconnecting ends the session at OpenAI and removes the tokens either way', function (int $status) {
    chatGptSignIn($this->owner);
    chatGptFake(['auth.openai.com/api/accounts/oauth/revoke' => Http::response('', $status)]);

    actingAs($this->owner)->delete(route('settings.ai.chatgpt.destroy'))->assertRedirect(route('settings.ai.edit'));

    Http::assertSent(fn (Request $request) => $request['token'] === 'refresh-1' && $request['client_id'] === 'oaiapp_1');
    expect(app(ChatGptConnection::class)->isConnected())->toBeFalse()->and(app(AiManager::class)->isEnabled())->toBeFalse();
})->with([200, 500]);

test('deleting the person who connected the plan forgets it', function () {
    chatGptSignIn($this->owner);
    chatGptFake(['auth.openai.com/api/accounts/oauth/revoke' => Http::response('')]);

    app(UserDeletionService::class)->delete($this->member);
    expect(app(ChatGptConnection::class)->isConnected())->toBeTrue();

    app(UserDeletionService::class)->delete($this->owner);
    expect(Setting::get(ChatGptConnection::KEY))->toBeNull();
});

test('the monthly limit stops AI until the next month, for every provider but a local one', function () {
    app(AiSettings::class)->save(chatGptOtherProvider(['driver' => 'openai', 'url' => null, 'api_key' => 'k', 'monthly_limit' => 2]));
    $usage = app(AiUsage::class);

    expect($usage->reserve(2))->toBeTrue()->and($usage->reserve(2))->toBeTrue()->and($usage->reserve(2))->toBeFalse()
        ->and(($ai = app(AiManager::class))->prompt(new ConnectionCheckAgent, 'Ping'))->toBeNull()
        ->and($ai->problem())->toContain('monthly limit')
        ->and($usage->thisMonth()['requests'])->toBe(2);
    Http::assertNothingSent();

    $this->travel(32)->days();
    expect($usage->thisMonth()['requests'])->toBe(0)->and($usage->reserve(2))->toBeTrue();

    // A local model is neither limited nor counted.
    ConnectionCheckAgent::fake([['ok' => true]]);
    app(AiSettings::class)->save(chatGptOtherProvider(['driver' => 'ollama', 'monthly_limit' => 2]));
    expect(app(AiSettings::class)->monthlyLimit())->toBeNull()
        ->and(chatGptAsk())->not->toBeNull()
        ->and($usage->thisMonth()['requests'])->toBe(1);
});

test('the monthly limit has a default and can be removed', function () {
    expect(app(AiSettings::class)->all()['monthly_limit'])->toBe(1000);

    actingAs($this->owner)->patch(route('settings.ai.update'), chatGptOtherProvider(['driver' => 'openai', 'url' => null, 'api_key' => 'k', 'monthly_limit' => '']))->assertSessionHasNoErrors();
    app()->forgetInstance(AiSettings::class);

    expect(app(AiSettings::class)->monthlyLimit())->toBeNull();
});

test('a second request while the first still talks to OpenAI is told to wait', function () {
    chatGptSignIn($this->owner);
    Sleep::fake(syncWithCarbon: true);
    Cache::lock('chatgpt_connection', 300)->get();

    actingAs($this->owner)->delete(route('settings.ai.chatgpt.destroy'))
        ->assertRedirect(route('settings.ai.edit'))
        ->assertInertiaFlash('toast.type', 'error')
        ->assertInertiaFlash('toast.message', 'ChatGPT is busy with another request. Try again in a minute.');
    expect(app(ChatGptConnection::class)->isConnected())->toBeTrue();

    Http::swap(new Factory);
    chatGptSignIn($this->owner)->assertSessionHasErrors(['address' => 'ChatGPT is busy with another request. Try again in a minute.']);
});

test('connecting again lists the models of the plan as it is now', function () {
    chatGptSignIn($this->owner);
    Http::swap(new Factory);
    Http::fake(['api.openai.com/v1/models' => Http::response(['models' => [['slug' => 'gpt-large', 'visibility' => 'list']]])]);
    chatGptSignIn($this->owner);

    expect(array_column(app(ChatGptConnection::class)->models(), 'slug'))->toBe(['gpt-large']);
});
