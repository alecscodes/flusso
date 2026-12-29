<?php

namespace App\Http\Controllers;

use App\Enums\AiFeature;
use App\Enums\StatementLineStatus;
use App\Enums\StatementParseStatus;
use App\Enums\StatementReadOutcome;
use App\Http\Requests\StatementUpdateRequest;
use App\Http\Requests\StatementUploadRequest;
use App\Models\Category;
use App\Models\Statement;
use App\Models\StatementLine;
use App\Models\Transaction;
use App\Models\User;
use App\Services\AccountService;
use App\Services\Ai\AiManager;
use App\Services\Statements\StatementImporter;
use App\Services\Statements\StatementMatcher;
use App\Services\Statements\StatementSearch;
use App\Services\Statements\StatementService;
use App\Support\FlashToast;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class StatementController extends Controller
{
    private const LINES_PER_PAGE = 100;

    private const CANDIDATES_PER_LINE = 3;

    /**
     * Create a new statement controller instance.
     */
    public function __construct(
        private readonly StatementService $statementService,
        private readonly StatementSearch $search,
        private readonly StatementMatcher $matcher,
        private readonly AccountService $accountService,
        private readonly AiManager $ai,
        private readonly StatementImporter $importer,
    ) {}

    /**
     * The vault: every statement, newest period first, and the search over all of them.
     */
    public function index(Request $request): Response
    {
        $this->authorize('viewAny', Statement::class);

        $user = $request->user();

        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:200'],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'institution' => ['nullable', 'string', 'max:120'],
            'account_id' => ['nullable', 'integer'],
            'amount_min' => ['nullable', 'numeric', 'min:0'],
            'amount_max' => ['nullable', 'numeric', 'min:0'],
        ]);

        $statements = $user->statements()
            ->select(['id', 'user_id', 'account_id', 'institution', 'account_label', 'period_start', 'period_end', 'original_filename', 'lines_truncated', 'text_truncated', 'skipped_rows', 'parse_status'])
            ->with('account:id,name')
            ->withCount([
                'lines',
                'lines as matched_lines_count' => fn ($query) => $query->where('match_status', StatementLineStatus::Matched->value),
                'lines as unmatched_lines_count' => fn ($query) => $query->where('match_status', StatementLineStatus::Unmatched->value),
            ])
            ->orderByDesc('period_end')
            ->orderByDesc('created_at')
            ->paginate(25)
            ->withQueryString()
            ->through(fn (Statement $statement) => [
                ...$this->summary($statement),
                'lines_count' => $statement->lines_count,
                'matched_lines_count' => $statement->matched_lines_count,
                'unmatched_lines_count' => $statement->unmatched_lines_count,
            ]);

        $this->redirectPastLastPage($statements);

        return Inertia::render('Statements/Index', [
            'statements' => $statements,
            'search' => $this->search->hasCriteria($filters) ? $this->search->search($user, $filters) : null,
            'filters' => [
                'q' => $filters['q'] ?? '',
                'date_from' => $filters['date_from'] ?? '',
                'date_to' => $filters['date_to'] ?? '',
                'institution' => $filters['institution'] ?? '',
                'account_id' => isset($filters['account_id']) ? (string) $filters['account_id'] : '',
                'amount_min' => isset($filters['amount_min']) ? (string) $filters['amount_min'] : '',
                'amount_max' => isset($filters['amount_max']) ? (string) $filters['amount_max'] : '',
            ],
            'accounts' => $this->accountOptions($user),
            'institutions' => $user->statements()->whereNotNull('institution')->distinct()->orderBy('institution')->pluck('institution'),
            'aiEnabled' => $this->ai->isEnabled(AiFeature::Statements),
            'maxUploadMb' => intdiv(StatementService::MAX_SIZE_KB, 1024),
        ]);
    }

    /**
     * Keep one or more files. A file that is already in the vault is skipped, not duplicated.
     */
    public function store(StatementUploadRequest $request): RedirectResponse
    {
        $user = $request->user();

        /** @var array{institution?: string|null, account_label?: string|null, account_id?: int|string|null, period_start?: string|null, period_end?: string|null} $details */
        $details = $request->safe()->only(['institution', 'account_label', 'account_id', 'period_start', 'period_end']);

        $added = [];
        $duplicates = [];

        foreach (Arr::wrap($request->file('files')) as $file) {
            $result = $this->statementService->store($user, $file, $details);

            if ($result['created']) {
                $added[] = $result['statement'];
            } else {
                $duplicates[] = $result['statement']->original_filename;
            }
        }

        if ($added === []) {
            throw ValidationException::withMessages([
                'files' => count($duplicates) === 1
                    ? 'This file is already in your vault.'
                    : 'These files are already in your vault.',
            ]);
        }

        // One toast is shown per response, so everything worth saying goes in it.
        $message = count($added) === 1 ? 'Statement added to your vault.' : count($added).' statements added to your vault.';

        if (collect($added)->contains(fn (Statement $statement) => $statement->parse_status === StatementParseStatus::PendingAi)) {
            $message .= ' The AI is reading what could not be read directly, which can take a few minutes.';
        }

        if ($duplicates !== []) {
            FlashToast::warning($message.' Skipped, already in your vault: '.implode(', ', $duplicates));
        } else {
            FlashToast::success($message);
        }

        return count($added) === 1 && $duplicates === []
            ? redirect()->route('statements.show', $added[0])
            : redirect()->route('statements.index');
    }

    /**
     * One statement: its lines with their match status, and what to check in the app.
     */
    public function show(Request $request, Statement $statement): Response
    {
        $this->authorize('view', $statement);

        $filter = $request->query('status');
        $status = is_string($filter) ? StatementLineStatus::tryFrom($filter) : null;

        $lines = $statement->lines()
            ->with('matchedTransaction')
            ->when($status !== null, fn ($query) => $query->where('match_status', $status?->value))
            ->orderBy('posted_on')
            ->orderBy('id')
            ->paginate(self::LINES_PER_PAGE)
            ->withQueryString();
        $this->redirectPastLastPage($lines);

        $pageIds = $lines->getCollection()->pluck('id')->all();
        // A statement without an account is checked against the one chosen to import into.
        $chosen = $statement->account_id === null ? (int) $request->query('import_account') : 0;
        $importAccountId = $chosen !== 0 && $request->user()->accounts()->whereKey($chosen)->exists() ? $chosen : null;
        $candidates = $this->matcher->lookUp($statement, $statement->account_id ?? $importAccountId, $pageIds)['candidates'];
        $suggestedCategories = $this->importer->suggestCategories(
            $request->user(),
            $lines->getCollection()->filter(fn (StatementLine $line) => $line->match_status === StatementLineStatus::Unmatched),
        );
        $statement->load('account:id,name,currency');

        // One grouped query for every count the page shows.
        $groups = $statement->lines()
            ->selectRaw('match_status, count(*) as total, sum(case when sign_uncertain = 1 then 1 else 0 end) as uncertain, sum(case when sign_reviewed = 1 then 1 else 0 end) as reviewed')
            ->groupBy('match_status')
            ->toBase()
            ->get()
            ->keyBy('match_status');

        $counts = $groups->map(fn (object $group) => (int) $group->total);
        $openStatuses = [StatementLineStatus::Unmatched->value, StatementLineStatus::Matched->value];

        return Inertia::render('Statements/Show', [
            'statement' => [
                ...$this->summary($statement),
                'account_id' => $statement->account_id,
                'currency' => $statement->account?->currency,
                'parser' => $statement->parser,
                'date_order_assumed' => $statement->date_order_assumed,
                'lines_count' => (int) $counts->sum(),
                'has_text' => filled($statement->extracted_text),
                'counts' => collect(StatementLineStatus::cases())->mapWithKeys(fn (StatementLineStatus $case) => [$case->value => (int) ($counts[$case->value] ?? 0)])->all(),
                'unmatched_totals' => $this->unmatchedTotals($statement),
                'sign_uncertain_count' => (int) $groups->only($openStatuses)->sum(fn (object $group) => (int) $group->uncertain),
                'can_reparse' => (int) $groups->sum(fn (object $group) => (int) $group->reviewed) === 0 && ($counts[StatementLineStatus::Imported->value] ?? 0) + ($counts[StatementLineStatus::Ignored->value] ?? 0) === 0,
            ],
            'lines' => $lines->through(fn (StatementLine $line) => [
                'id' => $line->id,
                'posted_on' => $line->posted_on->toDateString(),
                'amount' => $line->amount,
                'currency' => $line->currency,
                'description' => $line->description,
                'parsed_by' => $line->parsed_by,
                'sign_uncertain' => $line->sign_uncertain,
                'match_status' => $line->match_status->value,
                'matched_transaction' => $line->matchedTransaction ? $this->transactionSummary($line->matchedTransaction) : null,
                'suggested_category_id' => $suggestedCategories[$line->id] ?? null,
            ]),
            'candidates' => (object) collect($candidates)
                ->only($pageIds)
                ->map(fn (array $transactions) => array_map($this->transactionSummary(...), array_slice($transactions, 0, self::CANDIDATES_PER_LINE)))
                ->all(),
            'status' => $status?->value,
            'importAccountId' => $importAccountId,
            'accounts' => $this->accountOptions($request->user()),
            'categories' => $request->user()->categories()->orderBy('name')->get(['id', 'name', 'type'])
                ->map(fn (Category $category) => ['id' => $category->id, 'name' => $category->name, 'type' => $category->type->value])
                ->all(),
        ]);
    }

    /**
     * Change the institution, account or period and match the lines again.
     */
    public function update(StatementUpdateRequest $request, Statement $statement): RedirectResponse
    {
        DB::transaction(function () use ($request, $statement) {
            $statement->update($request->safe()->only(['institution', 'account_label', 'account_id', 'period_start', 'period_end']));

            if ($statement->wasChanged('account_id')) {
                $this->matcher->forget($statement); // what matched was in the other account
            }

            $this->matcher->match($statement->refresh());
        });

        FlashToast::success('Statement updated.');

        return redirect()->back(fallback: route('statements.show', $statement));
    }

    /**
     * Read the file again, for instance after turning AI on.
     */
    public function reparse(Statement $statement): RedirectResponse
    {
        $this->authorize('update', $statement);

        match ($this->statementService->reprocess($statement)) {
            StatementReadOutcome::Replaced => FlashToast::success($statement->parse_status === StatementParseStatus::PendingAi
                ? 'Statement read again. The AI is reading it, which can take a few minutes.'
                : 'Statement read again.'),
            StatementReadOutcome::Kept => FlashToast::warning($statement->parse_status === StatementParseStatus::PendingAi
                ? 'Nothing could be read directly this time, so the lines stay as they were. The AI is trying, which can take a few minutes.'
                : 'Nothing could be read from this file this time, so its lines stay as they were.'),
            StatementReadOutcome::Refused => FlashToast::error('Some lines were already imported, ignored or had their sign checked, so the statement is not read again.'),
            StatementReadOutcome::Failed => FlashToast::error('This file could not be read. It is kept; you can try again.'),
        };

        return redirect()->back(fallback: route('statements.show', $statement));
    }

    /**
     * Delete the statement with its file, lines and search rows.
     */
    public function destroy(Statement $statement): RedirectResponse
    {
        $this->authorize('delete', $statement);

        DB::transaction(fn () => $statement->delete());

        FlashToast::success('Statement deleted.');

        return redirect()->route('statements.index');
    }

    /**
     * Download the original file.
     */
    public function download(Statement $statement): BinaryFileResponse
    {
        $this->authorize('view', $statement);

        abort_if(! Storage::disk('local')->exists($statement->path), 404);

        return response()->download(
            Storage::disk('local')->path($statement->path),
            $statement->original_filename
        );
    }

    /**
     * What "import all unmatched" would add, per currency, so the owner sees the size of the action.
     *
     * @return list<array{currency: string|null, count: int, income: float|int, expense: float|int}>
     */
    private function unmatchedTotals(Statement $statement): array
    {
        $totals = [];

        $rows = $statement->lines()
            ->where('match_status', StatementLineStatus::Unmatched->value)
            ->selectRaw('currency, count(*) as total, sum(case when amount > 0 then cast(round(amount * 100) as integer) else 0 end) as income, sum(case when amount < 0 then cast(round(-amount * 100) as integer) else 0 end) as expense')
            ->groupBy('currency')
            ->orderBy('currency')
            ->toBase()
            ->get();

        foreach ($rows as $row) {
            $totals[] = [
                'currency' => $row->currency !== null ? (string) $row->currency : null,
                'count' => (int) $row->total,
                'income' => (int) $row->income / 100,
                'expense' => (int) $row->expense / 100,
            ];
        }

        return $totals;
    }

    /**
     * The accounts a statement can belong to or be imported into.
     *
     * @return list<array{id: int, name: string, currency: string}>
     */
    private function accountOptions(User $user): array
    {
        $options = [];

        foreach ($this->accountService->getAccountsForUser($user) as $account) {
            $options[] = ['id' => (int) $account->id, 'name' => (string) $account->name, 'currency' => (string) $account->currency];
        }

        return $options;
    }

    /**
     * What both the vault and the page of a statement show of it.
     *
     * @return array<string, mixed>
     */
    private function summary(Statement $statement): array
    {
        return [
            'id' => $statement->id,
            'original_filename' => $statement->original_filename,
            'institution' => $statement->institution,
            'account_label' => $statement->account_label,
            'account_name' => $statement->account?->name,
            'period_start' => $statement->period_start?->toDateString(),
            'period_end' => $statement->period_end?->toDateString(),
            'lines_truncated' => $statement->lines_truncated,
            'text_truncated' => $statement->text_truncated,
            'skipped_rows' => $statement->skipped_rows,
            'parse_status' => $statement->parse_status->value,
        ];
    }

    /**
     * What the page of a statement shows of a transaction that matches or resembles a line.
     *
     * @return array<string, mixed>
     */
    private function transactionSummary(Transaction $transaction): array
    {
        return [
            'id' => $transaction->id,
            'date' => $transaction->date->toDateString(),
            'description' => $transaction->description,
            'amount' => $transaction->amount,
            'type' => $transaction->type->value,
        ];
    }
}
