<?php

namespace App\Services\Statements;

/**
 * One transaction read from a statement, before it is stored.
 */
final readonly class ParsedLine
{
    /**
     * Create a new parsed line instance.
     *
     * @param  string  $date  Y-m-d
     * @param  string  $amount  signed, two decimals (negative is money out)
     * @param  string  $parsedBy  revolut, csv, pdf or ai
     * @param  bool  $signUncertain  the sign could not be told (an unsigned amount without a debit/credit column that places it), so it is positive
     */
    public function __construct(
        public string $date,
        public string $description,
        public string $amount,
        public ?string $currency,
        public string $parsedBy,
        public bool $signUncertain = false,
    ) {}

    /**
     * The day and the size of the amount: what stays the same whoever reads the sign.
     */
    public function key(): string
    {
        return $this->date.'|'.ltrim($this->amount, '-');
    }
}
