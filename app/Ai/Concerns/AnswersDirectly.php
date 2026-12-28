<?php

namespace App\Ai\Concerns;

use Laravel\Ai\Enums\Lab;

/**
 * Options for local models. The answers here are short and simple, yet a "thinking" model such as
 * qwen3 would reason for minutes on a home server before giving the same one. Ollama also cuts a
 * long prompt silently at 4096 tokens unless it is given more room.
 */
trait AnswersDirectly
{
    /**
     * @return array<string, mixed>
     */
    public function providerOptions(Lab|string $provider): array
    {
        return $provider === Lab::Ollama ? ['think' => false, 'num_ctx' => 8192] : [];
    }
}
