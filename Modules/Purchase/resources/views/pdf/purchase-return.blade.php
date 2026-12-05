@extends('purchase::pdf.layout')

@php
    $fmtMoney = fn ($v) => 'Rp ' . number_format((float) $v, 0, ',', '.');
    $fmtQty = fn ($v) => rtrim(rtrim(number_format((float) $v, 4, ',', '.'), '0'), ',');
@endphp

@section('content')
    <table class="info-grid">
        <tr>
            <td>
                <div class="info-heading">Supplier</div>
                <div class="bold" style="font-size: 11px;">{{ $returnDoc->supplier?->name ?? '-' }}</div>
                @if($returnDoc->supplier?->code)
                    <div class="muted">Kode: {{ $returnDoc->supplier->code }}</div>
                @endif
                <div class="muted">Gudang Asal: {{ $returnDoc->warehouse?->name ?? '-' }}</div>
            </td>
            <td>
                <div class="info-heading">Informasi Retur</div>
                <table class="meta-table">
                    <tr>
                        <td class="meta-label">Tanggal Retur</td>
                        <td class="meta-val">: {{ $returnDoc->return_date?->format('d/m/Y') ?? '-' }}</td>
                    </tr>
                    <tr>
                        <td class="meta-label">Rujukan GR</td>
                        <td class="meta-val">: {{ $returnDoc->goodsReceipt?->document_number ?? '-' }}</td>
                    </tr>
                    <tr>
                        <td class="meta-label">Penyelesaian</td>
                        <td class="meta-val">: {{ $returnDoc->settlement_method?->label() ?? '-' }}</td>
                    </tr>
                    <tr>
                        <td class="meta-label">Alasan Utama</td>
                        <td class="meta-val">: {{ $returnDoc->reason_code?->label() ?? '-' }}</td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>

    <table class="items">
        <thead>
            <tr>
                <th style="width: 5%;" class="text-center">#</th>
                <th style="width: 35%;">Produk / SKU</th>
                <th style="width: 12%;" class="text-right">Qty Retur</th>
                <th style="width: 14%;" class="text-right">Subtotal</th>
                <th style="width: 12%;" class="text-right">Pajak</th>
                <th style="width: 22%;" class="text-right">Total Nilai Retur</th>
            </tr>
        </thead>
        <tbody>
            @foreach($returnDoc->items as $idx => $item)
                <tr>
                    <td class="text-center">{{ $idx + 1 }}</td>
                    <td>
                        <div class="bold">{{ $item->productVariant?->product?->name ?? 'Produk' }}</div>
                        <div class="muted">SKU: {{ $item->productVariant?->sku ?? '-' }}</div>
                        @if($item->reason)
                            <div class="muted">Ket: {{ $item->reason }}</div>
                        @endif
                    </td>
                    <td class="text-right bold">{{ $fmtQty($item->unit_quantity) }} {{ $item->unit?->name }}</td>
                    <td class="text-right">{{ $fmtMoney($item->subtotal) }}</td>
                    <td class="text-right">{{ $fmtMoney($item->tax_amount) }}</td>
                    <td class="text-right bold">{{ $fmtMoney($item->line_total) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <table class="summary-wrap">
        <tr>
            <td style="width: 55%; padding-right: 12px;">
                <div class="notes-box">
                    <div class="info-heading">Catatan Retur / Debit Note</div>
                    <div>{{ $returnDoc->notes ?: 'Barang dikembalikan ke supplier sesuai rincian di atas.' }}</div>
                    @if($returnDoc->void_reason)
                        <div style="color: #991b1b; margin-top: 6px;">Alasan Void: {{ $returnDoc->void_reason }}</div>
                    @endif
                </div>
            </td>
            <td style="width: 45%;">
                <table class="totals">
                    <tr>
                        <td>Subtotal</td>
                        <td class="text-right">{{ $fmtMoney($returnDoc->subtotal) }}</td>
                    </tr>
                    <tr>
                        <td>Pajak (PPN)</td>
                        <td class="text-right">{{ $fmtMoney($returnDoc->tax_amount) }}</td>
                    </tr>
                    <tr class="grand">
                        <td>TOTAL DEBIT NOTE</td>
                        <td class="text-right">{{ $fmtMoney($returnDoc->grand_total) }}</td>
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
                <div class="sig-line">Gudang / Purchasing</div>
            </td>
            <td>
                <div>Disetujui Oleh,</div>
                <div class="sig-space"></div>
                <div class="sig-line">Manager / Finance</div>
            </td>
            <td>
                <div>Diterima Oleh,</div>
                <div class="sig-space"></div>
                <div class="sig-line">{{ $returnDoc->supplier?->name ?? 'Supplier' }}</div>
            </td>
        </tr>
    </table>
@endsection
