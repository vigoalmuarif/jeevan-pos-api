<?php

declare(strict_types=1);

namespace Modules\Inventory\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Core\Helpers\MerchantContext;
use Modules\Inventory\Models\StockBatch;
use Modules\Operational\Models\Warehouse;

/**
 * Manajemen saldo stok per Batch/Lot & Expiry Date (menggunakan tabel stock_batches eksisting)
 * serta pemotongan FEFO (First Expired, First Out).
 *
 * Kebijakan merge batch eksisting: unique(product_variant_id, warehouse_id, expiry_date).
 */
class StockBatchService
{
    public function addBatch(
        int $warehouseId,
        int $productVariantId,
        string $batchNumber,
        ?string $expiryDate,
        float $baseQuantity,
        float $unitCost,
        ?int $goodsReceiptId = null,
        ?string $notes = null,
    ): ?StockBatch {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        if (DB::transactionLevel() === 0) {
            throw new \LogicException('addBatch harus dijalankan di dalam DB::transaction().');
        }

        // Tabel stock_batches eksisting mensyaratkan expiry_date NOT NULL (merge by expiry_date).
        if (empty($expiryDate)) {
            return null;
        }

        $qty = number_format(round($baseQuantity, 4), 4, '.', '');
        if (bccomp($qty, '0', 4) <= 0) {
            throw ValidationException::withMessages(['batches' => 'Kuantitas batch harus lebih besar dari 0.']);
        }

        $batchNo = trim($batchNumber) !== '' ? trim($batchNumber) : null;
        $existing = StockBatch::query()
            ->where('merchant_id', $merchantId)
            ->where('warehouse_id', $warehouseId)
            ->where('product_variant_id', $productVariantId)
            ->whereDate('expiry_date', $expiryDate)
            ->lockForUpdate()
            ->first();

        if ($existing) {
            $existing->forceFill([
                'qty_received' => bcadd((string) $existing->qty_received, $qty, 4),
                'qty_remaining' => bcadd((string) $existing->qty_remaining, $qty, 4),
                'batch_number' => $batchNo ?? $existing->batch_number,
                'unit_cost' => round(max(0, $unitCost), 4),
                'notes' => $notes ?? $existing->notes,
            ])->save();

            return $existing;
        }

        return StockBatch::create([
            'warehouse_id' => $warehouseId,
            'product_variant_id' => $productVariantId,
            'batch_number' => $batchNo,
            'expiry_date' => $expiryDate,
            'qty_received' => $qty,
            'qty_remaining' => $qty,
            'unit_cost' => round(max(0, $unitCost), 4),
            'source_type' => $goodsReceiptId ? 'goods_receipt' : null,
            'source_id' => $goodsReceiptId,
            'created_by' => auth('merchant')->id(),
            'notes' => $notes,
        ]);
    }

    /**
     * Kurangi batch spesifik berdasarkan expiry_date (atau fallback batch_number) saat Void GR.
     */
    public function deductSpecificBatch(
        int $warehouseId,
        int $productVariantId,
        string $batchNumber,
        float $baseQuantity,
        ?string $expiryDate = null,
    ): void {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        if (DB::transactionLevel() === 0) {
            throw new \LogicException('deductSpecificBatch harus dijalankan di dalam DB::transaction().');
        }

        if (empty($expiryDate) && trim($batchNumber) === '') {
            return;
        }

        $qty = number_format(round(abs($baseQuantity), 4), 4, '.', '');
        $query = StockBatch::query()
            ->where('merchant_id', $merchantId)
            ->where('warehouse_id', $warehouseId)
            ->where('product_variant_id', $productVariantId);

        if (! empty($expiryDate)) {
            $query->whereDate('expiry_date', $expiryDate);
        } else {
            $query->where('batch_number', trim($batchNumber));
        }

        $batch = $query->lockForUpdate()->first();

        if (! $batch) {
            return;
        }

        if (bccomp((string) $batch->qty_remaining, $qty, 4) < 0) {
            $label = $batch->batch_number ?: ($batch->expiry_date?->toDateString() ?? '#' . $batch->id);
            throw ValidationException::withMessages([
                'batches' => "Stok batch {$label} tersisa {$batch->qty_remaining}, tidak mencukupi untuk membatalkan {$qty} (sebagian batch sudah terpakai/terjual).",
            ]);
        }

        $batch->forceFill([
            'qty_received' => bccomp((string) $batch->qty_received, $qty, 4) >= 0
                ? bcsub((string) $batch->qty_received, $qty, 4)
                : '0.0000',
            'qty_remaining' => bcsub((string) $batch->qty_remaining, $qty, 4),
        ])->save();
    }

    /**
     * Pemotongan otomatis FEFO (First Expired, First Out) saat terjadi mutasi keluar
     * (POS Sales, Transfer keluar, Adjustment keluar, Purchase Return).
     * Produk tanpa catatan batch tidak terpengaruh (no-op).
     */
    public function deductFefo(int $warehouseId, int $productVariantId, float $baseQuantity): void
    {
        $merchantId = MerchantContext::id();
        if (! $merchantId || $baseQuantity <= 0) {
            return;
        }

        $batches = StockBatch::query()
            ->where('merchant_id', $merchantId)
            ->where('warehouse_id', $warehouseId)
            ->where('product_variant_id', $productVariantId)
            ->where('qty_remaining', '>', 0)
            ->orderBy('expiry_date')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        if ($batches->isEmpty()) {
            return;
        }

        $remaining = number_format(round($baseQuantity, 4), 4, '.', '');

        foreach ($batches as $batch) {
            if (bccomp($remaining, '0', 4) <= 0) {
                break;
            }

            $available = (string) $batch->qty_remaining;
            $take = bccomp($available, $remaining, 4) >= 0 ? $remaining : $available;

            $batch->forceFill([
                'qty_remaining' => bcsub($available, $take, 4),
            ])->save();

            $remaining = bcsub($remaining, $take, 4);
        }
    }

    public function getOptions(): array
    {
        $merchantId = MerchantContext::id();

        $warehouses = Warehouse::query()
            ->where('merchant_id', $merchantId)
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name', 'code'])
            ->map(fn ($w) => ['id' => (int) $w->id, 'name' => (string) $w->name, 'code' => (string) ($w->code ?? '')])
            ->values()
            ->all();

        return ['warehouses' => $warehouses];
    }

    /**
     * Monitoring Batch & Kedaluwarsa untuk modul Inventory.
     */
    public function monitoring(array $filters = []): array
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        $today = Carbon::today();
        $in30 = $today->copy()->addDays(30)->toDateString();
        $in90 = $today->copy()->addDays(90)->toDateString();
        $todayStr = $today->toDateString();

        $warehouseId = ! empty($filters['warehouse_id']) ? (int) $filters['warehouse_id'] : null;
        $status = (string) ($filters['status'] ?? 'all');
        $search = trim((string) ($filters['search'] ?? ''));
        $includeEmpty = filter_var($filters['include_empty'] ?? false, FILTER_VALIDATE_BOOLEAN);

        $baseQuery = DB::table('stock_batches as sb')
            ->join('warehouses as w', 'w.id', '=', 'sb.warehouse_id')
            ->join('product_variants as pv', 'pv.id', '=', 'sb.product_variant_id')
            ->join('products as p', 'p.id', '=', 'pv.product_id')
            ->where('sb.merchant_id', $merchantId);

        if (! $includeEmpty) {
            $baseQuery->where('sb.qty_remaining', '>', 0);
        }
        if ($warehouseId !== null) {
            $baseQuery->where('sb.warehouse_id', $warehouseId);
        }
        if ($search !== '') {
            $like = '%' . $search . '%';
            $baseQuery->where(function ($q) use ($like) {
                $q->where('sb.batch_number', 'like', $like)
                    ->orWhere('p.name', 'like', $like)
                    ->orWhere('pv.name', 'like', $like)
                    ->orWhere('pv.sku', 'like', $like);
            });
        }

        $allForSummary = (clone $baseQuery)->get([
            'sb.expiry_date',
            'sb.qty_remaining',
            'sb.unit_cost',
        ]);

        $summary = [
            'total_batches' => $allForSummary->count(),
            'expired_count' => 0,
            'expiring_30_count' => 0,
            'expiring_90_count' => 0,
            'safe_count' => 0,
            'expired_value' => '0.00',
            'expiring_30_value' => '0.00',
        ];

        foreach ($allForSummary as $row) {
            $val = bcmul((string) $row->qty_remaining, (string) ($row->unit_cost ?? 0), 2);
            if ($row->expiry_date < $todayStr) {
                $summary['expired_count']++;
                $summary['expired_value'] = bcadd($summary['expired_value'], $val, 2);
            } elseif ($row->expiry_date <= $in30) {
                $summary['expiring_30_count']++;
                $summary['expiring_30_value'] = bcadd($summary['expiring_30_value'], $val, 2);
            } elseif ($row->expiry_date <= $in90) {
                $summary['expiring_90_count']++;
            } else {
                $summary['safe_count']++;
            }
        }

        $listQuery = clone $baseQuery;
        match ($status) {
            'expired' => $listQuery->where('sb.expiry_date', '<', $todayStr),
            'expiring_30' => $listQuery->where('sb.expiry_date', '>=', $todayStr)->where('sb.expiry_date', '<=', $in30),
            'expiring_90' => $listQuery->where('sb.expiry_date', '>', $in30)->where('sb.expiry_date', '<=', $in90),
            'safe' => $listQuery->where('sb.expiry_date', '>', $in90),
            default => null,
        };

        $rows = $listQuery
            ->orderBy('sb.expiry_date')
            ->orderBy('sb.id')
            ->limit(200)
            ->get([
                'sb.id',
                'sb.warehouse_id',
                'w.name as warehouse_name',
                'sb.product_variant_id',
                'p.name as product_name',
                'pv.name as variant_name',
                'pv.sku',
                'sb.batch_number',
                'sb.expiry_date',
                'sb.qty_received',
                'sb.qty_remaining',
                'sb.unit_cost',
                'sb.created_at',
                'sb.notes',
            ])
            ->map(function ($r) use ($today, $todayStr, $in30, $in90) {
                $daysLeft = (int) $today->diffInDays(Carbon::parse($r->expiry_date), false);
                $expiryStatus = match (true) {
                    $r->expiry_date < $todayStr => 'expired',
                    $r->expiry_date <= $in30 => 'expiring_30',
                    $r->expiry_date <= $in90 => 'expiring_90',
                    default => 'safe',
                };

                return [
                    'id' => (int) $r->id,
                    'warehouse_id' => (int) $r->warehouse_id,
                    'warehouse_name' => (string) $r->warehouse_name,
                    'product_variant_id' => (int) $r->product_variant_id,
                    'product_name' => (string) $r->product_name,
                    'variant_name' => $r->variant_name,
                    'sku' => (string) $r->sku,
                    'batch_number' => (string) ($r->batch_number ?? '—'),
                    'expiry_date' => $r->expiry_date,
                    'days_until_expiry' => $daysLeft,
                    'expiry_status' => $expiryStatus,
                    'qty_received' => (string) $r->qty_received,
                    'quantity' => (string) $r->qty_remaining,
                    'unit_cost' => (string) ($r->unit_cost ?? '0.0000'),
                    'stock_value' => bcmul((string) $r->qty_remaining, (string) ($r->unit_cost ?? 0), 2),
                    'received_at' => $r->created_at,
                    'notes' => $r->notes,
                ];
            })
            ->values()
            ->all();

        return [
            'summary' => $summary,
            'items' => $rows,
        ];
    }
}
