<?php

namespace App\Services\Ai;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Str;
use Laravel\Ai\Exceptions\AiException;
use Throwable;

/**
 * Why an AI provider did not answer, in its own words, so the owner can tell a wrong key from a wrong
 * model, an empty balance or a server that is not there. For the owner's screen only: a provider may
 * echo part of the request, so nothing but the status belongs in the log.
 */
class ProviderFailure
{
    /** The most of a provider's message to show. */
    private const int MAX_LENGTH = 220;

    /** The longest wait that still is a limit per minute, not one of the day or the month. */
    private const int MAX_WAIT_SECONDS = 60;

    /**
     * The status the provider answered with, or null when there was no answer.
     */
    public static function status(Throwable $exception): ?int
    {
        return self::response($exception)?->status();
    }

    /**
     * The seconds to wait before asking again, when the provider refused for too many requests and names a short wait.
     */
    public static function retryAfter(Throwable $exception): ?int
    {
        $response = self::response($exception);
        $seconds = $response?->status() === 429 ? $response->header('Retry-After') : '';

        return is_numeric($seconds) && $seconds >= 0 && $seconds <= self::MAX_WAIT_SECONDS ? max(1, (int) ceil((float) $seconds)) : null;
    }

    /**
     * One sentence for the owner, or null when the exception says nothing useful. The key never shows.
     */
    public static function describe(Throwable $exception, ?string $apiKey = null): ?string
    {
        $response = self::response($exception);
        $connection = self::find($exception, ConnectionException::class);

        $reason = match (true) {
            $response !== null => rtrim("The provider answered {$response->status()}: ".(self::message($response) ?? $response->reason()), ': '),
            $connection !== null => str_contains($connection->getMessage(), 'timed out')
                ? 'The provider took too long to answer.'
                : 'The provider could not be reached. Check the URL, and that this server can open it.',
            $exception instanceof AiException => $exception->getMessage(),
            default => null,
        };

        if ($reason === null) {
            return null;
        }

        return Str::limit(Str::squish(filled($apiKey) ? str_replace($apiKey, '…', $reason) : $reason), self::MAX_LENGTH);
    }

    /**
     * The message in an error answer. Every provider puts it somewhere else.
     */
    private static function message(Response $response): ?string
    {
        foreach (['error.message', 'error', 'message', 'detail', 'detail.0.msg', '0.error.message'] as $path) {
            $message = $response->json($path);

            if (is_string($message) && $message !== '') {
                return $message;
            }
        }

        return null;
    }

    /**
     * The HTTP answer behind an exception of the SDK.
     */
    private static function response(Throwable $exception): ?Response
    {
        return self::find($exception, RequestException::class)?->response;
    }

    /**
     * The first exception of a class in the chain of what caused what.
     *
     * @template T of Throwable
     *
     * @param  class-string<T>  $class
     * @return T|null
     */
    private static function find(?Throwable $exception, string $class): ?Throwable
    {
        while ($exception !== null && ! $exception instanceof $class) {
            $exception = $exception->getPrevious();
        }

        return $exception;
    }
}
