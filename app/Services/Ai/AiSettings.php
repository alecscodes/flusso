<?php

namespace App\Services\Ai;

use App\Enums\AiFeature;
use App\Models\Setting;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;

/**
 * The instance-wide AI configuration, kept in one `settings` row. The API key is
 * encrypted at rest and never leaves this class except through `all()`.
 *
 * @phpstan-type AiConfig array{enabled: bool, driver: string, url: string|null, model: string|null, api_key: string|null, vision: bool, monthly_limit: int|null, features: array<string, bool>}
 */
class AiSettings
{
    public const string KEY = 'ai_config';

    /** The owner's ChatGPT plan instead of an API key. */
    public const string CHATGPT = 'chatgpt';

    /** The owner's Claude Code program, with their own Claude subscription. */
    public const string CLAUDE_CODE = 'claude-code';

    /** Plenty for one household; keeps a mistake or a loop from running up a bill. */
    public const int DEFAULT_MONTHLY_LIMIT = 1000;

    /** @var AiConfig|null */
    private ?array $config = null;

    /**
     * Text providers of the Laravel AI SDK that need nothing beyond a key, a URL and a model.
     *
     * @var list<string>
     */
    public const array DRIVERS = [
        'ollama',
        'openai-compatible',
        'openai',
        self::CHATGPT,
        'anthropic',
        self::CLAUDE_CODE,
        'gemini',
        'openrouter',
        'groq',
        'mistral',
        'deepseek',
        'xai',
    ];

    /**
     * Get the configuration, read once per request.
     *
     * @return AiConfig
     */
    public function all(): array
    {
        return $this->config ??= $this->load();
    }

    /**
     * Read the stored configuration, with a default for everything that is missing.
     *
     * @return AiConfig
     */
    private function load(): array
    {
        $stored = json_decode((string) Setting::get(self::KEY, ''), true);
        $stored = is_array($stored) ? $stored : [];

        $features = [];
        foreach (AiFeature::cases() as $feature) {
            $features[$feature->value] = (bool) ($stored['features'][$feature->value] ?? true);
        }

        return [
            'enabled' => (bool) ($stored['enabled'] ?? false),
            'driver' => in_array($stored['driver'] ?? null, self::DRIVERS, true) ? $stored['driver'] : 'ollama',
            'url' => $this->baseUrl($stored['url'] ?? null),
            'model' => $this->filled($stored['model'] ?? null),
            'api_key' => $this->decrypt($stored['api_key'] ?? null),
            'vision' => (bool) ($stored['vision'] ?? false),
            'monthly_limit' => array_key_exists('monthly_limit', $stored) ? $this->limit($stored['monthly_limit']) : self::DEFAULT_MONTHLY_LIMIT,
            'features' => $features,
        ];
    }

    /**
     * Determine if a readable API key is stored.
     */
    public function hasApiKey(): bool
    {
        return $this->all()['api_key'] !== null;
    }

    /**
     * The most requests to send in a calendar month, or null for no limit. Local models cost nothing.
     */
    public function monthlyLimit(): ?int
    {
        $config = $this->all();

        return $config['driver'] === 'ollama' ? null : $config['monthly_limit'];
    }

    /**
     * Use the ChatGPT plan that was just connected, with the first model it offers unless one was
     * chosen before. When the models cannot be listed, a model chosen before stays.
     *
     * @param  list<array{slug: string, name: string, vision: bool}>  $models
     */
    public function useChatGpt(array $models): void
    {
        $current = $this->all();
        $keepsModel = $current['driver'] === self::CHATGPT
            && $current['model'] !== null
            && ($models === [] || in_array($current['model'], array_column($models, 'slug'), true));
        $model = $keepsModel ? $current['model'] : ($models[0]['slug'] ?? null);

        $this->save([
            ...$current,
            'enabled' => $model !== null,
            'driver' => self::CHATGPT,
            'model' => $model,
            'api_key' => null,
            'vision' => $keepsModel ? $current['vision'] : ($models[0]['vision'] ?? false),
        ]);
    }

    /**
     * What the form means. An empty `api_key` stands for the stored one, unless the provider or its URL
     * changed: a key is never sent to a server it was not entered for. `clear_api_key` removes it.
     *
     * @param  array<string, mixed>  $input
     * @return AiConfig
     */
    public function fromForm(array $input): array
    {
        $current = $this->all();

        // These have their own login and only one address.
        if (in_array($input['driver'], [self::CHATGPT, self::CLAUDE_CODE], true)) {
            $input = [...$input, 'url' => null, 'api_key' => null, 'clear_api_key' => true];
        }

        $url = $this->baseUrl($input['url'] ?? null);

        $features = [];
        foreach (AiFeature::cases() as $feature) {
            $features[$feature->value] = (bool) ($input['features'][$feature->value] ?? false);
        }

        return [
            'enabled' => (bool) ($input['enabled'] ?? false),
            'driver' => $input['driver'],
            'url' => $url,
            'model' => $this->filled($input['model'] ?? null),
            'api_key' => match (true) {
                $this->filled($input['api_key'] ?? null) !== null => $this->filled($input['api_key']),
                (bool) ($input['clear_api_key'] ?? false) => null,
                $input['driver'] !== $current['driver'] || $url !== $current['url'] => null,
                default => $current['api_key'],
            },
            'vision' => (bool) ($input['vision'] ?? false),
            'monthly_limit' => array_key_exists('monthly_limit', $input) ? $this->limit($input['monthly_limit']) : $current['monthly_limit'],
            'features' => $features,
        ];
    }

    /**
     * Save the form.
     *
     * @param  array<string, mixed>  $input
     */
    public function save(array $input): void
    {
        $config = $this->fromForm($input);

        Setting::set(self::KEY, json_encode([
            ...$config,
            'api_key' => $config['api_key'] === null ? null : Crypt::encryptString($config['api_key']),
        ], JSON_THROW_ON_ERROR));

        $this->config = null;
    }

    /**
     * The key of a configuration, else the one the deployment sets for the provider in its
     * environment. That one belongs to the URL of the environment (or the provider's own): it never
     * goes to another URL. Only "openai-compatible" has no URL of its own, so there it follows the saved one.
     *
     * @param  AiConfig  $config
     */
    public function usableKey(array $config): ?string
    {
        if ($config['api_key'] !== null) {
            return $config['api_key'];
        }

        $ownUrl = config("ai.providers.{$config['driver']}.url");
        $hasOwnUrl = is_string($ownUrl) && $ownUrl !== '';
        $isOwnUrl = $config['url'] === null
            || ($hasOwnUrl ? $config['url'] === rtrim($ownUrl, '/') : $config['driver'] === 'openai-compatible');

        if (! $isOwnUrl) {
            return null;
        }

        return $this->filled(config("ai.providers.{$config['driver']}.key"));
    }

    /**
     * The address requests are built on. Providers show the full address of one request in their
     * examples (".../v1/chat/completions"), so the end that is added again to every request goes.
     */
    private function baseUrl(mixed $value): ?string
    {
        $url = $this->filled($value);

        return $url === null ? null : rtrim((string) preg_replace('#/(?:chat/completions|completions|responses|messages|models|api/chat|api/tags|api/generate)/*$#i', '', $url), '/');
    }

    /**
     * Read a monthly limit; anything but a positive number means none.
     */
    private function limit(mixed $value): ?int
    {
        return is_numeric($value) && (int) $value > 0 ? (int) $value : null;
    }

    /**
     * Trim a text; an empty one counts as missing.
     */
    private function filled(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    /**
     * A key stored under another APP_KEY cannot be read any more: treat it as missing.
     */
    private function decrypt(mixed $value): ?string
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        try {
            return Crypt::decryptString($value);
        } catch (DecryptException) {
            return null;
        }
    }
}
