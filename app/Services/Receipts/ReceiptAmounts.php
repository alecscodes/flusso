<?php

namespace App\Services\Receipts;

use App\Services\Statements\Normalizer;

/**
 * Model output is untrusted: this turns whatever it wrote for an amount into a
 * positive number with at most two decimals, or into nothing.
 */
class ReceiptAmounts
{
    private const MAX = 9_999_999.99;

    /**
     * The amount a model wrote as a number or as text, or null when it is not a positive amount.
     */
    public static function parse(mixed $value): ?float
    {
        $amount = match (true) {
            is_string($value) => (float) Normalizer::amount($value),
            is_int($value), is_float($value) => round($value, 2),
            default => 0.0,
        };

        return $amount > 0 && $amount <= self::MAX ? $amount : null;
    }
}
