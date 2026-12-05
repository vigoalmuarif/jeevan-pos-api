@extends('purchase::pdf.layout')

@php
    $fmtMoney = fn ($v) => 'Rp ' . number_format((float) $v, 0, ',', '.');
    $fmtQty = fn ($v) => rtrim(rtrim(number_format((float) $v, 4, ',', '.'), '0'), ',');
@endphp

@section('content')
    <table class="info-grid">
        <tr>
            <td>
                <div class="info-heading">Supplier Pengirim</div>
                <div class="bold" style="font-size: 11px;">{{ $receipt->supplier?->name ?? '-' }}</div>
                @if($receipt->supplier?->code)
                    <div class="muted">Kode: {{ $receipt->supplier->code }}</div>
                @endif
                @if($receipt->delivery_note_number)
                    <div class="muted">No. Surat Jalan: <strong>{{ $receipt->delivery_note_number }}</strong></div>
                @endif
            </td>
            <td>
                <div class="info-heading">Informasi Penerimaan</div>
                <table class="meta-table">
                    <tr>
                        <td class="meta-label">Tanggal Terima</td>
                        <td class="meta-val">: {{ $receipt->receipt_date?->format('d/m/Y') ?? '-' }}</td>
                    </tr>
                    <tr>
                        <td class="meta-label">Gudang</td>
                        <td class="meta-val">: {{ $receipt->warehouse?->name ?? '-' }}</td>
                    </tr>
                    <tr>
                        <td class="meta-label">Referensi PO</td>
                        <td class="meta-val">: {{ $receipt->purchaseOrder?->document_number ?? 'Tanpa PO' }}</td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>

    <table class="items">
        <thead>
            <tr>
                <th style="width: 5%;" class="text-center">#</th>
                <th style="width: 37%;">Produk / SKU</th>
                <th style="width: 14%;" class="text-right">Qty Diterima</th>
                <th style="width: 14%;" class="text-right">Harga Satuan</th>
                <th style="width: 10%;" class="text-right">Diskon</th>
                <th style="width: 7%;" class="text-right">Pajak</th>
                <th style="width: 13%;" class="text-right">Total</th>
            </tr>
        </thead>
        <tbody>
            @foreach($receipt->items as $idx => $item)
                <tr>
                    <td class="text-center">{{ $idx + 1 }}</td>
                    <td>
                        <div class="bold">{{ $item->productVariant?->product?->name ?? 'Produk' }}</div>
                        <div class="muted">
                            {{ $item->productVariant?->name ? $item->productVariant->name . ' · ' : '' }}SKU: {{ $item->productVariant?->sku ?? '-' }}
                        </div>
                        @if($item->batches && $item->batches->isNotEmpty())
                            @foreach($item->batches as $batch)
                                <div class="muted" style="font-size: 9px;">
                                    Batch: <strong>{{ $batch->batch_number }}</strong>
                                    @if($batch->expiry_date) · Exp: {{ $batch->expiry_date->format('d/m/Y') }} @endif
                                    ({{ $fmtQty($batch->unit_quantity) }} {{ $item->unit?->name }})
                                </div>
                            @endforeach
                        @endif
                    </td>
                    <td class="text-right">
                        <div class="bold">{{ $fmtQty($item->unit_quantity) }} {{ $item->unit?->name }}</div>
                        <div class="muted">({{ $fmtQty($item->base_quantity) }} dasar)</div>
                    </td>
                    <td class="text-right">{{ $fmtMoney($item->unit_price) }}</td>
                    <td class="text-right">{{ $fmtMoney($item->discount_amount) }}</td>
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
                    <div class="info-heading">Catatan Penerimaan</div>
                    <div>{{ $receipt->notes ?: 'Barang telah diterima dan diperiksa sesuai kuantitas tercantum.' }}</div>
                    @if($receipt->void_reason)
                        <div style="color: #991b1b; margin-top: 6px;">Alasan Void: {{ $receipt->void_reason }}</div>
                    @endif
                </div>
            </td>
            <td style="width: 45%;">
                @php
                    $itemDiscountTotal = $receipt->items->sum(fn ($item) => (float) $item->discount_amount);
                    $grossSubtotal = (float) $receipt->items_subtotal + $itemDiscountTotal;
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
                    @if((float) $receipt->discount_amount > 0)
                        <tr>
                            <td>Diskon Dokumen</td>
                            <td class="text-right">-{{ $fmtMoney($receipt->discount_amount) }}</td>
                        </tr>
                    @endif
                    <tr>
                        <td>Pajak (PPN)</td>
                        <td class="text-right">{{ $fmtMoney($receipt->tax_amount) }}</td>
                    </tr>
                    @if((float) ($receipt->landed_cost_amount ?? 0) > 0)
                        <tr>
                            <td>Biaya Tambahan (Landed Cost)</td>
                            <td class="text-right">{{ $fmtMoney($receipt->landed_cost_amount) }}</td>
                        </tr>
                    @endif
                    <tr class="grand">
                        <td>TOTAL NILAI</td>
                        <td class="text-right">{{ $fmtMoney($receipt->grand_total) }}</td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>

    <table class="signatures">
        <tr>
            <td>
                <div>Diserahkan Oleh,</div>
                <div class="sig-space"></div>
                <div class="sig-line">Kurir / Supplier</div>
            </td>
            <td>
                <div>Diterima &amp; Diperiksa Oleh,</div>
                <div class="sig-space"></div>
                <div class="sig-line">Petugas Gudang</div>
            </td>
            <td>
                <div>Mengetahui,</div>
                <div class="sig-space"></div>
                <div class="sig-line">Kepala Gudang / Manager</div>
            </td>
        </tr>
    </table>
@endsection
