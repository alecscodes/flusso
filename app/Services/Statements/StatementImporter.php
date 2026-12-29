<?php

namespace App\Services\Statements;

use App\Enums\StatementLineStatus;
use App\Enums\TransactionType;
use App\Models\Account;
use App\Models\Category;
use App\Models\Statement;
use App\Models\StatementLine;
use App\Models\User;
use App\Services\CategorySuggestionService;
use App\Services\TransactionService;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Turns chosen statement lines into transactions. A line is only ever imported
 * from `unmatched`, and just before anything is created the matcher runs again,
 * so a line that is already in the app is linked, not duplicated.
 *
 * The whole batch is one DB transaction: a line that cannot be imported is
 * refused with a reason (and creates nothing) while the others go on; an
 * unexpected error rolls the entire batch back. The lines are locked, so a double
 * submit cannot import one line twice. Transactions are created through
 * TransactionService (the ledger keeps the balances), with the amount exactly as
 * printed on the statement, never converted.
 *
 * @phpstan-type ImportResult array{imported: int, already_in_app: int, refused: list<array{line_id: int, reason: string}>, remaining: int}
 */
class StatementImporter
{
    /** The most lines one request turns into transactions or links, so a big statement cannot time out and roll everything back. */
    public const MAX_LINES_PER_IMPORT = 500;

    /**
     * Create a new statement importer instance.
     */
    public function __construct(
        private readonly StatementMatcher $matcher,
        private readonly TransactionService $transactionService,
        private readonly CategorySuggestionService $categorySuggestions,
    ) {}

    /**
     * Import the chosen lines into the account, up to the cap per request.
     *
     * @param  array<int, array{description?: string|null, category_id?: int|null, force?: bool}>  $choices  per line id: the description and category the owner chose, and `force` to import a line that may already be in the app
     * @param  bool  $allUnmatched  also import the unmatched lines of the statement that have no choice (the category then comes from the owner's history), up to the cap per request
     * @return ImportResult
     */
    public function import(User $user, Statement $statement, Account $account, array $choices, bool $allUnmatched = false): array
    {
        return DB::transaction(function () use ($user, $statement, $account, $choices, $allUnmatched) {
            // Refused lines cost nothing and stay open, so only what is taken counts towards the cap:
            // otherwise the same refused lines would fill it every time and hide the rest.
            $lines = StatementLine::query()
                ->where('statement_id', $statement->id)
                ->where('user_id', $user->id)
                ->where(fn ($query) => $query
                    ->whereIn('id', array_keys($choices))
                    ->when($allUnmatched, fn ($query) => $query->orWhere('match_status', StatementLineStatus::Unmatched->value)))
                ->orderBy('posted_on')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            ['matches' => $matches, 'candidates' => $lookAlikes] = $this->matcher->lookUp($statement, $account->id);

            $categoryTypes = $user->categories()->get(['id', 'type'])
                ->mapWithKeys(fn (Category $category) => [$category->id => $category->type->value])
                ->all();

            // Looked up only for the lines about to be imported: a long statement has thousands of open ones.
            $suggest = $this->categorySuggester($user);

            $result = ['imported' => 0, 'already_in_app' => 0, 'refused' => [], 'remaining' => 0];

            foreach ($lines as $position => $line) {
                if ($result['imported'] + $result['already_in_app'] >= self::MAX_LINES_PER_IMPORT) {
                    $result['remaining'] = $lines->count() - $position;

                    break;
                }

                $notOpen = 'Only lines that are not in Flusso can be imported.';

                if ($line->match_status !== StatementLineStatus::Unmatched) {
                    $result['refused'][] = ['line_id' => $line->id, 'reason' => $notOpen];

                    continue;
                }

                // Before looking for it in the app: with the wrong sign it would be linked to the wrong transaction.
                if ($line->sign_uncertain) {
                    $result['refused'][] = ['line_id' => $line->id, 'reason' => 'The sign of this line is uncertain (money in or out): flip it, or confirm it is right, before importing.'];

                    continue;
                }

                if (isset($matches[$line->id]) && ! ($choices[$line->id]['force'] ?? false)) {
                    if ($this->claim($line, StatementLineStatus::Matched, $matches[$line->id])) {
                        $result['already_in_app']++;
                    } else {
                        $result['refused'][] = ['line_id' => $line->id, 'reason' => $notOpen];
                    }

                    continue;
                }

                $type = $this->typeFor($line);
                $choice = $choices[$line->id] ?? [];

                // Transactions of the app fit this line or nearly do: creating another could duplicate one of them.
                $lookAlike = count($lookAlikes[$line->id] ?? []);

                if ($lookAlike > 0 && ! ($choice['force'] ?? false)) {
                    $result['refused'][] = ['line_id' => $line->id, 'reason' => "Matches {$lookAlike} ".($lookAlike === 1 ? 'transaction' : 'transactions').' already in the app: ignore it or import it on its own.'];

                    continue;
                }

                $categoryId = match (true) {
                    array_key_exists('category_id', $choice) => $choice['category_id'],
                    $allUnmatched && $choice === [] => $suggest($line),
                    default => null,
                };

                if ($type === null) {
                    $result['refused'][] = ['line_id' => $line->id, 'reason' => 'A line of 0.00 is not a transaction.'];

                    continue;
                }

                $reason = $this->refusal($line, $account, $type, $categoryId, $categoryTypes);

                if ($reason !== null) {
                    $result['refused'][] = ['line_id' => $line->id, 'reason' => $reason];

                    continue;
                }

                // Claim the line first (a conditional update that only one request can win), so a
                // concurrent import of the same line can never create a second transaction.
                if (! $this->claim($line, StatementLineStatus::Imported, null)) {
                    $result['refused'][] = ['line_id' => $line->id, 'reason' => $notOpen];

                    continue;
                }

                $transaction = $this->transactionService->createTransaction($user, [
                    'account_id' => $account->id,
                    'type' => $type,
                    'amount' => ltrim((string) $line->amount, '-'),
                    'date' => $line->posted_on->toDateString(),
                    'description' => filled($choice['description'] ?? null) ? $choice['description'] : $line->description,
                    'category_id' => $categoryId,
                ]);

                StatementLine::query()->whereKey($line->id)->update(['matched_transaction_id' => $transaction->id]);
                $result['imported']++;
            }

            return $result;
        });
    }

    /**
     * The category the owner's history points to for each line (by line id), for the lines that have one.
     *
     * @param  iterable<StatementLine>  $lines
     * @return array<int, int>
     */
    public function suggestCategories(User $user, iterable $lines): array
    {
        $suggest = $this->categorySuggester($user);
        $suggested = [];

        foreach ($lines as $line) {
            $categoryId = $suggest($line);

            if ($categoryId !== null) {
                $suggested[$line->id] = $categoryId;
            }
        }

        return $suggested;
    }

    /**
     * A lookup of the category the owner's history points to for a line, which remembers its answers.
     *
     * @return Closure(StatementLine): (int|null)
     */
    private function categorySuggester(User $user): Closure
    {
        $history = [];
        $remembered = [];

        return function (StatementLine $line) use ($user, &$history, &$remembered): ?int {
            $type = $this->typeFor($line);

            if ($type === null) {
                return null;
            }

            // The same description gets the same answer: look it up once per request.
            $key = $type->value.'|'.Str::lower(trim((string) preg_replace('/\s+/u', ' ', $line->description)));

            if (! array_key_exists($key, $remembered)) {
                $history[$type->value] ??= $this->categorySuggestions->history($user, $type);
                $remembered[$key] = $this->categorySuggestions->fromHistory($history[$type->value], $line->description);
            }

            return $remembered[$key]['category_id'] ?? null;
        };
    }

    /**
     * Take an unmatched line out of the pool: only the request whose update changes the row gets it.
     */
    private function claim(StatementLine $line, StatementLineStatus $to, ?int $transactionId): bool
    {
        return StatementLine::query()
            ->whereKey($line->id)
            ->where('match_status', StatementLineStatus::Unmatched->value)
            ->update(['match_status' => $to->value, 'matched_transaction_id' => $transactionId]) === 1;
    }

    /**
     * Why the line cannot be imported into the account, or null when it can.
     *
     * @param  array<int, string>  $categoryTypes  the owner's categories: type by id
     */
    private function refusal(StatementLine $line, Account $account, TransactionType $type, ?int $categoryId, array $categoryTypes): ?string
    {
        if ($line->currency !== null && strtoupper($line->currency) !== strtoupper($account->currency)) {
            return "The line is in {$line->currency} but the account is in {$account->currency}; nothing is converted.";
        }

        if ($categoryId !== null && ! isset($categoryTypes[$categoryId])) {
            return 'That category is not available.';
        }

        if ($categoryId !== null && $categoryTypes[$categoryId] !== $type->value) {
            return "The category does not fit an {$type->value}.";
        }

        return null;
    }

    /**
     * Money out is an expense and money in an income; zero is neither.
     */
    private function typeFor(StatementLine $line): ?TransactionType
    {
        return match (Normalizer::cents($line->amount) <=> 0) {
            -1 => TransactionType::Expense,
            1 => TransactionType::Income,
            default => null,
        };
    }
}
