<?php

namespace App\Http\Controllers;

use App\Enums\AiFeature;
use App\Enums\TransactionType;
use App\Http\Requests\TransactionCategoryRequest;
use App\Models\Transaction;
use App\Services\Ai\AiManager;
use App\Services\CategoryService;
use App\Services\CategorySuggestionService;
use App\Services\TransactionService;
use App\Support\FlashToast;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Lists transactions without a category next to a suggestion for each. Applying a
 * suggestion only sets the category, through the normal update path.
 */
class TransactionCleanupController extends Controller
{
    /** The most transactions "apply all" changes in one go. */
    private const APPLY_ALL_LIMIT = 200;

    public function __construct(
        private TransactionService $transactionService,
        private CategoryService $categoryService,
        private CategorySuggestionService $suggestionService,
        private AiManager $ai,
    ) {}

    public function index(Request $request): Response
    {
        $this->authorize('viewAny', Transaction::class);

        $user = $request->user();

        $histories = [
            TransactionType::Expense->value => $this->suggestionService->history($user, TransactionType::Expense),
            TransactionType::Income->value => $this->suggestionService->history($user, TransactionType::Income),
        ];

        $transactions = $user->transactions()
            ->uncategorized()
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->with('account')
            ->paginate(25)
            ->withQueryString()
            ->through(fn (Transaction $transaction): array => [
                'id' => $transaction->id,
                'type' => $transaction->type->value,
                'amount' => $transaction->amount,
                'currency' => $transaction->currency,
                'description' => $transaction->description,
                'date' => $transaction->date->toDateString(),
                'account' => ['id' => $transaction->account->id, 'name' => $transaction->account->name],
                'suggestion' => $this->suggestionService->fromHistory($histories[$transaction->type->value], $transaction->description),
            ]);

        return Inertia::render('Transactions/Cleanup', [
            'transactions' => $transactions,
            'categories' => $this->categoryService->getCategoriesForUser($user),
            'aiEnabled' => $this->ai->isEnabled(AiFeature::Categorize),
        ]);
    }

    public function apply(TransactionCategoryRequest $request, Transaction $transaction): RedirectResponse
    {
        $this->setCategory($transaction, (int) $request->validated('category_id'));

        FlashToast::success('Category applied.');

        return redirect()->back(fallback: route('cleanup.index'));
    }

    /**
     * Apply every suggestion that comes from the owner's own history (never a model's guess).
     */
    public function applyAll(Request $request): RedirectResponse
    {
        $this->authorize('viewAny', Transaction::class);

        $user = $request->user();
        $applied = 0;

        foreach ([TransactionType::Expense, TransactionType::Income] as $type) {
            $history = $this->suggestionService->history($user, $type);
            $remembered = [];

            // Every row is looked at (newest first), so rows without a suggestion never hide older ones that have one.
            $user->transactions()
                ->uncategorized()
                ->where('type', $type->value)
                ->with('user')
                ->chunkByIdDesc(self::APPLY_ALL_LIMIT, function (Collection $transactions) use ($history, &$remembered, &$applied): bool {
                    foreach ($transactions as $transaction) {
                        $key = 'd:'.$transaction->description;

                        // The same description gets the same answer: look it up once.
                        if (! array_key_exists($key, $remembered)) {
                            $remembered[$key] = $this->suggestionService->fromHistory($history, $transaction->description);
                        }

                        $suggestion = $remembered[$key];

                        if ($suggestion === null) {
                            continue;
                        }

                        $this->setCategory($transaction, $suggestion['category_id']);

                        if (++$applied >= self::APPLY_ALL_LIMIT) {
                            return false;
                        }
                    }

                    return true;
                });

            if ($applied >= self::APPLY_ALL_LIMIT) {
                break;
            }
        }

        $applied > 0
            ? FlashToast::success($applied === 1 ? 'Category applied to 1 transaction.' : "Category applied to {$applied} transactions.")
            : FlashToast::info('Nothing to apply with confidence.');

        return redirect()->back(fallback: route('cleanup.index'));
    }

    private function setCategory(Transaction $transaction, int $categoryId): void
    {
        // The update path reads the owner; load it explicitly (lazy loading is off outside production).
        $transaction->loadMissing('user');

        $this->transactionService->updateTransaction($transaction, [
            'account_id' => $transaction->account_id,
            'type' => $transaction->type,
            'amount' => $transaction->amount,
            'date' => $transaction->date->toDateString(),
            'description' => $transaction->description,
            'category_id' => $categoryId,
        ]);
    }
}
