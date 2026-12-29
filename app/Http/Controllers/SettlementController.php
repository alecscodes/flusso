<?php

namespace App\Http\Controllers;

use App\Http\Requests\SettleRequest;
use App\Models\TransactionSettlement;
use App\Services\SettlementService;
use App\Support\FlashToast;
use Illuminate\Http\RedirectResponse;

class SettlementController extends Controller
{
    /**
     * Create a new settlement controller instance.
     */
    public function __construct(private SettlementService $settlementService) {}

    /**
     * Settle advances with an income.
     */
    public function store(SettleRequest $request): RedirectResponse
    {
        $user = $request->user();

        $income = $user->transactions()->findOrFail($request->integer('income_id'));

        $this->settlementService->allocate($user, $income, $request->validated('allocations'));

        FlashToast::success('Settled.');

        return redirect()->back(fallback: route('counterparties.index'));
    }

    /**
     * Take back a settlement: both transactions stay and are open again for its amount.
     */
    public function destroy(TransactionSettlement $settlement): RedirectResponse
    {
        $this->authorize('delete', $settlement);

        $settlement->delete();

        FlashToast::success('Settlement removed.');

        return redirect()->back(fallback: route('counterparties.index'));
    }
}
