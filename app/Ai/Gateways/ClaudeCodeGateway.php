<?php

namespace App\Ai\Gateways;

use App\Services\Ai\ClaudeCode;
use Generator;
use Illuminate\Support\Arr;
use Laravel\Ai\Contracts\Gateway\StepTextGateway;
use Laravel\Ai\Contracts\Providers\TextProvider;
use Laravel\Ai\Gateway\Anthropic\Concerns\MapsAttachments;
use Laravel\Ai\Gateway\StepContext;
use Laravel\Ai\Gateway\StepResponse;
use Laravel\Ai\Gateway\TextGenerationOptions;
use Laravel\Ai\Messages\Message;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\ObjectSchema;
use Laravel\Ai\Responses\Data\FinishReason;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\TextUsage;
use LogicException;

/**
 * Answers the single questions Flusso asks through the owner's Claude Code program.
 */
class ClaudeCodeGateway implements StepTextGateway
{
    use MapsAttachments;

    private const int TIMEOUT_SECONDS = 90;

    /**
     * Create a new claude code gateway instance.
     */
    public function __construct(private readonly ClaudeCode $claudeCode) {}

    /**
     * Ask the program and return its whole answer as one step.
     */
    public function generateTextStep(
        TextProvider $provider,
        string $model,
        ?string $instructions,
        array $messages,
        array $tools,
        ?array $schema,
        ?TextGenerationOptions $options,
        ?int $timeout,
        StepContext $stepContext,
    ): StepResponse {
        $content = [];

        foreach ($messages as $message) {
            $message = Message::tryFrom($message);
            $content[] = ['type' => 'text', 'text' => (string) $message->content];

            if ($message instanceof UserMessage) {
                array_push($content, ...array_values($this->mapAttachments($message->attachments)));
            }
        }

        $answer = $this->claudeCode->ask(
            $model,
            $instructions,
            $content,
            filled($schema) ? Arr::except((new ObjectSchema($schema))->toSchema(), ['name']) : null,
            $timeout ?? self::TIMEOUT_SECONDS,
        );

        return new StepResponse(
            text: $answer['text'],
            toolCalls: [],
            finishReason: FinishReason::Stop,
            usage: new TextUsage($answer['input_tokens'], $answer['output_tokens']),
            meta: new Meta($provider->name(), $answer['model']),
            structured: $answer['structured'],
        );
    }

    /**
     * Refuse to stream: Flusso only asks single questions.
     */
    public function generateStreamStep(
        string $invocationId,
        TextProvider $provider,
        string $model,
        ?string $instructions,
        array $messages,
        array $tools,
        ?array $schema,
        ?TextGenerationOptions $options,
        ?int $timeout,
        StepContext $stepContext,
    ): Generator {
        throw new LogicException('Claude Code answers are not streamed.');
    }
}
