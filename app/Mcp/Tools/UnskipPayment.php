<?php

namespace App\Mcp\Tools;

use App\Services\PaymentService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[Name('unskip_payment')]
#[Description('Undo skip_payment: the payment is due again.')]
#[IsDestructive(false)]
#[IsIdempotent]
class UnskipPayment extends FlussoTool
{
    /**
     * Create a new unskip payment instance.
     */
    public function __construct(private PaymentService $payments) {}

    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $payment = $this->owned($request, $this->user($request)->payments(), 'Payment');

        if ($payment instanceof Response) {
            return $payment;
        }

        $this->payments->unskip($payment);

        return Response::json($this->payment($payment->fresh(['account', 'category'])));
    }

    /**
     * Get the tool's input schema.
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()->description('The payment id (see list_payments).')->required(),
        ];
    }
}
