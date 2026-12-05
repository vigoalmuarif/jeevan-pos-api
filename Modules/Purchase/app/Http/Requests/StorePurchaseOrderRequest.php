<?php

namespace Modules\Purchase\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Core\Helpers\MerchantContext;

class StorePurchaseOrderRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $merchantId = MerchantContext::id();

        return [
            'supplier_id' => [
                'required',
                'integer',
                'min:1',
                Rule::exists('suppliers', 'id')->where('merchant_id', $merchantId)->where('is_active', true)->whereNull('deleted_at'),
            ],
            'warehouse_id' => [
                'required',
                'integer',
                'min:1',
                Rule::exists('warehouses', 'id')->where('merchant_id', $merchantId)->where('is_active', true)->whereNull('deleted_at'),
            ],
            'branch_id' => [
                'nullable',
                'integer',
                'min:1',
                Rule::exists('branches', 'id')->where('merchant_id', $merchantId)->where('is_active', true)->whereNull('deleted_at'),
            ],
            'order_date' => ['required', 'date'],
            'expected_date' => ['nullable', 'date', 'after_or_equal:order_date'],
            'is_tax_inclusive' => ['sometimes', 'boolean'],
            'discount_type' => ['nullable', Rule::in(['percent', 'amount'])],
            'discount_value' => ['nullable', 'numeric', 'min:0', 'max:999999999999'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.id' => ['nullable', 'integer', 'min:1'],
            'items.*.product_variant_id' => ['required', 'integer', 'min:1'],
            'items.*.unit_id' => ['required', 'integer', 'min:1'],
            'items.*.unit_quantity' => ['required', 'numeric', 'gt:0', 'max:999999999999'],
            'items.*.unit_price' => ['required', 'numeric', 'min:0', 'max:999999999999'],
            'items.*.discount_type' => ['nullable', Rule::in(['percent', 'amount'])],
            'items.*.discount_value' => ['nullable', 'numeric', 'min:0', 'max:999999999999'],
            'items.*.tax_rate' => ['nullable', 'numeric', 'between:0,100'],
            'items.*.notes' => ['nullable', 'string', 'max:255'],
        ];
    }
}
