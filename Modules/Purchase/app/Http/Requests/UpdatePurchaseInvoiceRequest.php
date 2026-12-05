<?php

namespace Modules\Purchase\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Core\Helpers\MerchantContext;

/**
 * Mengubah header faktur draft. supplier_id dan himpunan penerimaan tidak dapat diubah
 * (hapus draft lalu buat ulang), sehingga tidak ada di sini.
 */
class UpdatePurchaseInvoiceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'branch_id' => ['nullable', 'integer', Rule::exists('branches', 'id')->where('merchant_id', MerchantContext::id())],
            'supplier_invoice_number' => ['required', 'string', 'max:50'],
            'tax_invoice_number' => ['nullable', 'string', 'max:50'],
            'tax_invoice_date' => ['nullable', 'date'],
            'withholding_tax_type' => ['nullable', Rule::in(['pph_23', 'pph_21', 'pph_4_2', 'other'])],
            'withholding_tax_rate' => ['nullable', 'numeric', 'between:0,100'],
            'withholding_tax_amount' => ['nullable', 'numeric', 'min:0'],
            'invoice_date' => ['required', 'date'],
            'due_date' => ['nullable', 'date', 'after_or_equal:invoice_date'],
            'rounding_amount' => ['nullable', 'decimal:0,4'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ];
    }
}