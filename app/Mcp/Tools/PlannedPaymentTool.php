<?php

namespace App\Mcp\Tools;

use App\Enums\IntervalType;
use App\Http\Requests\RecurringPaymentRequest;
use App\Models\RecurringPayment;
use App\Models\User;
use App\Services\RecurringPaymentService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;

/**
 * Create/update/pause/resume of a planned payment share how tool arguments become
 * the form input of {@see RecurringPaymentRequest}: "once" is a single installment,
 * and an end date and an installment count exclude each other.
 */
abstract class PlannedPaymentTool extends FlussoTool
{
    /**
     * Create a new planned payment tool instance.
     */
    public function __construct(protected RecurringPaymentService $plannedPayments) {}

    /**
     * Get the tool's input schema: only the id, for the tools that pause and resume.
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()->description('The planned payment id.')->required(),
        ];
    }

    /**
     * Pause or resume the planned payment whose id was passed.
     */
    protected function setActive(Request $request, bool $isActive): Response
    {
        $user = $this->user($request);
        $rule = $this->owned($request, $user->recurringPayments(), 'Planned payment');

        if ($rule instanceof Response) {
            return $rule;
        }

        $input = [...$this->currentInput($rule), 'is_active' => $isActive];
        $rule = $this->plannedPayments->updateRecurringPayment($rule, $this->validatedInput($user, $input, $rule));

        return Response::json($this->present($rule));
    }

    /**
     * The rule as form input, for a tool that changes only part of it.
     *
     * @return array<string, mixed>
     */
    protected function currentInput(RecurringPayment $rule): array
    {
        return [
            'name' => $rule->name,
            'account_id' => $rule->account_id,
            'category_id' => $rule->category_id,
            'amount' => $rule->amount,
            'interval_type' => $rule->interval_type->value,
            'interval_value' => $rule->interval_value,
            'start_date' => $rule->start_date->toDateString(),
            'end_date' => $rule->end_date?->toDateString(),
            'installments' => $rule->installments,
            'is_active' => $rule->is_active,
        ];
    }

    /**
     * The form input after the tool arguments are applied to it.
     *
     * @param  array<string, mixed>  $current
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    protected function mergeInput(array $current, array $args): array
    {
        $input = [...$current, ...Arr::only($args, ['name', 'account_id', 'category_id', 'amount', 'start_date', 'end_date', 'installments'])];

        if (isset($args['repeat'])) {
            if ($args['repeat'] === 'once') {
                $input = [...$input, 'interval_type' => 'months', 'interval_value' => 1, 'installments' => 1, 'end_date' => null];
            } else {
                $input['interval_type'] = $args['repeat'];

                // Turning a one-time payment into a repeating one: it no longer ends after one,
                // unless the caller says how long it runs.
                if (($current['installments'] ?? null) === 1 && ! isset($args['installments']) && ! isset($args['end_date'])) {
                    $input['installments'] = null;
                }
            }
        }

        if (isset($args['every'])) {
            $input['interval_value'] = $args['every'];
        }

        if (isset($args['installments']) && ! isset($args['end_date'])) {
            $input['end_date'] = null;
        } elseif (isset($args['end_date']) && ! isset($args['installments'])) {
            $input['installments'] = null;
        }

        return $input;
    }

    /**
     * Validate the form input as the web form does; an edited rule may keep its archived category.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    protected function validatedInput(User $user, array $input, ?RecurringPayment $rule = null): array
    {
        return Validator::make($input, RecurringPaymentRequest::rulesFor($user, $rule), (new RecurringPaymentRequest)->messages())
            ->after(RecurringPaymentRequest::endsBefore2101(...))
            ->validate();
    }

    /**
     * The rule as the tools return it.
     *
     * @return array<string, mixed>
     */
    protected function present(RecurringPayment $rule): array
    {
        return $this->plannedPayment($rule->load(['account', 'category']));
    }

    /**
     * The input schema shared by the create and update tools.
     *
     * @return array<string, Type>
     */
    protected function fields(JsonSchema $schema): array
    {
        return [
            'name' => $schema->string()->description('What it is, e.g. "Rent".'),
            'account_id' => $schema->integer()->description('The account it is paid from (or received on).'),
            'category_id' => $schema->integer()->description('Its category; an income category makes it an expected income.'),
            'amount' => $schema->number()->min(0.01)->description('Per payment, in the account\'s currency; required again when the account changes to one in another currency.'),
            'repeat' => $schema->string()->enum(['once', ...array_column(IntervalType::cases(), 'value')])->description('"once" or the unit of the repetition.'),
            'every' => $schema->integer()->min(1)->description('Repeat every N units (default 1), e.g. every 3 months.'),
            'start_date' => $schema->string()->description('YYYY-MM-DD of the first payment.'),
            'end_date' => $schema->string()->nullable()->description('YYYY-MM-DD of the last possible payment. Exclusive with installments.'),
            'installments' => $schema->integer()->min(1)->nullable()->description('Total number of payments. Exclusive with end_date. Neither = repeats until stopped.'),
        ];
    }
}
