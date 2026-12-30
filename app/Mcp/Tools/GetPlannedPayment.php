<?php

namespace App\Mcp\Tools;

use App\Services\RecurringPaymentService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('get_planned_payment')]
#[Description('One planned payment with all its payments (occurrences, each paid, skipped, pending or overdue) and totals.')]
#[IsReadOnly]
class GetPlannedPayment extends FlussoTool
{
    /**
     * Create a new get planned payment instance.
     */
    public function __construct(private RecurringPaymentService $plannedPayments) {}

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $rule = $this->owned($request, $this->user($request)->recurringPayments()->with(['account', 'category', 'payments.account', 'payments.category']), 'Planned payment');

        if ($rule instanceof Response) {
            return $rule;
        }

        return Response::json([
            ...$this->plannedPayment($rule),
            'statistics' => $this->plannedPayments->getStatistics($rule),
            'payments' => $rule->payments->sortBy('occurrence')->map(fn ($payment) => $this->payment($payment))->values()->all(),
        ]);
    }

    /**
     * Get the tool's input schema.
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()->description('The planned payment id (see list_planned_payments).')->required(),
        ];
    }
}
