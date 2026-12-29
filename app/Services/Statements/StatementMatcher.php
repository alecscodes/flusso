<?php

namespace App\Services\Statements;

use App\Enums\StatementLineStatus;
use App\Enums\TransactionType;
use App\Models\Account;
use App\Models\Statement;
use App\Models\StatementLine;
use App\Models\Transaction;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Approximate matching of statement lines against the transactions of the
 * statement's account (it never writes to transactions). A line matches a
 * transaction with the same absolute amount, to the cent, within three days.
 * When several fit, the sign, a similar description and the exact date break the
 * tie; if that still leaves more than one the line stays unmatched and the owner
 * sees the candidates. A transaction of the amount rounded up to a whole unit is a
 * candidate too, never a match. A transaction matches at most one line.
 *
 * A transfer is one row that touches both of its accounts: it counts as money out
 * of its source and as `to_amount` into its destination.
 *
 * @phpstan-type Entry array{transaction: Transaction, days: int, score: int}
 */
class StatementMatcher
{
    public const DAY_WINDOW = 3;

    /**
     * Match the statement's open lines (unmatched or matched; imported and
     * ignored ones are left alone) and store the result. Without an account there is nothing to
     * compare with: lines recognised while importing into a chosen account stay as they are.
     */
    public function match(Statement $statement): void
    {
        if ($statement->account_id === null) {
            return;
        }

        DB::transaction(function () use ($statement) {
            $analysis = $this->analyze($statement, $statement->account_id);

            foreach ($analysis['lines'] as $line) {
                $transactionId = $analysis['matches'][$line->id] ?? null;

                $line->update([
                    'match_status' => $transactionId !== null ? StatementLineStatus::Matched : StatementLineStatus::Unmatched,
                    'matched_transaction_id' => $transactionId,
                ]);
            }
        });
    }

    /**
     * Open the matched lines again. Imported and ignored lines keep the owner's decision.
     */
    public function forget(Statement $statement): void
    {
        $statement->lines()
            ->where('match_status', StatementLineStatus::Matched->value)
            ->update(['match_status' => StatementLineStatus::Unmatched->value, 'matched_transaction_id' => null]);
    }

    /**
     * What the open lines have in the account right now (the statement's own, or the one chosen to
     * import into): the transaction each line matches, and for each unmatched line its look-alikes,
     * the transactions that nearly fit and are not matched by another line of the statement. Nothing is written.
     *
     * @param  list<int>|null  $lineIds  only these lines (the page being shown), or all of them
     * @return array{matches: array<int, int>, candidates: array<int, list<Transaction>>} keyed by statement line id
     */
    public function lookUp(Statement $statement, ?int $accountId, ?array $lineIds = null): array
    {
        $analysis = $this->analyze($statement, $accountId, $lineIds);

        $alreadyMatched = $statement->lines()
            ->whereNotNull('matched_transaction_id')
            ->pluck('matched_transaction_id')
            ->flip()
            ->all();

        $candidates = [];

        foreach ($analysis['lines'] as $line) {
            if ($line->match_status !== StatementLineStatus::Unmatched) {
                continue;
            }

            $options = array_values(array_filter(
                $analysis['options'][$line->id] ?? [],
                fn (array $entry) => ! isset($alreadyMatched[$entry['transaction']->id]),
            ));

            if ($options !== []) {
                $candidates[$line->id] = array_map(fn (array $entry) => $entry['transaction'], $options);
            }
        }

        return ['matches' => $analysis['matches'], 'candidates' => $candidates];
    }

    /**
     * Compare the statement's open lines with the transactions of the account.
     *
     * @param  list<int>|null  $onlyLineIds  analyse only these open lines
     * @return array{lines: Collection<int, StatementLine>, matches: array<int, int>, options: array<int, list<Entry>>}
     */
    private function analyze(Statement $statement, ?int $accountId, ?array $onlyLineIds = null): array
    {
        $open = [StatementLineStatus::Unmatched->value, StatementLineStatus::Matched->value];

        $lines = $statement->lines()
            ->whereIn('match_status', $open)
            ->when($onlyLineIds !== null, fn ($query) => $query->whereIn('id', $onlyLineIds))
            ->orderBy('posted_on')
            ->orderBy('id')
            ->get();

        if ($accountId === null || $lines->isEmpty()) {
            return ['lines' => $lines, 'matches' => [], 'options' => []];
        }

        $dayNumbers = $lines->map(fn (StatementLine $line) => $this->dayNumber($line->posted_on->toDateString()));
        $from = gmdate('Y-m-d', (int) (($dayNumbers->min() - self::DAY_WINDOW) * 86400));
        $to = gmdate('Y-m-d', (int) (($dayNumbers->max() + self::DAY_WINDOW) * 86400));

        // A transaction is matched by at most one line per statement, not across statements (a
        // quarterly statement overlaps the monthly ones): only the transactions of this statement's
        // own imported lines are taken.
        $taken = $statement->lines()
            ->whereNotNull('matched_transaction_id')
            ->whereNotIn('match_status', $open)
            ->pluck('matched_transaction_id')
            ->flip()
            ->all();

        $pool = [];

        $transactions = Transaction::query()
            ->where('user_id', $statement->user_id)
            ->forAccount($accountId)
            ->inPeriod($from, $to)
            ->get();

        foreach ($transactions as $transaction) {
            if (isset($taken[$transaction->id])) {
                continue;
            }

            $pool[$this->signedCents($transaction, $accountId)][] = $transaction;
        }

        $currency = Account::withTrashed()->whereKey($accountId)->value('currency');
        $options = [];
        $claims = [];

        foreach ($lines as $line) {
            // 100 RON is not the 100 EUR of the account.
            if ($line->currency !== null && strtoupper($line->currency) !== strtoupper((string) $currency)) {
                continue;
            }

            // Money out only matches money out (an expense, the source of a transfer), money in only money in.
            $cents = Normalizer::cents($line->amount);
            $roundedUp = intdiv($cents + ($cents < 0 ? -99 : 99), 100) * 100;
            $entries = $this->entries($line, $pool[$cents] ?? []);

            // The owner may have typed 14 for 13.70: worth showing, never a match by itself.
            $options[$line->id] = $roundedUp === $cents ? $entries : [...$entries, ...$this->entries($line, $pool[$roundedUp] ?? [])];
            $chosen = $this->choose($entries);

            // With the wrong sign the line would be linked to the wrong transaction.
            if ($chosen !== null && ! $line->sign_uncertain) {
                $claims[$chosen['transaction']->id][] = ['line' => $line->id, 'days' => $chosen['days'], 'score' => $chosen['score']];
            }
        }

        // One transaction, one line: the closest and most similar claimant wins.
        $matches = [];

        foreach ($claims as $transactionId => $claimants) {
            usort($claimants, fn (array $a, array $b) => [$a['days'], -$a['score'], $a['line']] <=> [$b['days'], -$b['score'], $b['line']]);
            $matches[$claimants[0]['line']] = $transactionId;
        }

        return ['lines' => $lines, 'matches' => $matches, 'options' => $options];
    }

    /**
     * Those of the transactions that are close enough in time to the line, with how close and how similar.
     *
     * @param  list<Transaction>  $transactions
     * @return list<Entry>
     */
    private function entries(StatementLine $line, array $transactions): array
    {
        $lineDay = $this->dayNumber($line->posted_on->toDateString());
        $entries = [];

        foreach ($transactions as $transaction) {
            $days = abs($this->dayNumber($transaction->date->toDateString()) - $lineDay);

            if ($days <= self::DAY_WINDOW) {
                $entries[] = ['transaction' => $transaction, 'days' => $days, 'score' => $this->similarity($line->description, $transaction->description)];
            }
        }

        return $entries;
    }

    /**
     * The one entry a line matches, or null when none or several fit.
     *
     * @param  list<Entry>  $entries
     * @return Entry|null
     */
    private function choose(array $entries): ?array
    {
        if (count($entries) <= 1) {
            return $entries[0] ?? null;
        }

        $set = $this->narrow($entries, fn (array $entry) => $entry['score'] > 0);

        if (count($set) > 1) {
            $set = $this->narrow($set, fn (array $entry) => $entry['days'] === 0);
        }

        return count($set) === 1 ? $set[0] : null;
    }

    /**
     * Only the entries passing the test, unless none does (a preference, never a rule).
     *
     * @param  list<Entry>  $entries
     * @param  callable(Entry): bool  $test
     * @return list<Entry>
     */
    private function narrow(array $entries, callable $test): array
    {
        $kept = array_values(array_filter($entries, $test));

        return $kept === [] ? $entries : $kept;
    }

    /**
     * The effect of a transaction on the account in cents: negative out, positive in.
     */
    private function signedCents(Transaction $transaction, int $accountId): int
    {
        if ($transaction->type === TransactionType::Transfer && $transaction->to_account_id === $accountId && $transaction->account_id !== $accountId) {
            return Normalizer::cents((string) $transaction->to_amount);
        }

        $cents = Normalizer::cents($transaction->amount);

        return $transaction->type === TransactionType::Income ? $cents : -$cents;
    }

    /**
     * The days from 1970 to a 'Y-m-d' date.
     */
    private function dayNumber(string $date): int
    {
        return intdiv((int) strtotime($date.' 00:00:00 UTC'), 86400);
    }

    /**
     * How many meaningful words the two descriptions share (0 when either is empty).
     */
    private function similarity(?string $a, ?string $b): int
    {
        $wordsA = $this->words($a);
        $wordsB = $this->words($b);

        return count(array_intersect($wordsA, $wordsB));
    }

    /**
     * The different words of a description, lowercase ASCII and at least three letters long.
     *
     * @return list<string>
     */
    private function words(?string $text): array
    {
        $words = preg_split('/[^a-z0-9]+/', Str::lower(Str::ascii((string) $text)), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_unique(array_filter($words, fn (string $word) => strlen($word) >= 3)));
    }
}
