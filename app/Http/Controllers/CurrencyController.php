<?php

namespace App\Http\Controllers;

use App\Services\CurrencyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CurrencyController extends Controller
{
    /**
     * Create a new currency controller instance.
     */
    public function __construct(
        private CurrencyService $currencyService
    ) {}

    /**
     * Get today's exchange rate between two currencies, never an older one: the form saves what it converts.
     */
    public function getRates(Request $request): JsonResponse
    {
        $request->validate([
            'from' => ['required', 'string', 'size:3', 'alpha:ascii'],
            'to' => ['required', 'string', 'size:3', 'alpha:ascii'],
        ]);

        $fromCurrency = strtoupper($request->input('from'));
        $toCurrency = strtoupper($request->input('to'));

        $rate = $this->currencyService->getRate($fromCurrency, $toCurrency, allowStale: false);

        if ($rate === null) {
            return response()->json([
                'error' => 'Unable to fetch exchange rate',
            ], 404);
        }

        return response()->json([
            'from' => $fromCurrency,
            'to' => $toCurrency,
            'rate' => $rate,
            'date' => now()->toDateString(),
        ]);
    }
}
