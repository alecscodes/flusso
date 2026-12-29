<?php

namespace App\Http\Controllers;

use App\Http\Requests\RecurringPaymentRequest;
use App\Models\RecurringPayment;
use App\Services\AccountService;
use App\Services\CategoryService;
use App\Services\RecurringPaymentService;
use App\Services\RecurringSuggestionService;
use App\Support\FlashToast;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class RecurringPaymentController extends Controller
{
    /**
     * Create a new recurring payment controller instance.
     */
    public function __construct(
        private RecurringPaymentService $recurringPaymentService,
        private AccountService $accountService,
        private CategoryService $categoryService,
        private RecurringSuggestionService $suggestionService
    ) {}

    /**
     * Show the planned payments, with the suggestions deferred.
     */
    public function index(Request $request): Response
    {
        $this->authorize('viewAny', RecurringPayment::class);

        $user = $request->user();

        return Inertia::render('RecurringPayments/Index', [
            'recurringPayments' => $this->recurringPaymentService->getRecurringPaymentsForUser($user),
            'accounts' => $this->accountService->getAccountsForUser($user),
            'categories' => $this->categoryService->getCategoriesForUser($user),
            'suggestions' => Inertia::defer(fn () => $this->suggestionService->suggestionsFor($user)),
            'dismissedSuggestions' => $this->suggestionService->dismissedFor($user),
        ]);
    }

    /**
     * Store a planned payment and schedule its payments.
     */
    public function store(RecurringPaymentRequest $request): RedirectResponse
    {
        $this->recurringPaymentService->createRecurringPayment($request->user(), $request->validated());

        FlashToast::success('Planned payment created.');

        return redirect()->back(fallback: route('planned-payments.index'));
    }

    /**
     * Show one planned payment with all its payments and statistics.
     */
    public function show(Request $request, RecurringPayment $recurringPayment): Response
    {
        $this->authorize('view', $recurringPayment);

        $user = $request->user();

        $this->recurringPaymentService->withPriceChanges(new Collection([$recurringPayment]));

        return Inertia::render('RecurringPayments/Show', [
            'recurringPayment' => $recurringPayment
                ->load(['account', 'category', 'payments.account', 'payments.category', 'payments.transaction.account'])
                ->append('status'),
            'statistics' => $this->recurringPaymentService->getStatistics($recurringPayment),
            'accounts' => $this->accountService->getAccountsForUser($user),
            'categories' => $this->categoryService->getCategoriesForUser($user),
        ]);
    }

    /**
     * Update a planned payment and its unpaid payments from today on.
     */
    public function update(RecurringPaymentRequest $request, RecurringPayment $recurringPayment): RedirectResponse
    {
        $this->recurringPaymentService->updateRecurringPayment($recurringPayment, $request->validated());

        FlashToast::success('Planned payment updated.');

        return redirect()->back(fallback: route('planned-payments.index'));
    }

    /**
     * Delete a planned payment and what it still owes.
     */
    public function destroy(RecurringPayment $recurringPayment): RedirectResponse
    {
        $this->authorize('delete', $recurringPayment);

        $this->recurringPaymentService->deleteRecurringPayment($recurringPayment);

        FlashToast::success('Planned payment deleted.');

        return redirect()->route('planned-payments.index');
    }
}
