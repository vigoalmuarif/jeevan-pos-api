<?php

namespace Modules\Purchase\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Purchase\Enums\PaymentMethod;

class PurchasePaymentIndexRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'sort' => ['sometimes', 'nullable', 'string', 'max:100'],
            'filter' => ['sometimes', 'array'],
            'filter.supplier_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'filter.status' => ['sometimes', 'nullable', Rule::in(['posted', 'voided'])],
            'filter.payment_method' => ['sometimes', 'nullable', Rule::enum(PaymentMethod::class)],
            'filter.payment_date_from' => ['sometimes', 'nullable', 'date'],
            'filter.payment_date_to' => ['sometimes', 'nullable', 'date'],
        ];
    }
}
