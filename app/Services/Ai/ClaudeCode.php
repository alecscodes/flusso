<?php

namespace App\Services\Ai;

use App\Exceptions\ClaudeCodeException;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

/**
 * The official Claude Code program, installed and signed in on this server by the owner, so their
 * own Claude subscription answers. Flusso only starts it: it never asks for, reads or passes on a
 * Claude login. Its own secrets (APP_KEY, API keys...) are kept from the program in turn.
 *
 * @phpstan-type Result array{structured: array<string, mixed>|null, text: string, model: string, input_tokens: int, output_tokens: int}
 */
class ClaudeCode
{
    /** What the program needs from the environment. Everything else is withheld. */
    private const array PASSED_ENVIRONMENT = [
        'PATH', 'LANG', 'LC_ALL', 'TZ', 'TMPDIR', 'HTTP_PROXY', 'HTTPS_PROXY', 'NO_PROXY', 'http_proxy', 'https_proxy', 'no_proxy',
        'SSL_CERT_FILE', 'SSL_CERT_DIR', 'NODE_EXTRA_CA_CERTS',
    ];

    /**
     * Determine if the owner installed the program.
     */
    public function isInstalled(): bool
    {
        return $this->binary() !== null;
    }

    /**
     * Ask one question, with no tools, no project files, no settings and nothing kept on disk.
     *
     * @param  list<array<string, mixed>>  $content  Anthropic content blocks
     * @param  array<string, mixed>|null  $schema
     * @return Result
     *
     * @throws ClaudeCodeException
     */
    public function ask(string $model, ?string $instructions, array $content, ?array $schema, int $timeout): array
    {
        $binary = $this->binary() ?? throw new ClaudeCodeException(ClaudeCodeException::FAILED);
        $directory = $this->home().'/flusso';
        File::ensureDirectoryExists($directory, 0700);

        $result = Process::path($directory)
            ->env($this->environment())
            ->timeout($timeout)
            ->input(json_encode(['type' => 'user', 'message' => ['role' => 'user', 'content' => $content]], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE)."\n")
            ->run([
                $binary, '--print', '--input-format=stream-json', '--output-format=stream-json', '--verbose',
                "--model={$model}",
                '--system-prompt='.($instructions ?? ''),
                '--tools=', '--strict-mcp-config', '--setting-sources=', '--disable-slash-commands', '--no-session-persistence',
                ...($schema === null ? [] : ['--json-schema='.json_encode($schema, JSON_THROW_ON_ERROR)]),
            ]);

        return $this->read($result->output(), $schema !== null);
    }

    /**
     * Read the answer out of the program's event stream.
     *
     * @return Result
     *
     * @throws ClaudeCodeException
     */
    private function read(string $output, bool $structured): array
    {
        $signedOut = false;
        $limitReached = false;

        foreach (explode("\n", $output) as $line) {
            $event = json_decode($line, true);

            if (! is_array($event)) {
                continue;
            }

            // A short throttle by the server is reported the same way, but without a moment when it ends.
            $limitReached = $limitReached
                || (($event['rate_limit_info']['status'] ?? null) === 'rejected' && isset($event['rate_limit_info']['resetsAt']));
            $signedOut = $signedOut || ($event['error'] ?? null) === 'authentication_failed';

            if (($event['type'] ?? null) !== 'result') {
                continue;
            }

            if ($event['is_error'] ?? true) {
                throw new ClaudeCodeException(match (true) {
                    $signedOut, ($event['api_error_status'] ?? null) === 401 => ClaudeCodeException::SIGNED_OUT,
                    $limitReached => ClaudeCodeException::USAGE_LIMIT,
                    in_array($event['api_error_status'] ?? null, [429, 529], true) => ClaudeCodeException::BUSY,
                    default => ClaudeCodeException::FAILED,
                });
            }

            $answer = $event['structured_output'] ?? null;

            if ($structured && ! is_array($answer)) {
                throw new ClaudeCodeException(ClaudeCodeException::FAILED);
            }

            $usage = $event['usage'] ?? [];

            return [
                'structured' => is_array($answer) ? $answer : null,
                'text' => is_array($answer) ? json_encode($answer, JSON_THROW_ON_ERROR) : (string) ($event['result'] ?? ''),
                'model' => (string) (array_key_first($event['modelUsage'] ?? []) ?? ''),
                'input_tokens' => (int) ($usage['input_tokens'] ?? 0) + (int) ($usage['cache_creation_input_tokens'] ?? 0) + (int) ($usage['cache_read_input_tokens'] ?? 0),
                'output_tokens' => (int) ($usage['output_tokens'] ?? 0),
            ];
        }

        throw new ClaudeCodeException($signedOut ? ClaudeCodeException::SIGNED_OUT : ClaudeCodeException::FAILED);
    }

    /**
     * Where the program lives and keeps its own login: on the persistent volume, so both survive an update.
     */
    public function home(): string
    {
        return (string) config('services.claude_code.home');
    }

    /**
     * Get the path of the program, or null when it is not installed.
     */
    private function binary(): ?string
    {
        $binary = $this->home().'/.local/bin/claude';

        return is_executable($binary) ? $binary : null;
    }

    /**
     * Get the environment the program starts with.
     *
     * @return array<string, string|false> false removes a variable
     */
    private function environment(): array
    {
        $inherited = array_map(strval(...), array_keys(getenv() + $_ENV));

        return [
            ...array_fill_keys(array_diff($inherited, self::PASSED_ENVIRONMENT), false),
            'HOME' => $this->home(),
            'DISABLE_AUTOUPDATER' => '1',
            'CLAUDE_CODE_DISABLE_NONESSENTIAL_TRAFFIC' => '1',
            // Otherwise "@/some/path" in the text of a statement attaches that file of this server.
            'CLAUDE_CODE_DISABLE_ATTACHMENTS' => '1',
        ];
    }
}
