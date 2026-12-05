@extends('purchase::pdf.layout')

@php
    $fmtMoney = fn ($v) => 'Rp ' . number_format((float) $v, 0, ',', '.');
    $fmtQty = fn ($v) => rtrim(rtrim(number_format((float) $v, 4, ',', '.'), '0'), ',');
    $fmtDate = fn ($v) => $v ? \Illuminate\Support\Carbon::parse($v)->format('d/m/Y') : '-';
    $payStatus = is_object($invoice['payment_status']) ? $invoice['payment_status']->value : (string) $invoice['payment_status'];
@endphp

@section('content')
    <table class="info-grid">
        <tr>
            <td>
                <div class="info-heading">Tagihan Dari Supplier</div>
                <div class="bold" style="font-size: 11px;">{{ $invoice['supplier_name'] ?? '-' }}</div>
                <div class="muted">No. Faktur Supplier: <strong>{{ $invoice['supplier_invoice_number'] ?? '-' }}</strong></div>
                @if(!empty($invoice['tax_invoice_number']))
                    <div class="muted">No. Faktur Pajak (NSFP): <strong>{{ $invoice['tax_invoice_number'] }}</strong></div>
                @endif
                <div class="muted">Status Bayar: <strong>{{ strtoupper($payStatus) }}</strong></div>
            </td>
            <td>
                <div class="info-heading">Informasi Faktur</div>
                <table class="meta-table">
                    <tr>
                        <td class="meta-label">Tanggal Faktur</td>
                        <td class="meta-val">: {{ $fmtDate($invoice['invoice_date'] ?? null) }}</td>
                    </tr>
                    <tr>
                        <td class="meta-label">Jatuh Tempo</td>
                        <td class="meta-val">: {{ $fmtDate($invoice['due_date'] ?? null) }}</td>
                    </tr>
                    <tr>
                        <td class="meta-label">Jenis Faktur</td>
                        <td class="meta-val">: {{ ($invoice['invoice_type'] ?? 'goods') === 'expense' ? 'Biaya / Jasa (Non-Stok)' : 'Pembelian Barang (' . count($invoice['receipts'] ?? []) . ' GR)' }}</td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>

    <table class="items">
        <thead>
            <tr>
                <th style="width: 5%;" class="text-center">#</th>
                <th style="width: 16%;">No. GR</th>
                <th style="width: 31%;">Produk / SKU</th>
                <th style="width: 11%;" class="text-right">Qty</th>
                <th style="width: 14%;" class="text-right">Harga Satuan</th>
                <th style="width: 9%;" class="text-right">Pajak</th>
                <th style="width: 14%;" class="text-right">Total</th>
            </tr>
        </thead>
        <tbody>
            @foreach($invoice['items'] as $idx => $item)
                <tr>
                    <td class="text-center">{{ $idx + 1 }}</td>
                    <td>{{ $item->goods_receipt_number ?: 'Non-Stok' }}</td>
                    <td>
                        @if(!empty($item->product_name))
                            <div class="bold">{{ $item->product_name }}</div>
                            <div class="muted">{{ $item->variant_name ? $item->variant_name . ' · ' : '' }}SKU: {{ $item->sku }}</div>
                        @else
                            <div class="bold">{{ $item->description ?? 'Biaya / Jasa' }}</div>
                            @if(!empty($item->expense_category))
                                <div class="muted">Kategori: {{ strtoupper($item->expense_category) }}</div>
                            @endif
                        @endif
                    </td>
                    <td class="text-right">{{ $fmtQty($item->unit_quantity) }} {{ $item->unit_name ?? '' }}</td>
                    <td class="text-right">{{ $fmtMoney($item->unit_price) }}</td>
                    <td class="text-right">{{ $fmtQty($item->tax_rate) }}%</td>
                    <td class="text-right bold">{{ $fmtMoney($item->line_total) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <table class="summary-wrap">
        <tr>
            <td style="width: 55%; padding-right: 12px;">
                <div class="notes-box">
                    <div class="info-heading">Catatan Faktur</div>
                    <div>{{ $invoice['notes'] ?: '-' }}</div>
                    @if(!empty($invoice['void_reason']))
                        <div style="color: #991b1b; margin-top: 6px;">Alasan Void: {{ $invoice['void_reason'] }}</div>
                    @endif
                </div>
            </td>
            <td style="width: 45%;">
                @php
                    $itemDiscountTotal = collect($invoice['items'] ?? [])->sum(fn ($item) => (float) ($item->discount_amount ?? 0));
                    $grossSubtotal = (float) ($invoice['items_subtotal'] ?? 0) + $itemDiscountTotal;
                @endphp
                <table class="totals">
                    <tr>
                        <td>{{ $itemDiscountTotal > 0 ? 'Subtotal Bruto' : 'Subtotal' }}</td>
                        <td class="text-right">{{ $fmtMoney($grossSubtotal) }}</td>
                    </tr>
                    @if($itemDiscountTotal > 0)
                        <tr>
                            <td>Diskon Per Item</td>
                            <td class="text-right">-{{ $fmtMoney($itemDiscountTotal) }}</td>
                        </tr>
                    @endif
                    @if((float) $invoice['discount_amount'] > 0)
                        <tr>
                            <td>Diskon Dokumen</td>
                            <td class="text-right">-{{ $fmtMoney($invoice['discount_amount']) }}</td>
                        </tr>
                    @endif
                    <tr>
                        <td>Pajak (PPN)</td>
                        <td class="text-right">{{ $fmtMoney($invoice['tax_amount']) }}</td>
                    </tr>
                    @if((float) ($invoice['withholding_tax_amount'] ?? 0) > 0)
                        <tr>
                            <td>Potongan PPh ({{ strtoupper(str_replace('_', ' ', (string) ($invoice['withholding_tax_type'] ?? 'PPh'))) }} {{ (float) ($invoice['withholding_tax_rate'] ?? 0) }}%)</td>
                            <td class="text-right">-{{ $fmtMoney($invoice['withholding_tax_amount']) }}</td>
                        </tr>
                    @endif
                    @if((float) $invoice['rounding_amount'] != 0.0)
                        <tr>
                            <td>Pembulatan</td>
                            <td class="text-right">{{ $fmtMoney($invoice['rounding_amount']) }}</td>
                        </tr>
                    @endif
                    <tr class="grand">
                        <td>GRAND TOTAL</td>
                        <td class="text-right">{{ $fmtMoney($invoice['grand_total']) }}</td>
                    </tr>
                    <tr>
                        <td>Sudah Dibayar / Debit Note</td>
                        <td class="text-right">{{ $fmtMoney($invoice['paid_amount']) }}</td>
                    </tr>
                    <tr>
                        <td class="bold">Sisa Hutang</td>
                        <td class="text-right bold">{{ $fmtMoney($invoice['balance_amount']) }}</td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>

    <table class="signatures">
        <tr>
            <td>
                <div>Dibukukan Oleh,</div>
                <div class="sig-space"></div>
                <div class="sig-line">Staff Finance / AP</div>
            </td>
            <td>
                <div>Diperiksa Oleh,</div>
                <div class="sig-space"></div>
                <div class="sig-line">Finance Manager</div>
            </td>
            <td>
                <div>Disetujui Oleh,</div>
                <div class="sig-space"></div>
                <div class="sig-line">Owner / Direktur</div>
            </td>
        </tr>
    </table>
@endsection
