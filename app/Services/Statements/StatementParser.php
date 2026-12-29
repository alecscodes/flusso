<?php

namespace App\Services\Statements;

/**
 * The deterministic parsers. The model-assisted fallback (AiLineParser) is only for text they
 * could not read, and runs separately because it can take minutes. A statement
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
