<?php

namespace App\Mcp\Tools;

use App\Services\PaymentService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Name('mark_payment_unpaid')]
#[Description('Undo a payment: its transaction is deleted, the account balance is corrected and the payment is open again (or gone, when its planned payment was deleted); if the transaction settled something with a person, those settlements are removed. Confirm with the user first.')]
#[IsDestructive]
class MarkPaymentUnpaid extends FlussoTool
{
    /**
     * Create a new mark payment unpaid instance.
     */
    public function __construct(private PaymentService $payments) {}

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $user = $this->user($request);
        $payment = $this->owned($request, $user->payments(), 'Payment');

        if ($payment instanceof Response) {
            return $payment;
        }

        $accountId = $payment->transaction?->account_id;
        $this->payments->markAsUnpaid($payment);
        $payment = $payment->fresh(['account', 'category']);

        return Response::json([
            'payment' => $payment === null ? null : $this->payment($payment),
            'balances' => $this->balances($user, [$accountId]),
        ]);
    }

    /**
     * Get the tool's input schema.
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()->description('The payment id.')->required(),
        ];
    }
}
