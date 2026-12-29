<?php

namespace App\Services\Statements;

use Illuminate\Support\Str;

/**
 * Turns the dates and amounts found in statements (any bank, Italian, Romanian
 * or English) into 'Y-m-d' and signed '-1234.56' strings, or null when unsure.
 */
final class Normalizer
{
    /** A date as printed in a statement line (regex fragment, needs the /u flag). */
    public const DATE_PATTERN = '\d{4}-\d{2}-\d{2}|\d{1,2}[\/.\-]\d{1,2}[\/.\-](?:\d{4}|\d{2})|\d{1,2}[ \-]\p{L}{3,9}\.?[ \-](?:\d{4}|\d{2})|\p{L}{3,9}\.? \d{1,2}, \d{4}';

    /**
     * An amount with two decimals: 1.234,56, 1,234.56 or 1 234,56 (regex fragment, needs the /u and /i flags).
     * A plain space groups thousands only where a column gap comes before the amount: "COOP 12 345,00" is 345,00.
     */
    public const AMOUNT_PATTERN = '[-+\x{2212}\x{2013}\x{2014}\x{FE63}\x{FF0D}]?\(?[€$£]?\s?(?:\d{1,3}(?:[.,\'\x{00A0}\x{202F}]\d{3})+|(?<=\s{2}|\s{2}\S|\s{2}\S.)\d{1,3}(?: \d{3})+|\d+)[.,]\d{2}\)?(?:[-\x{2212}\x{2013}\x{2014}\x{FE63}\x{FF0D}]|\s?(?:CR|DR)\b)?';

    /** Characters PDFs and spreadsheets print for a minus: U+2212, en dash, em dash, small hyphen-minus, fullwidth hyphen-minus. */
    private const MINUS_CHARACTERS = ["\u{2212}", "\u{2013}", "\u{2014}", "\u{FE63}", "\u{FF0D}"];

    private const MONTHS = [
        'gen' => 1, 'jan' => 1, 'feb' => 2, 'mar' => 3, 'apr' => 4, 'mag' => 5, 'may' => 5,
        'giu' => 6, 'jun' => 6, 'lug' => 7, 'jul' => 7, 'ago' => 8, 'aug' => 8,
        'set' => 9, 'sep' => 9, 'ott' => 10, 'oct' => 10, 'nov' => 11, 'dic' => 12, 'dec' => 12,
        'ian' => 1, 'mai' => 5, 'iun' => 6, 'iul' => 7, 'noi' => 11,
    ];

    /**
     * A signed amount with two decimals ("-1234.56"), from 1.234,56 / 1,234.56 /
     * (12.50) / 12,50- / 12.50 DR and similar. Null when it is not a number, or has more
     * than the ten digits a transaction may have. `$dotDecimal` says that a lone dot is
     * always the decimal one, so that 1.234 is not read as thousands.
     */
    public static function amount(string $value, bool $dotDecimal = false): ?string
    {
        $value = trim(str_replace(["\u{00A0}", "\u{2009}", "\u{202F}"], ' ', self::unifyMinus($value)));
        $negative = false;

        if (preg_match('/^\((.*)\)$/u', $value, $matches) === 1) {
            $negative = true;
            $value = $matches[1];
        }

        if (preg_match('/\s*(DR|CR)$/i', $value, $matches) === 1) {
            $negative = $negative || strtoupper($matches[1]) === 'DR';
            $value = substr($value, 0, -strlen($matches[0]));
        }

        $value = (string) preg_replace('/[^\d.,\'\s+-]/u', '', $value);

        if (str_contains($value, '-')) {
            $negative = true;
        }

        $value = str_replace(['-', '+', ' ', "'"], '', $value);

        if ($value === '' || preg_match('/^\d[\d.,]*$/', $value) !== 1) {
            return null;
        }

        if (! $dotDecimal || str_contains($value, ',')) {
            $value = self::withDotDecimal($value);
        }

        if (preg_match('/^(\d{1,10})(?:\.(\d+))?$/', $value, $matches) !== 1) {
            return null;
        }

        // Rounded on the third decimal, in whole numbers.
        $cents = intdiv((int) ($matches[1].str_pad(substr($matches[2] ?? '', 0, 3), 3, '0')) + 5, 10);

        return self::fromCents($negative ? -$cents : $cents);
    }

    /**
     * The whole cents of an amount with two decimals ("-1234.56" is -123456).
     */
    public static function cents(string $amount): int
    {
        return (int) str_replace('.', '', $amount);
    }

    /**
     * The amount with two decimals of a number of cents (-123456 is "-1234.56").
     */
    public static function fromCents(int $cents): string
    {
        return ($cents < 0 ? '-' : '').sprintf('%d.%02d', intdiv(abs($cents), 100), abs($cents) % 100);
    }

    /**
     * The ISO code of a printed currency ("lei", "€", "eur"), or null when it is none.
     */
    public static function currency(string $value): ?string
    {
        $code = mb_strtoupper(trim($value));
        $code = ['€' => 'EUR', '$' => 'USD', '£' => 'GBP', 'LEI' => 'RON', 'EURO' => 'EUR'][$code] ?? $code;

        return preg_match('/^[A-Z]{3}$/', $code) === 1 ? $code : null;
    }

    /**
     * Every kind of minus sign turned into a plain "-", before anything else is stripped from a number.
     */
    public static function unifyMinus(string $value): string
    {
        return str_replace(self::MINUS_CHARACTERS, '-', $value);
    }

    /**
     * A 'Y-m-d' date, or null. Day-first ("03/04/2024" is 3 April) unless told otherwise.
     */
    public static function date(string $value, bool $dayFirst = true): ?string
    {
        $value = trim($value);

        if (preg_match('/^(\d{4})[-\/](\d{1,2})[-\/](\d{1,2})(?:[T\s].*)?$/', $value, $m) === 1) {
            return self::buildDate((int) $m[1], (int) $m[2], (int) $m[3]);
        }

        if (preg_match('/^(\d{1,2})[\/.\-](\d{1,2})[\/.\-](\d{4}|\d{2})(?:[T\s,].*)?$/', $value, $m) === 1) {
            return $dayFirst
                ? self::buildDate((int) $m[3], (int) $m[2], (int) $m[1])
                : self::buildDate((int) $m[3], (int) $m[1], (int) $m[2]);
        }

        if (preg_match('/^(\d{1,2})[\s.\-\/]+(\p{L}{3,12})\.?,?[\s.\-\/]+(\d{4}|\d{2})(?:\D.*)?$/u', $value, $m) === 1) {
            $month = self::monthNumber($m[2]);

            return $month === null ? null : self::buildDate((int) $m[3], $month, (int) $m[1]);
        }

        if (preg_match('/^(\p{L}{3,12})\.?\s+(\d{1,2}),?\s+(\d{4})(?:\D.*)?$/u', $value, $m) === 1) {
            $month = self::monthNumber($m[1]);

            return $month === null ? null : self::buildDate((int) $m[3], $month, (int) $m[2]);
        }

        return null;
    }

    /**
     * The order of the all-numeric dates ("03/04/2024") of a whole file: any date
     * with a first number above 12 proves day-first, one with a second number above
     * 12 proves month-first. Without proof it is day-first, and `assumed` says that
     * this was a guess (there were numeric dates, none of them decisive).
     *
     * @param  list<string>  $values
     * @return array{dayFirst: bool, assumed: bool}
     */
    public static function dateOrder(array $values): array
    {
        $numeric = false;
        $monthFirst = false;

        foreach ($values as $value) {
            if (preg_match('/^(\d{1,2})[\/.\-](\d{1,2})[\/.\-]\d{2,4}/', trim($value), $m) !== 1) {
                continue;
            }

            $numeric = true;

            if ((int) $m[1] > 12) {
                return ['dayFirst' => true, 'assumed' => false];
            }

            if ((int) $m[2] > 12) {
                $monthFirst = true;
            }
        }

        return $monthFirst
            ? ['dayFirst' => false, 'assumed' => false]
            : ['dayFirst' => true, 'assumed' => $numeric];
    }

    /**
     * A column header reduced to lowercase ASCII without a "(EUR)" suffix, for matching.
     */
    public static function header(string $value): string
    {
        $value = Str::ascii(mb_strtolower(trim(ltrim($value, "\u{FEFF}"))));
        $value = (string) preg_replace('/\s*\(.*?\)/', '', $value);

        return trim((string) preg_replace('/\s+/', ' ', $value));
    }

    /**
     * The number with a dot for the decimals and nothing between the thousands.
     */
    private static function withDotDecimal(string $value): string
    {
        $lastComma = strrpos($value, ',');
        $lastDot = strrpos($value, '.');

        if ($lastComma !== false && $lastDot !== false) {
            $decimal = $lastComma > $lastDot ? ',' : '.';
            $thousands = $decimal === ',' ? '.' : ',';

            return str_replace($decimal, '.', str_replace($thousands, '', $value));
        }

        if ($lastComma === false && $lastDot === false) {
            return $value;
        }

        $separator = $lastComma !== false ? ',' : '.';
        $position = (int) strrpos($value, $separator);
        $before = substr($value, 0, $position);
        $after = substr($value, $position + 1);

        // "1.234" or "1.234.567" is thousands; banks always print two decimals.
        $isThousands = substr_count($value, $separator) > 1
            || (strlen($after) === 3 && strlen($before) >= 1 && strlen($before) <= 3 && $before !== '0');

        return $isThousands ? str_replace($separator, '', $value) : $before.'.'.$after;
    }

    /**
     * The month of an English, Italian or Romanian name, full or shortened.
     */
    private static function monthNumber(string $name): ?int
    {
        return self::MONTHS[Str::ascii(mb_strtolower(mb_substr($name, 0, 3)))] ?? null;
    }

    /**
     * The 'Y-m-d' date of its parts (24 is 2024), or null when there is no such day.
     */
    private static function buildDate(int $year, int $month, int $day): ?string
    {
        if ($year < 100) {
            $year += 2000;
        }

        if ($year < 1990 || $year > 2100 || ! checkdate($month, $day, $year)) {
            return null;
        }

        return sprintf('%04d-%02d-%02d', $year, $month, $day);
    }
}
