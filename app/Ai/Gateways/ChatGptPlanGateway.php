<?php

namespace App\Ai\Gateways;

use App\Exceptions\ChatGptPlanException;
use Illuminate\Http\Client\RequestException;
use Laravel\Ai\Contracts\Providers\TextProvider;
use Laravel\Ai\Gateway\OpenAi\OpenAiGateway;
use Laravel\Ai\Gateway\StepContext;
use Laravel\Ai\Gateway\StepResponse;
use Laravel\Ai\Gateway\TextGenerationOptions;
use Laravel\Ai\Providers\Provider;

/**
 * The Responses API paid by a ChatGPT plan instead of an API key. It only takes streamed,
 * unstored requests, no system messages and fewer options than the same API with a key.
 *
 * @see https://developers.openai.com/siwc/token-sharing-open-source/preview-limitations
 */
class ChatGptPlanGateway extends OpenAiGateway
{
    private const array UNSUPPORTED = ['include', 'max_output_tokens', 'metadata', 'previous_response_id', 'temperature', 'top_p', 'truncation', 'user'];

    /**
     * Read the stream to its end: the answer counts only once `response.completed` arrives.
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
        assert($provider instanceof Provider);
        $body = $this->buildStepBody($provider, $model, $instructions, $messages, $tools, $schema, $options, $stepContext);

        try {
            $response = $this->client($provider, $timeout)->post('responses', [...$body, 'stream' => true]);
        } catch (RequestException $exception) {
            throw new ChatGptPlanException(ChatGptPlanException::codeOf($exception->response), $exception->response->status());
        }

        $items = [];

        foreach ($this->parseServerSentEvents($response->toPsrResponse()->getBody()) as $event) {
            $type = $event['type'] ?? '';

            if ($type === 'response.output_item.done' && is_array($event['item'] ?? null)) {
                $items[] = $event['item'];
            }

            if (in_array($type, ['response.failed', 'response.incomplete', 'error'], true)) {
                throw new ChatGptPlanException((string) ($event['response']['error']['code'] ?? $event['error']['code'] ?? $event['code'] ?? $type));
            }

            if ($type === 'response.completed') {
                $data = $event['response'] ?? [];
                $data['output'] = ($data['output'] ?? []) ?: $items;

                return $this->parseTextResponse($data, $provider, filled($schema))->withRawResponse($response);
            }
        }

        throw new ChatGptPlanException('stream_interrupted');
    }

    /**
     * Build the request without what the plan refuses, with the instructions outside the messages.
     *
     * @param  array<int, mixed>  $messages
     * @param  array<int, mixed>  $tools
     * @param  array<string, mixed>|null  $schema
     * @return array<string, mixed>
     */
    protected function buildStepBody(
        TextProvider $provider,
        string $model,
        ?string $instructions,
        array $messages,
        array $tools,
        ?array $schema,
        ?TextGenerationOptions $options,
        StepContext $stepContext,
    ): array {
        assert($provider instanceof Provider);
        $body = $this->buildTextRequestBody($provider, $model, null, $messages, $tools, $schema, $options);

        return [
            ...array_diff_key($body, array_flip(self::UNSUPPORTED)),
            ...(filled($instructions) ? ['instructions' => $instructions] : []),
            'store' => false,
        ];
    }
}
