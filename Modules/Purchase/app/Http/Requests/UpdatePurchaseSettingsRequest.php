<?php

namespace Modules\Purchase\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdatePurchaseSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'default_tax_rate' => ['required', 'numeric', 'between:0,100'],
            'tax_in_cost' => ['required', 'boolean'],
            'prices_include_tax' => ['required', 'boolean'],
            'request_enabled' => ['required', 'boolean'],
            'separate_approver' => ['required', 'boolean'],
            'require_po' => ['required', 'boolean'],
            'price_variance_tolerance_percent' => ['required', 'numeric', 'between:0,100'],
            'block_invoice_on_variance_exceeded' => ['required', 'boolean'],
            'pr_product_scope' => ['nullable', Rule::in(['all', 'branch_soft', 'branch_strict', 'warehouse_type'])],
            'print' => ['nullable', 'array'],
            'print.paper_size' => ['nullable', Rule::in(['a4', 'a5', 'letter'])],
            'print.orientation' => ['nullable', Rule::in(['portrait', 'landscape'])],
            'print.company_name' => ['nullable', 'string', 'max:150'],
            'print.address' => ['nullable', 'string', 'max:500'],
            'print.phone' => ['nullable', 'string', 'max:50'],
            'print.email' => ['nullable', 'email', 'max:150'],
            'print.tax_number' => ['nullable', 'string', 'max:60'],
            'print.footer_note' => ['nullable', 'string', 'max:500'],
        ];
    }
}
