<?php

namespace App\Ai\Agents;

use App\Ai\Concerns\AnswersDirectly;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasProviderOptions;
use Laravel\Ai\Contracts\HasStructuredOutput;
use Laravel\Ai\Promptable;

/**
 * The tiny question behind "Test the saved configuration".
 */
class ConnectionCheckAgent implements Agent, HasProviderOptions, HasStructuredOutput
{
    use AnswersDirectly, Promptable;

    /**
     * Get the instructions that the agent should follow.
     */
    public function instructions(): string
    {
        return 'Answer with ok set to true.';
    }

    /**
     * A fixed shape, because some local models write their reasoning into a free text answer.
     *
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'ok' => $schema->boolean()->required(),
        ];
    }
}
