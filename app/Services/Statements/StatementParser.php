<?php

namespace App\Services\Statements;

/**
 * Deterministic parsers first; the model-assisted fallback only for text they
 * could not read, and run separately because it can take minutes. A statement
 * with no readable lines is still kept, just without lines.
 */
class StatementParser
{
    public const MAX_LINES = 20000;

    /**
     * Create a new statement parser instance.
     */
    public function __construct(
        private readonly RevolutCsvParser $revolut,
        private readonly GenericCsvParser $genericCsv,
        private readonly PdfLineParser $pdf,
        private readonly AiLineParser $ai,
    ) {}

    /**
     * The result of the deterministic parsers: parser 'none' without lines when none could read the text.
     */
    public function parse(string $text, bool $isCsv): ParseResult
    {
        $result = $isCsv
            ? $this->revolut->parse($text) ?? $this->genericCsv->parse($text)
            : $this->pdf->parse($text);

        return $result === null || $result->lines === []
            ? new ParseResult([], 'none', skippedRows: $result->skippedRows ?? 0)
            : $this->capped($result);
    }

    /**
     * Whether the model may be asked to read what the deterministic parsers cannot.
     */
    public function canUseAi(): bool
    {
        return $this->ai->isAvailable();
    }

    /**
     * Ask the model to read text the deterministic parsers could not. Null when it found nothing usable.
     */
    public function parseWithAi(string $text): ?ParseResult
    {
        $result = $this->ai->parse($text);

        return $result !== null ? $this->capped($result) : null;
    }

    /**
     * The result with at most the lines a statement may have, flagged when some were cut.
     */
    private function capped(ParseResult $result): ParseResult
    {
        if (count($result->lines) <= self::MAX_LINES) {
            return $result;
        }

        return new ParseResult(array_slice($result->lines, 0, self::MAX_LINES), $result->parser, $result->institution, true, $result->dateOrderAssumed, $result->partial, $result->skippedRows);
    }
}
