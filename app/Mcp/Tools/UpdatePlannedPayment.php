<?php

namespace App\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[Name('update_planned_payment')]
#[Description('Change a planned payment. Pass only the fields to change. The change applies to its unpaid payments from today on; payments edited individually keep their amount, and paid, skipped and past-due ones stay as they are.')]
#[IsDestructive(false)]
#[IsIdempotent]
class UpdatePlannedPayment extends PlannedPaymentTool
{
    /**
     * Handle the tool request.
     */
    public function handle(Request $request): Response
    {
        $user = $this->user($request);
        $rule = $this->owned($request, $user->recurringPayments(), 'Planned payment');

        if ($rule instanceof Response) {
            return $rule;
        }

        $args = $request->all();
        $input = $this->mergeInput($this->currentInput($rule), $args);

        // The old amount is in the wrong currency: the amount rule asks for a new one.
        if (isset($args['account_id']) && ! isset($args['amount']) && $user->accounts()->whereKey($args['account_id'])->value('currency') !== $rule->currency) {
            unset($input['amount']);
        }

        $rule = $this->plannedPayments->updateRecurringPayment($rule, $this->validatedInput($user, $input, $rule));

        return Response::json($this->present($rule));
    }

    /**
     * Get the tool's input schema.
     */
    public function schema(JsonSchema $schema): array
    {
        return ['id' => $schema->integer()->description('The planned payment id (see list_planned_payments).')->required(), ...$this->fields($schema)];
    }
}
