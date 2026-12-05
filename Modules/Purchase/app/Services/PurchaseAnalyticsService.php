<?php

namespace Modules\Purchase\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Modules\Core\Helpers\MerchantContext;
use Modules\Purchase\Enums\DocumentStatus;
use Modules\Purchase\Enums\PaymentStatus;

/**
 * Dashboard Pembelian & Vendor Performance Scorecard:
 *  - Spend Analysis (total belanja, PO terbuka, hutang berjalan & overdue)
 *  - On-Time Delivery Rate (OTIF %) & rata-rata Lead Time aktual (order_date -> receipt_date)
 *  - Return Rate % & Price Variance (PPV) per supplier
 *  - Top 10 produk pembelian terbesar
 */
class PurchaseAnalyticsService
{
    public function overview(?string $dateFrom = null, ?string $dateTo = null, ?int $branchId = null): array
    {
        $merchantId = $this->requireMerchant();
        $today = $this->merchantToday();

        // 1. Open POs (tidak dibatasi tanggal agar selalu mencerminkan komitmen aktif)
        $openPoQuery = DB::table('purchase_orders')
            ->where('merchant_id', $merchantId)
            ->whereIn('status', ['approved', 'partially_received'])
            ->whereNull('deleted_at');
        if ($branchId) {
            $openPoQuery->where('branch_id', $branchId);
        }
        $openPoRow = $openPoQuery->selectRaw('COUNT(*) as cnt, COALESCE(SUM(grand_total), 0) as total')->first();

        // 2. Active AP Payable & Overdue
        $apQuery = DB::table('purchase_invoices')
            ->where('merchant_id', $merchantId)
            ->where('status', DocumentStatus::Posted->value)
            ->where('payment_status', '<>', PaymentStatus::Paid->value)
            ->whereNull('deleted_at');
        if ($branchId) {
            $apQuery->where('branch_id', $branchId);
        }
        $totalPayable = bcadd((string) ($apQuery->sum('balance_amount') ?? '0'), '0', 4);

        $overdueQuery = (clone $apQuery)->whereDate('due_date', '<', $today);
        $overduePayable = bcadd((string) ($overdueQuery->sum('balance_amount') ?? '0'), '0', 4);

        // 3. Posted Invoices in period (Spend & Price Variance)
        $invQuery = DB::table('purchase_invoices')
            ->where('merchant_id', $merchantId)
            ->where('status', DocumentStatus::Posted->value)
            ->whereNull('deleted_at');
        if ($dateFrom) {
            $invQuery->whereDate('invoice_date', '>=', $dateFrom);
        }
        if ($dateTo) {
            $invQuery->whereDate('invoice_date', '<=', $dateTo);
        }
        if ($branchId) {
            $invQuery->where('branch_id', $branchId);
        }
        $invoicesBySupplier = $invQuery
            ->groupBy('supplier_id')
            ->selectRaw('supplier_id, COUNT(*) as invoice_count, COALESCE(SUM(grand_total), 0) as total_spend, COALESCE(SUM(price_variance_total), 0) as variance_total')
            ->get()
            ->keyBy('supplier_id');

        // 4. Posted Goods Receipts in period (with PO dates for OTIF & Lead Time)
        $grQuery = DB::table('goods_receipts as gr')
            ->leftJoin('purchase_orders as po', 'po.id', '=', 'gr.purchase_order_id')
            ->where('gr.merchant_id', $merchantId)
            ->where('gr.status', DocumentStatus::Posted->value)
            ->whereNull('gr.deleted_at');
        if ($dateFrom) {
            $grQuery->whereDate('gr.receipt_date', '>=', $dateFrom);
        }
        if ($dateTo) {
            $grQuery->whereDate('gr.receipt_date', '<=', $dateTo);
        }
        if ($branchId) {
            $grQuery->where('gr.branch_id', $branchId);
        }
        $receipts = $grQuery->get([
            'gr.id',
            'gr.supplier_id',
            'gr.receipt_date',
            'gr.grand_total',
            'po.order_date',
            'po.expected_date',
        ]);

        // 5. Posted Purchase Returns in period
        $retQuery = DB::table('purchase_returns')
            ->where('merchant_id', $merchantId)
            ->where('status', DocumentStatus::Posted->value)
            ->whereNull('deleted_at');
        if ($dateFrom) {
            $retQuery->whereDate('return_date', '>=', $dateFrom);
        }
        if ($dateTo) {
            $retQuery->whereDate('return_date', '<=', $dateTo);
        }
        if ($branchId) {
            $retQuery->where('branch_id', $branchId);
        }
        $returnsBySupplier = $retQuery
            ->groupBy('supplier_id')
            ->selectRaw('supplier_id, COUNT(*) as return_count, COALESCE(SUM(grand_total), 0) as total_returned')
            ->get()
            ->keyBy('supplier_id');

        // Collect all involved supplier IDs
        $supplierIds = collect()
            ->merge($invoicesBySupplier->keys())
            ->merge($receipts->pluck('supplier_id'))
            ->merge($returnsBySupplier->keys())
            ->unique()
            ->values();

        $suppliersMap = $supplierIds->isEmpty()
            ? collect()
            : DB::table('suppliers')
                ->where('merchant_id', $merchantId)
                ->whereIn('id', $supplierIds)
                ->get(['id', 'name', 'code'])
                ->keyBy('id');

        $receiptStats = [];
        $totalReceivedAll = '0.0000';
        foreach ($receipts as $gr) {
            $sid = (int) $gr->supplier_id;
            if (! isset($receiptStats[$sid])) {
                $receiptStats[$sid] = [
                    'receipt_count' => 0,
                    'received_total' => '0.0000',
                    'otif_eligible' => 0,
                    'otif_on_time' => 0,
                    'lead_time_days_sum' => 0,
                    'lead_time_count' => 0,
                ];
            }
            $receiptStats[$sid]['receipt_count']++;
            $receiptStats[$sid]['received_total'] = bcadd($receiptStats[$sid]['received_total'], (string) $gr->grand_total, 4);
            $totalReceivedAll = bcadd($totalReceivedAll, (string) $gr->grand_total, 4);

            if ($gr->expected_date && $gr->receipt_date) {
                $receiptStats[$sid]['otif_eligible']++;
                if ((string) $gr->receipt_date <= (string) $gr->expected_date) {
                    $receiptStats[$sid]['otif_on_time']++;
                }
            }
            if ($gr->order_date && $gr->receipt_date) {
                $days = max(0, (int) Carbon::parse($gr->order_date)->diffInDays(Carbon::parse($gr->receipt_date), false));
                $receiptStats[$sid]['lead_time_days_sum'] += $days;
                $receiptStats[$sid]['lead_time_count']++;
            }
        }

        $totalSpendAll = '0.0000';
        $totalReturnsAll = '0.0000';
        $vendors = [];

        foreach ($supplierIds as $sid) {
            $sid = (int) $sid;
            $sup = $suppliersMap->get($sid);
            $inv = $invoicesBySupplier->get($sid);
            $ret = $returnsBySupplier->get($sid);
            $rec = $receiptStats[$sid] ?? [
                'receipt_count' => 0,
                'received_total' => '0.0000',
                'otif_eligible' => 0,
                'otif_on_time' => 0,
                'lead_time_days_sum' => 0,
                'lead_time_count' => 0,
            ];

            $spend = bcadd((string) ($inv->total_spend ?? '0'), '0', 4);
            $returned = bcadd((string) ($ret->total_returned ?? '0'), '0', 4);
            $variance = bcadd((string) ($inv->variance_total ?? '0'), '0', 4);
            $totalSpendAll = bcadd($totalSpendAll, $spend, 4);
            $totalReturnsAll = bcadd($totalReturnsAll, $returned, 4);

            $baseForReturnRate = bccomp($rec['received_total'], '0', 4) > 0 ? $rec['received_total'] : $spend;
            $returnRate = bccomp($baseForReturnRate, '0', 4) > 0
                ? round(((float) $returned / (float) $baseForReturnRate) * 100, 2)
                : 0.0;

            $otifRate = $rec['otif_eligible'] > 0
                ? round(($rec['otif_on_time'] / $rec['otif_eligible']) * 100, 2)
                : null;

            $avgLeadTime = $rec['lead_time_count'] > 0
                ? round($rec['lead_time_days_sum'] / $rec['lead_time_count'], 1)
                : null;

            // Composite score 0..100: 60% OTIF (default 100 if no expected_date) + 40% Quality (100 - min(100, returnRate * 2))
            $otifScore = $otifRate ?? 100.0;
            $qualityScore = max(0.0, 100.0 - min(100.0, $returnRate * 2));
            $score = round(($otifScore * 0.6) + ($qualityScore * 0.4), 1);
            $grade = match (true) {
                $score >= 85 => 'A',
                $score >= 70 => 'B',
                default => 'C',
            };

            $vendors[] = [
                'supplier_id' => $sid,
                'supplier_name' => $sup?->name ?? "Supplier #{$sid}",
                'supplier_code' => $sup?->code,
                'receipt_count' => $rec['receipt_count'],
                'invoice_count' => (int) ($inv->invoice_count ?? 0),
                'return_count' => (int) ($ret->return_count ?? 0),
                'total_spend' => $spend,
                'received_total' => $rec['received_total'],
                'total_returned' => $returned,
                'return_rate_percent' => $returnRate,
                'on_time_delivery_rate' => $otifRate,
                'avg_lead_time_days' => $avgLeadTime,
                'price_variance_total' => $variance,
                'score' => $score,
                'grade' => $grade,
            ];
        }

        usort($vendors, fn (array $a, array $b) => bccomp($b['total_spend'], $a['total_spend'], 4));

        // 6. Top 10 Purchased Products in period
        $topQuery = DB::table('goods_receipt_items as gri')
            ->join('goods_receipts as gr', 'gr.id', '=', 'gri.goods_receipt_id')
            ->join('product_variants as pv', 'pv.id', '=', 'gri.product_variant_id')
            ->join('products as p', 'p.id', '=', 'pv.product_id')
            ->where('gr.merchant_id', $merchantId)
            ->where('gri.merchant_id', $merchantId)
            ->where('gr.status', DocumentStatus::Posted->value)
            ->whereNull('gr.deleted_at');
        if ($dateFrom) {
            $topQuery->whereDate('gr.receipt_date', '>=', $dateFrom);
        }
        if ($dateTo) {
            $topQuery->whereDate('gr.receipt_date', '<=', $dateTo);
        }
        if ($branchId) {
            $topQuery->where('gr.branch_id', $branchId);
        }

        $topProducts = $topQuery
            ->groupBy('pv.id', 'p.name', 'pv.name', 'pv.sku')
            ->selectRaw('pv.id as product_variant_id, p.name as product_name, pv.name as variant_name, pv.sku, SUM(gri.base_quantity) as total_base_qty, SUM(gri.line_total) as total_spend, AVG(gri.unit_cost) as avg_unit_cost')
            ->orderByDesc('total_spend')
            ->limit(10)
            ->get()
            ->map(fn ($row) => [
                'product_variant_id' => (int) $row->product_variant_id,
                'product_name' => $row->product_name,
                'variant_name' => $row->variant_name,
                'sku' => $row->sku,
                'total_base_qty' => round((float) $row->total_base_qty, 4),
                'total_spend' => bcadd((string) $row->total_spend, '0', 4),
                'avg_unit_cost' => bcadd((string) round((float) $row->avg_unit_cost, 4), '0', 4),
            ])
            ->values()
            ->all();

        $overallReturnBase = bccomp($totalReceivedAll, '0', 4) > 0 ? $totalReceivedAll : $totalSpendAll;
        $overallReturnRate = bccomp($overallReturnBase, '0', 4) > 0
            ? round(((float) $totalReturnsAll / (float) $overallReturnBase) * 100, 2)
            : 0.0;

        return [
            'date_from' => $dateFrom,
            'date_to' => $dateTo,
            'kpis' => [
                'total_spend' => $totalSpendAll,
                'total_received' => $totalReceivedAll,
                'total_payable' => $totalPayable,
                'overdue_payable' => $overduePayable,
                'open_po_count' => (int) ($openPoRow->cnt ?? 0),
                'open_po_value' => bcadd((string) ($openPoRow->total ?? '0'), '0', 4),
                'total_returns' => $totalReturnsAll,
                'return_rate_percent' => $overallReturnRate,
            ],
            'vendors' => $vendors,
            'top_products' => $topProducts,
        ];
    }

    private function requireMerchant(): int
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        return (int) $merchantId;
    }

    private function merchantToday(): string
    {
        $merchant = MerchantContext::get();
        $timezone = data_get($merchant?->metadata ?? [], 'timezone')
            ?: ($merchant?->timezone ?? null)
            ?: config('app.timezone', 'Asia/Jakarta');

        return now($timezone)->toDateString();
    }
}
