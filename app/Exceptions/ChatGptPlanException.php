<?php

namespace App\Exceptions;

use Illuminate\Http\Client\Response;
use RuntimeException;

/**
 * A request on the ChatGPT plan that failed. Carries OpenAI's error code only, never the
 * message, which can echo what was sent.
 */
class ChatGptPlanException extends RuntimeException
{
    /**
     * Create a new chat gpt plan exception instance.
     */
    public function __construct(public readonly string $errorCode, public readonly int $status = 0)
    {
        parent::__construct('ChatGPT plan request failed.');
    }

    /**
     * The machine-readable code of an OpenAI error (`{"error": "x"}` or `{"error": {"code": "x"}}`).
     */
    public static function codeOf(Response $response): string
    {
        $error = $response->json('error');
        $code = is_array($error) ? ($error['code'] ?? null) : $error;

        return is_string($code) && $code !== '' ? $code : 'http_'.$response->status();
    }

    /**
     * The plan, or the limit its owner set for this app, is used up.
     */
    public function isUsageLimit(): bool
    {
        return $this->errorCode === 'subscription_sharing_usage_limit_exceeded';
    }

    /**
     * The account or plan may not be used in other apps.
     */
    public function isNotEligible(): bool
    {
        return $this->errorCode === 'subscription_sharing_user_not_eligible';
    }
}
