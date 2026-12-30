<?php

namespace App\Http\Requests;

use App\Enums\TransactionType;
use App\Models\Transaction;
use App\Services\Receipts\ReceiptFileStore;
use App\Services\Receipts\ReceiptScanner;
use Illuminate\Foundation\Http\FormRequest;

/**
 * What the owner confirmed after reviewing a scanned receipt: expenses on one
 * account, in that account's currency, with the amounts exactly as typed.
 */
class ReceiptStoreRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user()->can('create', Transaction::class);
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $rules = TransactionRequest::rulesFor($this->user(), ['type' => TransactionType::Expense->value]);

        return [
            'account_id' => $rules['account_id'],
            'date' => $rules['date'],
            'token' => ['required', 'string', 'regex:'.ReceiptFileStore::TOKEN_PATTERN],
            'transactions' => ['required', 'array', 'min:1', 'max:'.ReceiptScanner::MAX_LINES],
            'transactions.*.amount' => $rules['amount'],
            'transactions.*.category_id' => $rules['category_id'],
            'transactions.*.description' => $rules['description'],
        ];
    }

    /**
     * Get the error messages for the defined validation rules.
     */
    public function messages(): array
    {
        return [
            'transactions.*.amount.min' => 'Amount must be at least 0.01.',
            'transactions.*.amount.decimal' => 'Use at most two decimals.',
        ];
    }
}
