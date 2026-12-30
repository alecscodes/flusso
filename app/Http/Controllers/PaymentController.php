<?php

namespace App\Http\Controllers;

use App\Http\Requests\MarkPaymentPaidRequest;
use App\Http\Requests\PaymentUpdateRequest;
use App\Models\Payment;
use App\Services\AccountService;
use App\Services\CategoryService;
use App\Services\PaymentService;
use App\Support\FlashToast;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class PaymentController extends Controller
{
    /**
     * Create a new payment controller instance.
     */
    public function __construct(
        private PaymentService $paymentService,
        private AccountService $accountService,
        private CategoryService $categoryService,
    ) {}

    /**
     * Show the overdue, current and later payments with their totals.
     */
    public function index(Request $request): Response
    {
        $this->authorize('viewAny', Payment::class);

        $user = $request->user();
        $balances = $this->accountService->getAccountSummary($user);
        $overview = $this->paymentService->getOverview($user, $balances['availableBalance']);

        return Inertia::render('Payments/Index', [
            'overduePayments' => $overview['overdue'],
            'periodPayments' => $overview['period'],
            'laterPayments' => $overview['later'],
            'monthlyTotals' => $overview['monthly_totals'],
            'accounts' => $balances['accounts'],
            'categories' => $this->categoryService->getCategoriesForUser($user),
            'totals' => $overview['totals'],
        ]);
    }

    /**
     * Change one unpaid payment by hand.
     */
    public function update(PaymentUpdateRequest $request, Payment $payment): RedirectResponse
    {
        $this->paymentService->updatePayment($payment, $request->validated());

        FlashToast::success('Payment updated.');

        return redirect()->back();
    }

    /**
     * Delete a payment that runs once, together with its rule.
     */
    public function destroy(Payment $payment): RedirectResponse
    {
        $this->authorize('delete', $payment);

        $this->paymentService->deletePayment($payment);

        FlashToast::success('Payment deleted.');

        return redirect()->route('payments.index');
    }

    /**
     * Mark a payment as not due.
     */
    public function skip(Payment $payment): RedirectResponse
    {
        $this->authorize('update', $payment);

        $this->paymentService->skip($payment);

        FlashToast::success('Payment skipped.');

        return redirect()->back();
    }

    /**
     * Make a skipped payment due again.
     */
    public function unskip(Payment $payment): RedirectResponse
    {
        $this->authorize('update', $payment);

        $this->paymentService->unskip($payment);

        FlashToast::success('Payment restored.');

        return redirect()->back();
    }

    /**
     * Pay a payment by booking its transaction.
     */
    public function markPaid(MarkPaymentPaidRequest $request, Payment $payment): RedirectResponse
    {
        $this->paymentService->markAsPaid($payment, $request->validated());

        FlashToast::success('Payment marked as paid.');

        return redirect()->back();
    }

    /**
     * Undo a paid payment by deleting its transaction.
     */
    public function markUnpaid(Payment $payment): RedirectResponse
    {
        $this->authorize('update', $payment);

        $this->paymentService->markAsUnpaid($payment);

        FlashToast::success('Payment marked as unpaid.');

        return redirect()->back();
    }
}
