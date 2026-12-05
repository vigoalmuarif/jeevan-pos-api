@extends('purchase::pdf.layout')

@php
    $fmtMoney = fn ($v) => 'Rp ' . number_format((float) $v, 0, ',', '.');
    $fmtQty = fn ($v) => rtrim(rtrim(number_format((float) $v, 4, ',', '.'), '0'), ',');
@endphp

@section('content')
    <table class="info-grid">
        <tr>
            <td>
                <div class="info-heading">Kepada Supplier</div>
                <div class="bold" style="font-size: 11px;">{{ $order->supplier?->name ?? '-' }}</div>
                @if($order->supplier?->code)
                    <div class="muted">Kode: {{ $order->supplier->code }}</div>
                @endif
                @if($order->supplier?->phone || $order->supplier?->email)
                    <div class="muted">
                        {{ $order->supplier?->phone }}
                        @if($order->supplier?->phone && $order->supplier?->email) &middot; @endif
                        {{ $order->supplier?->email }}
                    </div>
                @endif
            </td>
            <td>
                <div class="info-heading">Informasi Pesanan</div>
                <table class="meta-table">
                    <tr>
                        <td class="meta-label">Tanggal PO</td>
                        <td class="meta-val">: {{ $order->order_date?->format('d/m/Y') ?? '-' }}</td>
                    </tr>
                    <tr>
                        <td class="meta-label">Estimasi Tiba</td>
                        <td class="meta-val">: {{ $order->expected_date?->format('d/m/Y') ?? '-' }}</td>
                    </tr>
                    <tr>
                        <td class="meta-label">Gudang Tujuan</td>
                        <td class="meta-val">: {{ $order->warehouse?->name ?? '-' }}</td>
                    </tr>
                    @if($order->branch?->name)
                        <tr>
                            <td class="meta-label">Cabang</td>
                            <td class="meta-val">: {{ $order->branch->name }}</td>
                        </tr>
                    @endif
                </table>
            </td>
        </tr>
    </table>

    <table class="items">
        <thead>
            <tr>
                <th style="width: 5%;" class="text-center">#</th>
                <th style="width: 35%;">Produk / SKU</th>
                <th style="width: 12%;" class="text-right">Qty</th>
                <th style="width: 15%;" class="text-right">Harga Satuan</th>
                <th style="width: 11%;" class="text-right">Diskon</th>
                <th style="width: 8%;" class="text-right">Pajak</th>
                <th style="width: 14%;" class="text-right">Total</th>
            </tr>
        </thead>
        <tbody>
            @foreach($order->items as $idx => $item)
                <tr>
                    <td class="text-center">{{ $idx + 1 }}</td>
                    <td>
                        <div class="bold">{{ $item->productVariant?->product?->name ?? 'Produk' }}</div>
                        <div class="muted">
                            {{ $item->productVariant?->name ? $item->productVariant->name . ' · ' : '' }}SKU: {{ $item->productVariant?->sku ?? '-' }}
                        </div>
                        @if($item->notes)
                            <div class="muted">Catatan: {{ $item->notes }}</div>
                        @endif
                    </td>
                    <td class="text-right">{{ $fmtQty($item->unit_quantity) }} {{ $item->unit?->name }}</td>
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
                    <div class="info-heading">Catatan Pesanan</div>
                    <div>{{ $order->notes ?: 'Mohon cantumkan nomor PO pada surat jalan dan faktur tagihan.' }}</div>
                    @if($order->is_tax_inclusive)
                        <div class="muted" style="margin-top: 6px;">* Harga satuan sudah termasuk pajak (Tax Inclusive).</div>
                    @endif
                </div>
            </td>
            <td style="width: 45%;">
                @php
                    $itemDiscountTotal = $order->items->sum(fn ($item) => (float) $item->discount_amount);
                    $grossSubtotal = (float) $order->items_subtotal + $itemDiscountTotal;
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
                    @if((float) $order->discount_amount > 0)
                        <tr>
                            <td>Diskon Dokumen</td>
                            <td class="text-right">-{{ $fmtMoney($order->discount_amount) }}</td>
                        </tr>
                    @endif
                    <tr>
                        <td>Pajak (PPN)</td>
                        <td class="text-right">{{ $fmtMoney($order->tax_amount) }}</td>
                    </tr>
                    <tr class="grand">
                        <td>GRAND TOTAL</td>
                        <td class="text-right">{{ $fmtMoney($order->grand_total) }}</td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>

    <table class="signatures">
        <tr>
            <td>
                <div>Dibuat Oleh,</div>
                <div class="sig-space"></div>
                <div class="sig-line">Purchasing / Admin</div>
            </td>
            <td>
                <div>Disetujui Oleh,</div>
                <div class="sig-space"></div>
                <div class="sig-line">Manager / Owner</div>
            </td>
            <td>
                <div>Konfirmasi Supplier,</div>
                <div class="sig-space"></div>
                <div class="sig-line">{{ $order->supplier?->name ?? 'Supplier' }}</div>
            </td>
        </tr>
    </table>
@endsection
