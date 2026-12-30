<?php

namespace App\Services\Statements;

use App\Support\Money;

/**
 * Any bank's CSV: the header row is found by looking for a date column, a
 * description column and either one signed amount column or debit/credit columns
 * (English, Italian and Romanian names, comma or semicolon, any common date format).
 * A debit/credit indicator column decides the sign of an unsigned amount; where a
 * file prints no signs at all and has no indicator the lines are flagged for the owner.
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

    /**
     * The rows under the first recognisable header, or null when the file has none.
     */
    public function parse(string $content): ?ParseResult
    {
        $rows = CsvReader::rows($content, $truncated);

        foreach (array_slice($rows, 0, 20, true) as $index => $row) {
            $columns = $this->columns($row);

            if ($columns !== null) {
                return $this->read(array_slice($rows, $index + 1), $columns, $truncated);
            }
        }

        return null;
    }

    /**
     * The columns of a header row, or null when it is not one.
     *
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
     * The lines of the rows under the header.
     *
     * @param  list<list<string>>  $rows
     * @param  array{date: int, description: list<int>, amount: int|null, debit: int|null, credit: int|null, currency: int|null, direction: int|null}  $columns
     */
    private function read(array $rows, array $columns, bool $truncated): ParseResult
    {
        $order = Normalizer::dateOrder(array_map(fn (array $row) => $row[$columns['date']] ?? '', $rows));
        $lines = [];
        $skipped = 0;
        $signed = $columns['amount'] !== null && $this->printsSigns($rows, $columns['amount']);

        foreach ($rows as $row) {
            $date = Normalizer::date($row[$columns['date']] ?? '', $order['dayFirst']);
            $amount = $this->amount($row, $columns);

            if ($date === null || $amount === null) {
                $skipped += $date !== null || $amount !== null ? 1 : 0;

                continue;
            }

            $uncertain = false;

            if ($columns['amount'] !== null && Money::cents($amount) > 0) {
                $direction = $this->direction($columns['direction'] !== null ? ($row[$columns['direction']] ?? '') : '');
                $amount = $direction === 'debit' ? '-'.$amount : $amount;
                $uncertain = $direction === null && ! $signed;
            }

            $parts = [];

            foreach ($columns['description'] as $index) {
                $part = $row[$index] ?? '';

                if ($part !== '' && ! in_array($part, $parts, true)) {
                    $parts[] = $part;
                }
            }

            $currency = $columns['currency'] !== null ? Normalizer::currency($row[$columns['currency']] ?? '') : null;

            $lines[] = new ParsedLine(
                $date,
                implode(' - ', $parts),
                $amount,
                $currency,
                'csv',
                $uncertain,
            );
        }

        return new ParseResult($lines, 'csv', null, $truncated, $order['assumed'], skippedRows: $skipped);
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
     * The signed amount of a row: the amount column as printed, or the credit less the debit.
     *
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

        return Money::decimal(Money::cents($credit ?? '0.00') - abs(Money::cents($debit ?? '0.00')));
    }
}
