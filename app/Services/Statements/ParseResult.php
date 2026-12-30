<?php

namespace App\Services\Statements;

/**
 * What a parser found in a statement: the lines and, when it could tell, the bank.
 */
final readonly class ParseResult
{
    /**
     * Create a new parse result instance.
     *
     * @param  list<ParsedLine>  $lines
     * @param  int  $skippedRows  rows with a date or an amount that could not be read
     */
    public function __construct(
        public array $lines,
        public string $parser,
        public ?string $institution = null,
        public bool $truncated = false,
        public bool $dateOrderAssumed = false,
        public bool $partial = false,
        public int $skippedRows = 0,
    ) {}

    /**
     * Whether something is left to settle: no lines, a row that could not be read or a sign that could not be told.
     */
    public function isIncomplete(): bool
    {
        return $this->lines === [] || $this->skippedRows > 0
            || array_any($this->lines, fn (ParsedLine $line): bool => $line->signUncertain);
    }

    /**
     * The earliest line date (Y-m-d).
     */
    public function periodStart(): ?string
    {
        $dates = array_map(fn (ParsedLine $line) => $line->date, $this->lines);

        return $dates === [] ? null : min($dates);
    }

    /**
     * The latest line date (Y-m-d).
     */
    public function periodEnd(): ?string
    {
        $dates = array_map(fn (ParsedLine $line) => $line->date, $this->lines);

        return $dates === [] ? null : max($dates);
    }
}
