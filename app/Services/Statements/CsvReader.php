<?php

namespace App\Services\Statements;

/**
 * Reads bank CSV exports: any text encoding, comma/semicolon/tab/pipe separated.
 */
final class CsvReader
{
    /** At most this many rows, and columns of each, are kept, which bounds memory for a huge export. */
    public const MAX_ROWS = 20000;

    private const MAX_COLUMNS = 100;

    /** A longer line is not a row of a statement: it is read in pieces of this size. */
    private const MAX_LINE_BYTES = 65536;

    /**
     * The file's text as UTF-8 without a byte order mark and with "\n" line ends.
     */
    public static function decode(string $content): string
    {
        $content = ltrim($content, "\u{FEFF}");

        if (! mb_check_encoding($content, 'UTF-8')) {
            $content = mb_convert_encoding($content, 'UTF-8', 'Windows-1252');
        }

        return str_replace(["\r\n", "\r"], "\n", $content);
    }

    /**
     * The separator used most in the first lines of the file.
     */
    private static function detectDelimiter(string $content): string
    {
        // Only the start of the file matters, so a big export is not split into lines just for this.
        $head = substr($content, 0, 8192);
        $lines = array_slice(array_values(array_filter(explode("\n", $head), fn (string $line) => trim($line) !== '')), 0, 5);
        $best = ',';
        $bestCount = 0;

        foreach ([',', ';', "\t", '|'] as $delimiter) {
            $count = 0;

            foreach ($lines as $line) {
                $count += substr_count($line, $delimiter);
            }

            if ($count > $bestCount) {
                $best = $delimiter;
                $bestCount = $count;
            }
        }

        return $best;
    }

    /**
     * The non-empty rows of the file, and in `$truncated` whether it had more of them than the limit.
     *
     * @return list<list<string>> the cells are trimmed
     */
    public static function rows(string $content, ?bool &$truncated = null): array
    {
        $content = self::decode($content);
        $delimiter = self::detectDelimiter($content);
        $handle = fopen('php://temp', 'r+');

        if ($handle === false) {
            return [];
        }

        fwrite($handle, $content);
        rewind($handle);

        // A quote that is never closed would swallow every row after it: then each line is read on its own.
        $hasOpenQuote = substr_count($content, '"') % 2 === 1;
        $next = fn (): array|false => $hasOpenQuote
            ? (($line = fgets($handle, self::MAX_LINE_BYTES)) === false ? false : str_getcsv($line, $delimiter, '"', ''))
            : fgetcsv($handle, self::MAX_LINE_BYTES, $delimiter, '"', '');

        $rows = [];
        $truncated = false;

        while (($row = $next()) !== false) {
            $cells = array_map(fn (?string $cell) => trim((string) $cell), array_slice($row, 0, self::MAX_COLUMNS));

            if (implode('', $cells) === '') {
                continue;
            }

            if (count($rows) >= self::MAX_ROWS) {
                $truncated = true;

                break;
            }

            $rows[] = $cells;
        }

        fclose($handle);

        return $rows;
    }
}
