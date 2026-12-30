<?php

namespace App\Http\Requests;

use App\Enums\IntervalType;
use App\Models\RecurringPayment;
use App\Models\User;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Create and update share one set of rules. A planned payment ends never, on a
 * date, or after a number of installments (once = 1); currency is derived.
 */
class RecurringPaymentRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        $rule = $this->route('recurring_payment');

        return $rule
            ? $this->user()->can('update', $rule)
            : $this->user()->can('create', RecurringPayment::class);
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return self::rulesFor($this->user(), $this->route('recurring_payment'));
    }

    /**
     * Also used by the MCP tools. An edited rule may keep its category even if it was archived since.
     *
     * @return array<string, mixed>
     */
    public static function rulesFor(User $user, ?RecurringPayment $rule = null): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'account_id' => ['required', 'integer', $user->ownedAccountRule()],
            'category_id' => ['required', 'integer', $user->ownedCategoryRule($rule?->category_id)],
            'amount' => ['required', 'numeric', 'min:0.01', 'max:9999999999.99', 'decimal:0,2'],
            'interval_type' => ['required', Rule::enum(IntervalType::class)],
            'interval_value' => ['required', 'integer', 'min:1', 'max:1000'],
            'start_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before_or_equal:2100-12-31'],
            'end_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:start_date', 'before_or_equal:2100-12-31', 'prohibits:installments'],
            'installments' => ['nullable', 'integer', 'min:1', 'max:600'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * Get the error messages for the defined validation rules.
     */
    public function messages(): array
    {
        return [
            'end_date.prohibits' => 'Choose either an end date or a number of payments, not both.',
        ];
    }

    /**
     * Get the "after" validation callables for the request.
     *
     * @return array<int, Closure>
     */
    public function after(): array
    {
        return [self::endsBefore2101(...)];
    }

    /**
     * The last installment must still fall in this century (interval x installments can run away).
     * Also used by the MCP tools.
     */
    public static function endsBefore2101(Validator $validator): void
    {
        $input = $validator->getData();

        if ($validator->errors()->isNotEmpty() || ! isset($input['installments'])) {
            return;
        }

        $rule = (new RecurringPayment)->forceFill(Arr::only($input, ['interval_type', 'interval_value', 'start_date']));

        if ($rule->dateFor((int) $input['installments'] - 1)->year > 2100) {
            $validator->errors()->add('installments', 'The last payment would fall after 2100.');
        }
    }
}
