<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\FinanceUpdateRequest;
use App\Support\FlashToast;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class FinanceController extends Controller
{
    /**
     * Show the finance settings page.
     */
    public function edit(Request $request): Response
    {
        $user = $request->user();
        $currentPeriod = $user->getFinancialPeriod();

        return Inertia::render('Settings/Finance', [
            'resetDate' => $user->reset_date,
            'countAdvancesUntilSettled' => $user->count_advances_until_settled,
            'currentPeriod' => [
                'start' => $currentPeriod['start']->toDateString(),
                'end' => $currentPeriod['end']->toDateString(),
            ],
        ]);
    }

    /**
     * Update the finance settings.
     */
    public function update(FinanceUpdateRequest $request): RedirectResponse
    {
        $request->user()->update($request->validated());

        FlashToast::success('Finance settings saved.');

        return redirect()->route('settings.finance.edit');
    }
}
