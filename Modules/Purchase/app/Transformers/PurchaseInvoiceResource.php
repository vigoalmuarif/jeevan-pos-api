<?php

namespace Modules\Purchase\Transformers;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Arr;

class PurchaseInvoiceResource extends JsonResource
{
    public function toArray($request): array
    {
        $invoice = is_array($this->resource)
            ? $this->resource
            : ($this->resource instanceof Model ? $this->resource->toArray() : (array) $this->resource);

        return Arr::only($invoice, [
            'id',
            'document_number',
            'invoice_type',
            'supplier_id',
            'supplier_name',
            'branch_id',
            'supplier_invoice_number',
            'tax_invoice_number',
            'tax_invoice_date',
            'invoice_date',
            'due_date',
            'status',
            'payment_status',
            'is_overdue',
            'items_subtotal',
            'discount_amount',
            'tax_amount',
            'withholding_tax_type',
            'withholding_tax_rate',
            'withholding_tax_amount',
            'rounding_amount',
            'price_variance_total',
            'matching_status',
            'grand_total',
            'paid_amount',
            'balance_amount',
            'notes',
            'posted_at',
            'posted_by_name',
            'voided_at',
            'voided_by_name',
            'void_reason',
            'created_by_name',
            'updated_by_name',
            'created_at',
            'updated_at',
            'receipts',
            'items',
            'payments',
            'returns',
        ]);
    }
}
