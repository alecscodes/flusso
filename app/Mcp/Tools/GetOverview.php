<?php

namespace App\Mcp\Tools;

use App\Services\AccountService;
use App\Services\CurrencyService;
use App\Services\PaymentService;
use App\Services\TransactionService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('get_overview')]
#[Description('Where the money stands: today\'s date, every account balance, available/savings/total balance in the primary currency, income and expenses of the current financial period with the top spending categories, and the payments that are overdue or due in the next 30 days. `missing_rates` lists the currencies left out of the totals because no exchange rate is available. Start here for questions like "how much do I have" or "what is coming up".')]
#[IsReadOnly]
class GetOverview extends FlussoTool
{
    /**
     * Create a new get overview instance.
     */
    public function __construct(
        private AccountService $accounts,
        private TransactionService $transactions,
        private PaymentService $payments,
        private CurrencyService $currencies,
    ) {}

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $user = $this->user($request);
        $period = $user->getFinancialPeriod();
        $summary = $this->accounts->getAccountSummary($user);
        $totals = $this->transactions->getTransactionSummaryForPeriod($user, $period['start'], $period['end']);

        return Response::json([
            'today' => now()->toDateString(),
            'primary_currency' => $summary['primaryCurrency'],
            'accounts' => $summary['accounts']->map(fn ($account) => $this->account($account))->all(),
            'available_balance' => $summary['availableBalance'],
            'savings_balance' => $summary['savingsBalance'],
            'total_balance' => $summary['totalBalance'],
            'period' => [
                'start' => $period['start']->toDateString(),
                'end' => $period['end']->toDateString(),
                'income' => $totals['income'],
                'expenses' => $totals['expenses'],
                'net' => $totals['net'],
                'top_expense_categories' => $this->transactions->getCategorySpendingForPeriod($user, $period['start'], $period['end'], 5)
                    ->map(fn (array $row) => ['category' => $this->ref($row['category']), 'total' => $row['total'], 'count' => $row['count']])->all(),
            ],
            'overdue_payments' => $this->payments->getOverduePayments($user)->map(fn ($payment) => $this->payment($payment))->all(),
            'upcoming_payments_30_days' => $this->payments->getUpcomingPayments($user, now()->addDays(30))->map(fn ($payment) => $this->payment($payment))->all(),
            // Last: the totals above fill it.
            'missing_rates' => $this->currencies->missingRates(),
        ]);
    }

    /**
     * Get the tool's input schema.
     */
    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
