@extends('purchase::pdf.layout')

@php
    $fmtMoney = function ($v) {
        $num = (float) $v;
        $decimals = abs($num - round($num)) > 0.00001 ? 2 : 0;

        return 'Rp ' . number_format($num, $decimals, ',', '.');
    };
    $fmtDate = fn ($v) => $v ? \Illuminate\Support\Carbon::parse($v)->format('d/m/Y') : '-';
    $fmtDateTime = fn ($v) => $v ? \Illuminate\Support\Carbon::parse($v)->timezone(config('app.timezone', 'Asia/Jakarta'))->format('d/m/Y H:i') : '-';
    $methodLabel = is_object($payment['payment_method']) && method_exists($payment['payment_method'], 'label')
        ? $payment['payment_method']->label()
        : ucfirst((string) $payment['payment_method']);
@endphp

@section('content')
    <table class="info-grid">
        <tr>
            <td>
                <div class="info-heading">Dibayarkan Kepada</div>
                <div class="bold" style="font-size: 11px;">{{ $payment['supplier_name'] ?? '-' }}</div>
                <div class="muted">Metode: <strong>{{ $methodLabel }}</strong></div>
                @if(!empty($payment['reference_number']))
                    <div class="muted">No. Referensi: <strong>{{ $payment['reference_number'] }}</strong></div>
                @endif
            </td>
            <td>
                <div class="info-heading">Informasi Pembayaran</div>
                <table class="meta-table">
                    <tr>
                        <td class="meta-label">Tanggal Bayar</td>
                        <td class="meta-val">: {{ $fmtDate($payment['payment_date'] ?? null) }}</td>
                    </tr>
                    <tr>
                        <td class="meta-label">Total Dibayar</td>
                        <td class="meta-val">: {{ $fmtMoney($payment['amount']) }}</td>
                    </tr>
                    <tr>
                        <td class="meta-label">Jumlah Faktur</td>
                        <td class="meta-val">: {{ count($payment['allocations'] ?? []) }} faktur</td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>

    <table class="items">
        <thead>
            <tr>
                <th style="width: 6%;" class="text-center">#</th>
                <th style="width: 22%;">No. Faktur Internal</th>
                <th style="width: 22%;">No. Faktur Supplier</th>
                <th style="width: 14%;">Jatuh Tempo</th>
                <th style="width: 18%;" class="text-right">Total Faktur</th>
                <th style="width: 18%;" class="text-right">Nominal Dialokasi</th>
            </tr>
        </thead>
        <tbody>
            @foreach($payment['allocations'] as $idx => $alloc)
                <tr>
                    <td class="text-center">{{ $idx + 1 }}</td>
                    <td class="bold">{{ $alloc->invoice_number }}</td>
                    <td>{{ $alloc->supplier_invoice_number }}</td>
                    <td>{{ $fmtDate($alloc->due_date) }}</td>
                    <td class="text-right">{{ $fmtMoney($alloc->grand_total) }}</td>
                    <td class="text-right bold">{{ $fmtMoney($alloc->amount) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <table class="summary-wrap">
        <tr>
            <td style="width: 55%; padding-right: 12px;">
                <div class="notes-box">
                    <div class="info-heading">Catatan Pembayaran</div>
                    <div>{{ $payment['notes'] ?: '-' }}</div>
                    @if(!empty($payment['void_reason']))
                        <div style="color: #991b1b; margin-top: 6px;">
                            <strong>Dibatalkan (Void):</strong> {{ $payment['void_reason'] }}
                            @if(!empty($payment['voided_by_name']) || !empty($payment['voided_at']))
                                <div class="muted" style="margin-top: 2px;">
                                    Oleh {{ $payment['voided_by_name'] ?? '-' }} · {{ $fmtDateTime($payment['voided_at'] ?? null) }}
                                </div>
                            @endif
                        </div>
                    @endif
                </div>
            </td>
            <td style="width: 45%;">
                <table class="totals">
                    <tr class="grand">
                        <td>TOTAL PEMBAYARAN</td>
                        <td class="text-right">{{ $fmtMoney($payment['amount']) }}</td>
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
                <div class="sig-line">{{ $payment['created_by_name'] ?? 'Finance / Kasir' }}</div>
            </td>
            <td>
                <div>Disetujui Oleh,</div>
                <div class="sig-space"></div>
                <div class="sig-line">Manager / Owner</div>
            </td>
            <td>
                <div>Diterima Oleh,</div>
                <div class="sig-space"></div>
                <div class="sig-line">{{ $payment['supplier_name'] ?? 'Supplier' }}</div>
            </td>
        </tr>
    </table>
@endsection
