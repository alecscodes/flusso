<?php

namespace App\Http\Requests;

use App\Enums\AiFeature;
use App\Enums\ReceiptScanMode;
use App\Models\Transaction;
use App\Services\Ai\AiManager;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A receipt photo to read. Only images whose content is JPEG, PNG or WebP are taken
 * (HEIC is not supported: phones can share the photo as JPEG).
 */
class ReceiptScanRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user()->can('create', Transaction::class)
            && app(AiManager::class)->isEnabled(AiFeature::Receipts);
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'image' => ['required', 'file', 'mimetypes:image/jpeg,image/png,image/webp', 'max:10240', 'dimensions:max_width=12000,max_height=12000'],
            'mode' => ['required', Rule::enum(ReceiptScanMode::class)],
        ];
    }

    /**
     * Get the error messages for the defined validation rules.
     */
    public function messages(): array
    {
        return [
            'image.mimetypes' => 'Use a JPEG, PNG or WebP image.',
            'image.max' => 'The image must not exceed 10MB.',
            'image.dimensions' => 'The image must not exceed 12000 by 12000 pixels.',
        ];
    }

    /**
     * Whether the receipt becomes one transaction or one per category.
     */
    public function scanMode(): ReceiptScanMode
    {
        return ReceiptScanMode::from($this->string('mode')->toString());
    }
}
