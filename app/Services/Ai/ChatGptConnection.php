<?php

namespace App\Services\Ai;

use App\Exceptions\ChatGptPlanException;
use App\Exceptions\ChatGptSignInException;
use App\Models\Setting;
use App\Models\User;
use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * "Sign in with ChatGPT" for self-hosted apps: the owner's ChatGPT plan pays for the AI requests.
 * OpenAI only redirects to 127.0.0.1, which is the owner's computer and not this server, so they
 * paste the address they land on. State, PKCE and the nonce tie it to the attempt they started.
 *
 * @see https://developers.openai.com/siwc/token-sharing-open-source
 *
 * @phpstan-type Pending array{state: string, nonce: string, verifier: string, client_id: string|null, expires_at: int, url: string}
 * @phpstan-type Connection array{user_id: int, client_id: string, subject: string, email: string|null, access_token: string|null, refresh_token: string|null, expires_at: int, refreshed_at: int, declined: bool}
 */
class ChatGptConnection
{
    public const string KEY = 'chatgpt_connection';

    public const string API_URL = 'https://api.openai.com/v1';

    public const string USAGE_URL = 'https://chatgpt.com/settings/usage';

    private const string MODELS_KEY = 'chatgpt_models';

    private const string HOST_KEY = 'chatgpt_host_id';

    private const string ISSUER = 'https://auth.openai.com';

    private const string AUTHORIZE_URL = self::ISSUER.'/api/accounts/authorize';

    private const string TOKEN_URL = self::ISSUER.'/api/accounts/oauth/token';

    private const string REVOKE_URL = self::ISSUER.'/api/accounts/oauth/revoke';

    private const string JWKS_URL = self::ISSUER.'/.well-known/jwks.json';

    private const string REDIRECT_URI = 'http://127.0.0.1:1455/auth/callback';

    private const string PLAN_SCOPE = 'chatgpt.tokens.use.direct';

    private const string SCOPES = 'openid profile email offline_access resource.invoke '.self::PLAN_SCOPE;

    /** Refresh errors after which only a new sign-in helps; anything else may pass by itself. */
    private const array DEAD_SESSION = ['invalid_grant', 'invalid_refresh_token', 'token_expired', 'refresh_token_expired', 'refresh_token_invalidated', 'refresh_token_reused'];

    private const int SIGN_IN_MINUTES = 15;

    private const int REFRESH_BEFORE_SECONDS = 300;

    /** Refresh tokens live 30 days, so an instance that rarely uses AI renews in time. */
    private const int KEEP_ALIVE_DAYS = 7;

    /** A home server's clock is often a little off, and the ID token is checked right after it is issued. */
    private const int CLOCK_LEEWAY_SECONDS = 60;

    private const int HTTP_TIMEOUT = 20;

    /**
     * Start a sign-in. The caller keeps the result in the owner's session until complete().
     *
     * @return Pending
     */
    public function begin(bool $anotherAccount = false): array
    {
        $known = $anotherAccount ? null : $this->load();
        $state = Str::random(43);
        $nonce = Str::random(43);
        $verifier = Str::random(64);

        $url = self::AUTHORIZE_URL.'?'.http_build_query([
            'client_id' => $known['client_id'] ?? 'dynamic_agent_client',
            ...($known === null ? ['agent_name_hint' => 'Flusso'] : []),
            ...(isset($known['email']) ? ['login_hint' => $known['email']] : []),
            ...($known['declined'] ?? false ? ['prompt' => 'consent'] : []),
            'ext_agent_host_id' => $this->hostId(),
            'response_type' => 'code',
            'redirect_uri' => self::REDIRECT_URI,
            'scope' => self::SCOPES,
            'resource' => self::API_URL,
            'state' => $state,
            'nonce' => $nonce,
            'code_challenge_method' => 'S256',
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
        ], encoding_type: PHP_QUERY_RFC3986);

        return [
            'state' => $state,
            'nonce' => $nonce,
            'verifier' => $verifier,
            'client_id' => $known['client_id'] ?? null,
            'expires_at' => now()->addMinutes(self::SIGN_IN_MINUTES)->getTimestamp(),
            'url' => $url,
        ];
    }

    /**
     * Finish the sign-in with the address the browser was sent to.
     *
     * @param  Pending  $pending
     *
     * @throws ChatGptSignInException
     */
    public function complete(User $user, string $address, array $pending): void
    {
        parse_str((string) parse_url(trim($address), PHP_URL_QUERY), $query);
        $query = array_filter($query, is_string(...));

        if (! isset($query['state'])) {
            throw new ChatGptSignInException('Paste the whole address of the page you landed on. It starts with '.self::REDIRECT_URI.'?');
        }

        if ($pending['expires_at'] < now()->getTimestamp()
            || ! hash_equals($pending['state'], $query['state'])
            || ($query['iss'] ?? self::ISSUER) !== self::ISSUER) {
            throw new ChatGptSignInException('This address belongs to another or an expired sign-in. Start again.');
        }

        if (isset($query['error']) || ! isset($query['code'])) {
            throw new ChatGptSignInException(($query['error'] ?? null) === 'access_denied'
                ? 'You declined the access, so nothing was connected.'
                : 'ChatGPT did not complete the sign-in. Start again.');
        }

        $clientId = $pending['client_id'] ?? $query['client_id'] ?? null;

        if ($clientId === null || $clientId === 'dynamic_agent_client' || ($query['client_id'] ?? $clientId) !== $clientId) {
            throw new ChatGptSignInException('ChatGPT did not register the app correctly. Start again.');
        }

        $tokens = $this->exchange($clientId, $query['code'], $pending['verifier']);
        $identity = $this->identity((string) ($tokens['id_token'] ?? ''), $clientId, $pending['nonce']);

        $allowed = in_array(self::PLAN_SCOPE, explode(' ', (string) ($tokens['scope'] ?? '')), true)
            && is_string($tokens['access_token'] ?? null)
            && is_string($tokens['refresh_token'] ?? null);

        // Not while a renewal of the previous tokens is under way: it would write them back.
        $this->exclusively(function () use ($user, $pending, $clientId, $identity, $tokens, $allowed): void {
            if ($pending['client_id'] !== null && ($this->load()['subject'] ?? null) !== $identity['sub']) {
                throw new ChatGptSignInException('That is not the ChatGPT account connected before. Choose "Use another account" to switch.');
            }

            $this->save([
                'user_id' => $user->id,
                'client_id' => $clientId,
                'subject' => $identity['sub'],
                'email' => $identity['email'],
                'access_token' => $allowed ? $tokens['access_token'] : null,
                'refresh_token' => $allowed ? $tokens['refresh_token'] : null,
                'expires_at' => now()->getTimestamp() + (int) ($tokens['expires_in'] ?? 0),
                'refreshed_at' => now()->getTimestamp(),
                'declined' => ! $allowed,
            ]);

            // Another account or plan may offer other models.
            Cache::forget(self::MODELS_KEY);
        });

        if (! $allowed) {
            throw new ChatGptSignInException('You signed in, but without allowing Flusso to use your ChatGPT plan. Start again and allow it.');
        }
    }

    /**
     * Determine if a plan is connected.
     */
    public function isConnected(): bool
    {
        return ($this->load()['refresh_token'] ?? null) !== null;
    }

    /**
     * A ChatGPT plan is personal: only the person who connected it uses it, not the other
     * users of the instance. Queued work has to say whose it is.
     */
    public function isAvailableTo(?User $user): bool
    {
        return $user !== null && $this->isConnected() && $this->load()['user_id'] === $user->id;
    }

    /**
     * What the settings page shows. No token is in it.
     *
     * @return array{connected: bool, known: bool, email: string|null}
     */
    public function status(): array
    {
        $connection = $this->load();

        return [
            'connected' => $this->isConnected(),
            'known' => $connection !== null,
            'email' => $connection['email'] ?? null,
        ];
    }

    /**
     * A usable access token, renewed when it is about to expire, or null when the owner has to sign in again.
     */
    public function accessToken(): ?string
    {
        $connection = $this->load();

        if ($connection === null || $connection['access_token'] === null) {
            return null;
        }

        if (now()->getTimestamp() < $connection['expires_at'] - self::REFRESH_BEFORE_SECONDS) {
            return $connection['access_token'];
        }

        // A renewal that fails for now does not spoil a token that still works.
        return $this->refresh($connection['access_token'])
            ?? ($this->isConnected() && $connection['expires_at'] > now()->getTimestamp() ? $connection['access_token'] : null);
    }

    /**
     * Renew the tokens. One at a time, because each refresh token works once: whoever waited
     * finds a token other than the stale one and uses it.
     */
    public function refresh(string $staleToken): ?string
    {
        try {
            return $this->exclusively(function () use ($staleToken): ?string {
                $connection = $this->load();

                if ($connection === null || $connection['refresh_token'] === null) {
                    return null;
                }

                if ($connection['access_token'] !== $staleToken) {
                    return $connection['access_token'];
                }

                try {
                    $response = $this->post(self::TOKEN_URL, [
                        'grant_type' => 'refresh_token',
                        'client_id' => $connection['client_id'],
                        'refresh_token' => $connection['refresh_token'],
                        'resource' => self::API_URL,
                    ]);
                } catch (ConnectionException) {
                    return null;
                }

                $code = $response->successful() ? null : ChatGptPlanException::codeOf($response);

                if ($code !== null || ! is_string($response->json('access_token'))) {
                    Log::warning('Renewing the ChatGPT session failed.', ['code' => $code]);

                    if (in_array($code, self::DEAD_SESSION, true)) {
                        $this->save([...$connection, 'access_token' => null, 'refresh_token' => null]);
                    }

                    return null;
                }

                $this->save([
                    ...$connection,
                    'access_token' => $response->json('access_token'),
                    'refresh_token' => $response->json('refresh_token') ?? $connection['refresh_token'],
                    'expires_at' => now()->getTimestamp() + (int) $response->json('expires_in', 0),
                    'refreshed_at' => now()->getTimestamp(),
                ]);

                return $response->json('access_token');
            });
        } catch (ChatGptSignInException) {
            // Another request is still busy with the connection.
            return null;
        }
    }

    /**
     * Renew a session that has not been used for a while, before its refresh token expires.
     */
    public function keepAlive(): void
    {
        $connection = $this->load();

        if ($connection !== null
            && $connection['access_token'] !== null
            && $connection['refreshed_at'] < now()->subDays(self::KEEP_ALIVE_DAYS)->getTimestamp()) {
            $this->refresh($connection['access_token']);
        }
    }

    /**
     * Forget the tokens and end the session at OpenAI. The registration is kept for a later sign-in.
     *
     * @return bool whether OpenAI confirmed that the session ended
     */
    public function disconnect(): bool
    {
        return $this->exclusively(function (): bool {
            $connection = $this->load();

            if ($connection === null || $connection['refresh_token'] === null) {
                return true;
            }

            try {
                $revoked = Http::asForm()->timeout(self::HTTP_TIMEOUT)->retry(2, 500, throw: false)->post(self::REVOKE_URL, [
                    'token' => $connection['refresh_token'],
                    'token_type_hint' => 'refresh_token',
                    'client_id' => $connection['client_id'],
                ])->successful();
            } catch (ConnectionException) {
                $revoked = false;
            }

            $this->save([...$connection, 'access_token' => null, 'refresh_token' => null]);

            return $revoked;
        });
    }

    /**
     * End the session and forget everything, when the person who connected it deletes their account.
     */
    public function forgetUser(User $user): void
    {
        if (($this->load()['user_id'] ?? null) !== $user->id) {
            return;
        }

        try {
            $this->disconnect();
        } catch (Throwable $exception) {
            Log::warning('Ending the ChatGPT session failed.', ['exception' => $exception::class]);
        }

        Setting::query()->where('key', self::KEY)->delete();
    }

    /**
     * The models the plan offers, in OpenAI's order. Empty when they cannot be listed.
     *
     * @return list<array{slug: string, name: string, vision: bool}>
     */
    public function models(): array
    {
        $models = Cache::get(self::MODELS_KEY);

        if (is_array($models)) {
            return $models;
        }

        try {
            $token = $this->accessToken();
            $listed = $token === null ? [] : Http::withToken($token)->timeout(self::HTTP_TIMEOUT)->throw()->get(self::API_URL.'/models')->json('models');
        } catch (Throwable $exception) {
            Log::warning('Listing the ChatGPT models failed.', ['exception' => $exception::class]);

            return [];
        }

        $models = collect(is_array($listed) ? $listed : [])
            ->filter(fn (mixed $model) => is_array($model) && ($model['visibility'] ?? null) === 'list' && is_string($model['slug'] ?? null))
            ->map(fn (array $model): array => [
                'slug' => $model['slug'],
                'name' => (string) ($model['display_name'] ?? $model['slug']),
                'vision' => in_array('image', (array) ($model['input_modalities'] ?? []), true),
            ])
            ->values()
            ->all();

        if ($models !== []) {
            Cache::put(self::MODELS_KEY, $models, now()->addHour());
        }

        return $models;
    }

    /**
     * Trade the code of the sign-in for tokens.
     *
     * @return array<string, mixed>
     *
     * @throws ChatGptSignInException
     */
    private function exchange(string $clientId, string $code, string $verifier): array
    {
        try {
            $response = $this->post(self::TOKEN_URL, [
                'grant_type' => 'authorization_code',
                'client_id' => $clientId,
                'code' => $code,
                'code_verifier' => $verifier,
                'redirect_uri' => self::REDIRECT_URI,
                'resource' => self::API_URL,
            ]);
        } catch (ConnectionException) {
            throw new ChatGptSignInException('OpenAI could not be reached from this server. Try again.');
        }

        if (! $response->successful()) {
            Log::warning('The ChatGPT sign-in was refused.', ['code' => ChatGptPlanException::codeOf($response)]);

            throw new ChatGptSignInException('OpenAI refused this sign-in. The address works only once and for a few minutes: start again.');
        }

        return (array) $response->json();
    }

    /**
     * The verified person behind an ID token.
     *
     * @return array{sub: string, email: string|null}
     *
     * @throws ChatGptSignInException
     */
    private function identity(string $idToken, string $clientId, string $nonce): array
    {
        $leeway = JWT::$leeway;

        try {
            $keys = Http::timeout(self::HTTP_TIMEOUT)->throw()->get(self::JWKS_URL)->json();
            JWT::$leeway = self::CLOCK_LEEWAY_SECONDS;
            $claims = (array) JWT::decode($idToken, JWK::parseKeySet((array) $keys, 'RS256'));
        } catch (Throwable $exception) {
            Log::warning('The ChatGPT identity could not be verified.', ['exception' => $exception::class]);

            throw new ChatGptSignInException('The answer of OpenAI could not be verified. Start again, and check that the clock of this server is right.');
        } finally {
            JWT::$leeway = $leeway;
        }

        if (($claims['iss'] ?? null) !== self::ISSUER
            || ! in_array($clientId, (array) ($claims['aud'] ?? []), true)
            || ! isset($claims['exp'])
            || ! hash_equals($nonce, (string) ($claims['nonce'] ?? ''))
            || ! is_string($claims['sub'] ?? null)) {
            throw new ChatGptSignInException('The answer of OpenAI does not belong to this sign-in. Start again.');
        }

        return ['sub' => $claims['sub'], 'email' => is_string($claims['email'] ?? null) ? $claims['email'] : null];
    }

    /**
     * An opaque, stable identifier of this installation, as the sign-in requires.
     */
    private function hostId(): string
    {
        $hostId = Setting::get(self::HOST_KEY);

        if (! is_string($hostId) || $hostId === '') {
            $hostId = 'urn:uuid:'.Str::uuid()->toString();
            Setting::set(self::HOST_KEY, $hostId);
        }

        return $hostId;
    }

    /**
     * Send a form to OpenAI.
     *
     * @param  array<string, string>  $data
     */
    private function post(string $url, array $data): Response
    {
        return Http::asForm()->acceptJson()->timeout(self::HTTP_TIMEOUT)->post($url, $data);
    }

    /**
     * Run work on the stored tokens while nobody else can change them.
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     *
     * @throws ChatGptSignInException
     */
    private function exclusively(callable $work): mixed
    {
        try {
            return Cache::lock('chatgpt_connection', self::HTTP_TIMEOUT * 3)->block(self::HTTP_TIMEOUT + 5, $work);
        } catch (LockTimeoutException) {
            throw new ChatGptSignInException('ChatGPT is busy with another request. Try again in a minute.');
        }
    }

    /**
     * Tokens stored under another APP_KEY cannot be read any more: treat them as missing.
     *
     * @return Connection|null
     */
    private function load(): ?array
    {
        $stored = Setting::get(self::KEY);

        if (! is_string($stored) || $stored === '') {
            return null;
        }

        try {
            /** @var Connection|null */
            return json_decode(Crypt::decryptString($stored), true);
        } catch (DecryptException) {
            return null;
        }
    }

    /**
     * Store the connection, encrypted.
     *
     * @param  Connection  $connection
     */
    private function save(array $connection): void
    {
        Setting::set(self::KEY, Crypt::encryptString(json_encode($connection, JSON_THROW_ON_ERROR)));
    }
}
