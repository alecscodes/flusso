<?php

namespace App\Services\Statements;

/**
 * Any bank's CSV: the header row is found by looking for a date column, a
 * description column and either one signed amount column or debit/credit columns
 * (English, Italian and Romanian names, comma or semicolon, any common date format).
 * A file that prints every amount without a sign takes it from a debit/credit
 * indicator column; where there is none the lines are flagged for the owner.
 */
class GenericCsvParser
{
    private const DATE_HEADERS = [
        'data operazione', 'booking date', 'transaction date', 'posting date', 'data contabile',
        'data registrazione', 'completed date', 'date', 'data', 'fecha', 'data valuta', 'value date', 'started date',
        'data tranzactiei', 'data tranzactie', 'data procesarii', 'data inregistrarii',
    ];

    private const DESCRIPTION_HEADERS = [
        'description', 'descrizione', 'descrizione operazione', 'causale', 'details', 'dettagli', 'memo',
        'narrative', 'reference', 'payee', 'beneficiary', 'beneficiario', 'transaction description',
        'merchant', 'name', 'operazione', 'note', 'descriere', 'detalii', 'detalii tranzactie', 'explicatii',
    ];

    private const AMOUNT_HEADERS = ['amount', 'importo', 'value', 'totale', 'betrag', 'montant', 'suma'];

    private const DEBIT_HEADERS = [
        'debit', 'debits', 'debit amount', 'uscite', 'uscita', 'dare', 'importo dare', 'addebito', 'addebiti',
        'withdrawal', 'withdrawals', 'money out', 'paid out', 'iesiri', 'suma debit',
    ];

    private const CREDIT_HEADERS = [
        'credit', 'credits', 'credit amount', 'entrate', 'entrata', 'avere', 'importo avere', 'accredito',
        'accrediti', 'deposit', 'deposits', 'money in', 'paid in', 'intrari', 'suma credit',
    ];

    private const CURRENCY_HEADERS = ['currency', 'valuta', 'divisa', 'ccy', 'moneda'];

    /** Columns that may say which way an unsigned amount goes, the most explicit first. */
    private const DIRECTION_HEADERS = [
        'debit/credit', 'credit/debit', 'debit / credit', 'credit / debit', 'credit debit indicator', 'debit credit indicator',
        'dr/cr', 'cr/dr', 'd/c', 'c/d', 'dare/avere', 'segno', 'sign', 'direction', 'transaction type', 'tipo movimento', 'type', 'tipo', 'tip',
    ];

    private const DEBIT_VALUES = ['debit', 'dbit', 'deb', 'dr', 'db', 'd', '-', 'dare', 'addebito', 'uscita', 'out', 'withdrawal', 'expense', 'iesire'];

    private const CREDIT_VALUES = ['credit', 'crdt', 'cred', 'cr', 'c', '+', 'avere', 'accredito', 'entrata', 'in', 'deposit', 'income', 'intrare'];

    public function parse(string $content): ?ParseResult
    {
        $rows = CsvReader::rows($content, null, CsvReader::MAX_ROWS, $truncated);

        foreach (array_slice($rows, 0, 20, true) as $index => $row) {
            $columns = $this->columns($row);

            if ($columns !== null) {
                $data = array_slice($rows, $index + 1);
                $order = Normalizer::dateOrder(array_map(fn (array $row) => $row[$columns['date']] ?? '', $data));

                return new ParseResult($this->lines($data, $columns, $order['dayFirst']), 'csv', null, $truncated, $order['assumed']);
            }
        }

        return null;
    }

    /**
     * @param  list<string>  $headers
     * @return array{date: int, description: list<int>, amount: int|null, debit: int|null, credit: int|null, currency: int|null, direction: int|null}|null
     */
    private function columns(array $headers): ?array
    {
        $names = array_map(Normalizer::header(...), $headers);

        $date = $this->pick($names, self::DATE_HEADERS);
        $amount = $this->pick($names, self::AMOUNT_HEADERS);
        $debit = $this->pick($names, self::DEBIT_HEADERS);
        $credit = $this->pick($names, self::CREDIT_HEADERS);

        $description = [];

        foreach ($names as $index => $name) {
            if (in_array($name, self::DESCRIPTION_HEADERS, true) && count($description) < 3) {
                $description[] = $index;
            }
        }

        if ($date === null || $description === [] || ($amount === null && $debit === null && $credit === null)) {
            return null;
        }

        return [
            'date' => $date,
            'description' => $description,
            'amount' => $amount,
            'debit' => $debit,
            'credit' => $credit,
            'currency' => $this->pick($names, self::CURRENCY_HEADERS),
            'direction' => $this->pick($names, self::DIRECTION_HEADERS),
        ];
    }

    /**
     * The index of the first wanted header (in order of preference) that is present.
     *
     * @param  list<string>  $names
     * @param  list<string>  $wanted
     */
    private function pick(array $names, array $wanted): ?int
    {
        foreach ($wanted as $candidate) {
            $index = array_search($candidate, $names, true);

            if ($index !== false) {
                return $index;
            }
        }

        return null;
    }

    /**
     * @param  list<list<string>>  $rows
     * @param  array{date: int, description: list<int>, amount: int|null, debit: int|null, credit: int|null, currency: int|null, direction: int|null}  $columns
     * @return list<ParsedLine>
     */
    private function lines(array $rows, array $columns, bool $dayFirst): array
    {
        $lines = [];
        $signed = $columns['amount'] === null || $this->printsSigns($rows, $columns['amount']);

        foreach ($rows as $row) {
            $date = Normalizer::date($row[$columns['date']] ?? '', $dayFirst);
            $amount = $this->amount($row, $columns);

            if ($date === null || $amount === null) {
                continue;
            }

            $uncertain = false;

            if (! $signed && (float) $amount !== 0.0) {
                $direction = $this->direction($columns['direction'] !== null ? ($row[$columns['direction']] ?? '') : '');
                $amount = $direction === 'debit' ? '-'.$amount : $amount;
                $uncertain = $direction === null;
            }

            $parts = [];

            foreach ($columns['description'] as $index) {
                $part = $row[$index] ?? '';

                if ($part !== '' && ! in_array($part, $parts, true)) {
                    $parts[] = $part;
                }
            }

            $currency = $columns['currency'] !== null ? strtoupper($row[$columns['currency']] ?? '') : '';

            $lines[] = new ParsedLine(
                $date,
                mb_substr(implode(' - ', $parts), 0, 500),
                $amount,
                preg_match('/^[A-Z]{3}$/', $currency) === 1 ? $currency : null,
                implode(' | ', $row),
                'csv',
                $uncertain,
            );
        }

        return $lines;
    }

    /**
     * Whether the amount column carries signs: one minus or plus anywhere proves the bank prints them.
     *
     * @param  list<list<string>>  $rows
     */
    private function printsSigns(array $rows, int $column): bool
    {
        foreach ($rows as $row) {
            $value = trim($row[$column] ?? '');
            $amount = Normalizer::amount($value);

            if ($amount !== null && (str_starts_with($amount, '-') || preg_match('/^\+|\bCR$/i', $value) === 1)) {
                return true;
            }
        }

        return false;
    }

    /**
     * What an indicator cell says: 'debit' (money out), 'credit' (money in) or null when it says neither.
     */
    private function direction(string $value): ?string
    {
        $value = Normalizer::header($value);

        return match (true) {
            in_array($value, self::DEBIT_VALUES, true) => 'debit',
            in_array($value, self::CREDIT_VALUES, true) => 'credit',
            default => null,
        };
    }

    /**
     * @param  list<string>  $row
     * @param  array{date: int, description: list<int>, amount: int|null, debit: int|null, credit: int|null, currency: int|null, direction: int|null}  $columns
     */
    private function amount(array $row, array $columns): ?string
    {
        if ($columns['amount'] !== null) {
            return Normalizer::amount($row[$columns['amount']] ?? '');
        }

        $debit = $columns['debit'] !== null ? Normalizer::amount($row[$columns['debit']] ?? '') : null;
        $credit = $columns['credit'] !== null ? Normalizer::amount($row[$columns['credit']] ?? '') : null;

        if ($debit === null && $credit === null) {
            return null;
        }

        $total = abs((float) ($credit ?? 0)) - abs((float) ($debit ?? 0));

        return number_format($total, 2, '.', '');
    }
}
