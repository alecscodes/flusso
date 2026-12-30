<?php

namespace App\Enums;

/**
 * Where a statement line stands against the transactions in the app.
 */
enum StatementLineStatus: string
{
    case Unmatched = 'unmatched';
    case Matched = 'matched';
    case Imported = 'imported';
    case Ignored = 'ignored';

    /** The statuses of a line the owner has not decided on: neither imported nor ignored. */
    public const array OPEN = [self::Unmatched, self::Matched];
}
