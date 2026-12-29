<?php

namespace App\Services\Ai;

use App\Ai\Gateways\ChatGptPlanGateway;
use App\Ai\Gateways\ClaudeCodeGateway;
use App\Enums\AiFeature;
use App\Exceptions\ChatGptPlanException;
use App\Exceptions\ClaudeCodeException;
use App\Models\User;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Laravel\Ai\Ai;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Providers\AnthropicProvider;
use Laravel\Ai\Providers\OpenAiProvider;
use Laravel\Ai\Providers\Provider;
use Laravel\Ai\Responses\AgentResponse;
use Throwable;

/**
 * The one door to a language model. The provider, model and key come from the
 * owner's settings, so any provider of the Laravel AI SDK works, and every AI
 * feature degrades to "not available" instead of failing when it is off or down.
 */
class AiManager
{
    /** Drivers that work without an API key (local models and gateways). */
    private const array KEYLESS_DRIVERS = ['ollama', 'openai-compatible'];

    private const string PLAN_LIMIT_REACHED = 'Your ChatGPT plan, or the limit you set for Flusso in ChatGPT, is used up for now.';

    private const string CLAUDE_LIMIT_REACHED = 'The limit of your Claude subscription is used up for now.';

    private const string LIMIT_PAUSE_KEY = 'ai_plan_limit_reached_';

    /** How long to leave a used up plan alone before asking it again. */
    private const int LIMIT_PAUSE_MINUTES = 15;

    /** Why the last prompt() returned nothing, in words for the owner. */
    private ?string $problem = null;

    /**
     * Create a new ai manager instance.
     */
    public function __construct(
        private readonly AiSettings $settings,
        private readonly ChatGptConnection $chatGpt,
        private readonly AiUsage $usage,
        private readonly ClaudeCode $claudeCode,
    ) {}

    /**
     * Whether AI is switched on and complete enough to be called (optionally for one feature).
     */
    public function isEnabled(?AiFeature $feature = null): bool
    {
        $config = $this->settings->all();

        if (! $config['enabled'] || $config['model'] === null) {
            return false;
        }

        if ($config['driver'] === 'openai-compatible' && $config['url'] === null) {
            return false;
        }

        if ($config['driver'] === AiSettings::CHATGPT) {
            if (! $this->chatGpt->isAvailableTo(Auth::user())) {
                return false;
            }
        } elseif ($config['driver'] === AiSettings::CLAUDE_CODE) {
            if (! $this->isClaudeCodeAvailableTo(Auth::user())) {
                return false;
            }
        } elseif (! in_array($config['driver'], self::KEYLESS_DRIVERS, true) && $this->apiKey($config) === null) {
            return false;
        }

        return $feature === null || $config['features'][$feature->value];
    }

    /**
     * Whether the configured model accepts images (so a receipt photo can go to it directly).
     */
    public function supportsVision(): bool
    {
        return $this->settings->all()['vision'];
    }

    /**
     * Build the SDK provider for the saved settings.
     */
    public function provider(): Provider
    {
        $config = $this->settings->all();

        if ($config['driver'] === AiSettings::CHATGPT) {
            return $this->chatGptProvider((string) $config['model']);
        }

        if ($config['driver'] === AiSettings::CLAUDE_CODE) {
            /** @var AnthropicProvider $provider */
            $provider = Ai::build(['driver' => 'anthropic', 'key' => '', 'models' => ['text' => ['default' => $config['model']]]]);

            return $provider->useTextGateway(new ClaudeCodeGateway($this->claudeCode));
        }

        // Start from the SDK's own entry for the driver so default URLs stay intact.
        /** @var array<string, mixed> $base */
        $base = config("ai.providers.{$config['driver']}", ['driver' => $config['driver']]);

        return Ai::build([
            ...$base,
            'driver' => $config['driver'],
            'key' => $this->apiKey($config) ?? '',
            ...($config['url'] !== null ? ['url' => $config['url']] : []),
            'models' => ['text' => ['default' => $config['model']]],
        ]);
    }

    /**
     * The program is signed in with the owner's own subscription, which is for them alone.
     */
    private function isClaudeCodeAvailableTo(?User $user): bool
    {
        return $user !== null && $user->can('manage-instance') && $this->claudeCode->isInstalled();
    }

    /**
     * OpenAI paid by the owner's ChatGPT plan. The token only ever goes to OpenAI's own address.
     */
    private function chatGptProvider(string $model): Provider
    {
        $token = $this->chatGpt->accessToken();

        if ($token === null) {
            throw new ChatGptPlanException($this->chatGpt->isConnected() ? 'renewal_failed' : 'sign_in_required');
        }

        /** @var OpenAiProvider $provider */
        $provider = Ai::build([
            'driver' => 'openai',
            'key' => $token,
            'url' => ChatGptConnection::API_URL,
            'store' => false,
            'models' => ['text' => ['default' => $model]],
        ]);

        return $provider->useTextGateway(new ChatGptPlanGateway(app(Dispatcher::class)));
    }

    /**
     * The key saved in the settings, else the one the deployment sets for the provider in its
     * environment. That one belongs to the URL of the environment (or the provider's own): it never
     * goes to another URL. Only "openai-compatible" has no URL of its own, so there it follows the saved one.
     *
     * @param  array{driver: string, url: string|null, api_key: string|null, ...}  $config
     */
    private function apiKey(array $config): ?string
    {
        if ($config['api_key'] !== null) {
            return $config['api_key'];
        }

        $ownUrl = config("ai.providers.{$config['driver']}.url");
        $hasOwnUrl = is_string($ownUrl) && $ownUrl !== '';
        $isOwnUrl = $config['url'] === null
            || ($hasOwnUrl ? rtrim($config['url'], '/') === rtrim($ownUrl, '/') : $config['driver'] === 'openai-compatible');

        if (! $isOwnUrl) {
            return null;
        }

        $fromConfig = config("ai.providers.{$config['driver']}.key");

        return is_string($fromConfig) && $fromConfig !== '' ? $fromConfig : null;
    }

    /**
     * Prompt an agent with the configured provider. Returns null when AI is off
     * or the call fails: callers must always have a non-AI path.
     *
     * @param  list<mixed>  $attachments
     */
    public function prompt(Agent $agent, string $prompt, array $attachments = [], int $timeout = 90): ?AgentResponse
    {
        $this->problem = null;

        if (! $this->isEnabled()) {
            return null;
        }

        if ($this->isPlanLimitReached()) {
            $this->problem = $this->settings->all()['driver'] === AiSettings::CLAUDE_CODE ? self::CLAUDE_LIMIT_REACHED : self::PLAN_LIMIT_REACHED;

            return null;
        }

        try {
            $provider = $this->provider();

            // A local model costs nothing, so it does not use up what the paid ones may use.
            $isCounted = $this->settings->all()['driver'] !== 'ollama';

            if ($isCounted && ! $this->usage->reserve($this->settings->monthlyLimit())) {
                $this->problem = 'The monthly limit of AI requests set below is reached.';

                return null;
            }

            $response = $agent->prompt($prompt, attachments: $attachments, provider: [$provider], timeout: $timeout);

            if ($isCounted) {
                $this->usage->record($response->usage->inputTokens, $response->usage->outputTokens);
            }

            return $response;
        } catch (ChatGptPlanException $exception) {
            $this->handlePlanFailure($exception, $agent);

            return null;
        } catch (ClaudeCodeException $exception) {
            $this->handleClaudeFailure($exception, $agent);

            return null;
        } catch (Throwable $exception) {
            // Only the class: the message can carry the request URL (and a key in it) or an echo of the prompt.
            Log::warning('AI request failed.', [
                'agent' => $agent::class,
                'exception' => $exception::class,
            ]);

            return null;
        }
    }

    /**
     * Why the last prompt() returned nothing, when there is something the owner can do about it.
     */
    public function problem(): ?string
    {
        return $this->problem;
    }

    /**
     * Whether a plan (the one in use, unless named) recently answered that its limit is used up.
     */
    public function isPlanLimitReached(?string $driver = null): bool
    {
        return Cache::has($this->limitPauseKey($driver));
    }

    /**
     * Ask the plan again, because the owner may just have raised its limit.
     */
    public function forgetPlanLimit(): void
    {
        Cache::forget($this->limitPauseKey());
    }

    /**
     * Leave the used up plan alone for a while.
     */
    private function pauseForPlanLimit(): void
    {
        Cache::put($this->limitPauseKey(), true, now()->addMinutes(self::LIMIT_PAUSE_MINUTES));
    }

    /**
     * Get the cache key of the pause of a plan (the one in use, unless named).
     */
    private function limitPauseKey(?string $driver = null): string
    {
        return self::LIMIT_PAUSE_KEY.($driver ?? $this->settings->all()['driver']);
    }

    /**
     * Log a failed Claude Code request and put its reason in words for the owner.
     */
    private function handleClaudeFailure(ClaudeCodeException $exception, Agent $agent): void
    {
        Log::warning('AI request through Claude Code failed.', ['agent' => $agent::class, 'reason' => $exception->reason]);

        if ($exception->reason === ClaudeCodeException::USAGE_LIMIT) {
            $this->pauseForPlanLimit();
        }

        $this->problem = match ($exception->reason) {
            ClaudeCodeException::USAGE_LIMIT => self::CLAUDE_LIMIT_REACHED,
            ClaudeCodeException::SIGNED_OUT => 'Claude Code is not signed in on this server. Sign in with the second command below.',
            ClaudeCodeException::BUSY => 'Claude is too busy right now. Try again in a few minutes.',
            default => 'Claude Code gave no answer. Check the model name.',
        };
    }

    /**
     * Log a failed ChatGPT plan request and put its reason in words for the owner.
     */
    private function handlePlanFailure(ChatGptPlanException $exception, Agent $agent): void
    {
        Log::warning('AI request on the ChatGPT plan failed.', [
            'agent' => $agent::class,
            'code' => $exception->errorCode,
            'status' => $exception->status,
        ]);

        if ($exception->isUsageLimit()) {
            $this->pauseForPlanLimit();
        }

        // The plan was disconnected in ChatGPT, or the token went bad: renewing it tells which.
        if ($exception->status === 401) {
            try {
                $token = $this->chatGpt->accessToken();
                $token = $token === null ? null : $this->chatGpt->refresh($token);
            } catch (Throwable) {
                $token = null;
            }
        }

        $this->problem = match (true) {
            $exception->isUsageLimit() => self::PLAN_LIMIT_REACHED,
            $exception->isNotEligible() => 'This ChatGPT account or plan cannot be used in other apps.',
            $exception->errorCode === 'renewal_failed' => 'OpenAI could not renew the ChatGPT session right now. Try again in a few minutes.',
            ! $this->chatGpt->isConnected() => 'The ChatGPT session ended. Continue with ChatGPT again.',
            default => null,
        };
    }
}
