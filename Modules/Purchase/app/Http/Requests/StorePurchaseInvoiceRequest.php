<?php

namespace Modules\Purchase\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Core\Helpers\MerchantContext;

/**
 * Membuat faktur dari penerimaan barang. Izin diperiksa di route (middleware can:).
 * Aturan bisnis (GR harus posted, belum difakturkan, supplier sama) diperiksa service
 * di bawah kunci baris; di sini hanya format dan kepemilikan merchant.
 */
class StorePurchaseInvoiceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $merchantId = MerchantContext::id();

        return [
            'invoice_type' => ['sometimes', Rule::in(['goods', 'expense'])],
            'supplier_id' => ['required', 'integer', Rule::exists('suppliers', 'id')->where('merchant_id', $merchantId)],
            'branch_id' => ['nullable', 'integer', Rule::exists('branches', 'id')->where('merchant_id', $merchantId)],
            'supplier_invoice_number' => ['required', 'string', 'max:50'],
            'tax_invoice_number' => ['nullable', 'string', 'max:50'],
            'tax_invoice_date' => ['nullable', 'date'],
            'withholding_tax_type' => ['nullable', Rule::in(['pph_23', 'pph_21', 'pph_4_2', 'other'])],
            'withholding_tax_rate' => ['nullable', 'numeric', 'between:0,100'],
            'withholding_tax_amount' => ['nullable', 'numeric', 'min:0'],
            'invoice_date' => ['required', 'date'],
            // Kosong = diisi otomatis dari tempo pembayaran supplier.
            'due_date' => ['nullable', 'date', 'after_or_equal:invoice_date'],
            // Selisih pembulatan dengan tagihan supplier (bertanda, maks. 4 desimal).
            'rounding_amount' => ['nullable', 'decimal:0,4'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'goods_receipt_ids' => ['required_unless:invoice_type,expense', 'array'],
            'goods_receipt_ids.*' => ['integer', 'distinct'],
            'expense_items' => ['required_if:invoice_type,expense', 'array', 'min:1'],
            'expense_items.*.description' => ['required_with:expense_items', 'string', 'max:255'],
            'expense_items.*.expense_category' => ['nullable', 'string', 'max:80'],
            'expense_items.*.unit_quantity' => ['required_with:expense_items', 'numeric', 'gt:0'],
            'expense_items.*.unit_price' => ['required_with:expense_items', 'numeric', 'min:0'],
            'expense_items.*.tax_rate' => ['nullable', 'numeric', 'between:0,100'],
            'item_price_overrides' => ['nullable', 'array'],
            'item_price_overrides.*.goods_receipt_item_id' => ['required_with:item_price_overrides', 'integer', 'distinct'],
            'item_price_overrides.*.unit_price' => ['required_with:item_price_overrides', 'numeric', 'min:0'],
        ];
    }
}