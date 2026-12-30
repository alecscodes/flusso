<?php

namespace App\Mcp\Tools;

use App\Http\Requests\PaymentUpdateRequest;
use App\Services\PaymentService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Validator;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[Name('update_payment')]
#[Description('Change one unpaid payment (amount, due date, account or description) without touching the planned payment; the schedule then leaves this payment alone. Paid or skipped payments cannot be changed.')]
#[IsDestructive(false)]
#[IsIdempotent]
class UpdatePayment extends FlussoTool
{
    /**
     * Create a new update payment instance.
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

        $args = $request->all(['amount', 'due_date', 'account_id', 'description']);
        $input = [
            'amount' => $payment->amount,
            'due_date' => $payment->due_date->toDateString(),
            'account_id' => $payment->account_id,
            'description' => $payment->description,
            ...$args,
        ];

        // The old amount is in the wrong currency: the amount rule asks for a new one.
        if (isset($args['account_id']) && ! isset($args['amount']) && $user->accounts()->whereKey($args['account_id'])->value('currency') !== $payment->currency) {
            unset($input['amount']);
        }

        $data = Validator::validate($input, PaymentUpdateRequest::rulesFor($user));

        return Response::json($this->payment($this->payments->updatePayment($payment, $data)->load(['account', 'category'])));
    }

    /**
     * Get the tool's input schema.
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()->description('The payment id (see list_payments).')->required(),
            'amount' => $schema->number()->min(0.01)->description('Required again when the account changes to one in another currency.'),
            'due_date' => $schema->string()->description('YYYY-MM-DD.'),
            'account_id' => $schema->integer(),
            'description' => $schema->string()->nullable(),
        ];
    }
}
