<?php

namespace Modules\Purchase\Services;

use Illuminate\Support\Arr;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Modules\Core\Helpers\MerchantContext;
use Modules\Core\Support\DataTableConfig;
use Modules\Core\Support\ServerSideTable;
use Modules\Inventory\Enums\MutationType;
use Modules\Inventory\Services\StockService;
use Modules\Purchase\Enums\DocumentStatus;
use Modules\Purchase\Exceptions\PurchaseRuleException;
use Modules\Purchase\Models\GoodsReceipt;
use Modules\Purchase\Models\PurchaseOrder;
use Spatie\QueryBuilder\AllowedFilter;

/**
 * Siklus hidup Goods Receipt (penerimaan barang): create/update/delete draft, post, void.
 * Inilah SATU-SATUNYA tempat pembelian menggerakkan stok.
 *
 * Format input (sudah tervalidasi Form Request):
 *   $data  : branch_id?, purchase_order_id?, supplier_id, warehouse_id, receipt_date,
 *            delivery_note_number?, notes?, is_tax_inclusive?, discount_type?, discount_value?
 *   $lines : list of [product_variant_id, unit_id, unit_quantity, unit_price,
 *            discount_type?, discount_value?, tax_rate?, notes?, purchase_order_item_id?]
 *
 * Aturan:
 *  - Penerimaan dari PO: setiap baris wajib merujuk item PO dengan varian yang sama dan
 *    tidak boleh melebihi SISA PO. Barang di luar PO dicatat pada penerimaan tanpa PO.
 *  - Draft hanya diperiksa terhadap sisa PO untuk umpan balik cepat; pemeriksaan YANG
 *    MENENTUKAN dilakukan saat post, di bawah kunci baris PO.
 */
class GoodsReceiptService
{
    private const HEADER_FIELDS = [
        'branch_id',
        'purchase_order_id',
        'supplier_id',
        'warehouse_id',
        'receipt_date',
        'delivery_note_number',
        'notes',
    ];

    public function __construct(
        private readonly PurchaseDocumentPreparer $preparer,
        private readonly PurchaseOrderService $orders,
        private readonly StockService $stock,
        private readonly PurchaseDocumentNumberService $numbers,
        private readonly PurchaseSettingsResolver $settings,
        private readonly SupplierCatalogService $supplierCatalog,
    ) {}

    public function getPaginated(Request $request): LengthAwarePaginator
    {
        $config = new DataTableConfig(
            allowedFilters: [
                AllowedFilter::exact('status'),
                AllowedFilter::exact('supplier_id'),
                AllowedFilter::exact('warehouse_id'),
            ],
            allowedSorts: ['document_number', 'receipt_date', 'grand_total', 'created_at'],
            searchableColumns: ['document_number', 'delivery_note_number'],
            defaultSort: '-receipt_date',
        );

        return ServerSideTable::paginate(
            GoodsReceipt::query()->with(['supplier:id,name', 'warehouse:id,name'])->withCount('items'),
            $config,
            $request
        );
    }

    /** Pilihan aktif untuk form penerimaan, dibatasi ke merchant saat ini. */
    public function getOptions(): array
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        $suppliers = DB::table('suppliers')
            ->where('merchant_id', $merchantId)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->orderBy('name')
            ->get(['id', 'name', 'code']);

        $warehouses = DB::table('warehouses')
            ->where('merchant_id', $merchantId)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->orderBy('name')
            ->get(['id', 'name', 'code']);

        $settings = $this->settings->get();

        $orders = DB::table('purchase_orders')
            ->where('merchant_id', $merchantId)
            ->whereIn('status', ['approved', 'partially_received'])
            ->whereNull('deleted_at')
            ->orderByDesc('order_date')
            ->limit(100)
            ->get(['id', 'document_number', 'supplier_id', 'warehouse_id', 'order_date']);

        return [
            'suppliers' => $suppliers,
            'warehouses' => $warehouses,
            'orders' => $orders,
            'settings' => [
                'require_po' => $settings->requirePo,
            ],
        ];
    }

    /** Search active, stock-tracked product variants and their active units for the GR form. */
    public function searchProductUnits(string $search, ?int $supplierId = null): array
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        $variantsQuery = DB::table('products as p')
            ->join('product_variants as pv', 'pv.product_id', '=', 'p.id')
            ->where('p.merchant_id', $merchantId)
            ->where('pv.merchant_id', $merchantId)
            ->whereIn('p.type', ['product', 'raw_material', 'semi_finished'])
            ->where('p.track_stock', true)
            ->where('p.can_be_purchased', true)
            ->where('p.is_active', true)
            ->where('pv.is_active', true)
            ->whereNull('p.deleted_at')
            ->whereNull('pv.deleted_at')
            ->whereExists(function ($query) use ($merchantId) {
                $query->selectRaw('1')
                    ->from('product_variant_units as pvu')
                    ->join('product_variants as pv_unit', 'pv_unit.id', '=', 'pvu.product_variant_id')
                    ->join('product_unit_conversions as puc', function ($join) {
                        $join->on('puc.product_id', '=', 'pv_unit.product_id')
                            ->on('puc.unit_id', '=', 'pvu.unit_id');
                    })
                    ->join('units as u', 'u.id', '=', 'pvu.unit_id')
                    ->whereColumn('pvu.product_variant_id', 'pv.id')
                    ->where('pvu.merchant_id', $merchantId)
                    ->where('pv_unit.merchant_id', $merchantId)
                    ->where('puc.merchant_id', $merchantId)
                    ->where('pvu.is_active', true)
                    ->where('u.is_active', true)
                    ->whereNull('pvu.deleted_at')
                    ->whereNull('u.deleted_at')
                    ->where(function ($query) use ($merchantId) {
                        $query->whereNull('u.merchant_id')->orWhere('u.merchant_id', $merchantId);
                    });
            });

        if ($supplierId !== null) {
            $variantsQuery->where(function ($query) use ($merchantId, $supplierId) {
                $query->whereNotExists(function ($supplierQuery) use ($merchantId) {
                    $supplierQuery->selectRaw('1')
                        ->from('product_supplier as ps')
                        ->whereColumn('ps.product_id', 'p.id')
                        ->where('ps.merchant_id', $merchantId);
                })->orWhereExists(function ($supplierQuery) use ($merchantId, $supplierId) {
                    $supplierQuery->selectRaw('1')
                        ->from('product_supplier as ps')
                        ->whereColumn('ps.product_id', 'p.id')
                        ->where('ps.merchant_id', $merchantId)
                        ->where('ps.supplier_id', $supplierId);
                });
            });
        }

        $search = trim($search);
        if ($search !== '') {
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_strtolower($search));
            $like = '%' . $escaped . '%';
            $variantsQuery->where(function ($query) use ($like, $merchantId) {
                $query->whereRaw('LOWER(p.name) LIKE ?', [$like])
                    ->orWhereRaw("LOWER(COALESCE(pv.name, '')) LIKE ?", [$like])
                    ->orWhereRaw("LOWER(COALESCE(pv.sku, '')) LIKE ?", [$like])
                    ->orWhereExists(function ($unitsQuery) use ($like, $merchantId) {
                        $unitsQuery->selectRaw('1')
                            ->from('product_variant_units as pvu')
                            ->join('units as u', 'u.id', '=', 'pvu.unit_id')
                            ->whereColumn('pvu.product_variant_id', 'pv.id')
                            ->where('pvu.merchant_id', $merchantId)
                            ->where('pvu.is_active', true)
                            ->whereNull('pvu.deleted_at')
                            ->whereNull('u.deleted_at')
                            ->where(function ($unitsQuery) use ($like) {
                                $unitsQuery->whereRaw('LOWER(u.name) LIKE ?', [$like])
                                    ->orWhereRaw("LOWER(COALESCE(u.code, '')) LIKE ?", [$like]);
                            });
                    });
            });
        }

        $variants = $variantsQuery
            ->orderBy('p.name')
            ->orderBy('pv.sku')
            ->limit(30)
            ->get([
                'p.id as product_id',
                'p.name as product_name',
                'pv.id as product_variant_id',
                'pv.name as variant_name',
                'pv.sku',
                'p.tax_rate',
            ]);

        if ($variants->isEmpty()) {
            return [];
        }

        $units = DB::table('product_variant_units as pvu')
            ->join('product_variants as pv_unit', 'pv_unit.id', '=', 'pvu.product_variant_id')
            ->join('product_unit_conversions as puc', function ($join) {
                $join->on('puc.product_id', '=', 'pv_unit.product_id')
                    ->on('puc.unit_id', '=', 'pvu.unit_id');
            })
            ->join('units as u', 'u.id', '=', 'pvu.unit_id')
            ->whereIn('pvu.product_variant_id', $variants->pluck('product_variant_id'))
            ->where('pvu.merchant_id', $merchantId)
            ->where('pv_unit.merchant_id', $merchantId)
            ->where('puc.merchant_id', $merchantId)
            ->where('pvu.is_active', true)
            ->where('u.is_active', true)
            ->whereNull('pvu.deleted_at')
            ->whereNull('u.deleted_at')
            ->where(function ($query) use ($merchantId) {
                $query->whereNull('u.merchant_id')->orWhere('u.merchant_id', $merchantId);
            })
            ->orderByDesc('puc.is_base')
            ->orderBy('u.name')
            ->get([
                'pvu.product_variant_id',
                'pvu.unit_id',
                'u.name as unit_name',
                'u.code as unit_code',
                'puc.conversion_value as conversion_rate',
                'puc.is_base',
                'pvu.cost as unit_cost',
            ])
            ->groupBy('product_variant_id');

        $productIds = $variants->pluck('product_id')->unique()->values()->all();

        $catalogSuppliersByProduct = $productIds !== []
            ? DB::table('product_supplier')
                ->where('merchant_id', $merchantId)
                ->whereIn('product_id', $productIds)
                ->get(['product_id', 'supplier_id'])
                ->groupBy('product_id')
                ->map(fn ($rows) => $rows->pluck('supplier_id')->map(fn ($id) => (int) $id)->unique()->values()->all())
            : collect();

        $catalogByProduct = $supplierId !== null
            ? DB::table('product_supplier')
                ->where('merchant_id', $merchantId)
                ->where('supplier_id', $supplierId)
                ->whereIn('product_id', $productIds)
                ->get([
                    'product_id',
                    'supplier_sku',
                    'contract_price',
                    'last_purchase_price',
                    'last_purchased_at',
                    'min_order_qty',
                    'lead_time_days',
                    'is_preferred',
                ])
                ->keyBy('product_id')
            : collect();

        return $variants
            ->map(function ($variant) use ($units, $catalogByProduct, $catalogSuppliersByProduct) {
                $catalog = $catalogByProduct->get($variant->product_id);
                $contractBase = $catalog && $catalog->contract_price !== null && (float) $catalog->contract_price > 0
                    ? (float) $catalog->contract_price
                    : null;
                $lastBase = $catalog && $catalog->last_purchase_price !== null && (float) $catalog->last_purchase_price > 0
                    ? (float) $catalog->last_purchase_price
                    : null;

                return [
                    'product_id' => $variant->product_id,
                    'product_name' => $variant->product_name,
                    'product_variant_id' => $variant->product_variant_id,
                    'variant_name' => $variant->variant_name,
                    'sku' => $variant->sku,
                    'tax_rate' => $variant->tax_rate,
                    'catalog_supplier_ids' => $catalogSuppliersByProduct->get($variant->product_id) ?? [],
                    'supplier_catalog' => $catalog ? [
                        'supplier_sku' => $catalog->supplier_sku,
                        'contract_price' => $catalog->contract_price !== null ? (float) $catalog->contract_price : null,
                        'last_purchase_price' => $catalog->last_purchase_price !== null ? (float) $catalog->last_purchase_price : null,
                        'last_purchased_at' => $catalog->last_purchased_at,
                        'min_order_qty' => $catalog->min_order_qty !== null ? (float) $catalog->min_order_qty : null,
                        'lead_time_days' => $catalog->lead_time_days !== null ? (int) $catalog->lead_time_days : null,
                        'is_preferred' => (bool) $catalog->is_preferred,
                    ] : null,
                    'units' => $units->get($variant->product_variant_id, collect())
                        ->map(function ($unit) use ($contractBase, $lastBase) {
                            $row = (array) $unit;
                            $conv = (float) ($row['conversion_rate'] ?? 1);
                            if ($contractBase !== null) {
                                $row['suggested_unit_price'] = round($contractBase * $conv, 4);
                                $row['price_source'] = 'contract';
                            } elseif ($lastBase !== null) {
                                $row['suggested_unit_price'] = round($lastBase * $conv, 4);
                                $row['price_source'] = 'last_purchase';
                            } else {
                                $row['suggested_unit_price'] = $row['unit_cost'] !== null ? (float) $row['unit_cost'] : 0.0;
                                $row['price_source'] = 'master_cost';
                            }

                            return $row;
                        })
                        ->values()
                        ->all(),
                ];
            })
            ->all();
    }

    public function find(int $id): GoodsReceipt
    {
        $receipt = GoodsReceipt::query()
            ->with([
                'supplier:id,name,code',
                'warehouse:id,name,code',
                'purchaseOrder:id,document_number,order_date',
                'items.productVariant.product:id,name,track_expiry',
                'items.unit:id,name,code',
                'items.batches',
                'purchaseReturns' => fn ($q) => $q->select([
                    'id', 'merchant_id', 'goods_receipt_id', 'document_number',
                    'return_date', 'status', 'settlement_method', 'reason_code', 'grand_total',
                ])->orderByDesc('return_date')->orderByDesc('id'),
                'purchaseReturns.items.productVariant.product:id,name',
                'purchaseReturns.items.unit:id,name,code',
                'creator:id,name',
                'updater:id,name',
                'poster:id,name',
                'voider:id,name',
            ])
            ->findOrFail($id);

        $this->attachAvailableUnits($receipt);

        return $receipt;
    }

    private function attachAvailableUnits(GoodsReceipt $receipt): void
    {
        $variantIds = $receipt->items->pluck('product_variant_id')->filter()->unique()->values()->all();
        if ($variantIds === [] || ! MerchantContext::check()) {
            return;
        }
        $merchantId = (int) MerchantContext::id();

        $unitsByVariant = DB::table('product_variants as pv')
            ->join('products as p', 'p.id', '=', 'pv.product_id')
            ->join('product_variant_units as pvu', 'pvu.product_variant_id', '=', 'pv.id')
            ->join('product_unit_conversions as puc', function ($join) {
                $join->on('puc.product_id', '=', 'p.id')
                    ->on('puc.unit_id', '=', 'pvu.unit_id');
            })
            ->join('units as u', 'u.id', '=', 'pvu.unit_id')
            ->whereIn('pv.id', $variantIds)
            ->where('p.merchant_id', $merchantId)
            ->where('pv.merchant_id', $merchantId)
            ->where('pvu.merchant_id', $merchantId)
            ->where('puc.merchant_id', $merchantId)
            ->where(function ($builder) use ($merchantId) {
                $builder->whereNull('u.merchant_id')->orWhere('u.merchant_id', $merchantId);
            })
            ->where('pvu.is_active', true)
            ->where('u.is_active', true)
            ->whereNull('pvu.deleted_at')
            ->whereNull('u.deleted_at')
            ->select([
                'pv.id as product_variant_id',
                'u.id as unit_id',
                'u.name as unit_name',
                'u.code as unit_code',
                'puc.conversion_value as conversion_rate',
                'puc.is_base',
                'pvu.cost as unit_cost',
            ])
            ->orderByDesc('puc.is_base')
            ->orderBy('u.name')
            ->get()
            ->groupBy('product_variant_id');

        foreach ($receipt->items as $item) {
            $units = ($unitsByVariant->get($item->product_variant_id) ?? collect())->map(fn ($u) => [
                'unit_id' => (int) $u->unit_id,
                'unit_name' => $u->unit_name,
                'unit_code' => $u->unit_code,
                'conversion_rate' => (float) $u->conversion_rate,
                'is_base' => (bool) $u->is_base,
                'unit_cost' => $u->unit_cost !== null ? (float) $u->unit_cost : 0.0,
            ])->values()->all();

            $item->setAttribute('available_units', $units);
        }
    }

    public function create(array $data, array $lines): GoodsReceipt
    {
        return DB::transaction(function () use ($data, $lines) {
            if ($this->settings->get()->requirePo && empty($data['purchase_order_id'])) {
                throw new PurchaseRuleException('Pengaturan mewajibkan penerimaan barang dibuat dari Purchase Order.');
            }

            $order = $this->loadOrderForReceipt($data['purchase_order_id'] ?? null, (int) $data['supplier_id']);
            // Defense-in-depth (IDOR/DoS guard): GR tanpa PO tidak boleh menyimpan purchase_order_item_id mentah.
            if ($order === null) {
                $lines = array_map(static fn (array $line): array => array_merge($line, ['purchase_order_item_id' => null]), $lines);
            }
            $prepared = $this->preparer->prepare($data, $lines, forReceipt: true);

            if ($order !== null) {
                $this->assertNoDraftForOrder($order);
                $this->assertWithinOrder($order, $prepared->items, lock: false);
            }

            $receipt = new GoodsReceipt();
            $receipt->fill(array_merge(
                Arr::only($data, self::HEADER_FIELDS),
                $prepared->header,
                ['document_number' => $this->numbers->generate('goods_receipt')],
            ));
            $receipt->save();
            $createdItems = $receipt->items()->createMany($prepared->items);
            $this->syncItemBatches($receipt, $createdItems, array_values($lines));

            return $receipt->load('items.batches');
        });
    }

    /** Hanya draft; item diganti seluruhnya karena belum ada stok yang bergerak. */
    public function update(GoodsReceipt $receipt, array $data, array $lines): GoodsReceipt
    {
        return DB::transaction(function () use ($receipt, $data, $lines) {
            $receipt = $this->lock($receipt);

            if (! $receipt->status->isEditable()) {
                throw new PurchaseRuleException('Hanya penerimaan berstatus draft yang dapat diubah.');
            }

            if ($this->settings->get()->requirePo && empty($data['purchase_order_id'])) {
                throw new PurchaseRuleException('Pengaturan mewajibkan penerimaan barang dibuat dari Purchase Order.');
            }

            $order = $this->loadOrderForReceipt($data['purchase_order_id'] ?? null, (int) $data['supplier_id']);
            // Defense-in-depth (IDOR/DoS guard): GR tanpa PO tidak boleh menyimpan purchase_order_item_id mentah.
            if ($order === null) {
                $lines = array_map(static fn (array $line): array => array_merge($line, ['purchase_order_item_id' => null]), $lines);
            }
            $prepared = $this->preparer->prepare($data, $lines, forReceipt: true);

            if ($order !== null) {
                $this->assertNoDraftForOrder($order, $receipt->getKey());
                $this->assertWithinOrder($order, $prepared->items, lock: false);
            }

            $receipt->fill(array_merge(Arr::only($data, self::HEADER_FIELDS), $prepared->header))->save();
            $receipt->items()->delete();
            $createdItems = $receipt->items()->createMany($prepared->items);
            $this->syncItemBatches($receipt, $createdItems, array_values($lines));

            return $receipt->load('items.batches');
        });
    }

    public function delete(GoodsReceipt $receipt): void
    {
        DB::transaction(function () use ($receipt) {
            $receipt = $this->lock($receipt);

            if (! $receipt->status->isEditable()) {
                throw new PurchaseRuleException('Hanya draft yang dapat dihapus. Penerimaan yang sudah diposting dibatalkan (void).');
            }

            $receipt->delete(); // soft delete
        });
    }

    /**
     * Posting: stok bertambah, HPP (moving average) diperbarui, qty diterima pada PO bertambah.
     * Seluruhnya satu transaksi: bila satu item gagal, tidak ada stok yang setengah berubah.
     */
    public function post(GoodsReceipt $receipt): GoodsReceipt
    {
        return DB::transaction(function () use ($receipt) {
            // Baca ulang dengan kunci: dua klik "Posting" bersamaan tidak boleh sama-sama lolos.
            $receipt = $this->lock($receipt, withItems: true);

            if (! $receipt->status->canPost()) {
                throw new PurchaseRuleException('Hanya penerimaan berstatus draft yang dapat diposting.');
            }
            if ($receipt->items->isEmpty()) {
                throw new PurchaseRuleException('Penerimaan tanpa item tidak dapat diposting.');
            }

            // Pemeriksaan sisa PO yang MENENTUKAN: baris PO dikunci, sehingga dua penerimaan
            // yang diposting bersamaan tidak bisa sama-sama memakai sisa yang sama.
            $order = null;
            $receivedByOrderItem = [];
            if ($receipt->purchase_order_id !== null) {
                $order = PurchaseOrder::query()->lockForUpdate()->findOrFail($receipt->purchase_order_id);
                if (! $order->status->canReceive()) {
                    throw new PurchaseRuleException('PO sudah tidak dapat menerima barang (status: ' . $order->status->label() . ').');
                }
                $receivedByOrderItem = $this->assertWithinOrder($order, $receipt->items, lock: true);
            }

            // Item diurutkan tetap sebelum memutasi stok: baris warehouse_stocks dikunci
            // berurutan, sehingga dua posting bersamaan tidak saling menunggu (deadlock).
            $items = $receipt->items->sortBy([['product_variant_id', 'asc'], ['id', 'asc']]);

            $stockBatches = app(\Modules\Inventory\Services\StockBatchService::class);
            $hasBatchTable = \Illuminate\Support\Facades\Schema::hasTable('stock_batches');
            $trackExpiryByVariant = $hasBatchTable
                ? DB::table('product_variants as pv')
                    ->join('products as p', 'p.id', '=', 'pv.product_id')
                    ->where('pv.merchant_id', $receipt->merchant_id)
                    ->whereIn('pv.id', $items->pluck('product_variant_id')->unique())
                    ->get(['pv.id', 'p.name', 'p.track_expiry'])
                    ->keyBy('id')
                : collect();

            foreach ($items as $item) {
                $variantMeta = $trackExpiryByVariant->get($item->product_variant_id);
                if ($variantMeta && ! empty($variantMeta->track_expiry)) {
                    $itemBatches = $item->batches ?? collect();
                    if ($itemBatches->isEmpty() || $itemBatches->contains(fn ($b) => $b->expiry_date === null)) {
                        throw new PurchaseRuleException(
                            "Produk \"{$variantMeta->name}\" mewajibkan pencatatan batch & tanggal kedaluwarsa saat penerimaan."
                        );
                    }
                }

                // unit_cost (per SATUAN DASAR) sudah memuat diskon, alokasi diskon header,
                // dan pajak bila tax_in_cost; inilah yang memengaruhi moving average.
                $this->stock->recordMutation(
                    warehouseId: $receipt->warehouse_id,
                    productVariantId: $item->product_variant_id,
                    baseQuantity: (float) $item->base_quantity,
                    mutationType: MutationType::PurchaseReceipt->value,
                    incomingUnitCost: (float) $item->unit_cost,
                    referenceType: 'goods_receipt',
                    referenceId: $receipt->id,
                    referenceNumber: $receipt->document_number,
                    notes: $receipt->notes,
                );

                if ($hasBatchTable && ($item->batches ?? collect())->isNotEmpty()) {
                    foreach ($item->batches as $batch) {
                        $stockBatches->addBatch(
                            warehouseId: (int) $receipt->warehouse_id,
                            productVariantId: (int) $item->product_variant_id,
                            batchNumber: (string) $batch->batch_number,
                            expiryDate: $batch->expiry_date?->toDateString(),
                            baseQuantity: (float) $batch->base_quantity,
                            unitCost: (float) $item->unit_cost,
                            goodsReceiptId: (int) $receipt->id,
                            notes: $batch->notes,
                        );
                    }
                }
            }

            if ($order !== null) {
                $this->orders->applyReceipt($order, $receivedByOrderItem);
            }

            $receipt->forceFill([
                'status' => DocumentStatus::Posted,
                'posted_at' => now(),
                'posted_by' => auth('merchant')->id(),
            ])->save();

            // Perbarui last_purchase_price pada katalog supplier (product_supplier) bila sudah terdaftar
            $productIdsByVariant = DB::table('product_variants')
                ->where('merchant_id', $receipt->merchant_id)
                ->whereIn('id', $items->pluck('product_variant_id')->unique())
                ->pluck('product_id', 'id');

            $basePricesByProduct = [];
            foreach ($items as $item) {
                $productId = $productIdsByVariant->get($item->product_variant_id);
                if (! $productId || bccomp((string) $item->base_quantity, '0', 4) <= 0) {
                    continue;
                }
                $netBasePrice = bccomp((string) $item->subtotal, '0', 4) > 0
                    ? bcdiv((string) $item->subtotal, (string) $item->base_quantity, 4)
                    : (string) $item->unit_cost;
                $basePricesByProduct[(int) $productId] = $netBasePrice;
            }
            $this->supplierCatalog->recordLastPurchasePrices(
                (int) $receipt->supplier_id,
                $basePricesByProduct,
                $receipt->receipt_date ?? now()
            );

            return $receipt;
        });
    }

    /**
     * Void: stok dikembalikan lewat mutasi pembalik (ledger tidak pernah diedit), dan qty
     * diterima pada PO dikurangi. Ditolak bila sudah difakturkan, atau bila pengembalian
     * membuat stok negatif sementara merchant tidak mengizinkannya (diputuskan StockService).
     */
    public function void(GoodsReceipt $receipt, string $reason): GoodsReceipt
    {
        return DB::transaction(function () use ($receipt, $reason) {
            $receipt = $this->lock($receipt, withItems: true);

            if (! $receipt->status->canVoid()) {
                throw new PurchaseRuleException('Hanya penerimaan yang sudah diposting yang dapat di-void.');
            }
            // Faktur menyalin nilai penerimaan ini; faktur harus di-void lebih dulu agar
            // hutang dan stok tidak saling bertentangan.
            if ($receipt->isInvoiced()) {
                throw new PurchaseRuleException('Penerimaan sudah difakturkan. Batalkan fakturnya terlebih dahulu.');
            }
            // Retur pembelian (draft/posted) merujuk penerimaan ini; harus dihapus/di-void
            // lebih dulu agar tidak terjadi double-reversal stok dan retur yatim.
            if ($receipt->purchaseReturns()
                ->whereIn('status', [DocumentStatus::Draft->value, DocumentStatus::Posted->value])
                ->exists()) {
                throw new PurchaseRuleException('Penerimaan memiliki retur pembelian aktif (draft/posted). Hapus atau batalkan returnya terlebih dahulu.');
            }

            $order = null;
            if ($receipt->purchase_order_id !== null) {
                // Urutan lock diseragamkan dengan post(): goods_receipts -> purchase_orders -> warehouse_stocks -> stock_batches
                // untuk mencegah AB-BA deadlock saat post() dan void() berjalan bersamaan.
                $order = PurchaseOrder::query()->lockForUpdate()->findOrFail($receipt->purchase_order_id);
            }

            $items = $receipt->items->sortBy([['product_variant_id', 'asc'], ['id', 'asc']]);
            $stockBatches = app(\Modules\Inventory\Services\StockBatchService::class);
            $hasBatchTable = \Illuminate\Support\Facades\Schema::hasTable('stock_batches');

            foreach ($items as $item) {
                $this->stock->recordMutation(
                    warehouseId: $receipt->warehouse_id,
                    productVariantId: $item->product_variant_id,
                    baseQuantity: -(float) $item->base_quantity,
                    mutationType: MutationType::PurchaseReceiptVoid->value,
                    referenceType: 'goods_receipt',
                    referenceId: $receipt->id,
                    referenceNumber: $receipt->document_number,
                    notes: "Void {$receipt->document_number}: {$reason}",
                    reversedUnitCost: (float) $item->unit_cost,
                );

                if ($hasBatchTable && ($item->batches ?? collect())->isNotEmpty()) {
                    foreach ($item->batches as $batch) {
                        // post() hanya mencatat ke stock_batches jika expiry_date terisi; skip bila null agar tidak memotong batch GR lain.
                        if ($batch->expiry_date === null) {
                            continue;
                        }
                        $stockBatches->deductSpecificBatch(
                            warehouseId: (int) $receipt->warehouse_id,
                            productVariantId: (int) $item->product_variant_id,
                            batchNumber: (string) $batch->batch_number,
                            baseQuantity: (float) $batch->base_quantity,
                            expiryDate: $batch->expiry_date->toDateString(),
                        );
                    }
                }
            }

            if ($order !== null) {
                $this->orders->revertReceipt($order, $this->sumByOrderItem($receipt->items));
            }

            $receipt->forceFill([
                'status' => DocumentStatus::Voided,
                'voided_at' => now(),
                'voided_by' => auth('merchant')->id(),
                'void_reason' => $reason,
            ])->save();

            return $receipt;
        });
    }

    /** PO harus terbuka dan milik supplier yang sama dengan penerimaan. */
    private function loadOrderForReceipt(mixed $orderId, int $supplierId): ?PurchaseOrder
    {
        if ($orderId === null || $orderId === '') {
            return null;
        }

        // MerchantScope: PO milik merchant lain tidak akan ditemukan.
        // Kunci PO agar pembuatan dua draft untuk PO yang sama berjalan serial.
        $order = PurchaseOrder::query()->lockForUpdate()->findOrFail((int) $orderId);

        if (! $order->status->canReceive()) {
            throw new PurchaseRuleException('PO ini belum disetujui atau sudah tidak dapat menerima barang.');
        }
        if ((int) $order->supplier_id !== $supplierId) {
            throw new PurchaseRuleException('Supplier penerimaan harus sama dengan supplier pada PO.');
        }

        return $order;
    }

    /**
     * Satu PO hanya boleh memiliki satu draft Goods Receipt aktif.
     * Penerimaan posted tetap boleh lebih dari satu untuk mendukung partial receipt.
     */
    private function assertNoDraftForOrder(PurchaseOrder $order, ?int $ignoreReceiptId = null): void
    {
        $query = GoodsReceipt::query()
            ->where('purchase_order_id', $order->getKey())
            ->where('status', DocumentStatus::Draft->value);

        if ($ignoreReceiptId !== null) {
            $query->whereKeyNot($ignoreReceiptId);
        }

        if ($query->exists()) {
            throw new PurchaseRuleException(
                "PO {$order->document_number} sudah memiliki draft penerimaan barang. Selesaikan, ubah, atau hapus draft tersebut terlebih dahulu."
            );
        }
    }

    /**
     * Pastikan setiap baris merujuk item PO yang benar dan total per item PO tidak melebihi sisa.
     *
     * @param  iterable<array<string,mixed>|\Modules\Purchase\Models\GoodsReceiptItem> $items
     * @return array<int,string> id item PO => total qty satuan dasar yang diminta
     */
    private function assertWithinOrder(PurchaseOrder $order, iterable $items, bool $lock): array
    {
        $query = $order->items()->orderBy('id');
        if ($lock) {
            $query->lockForUpdate();
        }
        $orderItems = $query->get()->keyBy('id');

        $requested = [];
        foreach ($items as $item) {
            $orderItemId = data_get($item, 'purchase_order_item_id');
            if ($orderItemId === null) {
                throw new PurchaseRuleException('Setiap baris penerimaan dari PO harus merujuk item PO. Barang di luar PO dicatat pada penerimaan tanpa PO.');
            }

            $orderItem = $orderItems->get((int) $orderItemId)
                ?? throw new PurchaseRuleException("Item PO #{$orderItemId} bukan bagian dari PO ini.");

            if ((int) data_get($item, 'product_variant_id') !== (int) $orderItem->product_variant_id) {
                throw new PurchaseRuleException("Produk pada baris tidak sesuai dengan item PO #{$orderItemId}.");
            }

            $requested[$orderItem->id] = bcadd($requested[$orderItem->id] ?? '0', (string) data_get($item, 'base_quantity'), 4);
        }

        foreach ($requested as $orderItemId => $qty) {
            if (bccomp($qty, (string) $orderItems->get($orderItemId)->remaining_base_quantity, 4) > 0) {
                throw new PurchaseRuleException("Penerimaan melebihi sisa PO pada item #{$orderItemId}.");
            }
        }

        return $requested;
    }

    /**
     * @param  iterable<\Modules\Purchase\Models\GoodsReceiptItem> $items
     * @return array<int,string>
     */
    private function sumByOrderItem(iterable $items): array
    {
        $sum = [];
        foreach ($items as $item) {
            if ($item->purchase_order_item_id === null) {
                continue;
            }
            $sum[$item->purchase_order_item_id] = bcadd($sum[$item->purchase_order_item_id] ?? '0', (string) $item->base_quantity, 4);
        }

        return $sum;
    }

    /**
     * Simpan pecahan batch/expiry per baris item GR (mendukung multi-expiry per item).
     * Nomor batch di-generate otomatis jika kosong (mis. GR-202611-0001-L1-B1).
     */
    private function syncItemBatches(GoodsReceipt $receipt, \Illuminate\Support\Collection $createdItems, array $rawLines): void
    {
        if (! \Illuminate\Support\Facades\Schema::hasTable('goods_receipt_item_batches')) {
            return;
        }

        foreach ($createdItems->values() as $lineIdx => $item) {
            $rawBatches = $rawLines[$lineIdx]['batches'] ?? [];
            if (! is_array($rawBatches) || $rawBatches === []) {
                continue;
            }

            $sumUnitQty = '0.0000';
            $sumBaseQty = '0.0000';
            $itemBaseQty = number_format((float) $item->base_quantity, 4, '.', '');
            $batchList = array_values($rawBatches);
            $lastIdx = count($batchList) - 1;
            $records = [];
            foreach ($batchList as $batchIdx => $b) {
                $unitQty = number_format((float) ($b['unit_quantity'] ?? 0), 4, '.', '');
                if (bccomp($unitQty, '0', 4) <= 0) {
                    throw new PurchaseRuleException('Kuantitas setiap batch harus lebih besar dari 0.');
                }

                $sumUnitQty = bcadd($sumUnitQty, $unitQty, 4);
                $batchNo = trim((string) ($b['batch_number'] ?? ''));
                if ($batchNo === '') {
                    $batchNo = sprintf('%s-L%d-B%d', $receipt->document_number, $lineIdx + 1, $batchIdx + 1);
                }

                // Pastikan SUM(batches.base_quantity) persis sama dengan item.base_quantity (anti drift pembulatan)
                if ($batchIdx === $lastIdx) {
                    $baseQty = bcsub($itemBaseQty, $sumBaseQty, 4);
                    if (bccomp($baseQty, '0', 4) <= 0) {
                        $baseQty = number_format((float) bcmul($unitQty, (string) $item->conversion_rate, 10), 4, '.', '');
                    }
                } else {
                    $baseQty = number_format((float) bcmul($unitQty, (string) $item->conversion_rate, 10), 4, '.', '');
                }
                $sumBaseQty = bcadd($sumBaseQty, $baseQty, 4);

                $records[] = [
                    'batch_number' => $batchNo,
                    'expiry_date' => ! empty($b['expiry_date']) ? $b['expiry_date'] : null,
                    'unit_quantity' => $unitQty,
                    'base_quantity' => $baseQty,
                    'notes' => isset($b['notes']) && trim((string) $b['notes']) !== '' ? trim((string) $b['notes']) : null,
                ];
            }

            $itemUnitQty = number_format((float) $item->unit_quantity, 4, '.', '');
            if (bccomp($sumUnitQty, $itemUnitQty, 4) !== 0) {
                throw new PurchaseRuleException(
                    "Total kuantitas batch ({$sumUnitQty}) pada baris #" . ($lineIdx + 1) . " harus sama dengan kuantitas diterima ({$itemUnitQty})."
                );
            }

            $item->batches()->createMany($records);
        }
    }

    /** Kunci baris dan baca ulang (status model dari pemanggil bisa sudah basi). */
    private function lock(GoodsReceipt $receipt, bool $withItems = false): GoodsReceipt
    {
        $query = GoodsReceipt::query()->lockForUpdate();
        if ($withItems) {
            $query->with(\Illuminate\Support\Facades\Schema::hasTable('goods_receipt_item_batches') ? ['items.batches'] : ['items']);
        }

        return $query->findOrFail($receipt->getKey());
    }
}
