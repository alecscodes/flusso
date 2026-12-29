<?php

namespace App\Http\Requests\Settings;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class FinanceUpdateRequest extends FormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'reset_date' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:31'],
            'count_advances_until_settled' => ['sometimes', 'boolean'],
        ];
    }
}
