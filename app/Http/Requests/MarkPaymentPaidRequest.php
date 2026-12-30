<?php

namespace App\Http\Requests;

use App\Models\Payment;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Everything is optional: by default the occurrence is paid as planned, today.
 */
class MarkPaymentPaidRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user()->can('update', $this->route('payment'));
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return self::rulesFor($this->user(), $this->route('payment'), $this->all());
    }

    /**
     * Also used by the MCP tools. Paying from an account in another currency than
     * the planned one needs the amount (the planned amount is in the wrong currency).
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public static function rulesFor(User $user, Payment $payment, array $input = []): array
    {
        $accountId = $input['account_id'] ?? null;
        $needsAmount = filled($accountId) && $user->accounts()->whereKey($accountId)->value('currency') !== $payment->currency;

        return [
            'amount' => [Rule::requiredIf($needsAmount), 'nullable', 'numeric', 'min:0.01', 'max:9999999999.99', 'decimal:0,2'],
            'date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:1900-01-01', 'before_or_equal:2100-12-31'],
            'account_id' => ['nullable', 'integer', $user->ownedAccountRule()],
        ];
    }

    /**
     * Get the error messages for the defined validation rules.
     */
    public function messages(): array
    {
        return [
            'amount.required' => 'Enter the amount in the currency of the account you pay from.',
        ];
    }
}
