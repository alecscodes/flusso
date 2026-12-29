<?php

namespace App\Http\Requests;

use App\Models\Counterparty;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Create and update share one rule: a person has a name. That no other person of the user has it is checked by the CounterpartyService.
 */
class CounterpartyRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        $counterparty = $this->route('counterparty');

        return $counterparty instanceof Counterparty
            ? $this->user()->can('update', $counterparty)
            : $this->user()->can('create', Counterparty::class);
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:100'],
        ];
    }
}
