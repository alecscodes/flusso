<?php

namespace App\Services\Statements;

/**
 * Revolut's account statement export: Type, Product, Started Date, Completed Date,
 * Description, Amount, Fee, Currency, State, Balance. Only completed rows count,
 * and a fee becomes a line of its own because the amount excludes it.
 */
class RevolutCsvParser
{
    /**
     * The completed rows of the export, or null when the file is not one.
     */
    public function parse(string $content): ?ParseResult
    {
        $rows = CsvReader::rows($content, $truncated);

        foreach (array_slice($rows, 0, 5, true) as $index => $row) {
            $columns = $this->columns($row);

            if ($columns !== null) {
                return $this->read(array_slice($rows, $index + 1), $columns, $truncated);
            }
        }

        return null;
    }

    /**
     * The index of every column by its header, or null when a Revolut one is missing.
     *
     * @param  list<string>  $headers
     * @return array<string, int>|null
     */
    private function columns(array $headers): ?array
    {
        $columns = [];

        foreach ($headers as $index => $header) {
            $columns[Normalizer::header($header)] ??= $index;
        }

        foreach (['started date', 'completed date', 'description', 'amount'] as $required) {
            if (! isset($columns[$required])) {
                return null;
            }
        }

        return $columns;
    }

    /**
     * The lines of the rows under the header. Revolut writes ISO dates, but a spreadsheet
     * that saved the file again may have changed them, so their order is worked out too.
     *
     * @param  list<list<string>>  $rows
     * @param  array<string, int>  $columns
     */
    private function read(array $rows, array $columns, bool $truncated): ParseResult
    {
        $date = fn (array $row): string => ($row[$columns['completed date']] ?? '') !== '' ? $row[$columns['completed date']] : ($row[$columns['started date']] ?? '');
        $order = Normalizer::dateOrder(array_map($date, $rows));
        $lines = [];
        $skipped = 0;

        foreach ($rows as $row) {
            $cell = fn (string $name): string => isset($columns[$name]) ? ($row[$columns[$name]] ?? '') : '';

            $state = strtoupper($cell('state'));

            if ($state !== '' && $state !== 'COMPLETED') {
                continue;
            }

            $postedOn = Normalizer::date($date($row), $order['dayFirst']);
            $amount = Normalizer::amount($cell('amount'), dotDecimal: true);

            if ($postedOn === null || $amount === null) {
                $skipped += $postedOn !== null || $amount !== null ? 1 : 0;

                continue;
            }

            $currency = strtoupper($cell('currency'));
            $currency = preg_match('/^[A-Z]{3}$/', $currency) === 1 ? $currency : null;
            $description = $cell('description');

            $lines[] = new ParsedLine($postedOn, $description, $amount, $currency, 'revolut');

            $fee = Normalizer::amount($cell('fee'), dotDecimal: true);

            if ($fee !== null && $fee !== '0.00') {
                $lines[] = new ParsedLine($postedOn, 'Fee: '.$description, '-'.ltrim($fee, '-'), $currency, 'revolut');
            }
        }

        return new ParseResult($lines, 'revolut', 'Revolut', $truncated, $order['assumed'], skippedRows: $skipped);
    }
}
