<?php

namespace App\Mcp\Tools;

use App\Services\PaymentService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('list_payments')]
#[Description('The dated payments of the planned payments. scope "overdue": unpaid ones past their due date. "upcoming": unpaid ones due from today on, within `days` days (default 30). "range": everything due between date_from and date_to, paid and skipped ones included. Each has a status: pending, overdue, paid or skipped.')]
#[IsReadOnly]
class ListPayments extends FlussoTool
{
    /**
     * Create a new list payments instance.
     */
    public function __construct(private PaymentService $payments) {}

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $user = $this->user($request);

        $input = $request->validate([
            'scope' => ['required', 'in:overdue,upcoming,range'],
            'days' => ['nullable', 'integer', 'min:1', 'max:730'],
            'date_from' => ['required_if:scope,range', 'nullable', 'date_format:Y-m-d'],
            'date_to' => ['required_if:scope,range', 'nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
        ]);

        $payments = match ($input['scope']) {
            'overdue' => $this->payments->getOverduePayments($user),
            'upcoming' => $this->payments->getUpcomingPayments($user, now()->addDays($input['days'] ?? 30)),
            default => $this->payments->getPaymentsBetween($user, $input['date_from'], $input['date_to']),
        };

        return Response::json($payments->map(fn ($payment) => $this->payment($payment))->all());
    }

    /**
     * Get the tool's input schema.
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'scope' => $schema->string()->enum(['overdue', 'upcoming', 'range'])->required(),
            'days' => $schema->integer()->min(1)->max(730)->description('upcoming only: how far ahead, default 30. Planned payments without an end are only scheduled 12 months ahead.'),
            'date_from' => $schema->string()->description('range only: YYYY-MM-DD.'),
            'date_to' => $schema->string()->description('range only: YYYY-MM-DD.'),
        ];
    }
}
