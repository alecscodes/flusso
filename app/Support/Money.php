<?php

namespace App\Support;

/**
 * Amounts as whole cents and back, so that sums never drift.
 */
class Money
{
    /**
     * An amount in cents.
     */
    public static function cents(mixed $amount): int
    {
        return (int) round(((float) $amount) * 100);
    }

    /**
     * Cents back to a decimal string, e.g. 1050 -> "10.50".
     */
    public static function decimal(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }
}
