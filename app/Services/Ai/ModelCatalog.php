<?php

namespace App\Services\Ai;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;

/**
 * The models a provider offers, asked from the provider itself, so nobody has to type a name.
 *
 * @phpstan-import-type AiConfig from AiSettings
 *
 * @phpstan-type AiModel array{slug: string, name: string, vision: bool|null}
 */
class ModelCatalog
{
    private const int HTTP_TIMEOUT = 15;

    /** OpenRouter's list is public; the others have no key, or their own login. */
    private const array LISTED_WITHOUT_KEY = ['ollama', 'openai-compatible', 'openrouter', AiSettings::CHATGPT, AiSettings::CLAUDE_CODE];

    /** The addresses the SDK uses for the providers that have none in its config file. */
    private const array DEFAULT_URLS = [
        'openrouter' => 'https://openrouter.ai/api/v1',
        'groq' => 'https://api.groq.com/openai/v1',
        'mistral' => 'https://api.mistral.ai/v1',
        'deepseek' => 'https://api.deepseek.com/v1',
        'xai' => 'https://api.x.ai/v1',
    ];

    /** The names Claude Code gives to the newest model of each size, the lightest on a subscription first. */
    private const array CLAUDE_CODE_MODELS = [
        ['slug' => 'haiku', 'name' => 'haiku', 'vision' => true],
        ['slug' => 'sonnet', 'name' => 'sonnet', 'vision' => true],
        ['slug' => 'opus', 'name' => 'opus', 'vision' => true],
    ];

    /** Models that do something else than answer in text; most lists do not say so in a field. */
    private const string NOT_FOR_TEXT = '/embed|whisper|transcri|tts|speech|audio|voxtral|realtime|dall-e|image|imagine|sora|veo|video|moderation|rerank|ocr|guard|babbage|davinci/i';

    /**
     * Create a new model catalog instance.
     */
    public function __construct(
        private readonly AiSettings $settings,
        private readonly ChatGptConnection $chatGpt,
    ) {}

    /**
     * What the owner still has to fill in before the provider can be asked, or null when nothing.
     *
     * @param  AiConfig  $config
     */
    public function missing(array $config): ?string
    {
        return match (true) {
            $config['driver'] === 'openai-compatible' && $config['url'] === null => 'Enter the base URL to see the models.',
            ! in_array($config['driver'], self::LISTED_WITHOUT_KEY, true) && $this->settings->usableKey($config) === null => 'Enter the API key to see the models.',
            default => null,
        };
    }

    /**
     * The models that can do Flusso's work, by name. `vision` is null when the provider does not say.
     *
     * @param  AiConfig  $config
     * @return list<AiModel>
     *
     * @throws ConnectionException|RequestException
     */
    public function models(array $config): array
    {
        if ($config['driver'] === AiSettings::CHATGPT) {
            return $this->chatGpt->models(); // already in the order OpenAI recommends
        }

        if ($config['driver'] === AiSettings::CLAUDE_CODE) {
            return self::CLAUDE_CODE_MODELS;
        }

        $models = collect($this->listed($config))
            ->filter(fn (mixed $model): bool => is_array($model) && $this->isForText($model))
            ->map(fn (array $model): array => $this->describe($model))
            ->filter(fn (array $model): bool => $model['slug'] !== '')
            ->unique('slug')
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)
            ->all();

        return array_values($models);
    }

    /**
     * Ask the provider for its list. A redirect is not followed: the key is meant for this address.
     *
     * @param  AiConfig  $config
     * @return array<array-key, mixed>
     *
     * @throws ConnectionException|RequestException
     */
    private function listed(array $config): array
    {
        $driver = $config['driver'];
        $key = $this->settings->usableKey($config) ?? '';
        $url = rtrim((string) ($config['url'] ?? config("ai.providers.{$driver}.url") ?? self::DEFAULT_URLS[$driver] ?? ''), '/');
        $request = Http::baseUrl($url)->timeout(self::HTTP_TIMEOUT)->withoutRedirecting()->acceptJson()->throw();

        $listed = match ($driver) {
            'ollama' => ($key === '' ? $request : $request->withToken($key))->get('/api/tags')->json('models'),
            'anthropic' => $request->withHeaders(['x-api-key' => $key, 'anthropic-version' => '2023-06-01'])->get('/models', ['limit' => 1000])->json('data'),
            'gemini' => $request->withHeaders(['x-goog-api-key' => $key])->get('/models', ['pageSize' => 1000])->json('models'),
            default => ($key === '' ? $request : $request->withToken($key))->get('/models')->json('data'),
        };

        return is_array($listed) ? $listed : [];
    }

    /**
     * Whether a listed model answers in text, and in a fixed shape where the provider says so.
     *
     * @param  array<string, mixed>  $model
     */
    private function isForText(array $model): bool
    {
        // OpenRouter and Mistral say what a model can do; Gemini lists the methods it has.
        return match (true) {
            is_array($model['supported_parameters'] ?? null) => array_intersect(['structured_outputs', 'response_format'], $model['supported_parameters']) !== []
                && in_array('text', (array) ($model['architecture']['output_modalities'] ?? ['text']), true),
            isset($model['capabilities']['completion_chat']) => $model['capabilities']['completion_chat'] === true && preg_match(self::NOT_FOR_TEXT, $this->slug($model)) !== 1,
            is_array($model['supportedGenerationMethods'] ?? null) && ! in_array('generateContent', $model['supportedGenerationMethods'], true) => false,
            default => preg_match(self::NOT_FOR_TEXT, $this->slug($model)) !== 1,
        };
    }

    /**
     * The name to call a listed model by, the one to show and whether it reads images.
     *
     * @param  array<string, mixed>  $model
     * @return AiModel
     */
    private function describe(array $model): array
    {
        $slug = $this->slug($model);
        $inputs = $model['architecture']['input_modalities'] ?? null;

        return [
            'slug' => $slug,
            'name' => $slug,
            'vision' => match (true) {
                is_array($inputs) => in_array('image', $inputs, true),
                is_bool($model['capabilities']['vision'] ?? null) => $model['capabilities']['vision'],
                default => null,
            },
        ];
    }

    /**
     * The name to call a listed model by.
     *
     * @param  array<string, mixed>  $model
     */
    private function slug(array $model): string
    {
        $slug = $model['id'] ?? $model['name'] ?? '';

        return is_string($slug) ? (string) preg_replace('#^models/#', '', $slug) : '';
    }
}
