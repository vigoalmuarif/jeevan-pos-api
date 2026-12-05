<?php

namespace Modules\Purchase\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Modules\Core\Helpers\MerchantContext;

/**
 * Mengelola Katalog Harga & Informasi Pembelian per Supplier (Purchasing Info Record)
 * pada tabel product_supplier: supplier_sku, contract_price, last_purchase_price, MOQ, lead time.
 */
class SupplierCatalogService
{
    public function listForSupplier(int $supplierId, string $search = ''): Collection
    {
        $merchantId = $this->requireMerchant();

        $query = DB::table('product_supplier as ps')
            ->join('products as p', 'p.id', '=', 'ps.product_id')
            ->where('ps.merchant_id', $merchantId)
            ->where('p.merchant_id', $merchantId)
            ->where('ps.supplier_id', $supplierId)
            ->whereNull('p.deleted_at');

        $search = trim($search);
        if ($search !== '') {
            $like = '%'.mb_strtolower($search).'%';
            $query->where(function ($q) use ($like) {
                $q->whereRaw('LOWER(p.name) LIKE ?', [$like])
                    ->orWhereRaw("LOWER(COALESCE(ps.supplier_sku, '')) LIKE ?", [$like]);
            });
        }

        return $query
            ->orderByDesc('ps.is_preferred')
            ->orderBy('p.name')
            ->get([
                'ps.id',
                'ps.supplier_id',
                'ps.product_id',
                'p.name as product_name',
                'ps.supplier_sku',
                'ps.contract_price',
                'ps.last_purchase_price',
                'ps.last_purchased_at',
                'ps.min_order_qty',
                'ps.lead_time_days',
                'ps.is_preferred',
                'ps.updated_at',
            ]);
    }

    public function upsert(int $supplierId, array $data): object
    {
        $merchantId = $this->requireMerchant();
        $productId = (int) $data['product_id'];

        return DB::transaction(function () use ($merchantId, $supplierId, $productId, $data) {
            if (! empty($data['is_preferred'])) {
                DB::table('product_supplier')
                    ->where('merchant_id', $merchantId)
                    ->where('product_id', $productId)
                    ->where('supplier_id', '<>', $supplierId)
                    ->update(['is_preferred' => false, 'updated_at' => now()]);
            }

            $existing = DB::table('product_supplier')
                ->where('merchant_id', $merchantId)
                ->where('supplier_id', $supplierId)
                ->where('product_id', $productId)
                ->first();

            $payload = [
                'supplier_sku' => $data['supplier_sku'] ?? null,
                'contract_price' => isset($data['contract_price']) && $data['contract_price'] !== ''
                    ? (string) $data['contract_price']
                    : null,
                'min_order_qty' => isset($data['min_order_qty']) && $data['min_order_qty'] !== ''
                    ? (string) $data['min_order_qty']
                    : null,
                'lead_time_days' => isset($data['lead_time_days']) && $data['lead_time_days'] !== ''
                    ? (int) $data['lead_time_days']
                    : null,
                'is_preferred' => (bool) ($data['is_preferred'] ?? false),
                'updated_at' => now(),
            ];

            if ($existing) {
                DB::table('product_supplier')
                    ->where('id', $existing->id)
                    ->update($payload);
                $id = $existing->id;
            } else {
                $id = DB::table('product_supplier')->insertGetId(array_merge($payload, [
                    'merchant_id' => $merchantId,
                    'supplier_id' => $supplierId,
                    'product_id' => $productId,
                    'created_at' => now(),
                ]));
            }

            return DB::table('product_supplier as ps')
                ->join('products as p', 'p.id', '=', 'ps.product_id')
                ->where('ps.id', $id)
                ->first([
                    'ps.id',
                    'ps.supplier_id',
                    'ps.product_id',
                    'p.name as product_name',
                    'ps.supplier_sku',
                    'ps.contract_price',
                    'ps.last_purchase_price',
                    'ps.last_purchased_at',
                    'ps.min_order_qty',
                    'ps.lead_time_days',
                    'ps.is_preferred',
                    'ps.updated_at',
                ]);
        });
    }

    public function delete(int $supplierId, int $productId): void
    {
        $merchantId = $this->requireMerchant();

        DB::table('product_supplier')
            ->where('merchant_id', $merchantId)
            ->where('supplier_id', $supplierId)
            ->where('product_id', $productId)
            ->delete();
    }

    /**
     * Perbarui harga beli terakhir (per satuan dasar) pada entri katalog supplier yang sudah terdaftar.
     * Sengaja hanya UPDATE (bukan INSERT) agar produk umum tanpa supplier tidak terkunci ke 1 supplier.
     *
     * @param array<int, string> $baseUnitPriceByProductId product_id => harga netto per satuan dasar
     */
    public function recordLastPurchasePrices(int $supplierId, array $baseUnitPriceByProductId, mixed $purchasedAt = null): void
    {
        if ($baseUnitPriceByProductId === []) {
            return;
        }

        $merchantId = $this->requireMerchant();
        $timestamp = $purchasedAt ?? now();

        $existingProductIds = DB::table('product_supplier')
            ->where('merchant_id', $merchantId)
            ->where('supplier_id', $supplierId)
            ->whereIn('product_id', array_keys($baseUnitPriceByProductId))
            ->pluck('product_id');

        foreach ($existingProductIds as $productId) {
            $price = $baseUnitPriceByProductId[(int) $productId] ?? null;
            if ($price === null || bccomp($price, '0', 4) <= 0) {
                continue;
            }

            DB::table('product_supplier')
                ->where('merchant_id', $merchantId)
                ->where('supplier_id', $supplierId)
                ->where('product_id', (int) $productId)
                ->update([
                    'last_purchase_price' => $price,
                    'last_purchased_at' => $timestamp,
                    'updated_at' => now(),
                ]);
        }
    }

    private function requireMerchant(): int
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        return (int) $merchantId;
    }
}
