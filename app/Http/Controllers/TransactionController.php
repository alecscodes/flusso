<?php

namespace App\Http\Controllers;

use App\Enums\AiFeature;
use App\Enums\TransactionType;
use App\Http\Requests\TransactionRequest;
use App\Models\Transaction;
use App\Models\TransactionFile;
use App\Services\AccountService;
use App\Services\Ai\AiManager;
use App\Services\CategoryService;
use App\Services\CurrencyService;
use App\Services\TransactionService;
use App\Support\FlashToast;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class TransactionController extends Controller
{
    /**
     * Create a new transaction controller instance.
     */
    public function __construct(
        private TransactionService $transactionService,
        private AccountService $accountService,
        private CategoryService $categoryService,
        private CurrencyService $currencyService,
    ) {}

    /**
     * Show the transactions that match the filters, newest first.
     */
    public function index(Request $request, AiManager $ai): Response
    {
        $this->authorize('viewAny', Transaction::class);

        $user = $request->user();

        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'account_id' => ['nullable', 'integer'],
            'category_id' => ['nullable', 'integer'],
            'type' => ['nullable', Rule::enum(TransactionType::class)],
            'date_start' => ['nullable', 'date_format:Y-m-d'],
            'date_end' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_start'],
        ]);

        $transactions = $user->transactions()
            ->filter($filters)
            ->with(['account', 'category', 'toAccount', 'files', 'counterparty'])
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->paginate(50)
            ->withQueryString();
        $this->redirectPastLastPage($transactions);

        $hasDateFilters = $request->filled('date_start') || $request->filled('date_end');

        return Inertia::render('Transactions/Index', [
            'transactions' => $transactions,
            'accounts' => $this->accountService->getAccountsForUser($user),
            'categories' => $this->categoryService->getCategoriesForUser($user),
            'categorySpending' => $hasDateFilters
                ? $this->transactionService->getCategorySpendingForPeriod(
                    $user,
                    $request->date('date_start'),
                    $request->date('date_end'),
                    limit: 100,
                    filters: $filters,
                )
                : [],
            'hasDateFilters' => $hasDateFilters,
            'uncategorizedCount' => $user->transactions()->uncategorized()->count(),
            'primaryCurrency' => $this->currencyService->getPrimaryCurrency($user),
            'receiptScanEnabled' => $ai->isEnabled(AiFeature::Receipts),
        ]);
    }

    /**
     * Book a new transaction.
     */
    public function store(TransactionRequest $request): RedirectResponse
    {
        $this->transactionService->createTransaction($request->user(), $request->validated());

        FlashToast::success('Transaction created.');

        return redirect()->back(fallback: route('transactions.index'));
    }

    /**
     * Replace the data of a transaction.
     */
    public function update(TransactionRequest $request, Transaction $transaction): RedirectResponse
    {
        $this->transactionService->updateTransaction($transaction, $request->validated());

        FlashToast::success('Transaction updated.');

        return redirect()->back(fallback: route('transactions.index'));
    }

    /**
     * Delete a transaction.
     */
    public function destroy(Transaction $transaction): RedirectResponse
    {
        $this->authorize('delete', $transaction);

        $this->transactionService->deleteTransaction($transaction);

        FlashToast::success('Transaction deleted.');

        return redirect()->back(fallback: route('transactions.index'));
    }

    /**
     * Download a file attached to a transaction.
     */
    public function downloadFile(Transaction $transaction, TransactionFile $file): BinaryFileResponse
    {
        $this->authorize('view', $transaction);

        abort_if(! Storage::disk('local')->exists($file->path), 404);

        return response()->download(
            Storage::disk('local')->path($file->path),
            $file->original_filename
        );
    }
}
