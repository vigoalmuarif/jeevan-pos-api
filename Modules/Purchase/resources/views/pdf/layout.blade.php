<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <title>{{ $documentTitle }} - {{ $documentNumber }}</title>
    <style>
        @page {
            margin: 18mm 14mm 18mm 14mm;
        }
        * {
            box-sizing: border-box;
        }
        body {
            font-family: DejaVu Sans, Arial, Helvetica, sans-serif;
            font-size: 10px;
            line-height: 1.45;
            color: #1e293b;
            margin: 0;
            padding: 0;
        }
        .header-table {
            width: 100%;
            border-collapse: collapse;
            border-bottom: 2px solid #0f172a;
            padding-bottom: 10px;
            margin-bottom: 14px;
        }
        .header-table td {
            vertical-align: top;
            padding-bottom: 8px;
        }
        .company-name {
            font-size: 15px;
            font-weight: bold;
            color: #0f172a;
            margin: 0 0 3px 0;
        }
        .company-meta {
            font-size: 9px;
            color: #475569;
            margin: 0;
        }
        .doc-title {
            font-size: 15px;
            font-weight: bold;
            color: #0f172a;
            text-align: right;
            margin: 0 0 4px 0;
            letter-spacing: 0.4px;
        }
        .doc-number {
            font-size: 11px;
            font-weight: bold;
            color: #334155;
            text-align: right;
            margin: 0 0 4px 0;
        }
        .status-badge {
            display: inline-block;
            padding: 2px 7px;
            font-size: 8.5px;
            font-weight: bold;
            text-transform: uppercase;
            border-radius: 3px;
            border: 1px solid #cbd5e1;
            background: #f1f5f9;
            color: #334155;
        }
        .status-posted, .status-approved, .status-received, .status-paid {
            border-color: #86efac;
            background: #dcfce7;
            color: #166534;
        }
        .status-voided, .status-cancelled {
            border-color: #fca5a5;
            background: #fee2e2;
            color: #991b1b;
        }
        .status-draft, .status-partial, .status-partially_received {
            border-color: #fde68a;
            background: #fef3c7;
            color: #92400e;
        }
        .info-grid {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 14px;
        }
        .info-grid td {
            vertical-align: top;
            width: 50%;
            padding: 6px 8px;
            border: 1px solid #e2e8f0;
            background: #f8fafc;
        }
        .info-heading {
            font-size: 8.5px;
            font-weight: bold;
            text-transform: uppercase;
            color: #64748b;
            letter-spacing: 0.5px;
            margin: 0 0 4px 0;
        }
        .meta-table {
            width: 100%;
            border-collapse: collapse;
        }
        .meta-table td {
            border: none;
            background: transparent;
            padding: 1.5px 0;
            width: auto;
            font-size: 9.5px;
        }
        .meta-label {
            color: #64748b;
            width: 110px !important;
        }
        .meta-val {
            font-weight: bold;
            color: #0f172a;
        }
        table.items {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 14px;
        }
        table.items thead {
            display: table-header-group;
        }
        table.items th {
            background: #0f172a;
            color: #ffffff;
            font-size: 9px;
            font-weight: bold;
            text-align: left;
            padding: 6px 6px;
            border: 1px solid #0f172a;
        }
        table.items td {
            padding: 6px 6px;
            border: 1px solid #e2e8f0;
            vertical-align: top;
            font-size: 9.5px;
        }
        table.items tr:nth-child(even) td {
            background: #f8fafc;
        }
        .text-right { text-align: right !important; }
        .text-center { text-align: center !important; }
        .muted { color: #64748b; font-size: 8.5px; }
        .bold { font-weight: bold; }
        .summary-wrap {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 18px;
        }
        .summary-wrap td {
            vertical-align: top;
        }
        .notes-box {
            border: 1px solid #e2e8f0;
            background: #f8fafc;
            padding: 8px;
            font-size: 9px;
            min-height: 55px;
        }
        table.totals {
            width: 100%;
            border-collapse: collapse;
        }
        table.totals td {
            padding: 4px 6px;
            font-size: 9.5px;
            border-bottom: 1px solid #e2e8f0;
        }
        table.totals tr.grand td {
            border-top: 2px solid #0f172a;
            border-bottom: 2px solid #0f172a;
            font-size: 11px;
            font-weight: bold;
            background: #f1f5f9;
            color: #0f172a;
            padding: 6px;
        }
        table.signatures {
            width: 100%;
            border-collapse: collapse;
            margin-top: 24px;
            page-break-inside: avoid;
        }
        table.signatures td {
            width: 33.33%;
            text-align: center;
            vertical-align: bottom;
            padding: 0 10px;
            font-size: 9px;
        }
        .sig-space {
            height: 52px;
        }
        .sig-line {
            border-top: 1px solid #475569;
            padding-top: 4px;
            font-weight: bold;
            color: #334155;
        }
        .doc-footer {
            position: fixed;
            bottom: -10mm;
            left: 0;
            right: 0;
            border-top: 1px solid #e2e8f0;
            padding-top: 4px;
            font-size: 8px;
            color: #64748b;
        }
        .watermark {
            position: fixed;
            top: 42%;
            left: 18%;
            font-size: 64px;
            font-weight: bold;
            color: rgba(220, 38, 38, 0.12);
            transform: rotate(-28deg);
            z-index: -1;
            letter-spacing: 6px;
        }
    </style>
</head>
<body>
    @if(in_array($status, ['draft', 'voided', 'cancelled'], true))
        <div class="watermark">{{ strtoupper($statusLabel) }}</div>
    @endif

    <table class="header-table">
        <tr>
            <td style="width: 58%;">
                <div class="company-name">{{ $company['name'] }}</div>
                @if(!empty($company['address']))
                    <div class="company-meta">{{ $company['address'] }}</div>
                @endif
                <div class="company-meta">
                    @if(!empty($company['phone'])) Telp: {{ $company['phone'] }} @endif
                    @if(!empty($company['email'])) &middot; {{ $company['email'] }} @endif
                    @if(!empty($company['tax_number'])) &middot; NPWP: {{ $company['tax_number'] }} @endif
                </div>
            </td>
            <td style="width: 42%; text-align: right;">
                <div class="doc-title">{{ $documentTitle }}</div>
                <div class="doc-number">{{ $documentNumber }}</div>
                <span class="status-badge status-{{ $status }}">{{ $statusLabel }}</span>
            </td>
        </tr>
    </table>

    @yield('content')

    <div class="doc-footer">
        <table style="width: 100%; border-collapse: collapse;">
            <tr>
                <td>{{ $company['footer_note'] }}</td>
                <td class="text-right">Dicetak: {{ $printedAt }} &middot; {{ $documentNumber }}</td>
            </tr>
        </table>
    </div>
</body>
</html>
