<?php

namespace Modules\Purchase\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Core\Helpers\MerchantContext;

class UpsertSupplierCatalogRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $merchantId = MerchantContext::id();

        return [
            'product_id' => [
                'required',
                'integer',
                'min:1',
                Rule::exists('products', 'id')
                    ->where('merchant_id', $merchantId)
                    ->whereNull('deleted_at'),
            ],
            'supplier_sku' => ['nullable', 'string', 'max:100'],
            'contract_price' => ['nullable', 'numeric', 'min:0'],
            'min_order_qty' => ['nullable', 'numeric', 'gt:0'],
            'lead_time_days' => ['nullable', 'integer', 'min:0', 'max:3650'],
            'is_preferred' => ['sometimes', 'boolean'],
        ];
    }
}
