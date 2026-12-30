<?php

namespace App\Services\Statements;

/**
 * Reads the text of a PDF statement (as `pdftotext -layout` prints it) line by
 * line: a date, an optional second date, a description and one or two amounts
 * (the transaction, then the running balance), or three when the bank prints 0,00
 * in the empty one of its debit and credit columns.
 *
 * Two things are decided from the whole statement, not line by line: whether the
 * all-numeric dates are day-first or month-first (like the CSV parser does), and,
 * when the header has separate debit and credit columns, the sign of an unsigned
 * amount from the column it sits in. Two layouts need more: Banca Transilvania prints the date only once a day,
 * and Revolut lists the reverted payments, which never moved the balance, in a table without a balance column. An amount that cannot be placed in a column
 * stays positive and the line is flagged so the owner can fix its sign.
 *
 * @phpstan-type Marker array{kind: string, start: int, end: int}
 * @phpstan-type Row array{dates: list<string>, description: string, token: string, value: string|null, currency: string|null, start: int, end: int, markers: list<Marker>|null}
 */
class PdfLineParser
{
    /** A line starting like this is a balance, whatever follows ("Saldo finale al 31 marzo in euro"). */
    private const BALANCE_START = 'saldo|saldi|sold|soldul|opening|closing|riporto|brought forward|carried forward|balance (?:brought|carried)';

    /** A line starting like this may be a shop too (TOTAL ENERGIES): it is a total only when all its words are among these. */
    private const TOTAL_START = 'balance|totale|totali|total|totals';

    private const TOTAL_WORDS = self::BALANCE_START.'|'.self::TOTAL_START.'|brought|carried|forward|final[ei]?|initial|ini[tțţ]ial|contabile|disponibile|available|previous|current|ledger|new|old|attuale'
        .'|movimenti|operazioni|commissioni|transactions|payments|fees|interests?|debits?|credits?|dare|avere|addebiti|accrediti|entrate|uscite|intr[aă]ri|ie[sșş]iri|deposits|withdrawals|money|in|out|rulaj|zi|ziua'
        .'|(?:gen|jan|ian|feb|mar|apr|mag|may|mai|giu|jun|iun|lug|jul|iul|ago|aug|set|sep|ott|oct|nov|noi|dic|dec)\p{L}*'
        .'|conto|corrente|account|cont|periodo|period|data|date|al|alla|a|at|on|of|as|del|della|dal|di|il|in|la|de|from|to|per|the|for|e|and|si|[sșş]i|euro?|ron|lei|usd|gbp|chf|n|nr|no';

    /** Column header words, in English, Italian and Romanian (regex fragments, need the /iu flags). */
    private const DEBIT_WORDS = 'debit|debits|dare|addebiti|addebito|uscite|ie[sșş]iri|withdrawals?|money out|sume retrase';

    private const CREDIT_WORDS = 'credit|credits|avere|accrediti|accredito|entrate|intr[aă]ri|deposits?|money in|sume ad[aă]ugate';

    private const BALANCE_WORDS = 'saldo|balance|sold';

    /** The total of a day, printed by banks that print the date once a day (Banca Transilvania). */
    private const DAY_TOTAL = '/^\s*(?:\S+\s+)?RULAJ (?:ZI|TOTAL)\b/mu';

    /** How far (in characters) an amount may sit from its column header and still count as under it. */
    private const MAX_COLUMN_DRIFT = 8;

    /** How much closer the best column must be than the next one for the choice to be certain. */
    private const MIN_COLUMN_MARGIN = 3;

    /** No line of a real statement is longer; the patterns would take minutes on one of megabytes. */
    private const MAX_LINE_BYTES = 2000;

    /**
     * The movements in the text, or null when no line looks like one.
     */
    public function parse(string $text): ?ParseResult
    {
        $rawLines = array_filter(preg_split('/\R/u', $text) ?: [], fn (string $line) => strlen($line) <= self::MAX_LINE_BYTES);
        $isRevolut = str_contains($text, 'Revolut Bank');
        $isDatedOnceADay = preg_match(self::DAY_TOTAL, $text) === 1;

        $rows = $isDatedOnceADay ? $this->rowsByDay($rawLines, $this->accountCurrency($text)) : $this->rows($rawLines);

        if ($isRevolut) {
            $rows = $this->withoutReverted($rows);
        }

        $order = Normalizer::dateOrder(array_merge(...array_column($rows, 'dates')));
        $lines = [];
        $skipped = 0;

        foreach ($rows as $row) {
            $posted = Normalizer::date($row['dates'][0], $order['dayFirst']);
            [$value, $uncertain] = $this->signedAmount($row);

            if ($posted === null || $value === null) {
                $skipped++;

                continue;
            }

            $lines[] = new ParsedLine($posted, $row['description'], $value, $row['currency'], 'pdf', $uncertain);
        }

        $institution = match (true) {
            $isRevolut => 'Revolut',
            $isDatedOnceADay && stripos($text, 'BANCA TRANSILVANIA') !== false => 'Banca Transilvania',
            default => null,
        };

        return $rows === [] ? null : new ParseResult($lines, 'pdf', $institution, dateOrderAssumed: $order['assumed'], skippedRows: $skipped);
    }

    /**
     * The rows of a statement with a date on every movement.
     *
     * @param  array<int, string>  $rawLines
     * @return list<Row>
     */
    private function rows(array $rawLines): array
    {
        $rows = [];
        $markers = null;
        $booked = $this->bookedCurrency($rawLines);

        foreach ($rawLines as $rawLine) {
            $markers = $this->headerMarkers($rawLine) ?? $markers;
            $row = $this->row(rtrim($rawLine), $markers, $booked);

            if ($row !== null) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    /**
     * The rows of a statement with the date only on the first movement of a day. The lines below a
     * movement, up to its reference, say who was paid and what for, so they join its description.
     *
     * @param  array<int, string>  $rawLines
     * @return list<Row>
     */
    private function rowsByDay(array $rawLines, ?string $currency): array
    {
        $rows = [];
        $markers = null;
        $day = null;
        $isInDetails = false;

        foreach ($rawLines as $rawLine) {
            $line = rtrim($rawLine);
            $markers = $this->headerMarkers($line) ?? $markers;

            if ($line === '' || preg_match(self::DAY_TOTAL, $line) === 1) {
                // After the total of a day come only balances, until the next date.
                $day = $line === '' ? $day : null;
                $isInDetails = false;

                continue;
            }

            if (preg_match('/^\s*('.Normalizer::DATE_PATTERN.')\s/iu', $line, $found) === 1) {
                $day = $found[1];
            } elseif ($day !== null && preg_match('/^\s{'.(strlen($day) + 1).'}/', $line) === 1) {
                $line = $day.substr($line, strlen($day));
            }

            $row = $day === null ? null : $this->row($line, $markers);

            if ($row !== null && ! $this->signedAmount($row)[1]) {
                $rows[] = [...$row, 'currency' => $row['currency'] ?? $currency];
                $isInDetails = true;
            } elseif ($isInDetails && ! str_starts_with(trim($rawLine), 'REF:')) {
                $rows[array_key_last($rows)]['description'] .= ' '.trim($rawLine);
            } else {
                $isInDetails = false;
            }
        }

        // The account number and the bank codes after it say nothing to a reader.
        return array_map(fn (array $row): array => [
            ...$row,
            'description' => rtrim((string) preg_replace('/[;\s]+[A-Z]{2}\d{2}[A-Z]{4}[A-Z\d]{10,}\b.*$/u', '', $row['description']), '; '),
        ], $rows);
    }

    /**
     * The rows that moved the balance: a table without a balance column lists the reverted ones.
     *
     * @param  list<Row>  $rows
     * @return list<Row>
     */
    private function withoutReverted(array $rows): array
    {
        return array_values(array_filter($rows, fn (array $row): bool => $row['markers'] === null || in_array('balance', array_column($row['markers'], 'kind'), true)));
    }

    /**
     * The currency printed next to "Valuta", for a statement that has none on its lines.
     */
    private function accountCurrency(string $text): ?string
    {
        return preg_match('/\bValuta\b.{0,400}?(?<![\p{L}\d])('.Normalizer::CURRENCY_PATTERN.')(?![\p{L}\d])/su', $text, $found) === 1
            ? Normalizer::currency($found[1])
            : null;
    }

    /**
     * The debit, credit and balance column headers of a header line, or null when the
     * line is not a header with both a debit and a credit column. A header has no numbers:
     * "Totale entrate 2.500,00  Totale uscite 645,30" is a summary.
     *
     * @return list<Marker>|null
     */
    private function headerMarkers(string $line): ?array
    {
        if (preg_match('/\d/', $line) === 1) {
            return null;
        }

        $markers = [];

        foreach (['debit' => self::DEBIT_WORDS, 'credit' => self::CREDIT_WORDS, 'balance' => self::BALANCE_WORDS] as $kind => $words) {
            preg_match_all("/(?<!\\p{L})(?:{$words})(?!\\p{L})/iu", $line, $found, PREG_OFFSET_CAPTURE);

            foreach ($found[0] as [$word, $byteOffset]) {
                $start = mb_strlen(substr($line, 0, $byteOffset));
                $markers[] = ['kind' => $kind, 'start' => $start, 'end' => $start + mb_strlen($word)];
            }
        }

        $kinds = array_column($markers, 'kind');

        return in_array('debit', $kinds, true) && in_array('credit', $kinds, true) ? $markers : null;
    }

    /**
     * A dated line with a description and an amount, with where the amount sits in the line.
     *
     * @param  list<Marker>|null  $markers
     * @param  string|null  $booked  the currency of the statement's account, when it can be told
     * @return Row|null
     */
    private function row(string $line, ?array $markers, ?string $booked = null): ?array
    {
        $date = Normalizer::DATE_PATTERN;
        $amount = Normalizer::AMOUNT_PATTERN;

        if (preg_match("/^\\s*({$date})(?:\\s+({$date}))?\\s+(.+)\$/iu", $line, $matches, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }

        $rest = $matches[3][0];
        $restOffset = $matches[3][1];
        $amounts = [];

        while (count($amounts) < 3 && preg_match("/^(.*?)\\s+({$amount})(?:\\s?(".Normalizer::CURRENCY_PATTERN.'))?$/iu', $rest, $found, PREG_OFFSET_CAPTURE) === 1) {
            $value = Normalizer::amount($found[2][0]);

            // A third amount only counts next to a 0,00: otherwise it is part of the description.
            if (count($amounts) === 2 && $value !== '0.00' && $amounts[0]['value'] !== '0.00') {
                break;
            }

            array_unshift($amounts, ['token' => $found[2][0], 'value' => $value, 'offset' => $restOffset + $found[2][1], 'currency' => $this->currencyOf($found[2][0], $found[3][0] ?? '')]);
            $rest = $found[1][0];
        }

        $description = trim((string) preg_replace('/\s+/u', ' ', $rest));

        if ($amounts === [] || preg_match('/\p{L}/u', $description) !== 1 || $this->isSummary($description)) {
            return null;
        }

        // Two currencies on one line are what was paid abroad and what was booked: the booked one
        // counts, which is the statement's own currency, else the last one printed.
        if (count($amounts) === 2 && $amounts[0]['currency'] !== null && $amounts[1]['currency'] !== null && $amounts[0]['currency'] !== $amounts[1]['currency']) {
            $amounts = [$amounts[0]['currency'] === $booked ? $amounts[0] : $amounts[1]];
        }

        // The last of several amounts is the balance, unless the header has no column for it. Of the
        // others the first that is not 0,00 counts: some banks print that in the empty column.
        $hasBalance = count($amounts) === 3 || $markers === null || in_array('balance', array_column($markers, 'kind'), true);
        $movements = count($amounts) > 1 && $hasBalance ? array_slice($amounts, 0, -1) : $amounts;
        $movement = array_find($movements, fn (array $printed) => $printed['value'] !== '0.00') ?? $movements[0];

        $start = mb_strlen(substr($line, 0, $movement['offset']));

        return [
            'dates' => array_filter([$matches[1][0], $matches[2][0]], fn (string $value) => $value !== ''),
            'description' => $description,
            'token' => $movement['token'],
            'value' => $movement['value'],
            'currency' => $movement['currency'],
            'start' => $start,
            'end' => $start + mb_strlen($movement['token']),
            'markers' => $markers,
        ];
    }

    /**
     * The currency printed on the most dated lines, or null when none or several come first: a line
     * paid abroad also shows the booked amount, so the account's own currency is on every line.
     *
     * @param  array<int, string>  $lines
     */
    private function bookedCurrency(array $lines): ?string
    {
        $counts = [];

        foreach ($lines as $line) {
            if (preg_match('/^\s*(?:'.Normalizer::DATE_PATTERN.')/iu', $line) !== 1) {
                continue;
            }

            preg_match_all('/('.Normalizer::AMOUNT_PATTERN.')(?:\s?('.Normalizer::CURRENCY_PATTERN.')(?!\p{L}))?/iu', $line, $found, PREG_SET_ORDER);

            foreach (array_unique(array_filter(array_map(fn (array $match) => $this->currencyOf($match[1], $match[2] ?? ''), $found))) as $currency) {
                $counts[$currency] = ($counts[$currency] ?? 0) + 1;
            }
        }

        if ($counts === []) {
            return null;
        }

        $top = array_keys($counts, max($counts), true);

        return count($top) === 1 ? (string) $top[0] : null;
    }

    /**
     * Whether the description is that of a balance or total line ("Saldo iniziale al 01/03"), and
     * not a payment to somebody whose name starts like one ("TOTAL ENERGIES ROMA").
     */
    private function isSummary(string $description): bool
    {
        return preg_match('/^(?:'.self::BALANCE_START.')(?!\p{L})/iu', $description) === 1
            || (preg_match('/^(?:'.self::TOTAL_START.')(?!\p{L})/iu', $description) === 1
                && preg_match('/^(?:(?:'.self::TOTAL_WORDS.')(?!\p{L})|[^\p{L}])+$/iu', $description) === 1);
    }

    /**
     * The currency printed with an amount (a code or symbol after it, or a symbol in front), or null.
     */
    private function currencyOf(string $token, string $suffix): ?string
    {
        $code = mb_strtoupper($suffix);

        if ($code === '' && preg_match('/[€$£]/u', $token, $symbol) === 1) {
            $code = $symbol[0];
        }

        return $code === '' ? null : Normalizer::currency($code);
    }

    /**
     * The signed amount of a row and whether its sign is a guess. An amount that
     * carries its own sign is taken as printed; an unsigned one in a debit column is
     * money out, in a credit column money in, and anywhere else a guess (flagged).
     *
     * @param  Row  $row
     * @return array{0: string|null, 1: bool}
     */
    private function signedAmount(array $row): array
    {
        $value = $row['value'];

        if ($value === null || $value === '0.00' || $this->hasOwnSign(Normalizer::unifyMinus($row['token']))) {
            return [$value, false];
        }

        // No sign of its own and no debit/credit columns to tell: money in or out is a guess.
        if ($row['markers'] === null) {
            return [$value, true];
        }

        return match ($this->columnOf($row['start'], $row['end'], $row['markers'])) {
            'debit' => ['-'.$value, false],
            'credit' => [$value, false],
            default => [$value, true],
        };
    }

    /**
     * A minus, a plus, brackets or CR/DR in the printed amount.
     */
    private function hasOwnSign(string $token): bool
    {
        return preg_match('/^[^\d]*[-+(]|[-)]\s*$|\b(?:CR|DR)\s*$/iu', $token) === 1;
    }

    /**
     * The kind of the header column the amount sits under (aligned by an edge or the
     * middle), or null when it is not clearly under one debit or credit column.
     *
     * @param  list<Marker>  $markers
     */
    private function columnOf(int $start, int $end, array $markers): ?string
    {
        $drifts = [];

        foreach ($markers as $marker) {
            $drifts[] = [
                'kind' => $marker['kind'],
                'drift' => min(
                    abs($end - $marker['end']),
                    abs($start - $marker['start']),
                    abs(intdiv($start + $end, 2) - intdiv($marker['start'] + $marker['end'], 2)),
                ),
            ];
        }

        usort($drifts, fn (array $a, array $b) => $a['drift'] <=> $b['drift']);

        $best = $drifts[0];
        $next = $drifts[1] ?? null;

        if ($best['drift'] > self::MAX_COLUMN_DRIFT || ($next !== null && $next['drift'] - $best['drift'] < self::MIN_COLUMN_MARGIN)) {
            return null;
        }

        return $best['kind'] === 'balance' ? null : $best['kind'];
    }
}
