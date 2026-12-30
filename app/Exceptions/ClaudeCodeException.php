<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * A run of the Claude Code program that gave no answer. Never carries its output, which can
 * echo what was sent.
 */
class ClaudeCodeException extends RuntimeException
{
    public const string SIGNED_OUT = 'signed_out';

    public const string USAGE_LIMIT = 'usage_limit';

    public const string BUSY = 'busy';

    public const string FAILED = 'failed';

    /**
     * Create a new claude code exception instance.
     */
    public function __construct(public readonly string $reason)
    {
        parent::__construct('Claude Code gave no answer.');
    }
}
