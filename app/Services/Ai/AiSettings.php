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
            'url' => $this->filled($stored['url'] ?? null),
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
     * Save the form. An empty `api_key` keeps the stored one, unless the provider or its URL
     * changed: a key is never sent to a server it was not entered for. `clear_api_key` removes it.
     *
     * @param  array<string, mixed>  $input
     */
    public function save(array $input): void
    {
        $current = $this->all();

        // These have their own login and only one address.
        if (in_array($input['driver'], [self::CHATGPT, self::CLAUDE_CODE], true)) {
            $input = [...$input, 'url' => null, 'api_key' => null, 'clear_api_key' => true];
        }

        $apiKey = match (true) {
            is_string($input['api_key'] ?? null) && trim($input['api_key']) !== '' => trim($input['api_key']),
            (bool) ($input['clear_api_key'] ?? false) => null,
            $input['driver'] !== $current['driver'] || $this->filled($input['url'] ?? null) !== $current['url'] => null,
            default => $current['api_key'],
        };

        $features = [];
        foreach (AiFeature::cases() as $feature) {
            $features[$feature->value] = (bool) ($input['features'][$feature->value] ?? false);
        }

        Setting::set(self::KEY, json_encode([
            'enabled' => (bool) ($input['enabled'] ?? false),
            'driver' => $input['driver'],
            'url' => $this->filled($input['url'] ?? null),
            'model' => $this->filled($input['model'] ?? null),
            'api_key' => $apiKey === null ? null : Crypt::encryptString($apiKey),
            'vision' => (bool) ($input['vision'] ?? false),
            'monthly_limit' => array_key_exists('monthly_limit', $input) ? $this->limit($input['monthly_limit']) : $current['monthly_limit'],
            'features' => $features,
        ], JSON_THROW_ON_ERROR));

        $this->config = null;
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
