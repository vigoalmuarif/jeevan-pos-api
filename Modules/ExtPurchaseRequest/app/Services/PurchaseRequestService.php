<?php

declare(strict_types=1);

namespace Modules\ExtPurchaseRequest\Services;

use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Core\Helpers\MerchantContext;
use Modules\ExtPurchaseRequest\Enums\PurchaseRequestSource;
use Modules\ExtPurchaseRequest\Enums\PurchaseRequestStatus;
use Modules\ExtPurchaseRequest\Models\PurchaseRequest;
use Modules\ExtPurchaseRequest\Models\PurchaseRequestItem;
use Modules\Purchase\Exceptions\PurchaseRuleException;
use Modules\Purchase\Models\PurchaseOrder;
use Modules\Purchase\Services\PurchaseDocumentNumberService;
use Modules\Purchase\Services\PurchaseLineResolver;
use Modules\Purchase\Services\PurchaseOrderService;
use Modules\Purchase\Services\PurchaseSettingsResolver;
use Modules\Purchase\Support\Numeric;
use Modules\Purchase\Support\Quantity;
use Modules\Purchase\Support\SeparationOfDuties;

/**
 * Purchase Request (PR): permintaan pembelian internal. Tidak menggerakkan stok maupun hutang.
 * Fitur ini OPSIONAL: aktif hanya bila setting merchant purchase.request_enabled = true.
 */
class PurchaseRequestService
{
    private const HEADER_FIELDS = ['branch_id', 'warehouse_id', 'request_date', 'required_date', 'notes'];

    public function __construct(
        private readonly PurchaseLineResolver $lineResolver,
        private readonly PurchaseDocumentNumberService $numbers,
        private readonly PurchaseSettingsResolver $settings,
        private readonly PurchaseOrderService $orders,
        private readonly PurchaseRequestOrderLinker $links,
        private readonly \Modules\Purchase\Services\PurchaseApprovalService $approvals,
    ) {}

    // -------------------------------------------------------
    // Query / Listing
    // -------------------------------------------------------

    public function getPaginated(array $filters = [], int $perPage = 15)
    {
        $this->requireMerchant();
        $perPage = min(max($perPage, 1), 100);

        $estimatedTotalSub = DB::table('purchase_request_items as pri')
            ->whereColumn('pri.purchase_request_id', 'purchase_requests.id')
            ->selectRaw('COALESCE(SUM(CASE WHEN pri.estimated_unit_price IS NOT NULL THEN pri.unit_quantity * pri.estimated_unit_price ELSE 0 END), 0)');

        $query = PurchaseRequest::query()
            ->select('purchase_requests.*')
            ->selectSub($estimatedTotalSub, 'estimated_total_sum')
            ->with([
                'warehouse:id,name,code',
                'branch:id,name,code',
                'creator:id,name',
            ])
            ->withCount('items');

        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['warehouse_id'])) {
            $query->where('warehouse_id', $filters['warehouse_id']);
        }
        if (! empty($filters['branch_id'])) {
            $query->where('branch_id', $filters['branch_id']);
        }
        if (! empty($filters['source'])) {
            $query->where('source', $filters['source']);
        }
        if (! empty($filters['search'])) {
            $term = '%'.mb_strtolower(trim((string) $filters['search'])).'%';
            $query->where(function ($q) use ($term) {
                $q->whereRaw('LOWER(document_number) LIKE ?', [$term])
                    ->orWhereRaw("LOWER(COALESCE(notes, '')) LIKE ?", [$term]);
            });
        }

        $allowedSorts = ['document_number', 'request_date', 'required_date', 'status', 'created_at', 'id'];
        $sortBy = is_string($filters['sort_by'] ?? null) && in_array($filters['sort_by'], $allowedSorts, true)
            ? $filters['sort_by']
            : null;
        $sortDir = strtolower((string) ($filters['sort_dir'] ?? 'desc')) === 'asc' ? 'asc' : 'desc';

        if ($sortBy !== null) {
            $query->orderBy($sortBy, $sortDir)->orderByDesc('id');
        } else {
            $query->orderByDesc('request_date')->orderByDesc('id');
        }

        return $query->paginate($perPage);
    }

    public function find(int $id): PurchaseRequest
    {
        $this->requireMerchant();

        $request = PurchaseRequest::query()
            ->with([
                'warehouse:id,name,code',
                'branch:id,name,code',
                'creator:id,name',
                'submitter:id,name',
                'approver:id,name',
                'rejecter:id,name',
                'canceller:id,name',
                'closer:id,name',
                'items.productVariant.product:id,name,can_be_sold',
                'items.unit:id,name,code',
                'items.suggestedSupplier:id,name,code',
                'items.orderLinks.orderItem.purchaseOrder:id,document_number,status,order_date',
            ])
            ->findOrFail($id);

        $this->attachAvailableUnits($request);

        return $request;
    }

    private function attachAvailableUnits(PurchaseRequest $request): void
    {
        $variantIds = $request->items->pluck('product_variant_id')->filter()->unique()->values()->all();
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

        foreach ($request->items as $item) {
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

    public function getOptions(): array
    {
        $merchantId = $this->requireMerchant();
        $warehouses = DB::table('warehouses')
            ->where('merchant_id', $merchantId)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->orderBy('name')
            ->get(['id', 'name', 'code', 'type']);

        $branches = DB::table('branches')
            ->where('merchant_id', $merchantId)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->orderBy('name')
            ->get(['id', 'name', 'code']);

        $suppliers = DB::table('suppliers')
            ->where('merchant_id', $merchantId)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->orderBy('name')
            ->get(['id', 'name', 'code']);

        $branchWarehouses = DB::table('branch_warehouses')
            ->where('merchant_id', $merchantId)
            ->where('is_active', true)
            ->get(['branch_id', 'warehouse_id', 'is_primary']);

        $settings = $this->settings->get();

        return [
            'warehouses' => $warehouses,
            'branches' => $branches,
            'branch_warehouses' => $branchWarehouses,
            'suppliers' => $suppliers,
            'settings' => [
                'request_enabled' => $settings->requestEnabled,
                'separate_approver' => $settings->separateApprover,
                'prices_include_tax' => $settings->pricesIncludeTax,
                'default_tax_rate' => (float) $settings->defaultTaxRate,
                'pr_product_scope' => $settings->prProductScope,
            ],
        ];
    }

    /**
     * Cari produk/varian untuk item PR:
     * - Menyertakan produk jual (can_be_sold = true, difilter jika cabang punya assortment)
     * - Menyertakan produk non-jual (can_be_sold = false: bahan baku / packaging / operasional)
     * - Menyertakan on_hand_stock jika warehouse_id diberikan
     * - Memfilter exclude_variant_ids agar produk yang sudah dipilih tidak muncul kembali
     */
    public function searchProductOptions(array $filters = []): array
    {
        $merchantId = $this->requireMerchant();

        $search = trim((string) ($filters['search'] ?? ''));
        $warehouseId = isset($filters['warehouse_id']) && $filters['warehouse_id'] !== '' ? (int) $filters['warehouse_id'] : null;
        $branchId = isset($filters['branch_id']) && $filters['branch_id'] !== '' ? (int) $filters['branch_id'] : null;
        $canBeSold = isset($filters['can_be_sold']) ? filter_var($filters['can_be_sold'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) : null;
        $includeUnassigned = filter_var($filters['include_unassigned'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $perPage = min(max((int) ($filters['per_page'] ?? 30), 1), 50);

        $excludeVariantIds = collect($filters['exclude_variant_ids'] ?? [])
            ->filter(fn ($id) => is_numeric($id) && (int) $id > 0)
            ->map(fn ($id) => (int) $id)
            ->all();

        $query = DB::table('products as p')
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
            ->whereExists(function ($unitQuery) use ($merchantId) {
                $unitQuery->selectRaw('1')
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
                    ->where(function ($q) use ($merchantId) {
                        $q->whereNull('u.merchant_id')->orWhere('u.merchant_id', $merchantId);
                    });
            });

        if ($excludeVariantIds !== []) {
            $query->whereNotIn('pv.id', $excludeVariantIds);
        }

        // 1. Validasi relasi Gudang & Cabang jika keduanya dipilih
        if ($warehouseId !== null && $branchId !== null) {
            $isLinked = DB::table('branch_warehouses')
                ->where('merchant_id', $merchantId)
                ->where('warehouse_id', $warehouseId)
                ->where('branch_id', $branchId)
                ->where('is_active', true)
                ->exists();

            if (! $isLinked) {
                return [];
            }
        }

        // 2. Evaluasi kebijakan cakupan produk PR berdasarkan setting merchant (pr_product_scope)
        $scopeCtx = $this->resolveScopeContext($warehouseId, $branchId, $includeUnassigned);
        $catalogBranchIds = $scopeCtx['catalog_branch_ids'];

        // 3. Terapkan filter assortment cabang jika kebijakan mengharuskan penyaringan
        if ($scopeCtx['should_filter'] && $catalogBranchIds !== []) {
            $query->where(function ($sub) use ($merchantId, $catalogBranchIds) {
                // Selalu sertakan produk non-jual (bahan baku/supplies operasional)
                $sub->where('p.can_be_sold', false);

                // Untuk produk yang dijual, HANYA yang terdaftar di branch_active_products untuk cabang target
                $sub->orWhere(function ($q) use ($merchantId, $catalogBranchIds) {
                    $q->where('p.can_be_sold', true)
                        ->whereExists(function ($bap) use ($merchantId, $catalogBranchIds) {
                            $bap->selectRaw('1')
                                ->from('branch_active_products as bap')
                                ->whereColumn('bap.product_variant_id', 'pv.id')
                                ->whereIn('bap.branch_id', $catalogBranchIds)
                                ->where('bap.merchant_id', $merchantId);
                        });
                });
            });
        }

        // Filter manual can_be_sold jika secara spesifik dikirim
        if ($canBeSold !== null) {
            $query->where('p.can_be_sold', $canBeSold);
        }

        // Filter pencarian (case-insensitive untuk PostgreSQL & SQLite)
        if ($search !== '') {
            $lowerSearch = mb_strtolower($search);
            $like = "%{$lowerSearch}%";
            $query->where(function ($builder) use ($like) {
                $builder->whereRaw('LOWER(p.name) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(COALESCE(pv.name, \'\')) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(pv.sku) LIKE ?', [$like]);
            });
        }

        if ($catalogBranchIds !== [] && ! $scopeCtx['should_filter']) {
            $placeholders = implode(',', array_fill(0, count($catalogBranchIds), '?'));
            $query->orderByRaw(
                "CASE WHEN p.can_be_sold = false OR EXISTS (SELECT 1 FROM branch_active_products bap WHERE bap.product_variant_id = pv.id AND bap.merchant_id = ? AND bap.branch_id IN ({$placeholders})) THEN 0 ELSE 1 END",
                array_merge([$merchantId], $catalogBranchIds)
            );
        }

        $variants = $query
            ->select([
                'pv.id as product_variant_id',
                'p.id as product_id',
                'p.name as product_name',
                'pv.name as variant_name',
                'pv.sku',
                'p.can_be_sold',
            ])
            ->orderBy('p.name')
            ->orderBy('pv.sku')
            ->limit($perPage)
            ->get();

        if ($variants->isEmpty()) {
            return [];
        }

        $variantIds = $variants->pluck('product_variant_id')->all();
        $productIds = $variants->pluck('product_id')->unique()->all();

        // 1. Ambil konversi satuan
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

        // 2. Ambil saldo stok jika warehouse_id diberikan
        $stocksByVariant = $warehouseId
            ? DB::table('warehouse_stocks')
                ->where('merchant_id', $merchantId)
                ->where('warehouse_id', $warehouseId)
                ->whereIn('product_variant_id', $variantIds)
                ->pluck('quantity', 'product_variant_id')
            : collect();

        // 3. Ambil supplier utama aktif (prioritaskan is_preferred jika kolom tersedia)
        $suppliersByProduct = DB::table('product_supplier as ps')
            ->join('suppliers as s', 's.id', '=', 'ps.supplier_id')
            ->where('ps.merchant_id', $merchantId)
            ->where('s.merchant_id', $merchantId)
            ->where('s.is_active', true)
            ->whereNull('s.deleted_at')
            ->whereIn('ps.product_id', $productIds)
            ->when(
                \Illuminate\Support\Facades\Schema::hasColumn('product_supplier', 'is_preferred'),
                fn ($q) => $q->orderByDesc('ps.is_preferred'),
            )
            ->orderBy('ps.id')
            ->get(['ps.product_id', 'ps.supplier_id'])
            ->groupBy('product_id');

        // 4. Cek keanggotaan katalog cabang untuk penandaan badge & prioritas urutan
        $inBranchCatalogIds = $catalogBranchIds !== []
            ? DB::table('branch_active_products')
                ->where('merchant_id', $merchantId)
                ->whereIn('branch_id', $catalogBranchIds)
                ->whereIn('product_variant_id', $variantIds)
                ->pluck('product_variant_id')
                ->map(fn ($id) => (int) $id)
                ->flip()
            : collect();

        $mapped = $variants->map(function ($variant) use ($unitsByVariant, $stocksByVariant, $suppliersByProduct, $inBranchCatalogIds, $catalogBranchIds, $warehouseId) {
            $units = ($unitsByVariant->get($variant->product_variant_id) ?? collect())->map(fn ($u) => [
                'unit_id' => (int) $u->unit_id,
                'unit_name' => $u->unit_name,
                'unit_code' => $u->unit_code,
                'conversion_rate' => (float) $u->conversion_rate,
                'is_base' => (bool) $u->is_base,
                'unit_cost' => $u->unit_cost !== null ? (float) $u->unit_cost : 0.0,
            ])->values()->all();

            $onHandStock = (float) ($stocksByVariant->get($variant->product_variant_id) ?? 0.0);
            $isInBranchCatalog = ! $variant->can_be_sold
                || $catalogBranchIds === []
                || $inBranchCatalogIds->has((int) $variant->product_variant_id);
            $typeLabel = $variant->can_be_sold
                ? ($isInBranchCatalog ? '[Jual]' : '[Di Luar Katalog]')
                : '[Non-Jual]';
            $stockLabel = $warehouseId ? ' (Stok: ' . rtrim(rtrim(number_format($onHandStock, 4, '.', ''), '0'), '.') . ')' : '';
            $variantSuffix = $variant->variant_name ? ' / ' . $variant->variant_name : '';
            $label = "{$variant->product_name}{$variantSuffix} · SKU {$variant->sku} {$typeLabel}{$stockLabel}";

            $suggestedSupplierId = $suppliersByProduct->get($variant->product_id)?->first()?->supplier_id;

            return [
                'selection' => (string) $variant->product_variant_id,
                'product_variant_id' => (int) $variant->product_variant_id,
                'product_id' => (int) $variant->product_id,
                'product_name' => $variant->product_name,
                'variant_name' => $variant->variant_name,
                'sku' => $variant->sku,
                'can_be_sold' => (bool) $variant->can_be_sold,
                'is_in_branch_catalog' => $isInBranchCatalog,
                'on_hand_stock' => $onHandStock,
                'suggested_supplier_id' => $suggestedSupplierId ? (int) $suggestedSupplierId : null,
                'label' => $label,
                'units' => $units,
            ];
        });

        // Saat mode terbuka (all / include_unassigned) dengan konteks cabang, prioritaskan produk katalog cabang di atas
        if ($catalogBranchIds !== [] && ! $scopeCtx['should_filter']) {
            $mapped = $mapped->sortBy(fn (array $item) => $item['is_in_branch_catalog'] ? 0 : 1);
        }

        return $mapped->values()->all();
    }

    /**
     * Auto-Replenishment: rekomendasikan item di gudang yang stok efektifnya
     * (on_hand + on_order PO aktif) berada di bawah min_quantity pada warehouse_stock_thresholds,
     * lengkap dengan supplier prioritas, MOQ, dan estimasi harga dari katalog supplier.
     */
    public function getLowStockSuggestions(int $warehouseId, ?int $branchId = null): array
    {
        $merchantId = $this->requireMerchant();
        if ($warehouseId <= 0) {
            return [];
        }

        if ($branchId !== null) {
            $isLinked = DB::table('branch_warehouses')
                ->where('merchant_id', $merchantId)
                ->where('warehouse_id', $warehouseId)
                ->where('branch_id', $branchId)
                ->where('is_active', true)
                ->exists();

            if (! $isLinked) {
                return [];
            }
        }

        $query = DB::table('warehouse_stock_thresholds as wst')
            ->join('product_variants as pv', 'pv.id', '=', 'wst.product_variant_id')
            ->join('products as p', 'p.id', '=', 'pv.product_id')
            ->leftJoin('warehouse_stocks as ws', function ($join) use ($warehouseId, $merchantId) {
                $join->on('ws.product_variant_id', '=', 'wst.product_variant_id')
                    ->where('ws.warehouse_id', '=', $warehouseId)
                    ->where('ws.merchant_id', '=', $merchantId);
            })
            ->where('wst.merchant_id', $merchantId)
            ->where('wst.warehouse_id', $warehouseId)
            ->where('wst.is_active', true)
            ->where('p.merchant_id', $merchantId)
            ->where('pv.merchant_id', $merchantId)
            ->whereIn('p.type', ['product', 'raw_material', 'semi_finished'])
            ->where('p.track_stock', true)
            ->where('p.can_be_purchased', true)
            ->where('p.is_active', true)
            ->where('pv.is_active', true)
            ->whereNull('p.deleted_at')
            ->whereNull('pv.deleted_at')
            ->whereRaw('COALESCE(ws.quantity, 0) < wst.min_quantity');

        $scopeCtx = $this->resolveScopeContext($warehouseId, $branchId, false);
        if ($scopeCtx['should_filter'] && $scopeCtx['catalog_branch_ids'] !== []) {
            $catalogBranchIds = $scopeCtx['catalog_branch_ids'];
            $query->where(function ($sub) use ($merchantId, $catalogBranchIds) {
                $sub->where('p.can_be_sold', false)
                    ->orWhere(function ($q) use ($merchantId, $catalogBranchIds) {
                        $q->where('p.can_be_sold', true)
                            ->whereExists(function ($bap) use ($merchantId, $catalogBranchIds) {
                                $bap->selectRaw('1')
                                    ->from('branch_active_products as bap')
                                    ->whereColumn('bap.product_variant_id', 'pv.id')
                                    ->whereIn('bap.branch_id', $catalogBranchIds)
                                    ->where('bap.merchant_id', $merchantId);
                            });
                    });
            });
        }

        $thresholds = $query
            ->select([
                'pv.id as product_variant_id',
                'p.id as product_id',
                'p.name as product_name',
                'pv.name as variant_name',
                'pv.sku',
                'p.can_be_sold',
                'wst.min_quantity',
                'wst.max_quantity',
                DB::raw('COALESCE(ws.quantity, 0) as current_stock'),
            ])
            ->orderBy('p.name')
            ->orderBy('pv.sku')
            ->get();

        if ($thresholds->isEmpty()) {
            return [];
        }

        $variantIds = $thresholds->pluck('product_variant_id')->all();
        $productIds = $thresholds->pluck('product_id')->unique()->all();

        // Hitung qty on-order dari PO terbuka (approved / partially_received) untuk gudang ini
        $onOrderByVariant = DB::table('purchase_order_items as poi')
            ->join('purchase_orders as po', 'po.id', '=', 'poi.purchase_order_id')
            ->where('po.merchant_id', $merchantId)
            ->where('poi.merchant_id', $merchantId)
            ->where('po.warehouse_id', $warehouseId)
            ->whereIn('po.status', ['approved', 'partially_received'])
            ->whereNull('po.deleted_at')
            ->whereIn('poi.product_variant_id', $variantIds)
            ->groupBy('poi.product_variant_id')
            ->selectRaw('poi.product_variant_id, SUM(CASE WHEN poi.base_quantity > poi.received_base_quantity THEN poi.base_quantity - poi.received_base_quantity ELSE 0 END) as on_order_qty')
            ->pluck('on_order_qty', 'product_variant_id');

        // Hitung sisa qty permintaan dari PR terbuka (submitted / approved / partially_ordered) agar tidak double-request
        $openPrByVariant = DB::table('purchase_request_items as pri')
            ->join('purchase_requests as pr', 'pr.id', '=', 'pri.purchase_request_id')
            ->where('pr.merchant_id', $merchantId)
            ->where('pri.merchant_id', $merchantId)
            ->where('pr.warehouse_id', $warehouseId)
            ->whereIn('pr.status', [
                PurchaseRequestStatus::Submitted->value,
                PurchaseRequestStatus::Approved->value,
                PurchaseRequestStatus::PartiallyOrdered->value,
            ])
            ->whereNull('pr.deleted_at')
            ->whereIn('pri.product_variant_id', $variantIds)
            ->groupBy('pri.product_variant_id')
            ->selectRaw('pri.product_variant_id, SUM(CASE WHEN pri.base_quantity > pri.ordered_base_quantity THEN pri.base_quantity - pri.ordered_base_quantity ELSE 0 END) as open_pr_qty')
            ->pluck('open_pr_qty', 'product_variant_id');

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

        $suppliersByProduct = DB::table('product_supplier')
            ->where('merchant_id', $merchantId)
            ->whereIn('product_id', $productIds)
            ->orderByDesc('is_preferred')
            ->orderBy('id')
            ->get()
            ->groupBy('product_id');

        $suggestions = [];
        foreach ($thresholds as $row) {
            $units = ($unitsByVariant->get($row->product_variant_id) ?? collect())->map(fn ($u) => [
                'unit_id' => (int) $u->unit_id,
                'unit_name' => $u->unit_name,
                'unit_code' => $u->unit_code,
                'conversion_rate' => (float) $u->conversion_rate,
                'is_base' => (bool) $u->is_base,
                'unit_cost' => $u->unit_cost !== null ? (float) $u->unit_cost : 0.0,
            ])->values()->all();

            if ($units === []) {
                continue;
            }

            $currentStock = (float) $row->current_stock;
            $onOrder = (float) ($onOrderByVariant->get($row->product_variant_id) ?? 0.0);
            $openPr = (float) ($openPrByVariant->get($row->product_variant_id) ?? 0.0);
            $effectiveStock = $currentStock + $onOrder + $openPr;
            $minQty = (float) $row->min_quantity;
            $maxQty = (float) ($row->max_quantity ?? $row->min_quantity);

            if ($effectiveStock >= $minQty) {
                continue;
            }

            $catalog = $suppliersByProduct->get($row->product_id)?->first();
            $moq = $catalog && $catalog->min_order_qty !== null ? (float) $catalog->min_order_qty : 0.0;
            $targetQty = max($maxQty - $effectiveStock, $minQty - $effectiveStock, 1.0);
            $suggestedQty = round(max($targetQty, $moq), 4);

            $baseUnit = collect($units)->firstWhere('is_base', true) ?? $units[0];
            $estimatedPrice = $catalog && $catalog->contract_price !== null && (float) $catalog->contract_price > 0
                ? (float) $catalog->contract_price
                : ($catalog && $catalog->last_purchase_price !== null && (float) $catalog->last_purchase_price > 0
                    ? (float) $catalog->last_purchase_price
                    : (float) $baseUnit['unit_cost']);

            $typeLabel = $row->can_be_sold ? '[Jual]' : '[Non-Jual]';
            $stockLabel = ' (Stok: ' . rtrim(rtrim(number_format($currentStock, 4, '.', ''), '0'), '.') . ')';
            $variantSuffix = $row->variant_name ? ' / ' . $row->variant_name : '';

            $suggestions[] = [
                'selection' => (string) $row->product_variant_id,
                'product_variant_id' => (int) $row->product_variant_id,
                'product_id' => (int) $row->product_id,
                'product_name' => $row->product_name,
                'variant_name' => $row->variant_name,
                'sku' => $row->sku,
                'can_be_sold' => (bool) $row->can_be_sold,
                'on_hand_stock' => $currentStock,
                'on_order_stock' => $onOrder,
                'open_pr_stock' => $openPr,
                'min_quantity' => $minQty,
                'max_quantity' => $maxQty,
                'suggested_quantity' => $suggestedQty,
                'suggested_unit_id' => (int) $baseUnit['unit_id'],
                'suggested_supplier_id' => $catalog ? (int) $catalog->supplier_id : null,
                'estimated_unit_price' => $estimatedPrice,
                'label' => "{$row->product_name}{$variantSuffix} · SKU {$row->sku} {$typeLabel}{$stockLabel}",
                'units' => $units,
            ];
        }

        return $suggestions;
    }

    public function getApprovedItems(array $filters = []): Collection
    {
        $merchantId = $this->requireMerchant();
        $defaultTaxRate = (float) $this->settings->get()->defaultTaxRate;

        $items = PurchaseRequestItem::query()
            ->whereHas('purchaseRequest', function ($q) use ($filters) {
                $q->whereIn('status', [PurchaseRequestStatus::Approved, PurchaseRequestStatus::PartiallyOrdered])
                    ->when($filters['purchase_request_id'] ?? null, fn ($q, $id) => $q->whereKey((int) $id))
                    ->when($filters['warehouse_id'] ?? null, fn ($q, $id) => $q->where('warehouse_id', (int) $id))
                    ->when($filters['branch_id'] ?? null, fn ($q, $id) => $q->where('branch_id', (int) $id));
            })
            ->when($filters['product_variant_id'] ?? null, fn ($q, $id) => $q->where('product_variant_id', (int) $id))
            ->whereRaw('base_quantity > ordered_base_quantity')
            ->with([
                'purchaseRequest:id,document_number,request_date,required_date,warehouse_id,branch_id',
                'purchaseRequest.warehouse:id,name,code',
                'purchaseRequest.branch:id,name',
                'productVariant:id,product_id,sku,name',
                'productVariant.product:id,name,tax_rate',
                'unit:id,name,code',
                'suggestedSupplier:id,name,code',
            ])
            ->orderByDesc('id')
            ->limit(200)
            ->get();

        if ($items->isEmpty()) {
            return $items;
        }

        $productIds = $items
            ->map(fn ($item) => $item->productVariant?->product_id)
            ->filter()
            ->unique()
            ->values()
            ->all();

        // 1 query batch ke katalog harga supplier (product_supplier) agar bebas N+1
        $catalogsByProduct = $productIds !== []
            ? DB::table('product_supplier')
                ->where('merchant_id', $merchantId)
                ->whereIn('product_id', $productIds)
                ->orderByDesc('is_preferred')
                ->orderBy('id')
                ->get([
                    'product_id',
                    'supplier_id',
                    'contract_price',
                    'last_purchase_price',
                    'min_order_qty',
                    'lead_time_days',
                    'is_preferred',
                ])
                ->groupBy('product_id')
            : collect();

        foreach ($items as $item) {
            $productId = $item->productVariant?->product_id;
            $rows = $productId ? ($catalogsByProduct->get($productId) ?? collect()) : collect();
            $preferred = $rows->firstWhere('is_preferred', true);
            $productTax = $item->productVariant?->product?->tax_rate;

            $item->setAttribute('resolved_tax_rate', $productTax !== null ? (float) $productTax : $defaultTaxRate);
            $item->setAttribute('preferred_supplier_id', $preferred ? (int) $preferred->supplier_id : null);
            $item->setAttribute('supplier_catalogs', $rows->map(fn ($row) => [
                'supplier_id' => (int) $row->supplier_id,
                'contract_price' => $row->contract_price !== null ? (float) $row->contract_price : null,
                'last_purchase_price' => $row->last_purchase_price !== null ? (float) $row->last_purchase_price : null,
                'min_order_qty' => $row->min_order_qty !== null ? (float) $row->min_order_qty : null,
                'lead_time_days' => $row->lead_time_days !== null ? (int) $row->lead_time_days : null,
                'is_preferred' => (bool) $row->is_preferred,
            ])->values()->all());
        }

        return $items;
    }

    public function getApprovedItemOptions(string $type, string $search = ''): Collection
    {
        $merchantId = $this->requireMerchant();
        $term = mb_strtolower(trim($search));
        $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term).'%';
        $statuses = [
            PurchaseRequestStatus::Approved->value,
            PurchaseRequestStatus::PartiallyOrdered->value,
        ];

        if ($type === 'purchase_request') {
            $query = DB::table('purchase_requests as pr')
                ->where('pr.merchant_id', $merchantId)
                ->whereIn('pr.status', $statuses)
                ->whereExists(function ($q) {
                    $q->selectRaw('1')
                        ->from('purchase_request_items as pri')
                        ->whereColumn('pri.purchase_request_id', 'pr.id')
                        ->whereRaw('pri.base_quantity > pri.ordered_base_quantity');
                });

            if ($term !== '') {
                $query->whereRaw('LOWER(pr.document_number) LIKE ?', [$like]);
            }

            return $query
                ->orderBy('pr.document_number')
                ->limit(30)
                ->get(['pr.id', 'pr.document_number as label'])
                ->map(fn ($r) => ['id' => (int) $r->id, 'label' => $r->label]);
        }

        if ($type === 'warehouse' || $type === 'branch') {
            $table = $type === 'warehouse' ? 'warehouses' : 'branches';
            $column = $type === 'warehouse' ? 'warehouse_id' : 'branch_id';

            $query = DB::table("{$table} as t")
                ->where('t.merchant_id', $merchantId)
                ->whereExists(function ($q) use ($merchantId, $statuses, $column) {
                    $q->selectRaw('1')
                        ->from('purchase_requests as pr')
                        ->join('purchase_request_items as pri', 'pri.purchase_request_id', '=', 'pr.id')
                        ->whereColumn("pr.{$column}", 't.id')
                        ->where('pr.merchant_id', $merchantId)
                        ->whereIn('pr.status', $statuses)
                        ->whereRaw('pri.base_quantity > pri.ordered_base_quantity');
                });

            if ($term !== '') {
                $query->where(function ($q) use ($like) {
                    $q->whereRaw('LOWER(t.name) LIKE ?', [$like])
                        ->orWhereRaw("LOWER(COALESCE(t.code, '')) LIKE ?", [$like]);
                });
            }

            return $query
                ->orderBy('t.name')
                ->limit(30)
                ->get(['t.id', 't.name', 't.code'])
                ->map(fn ($r) => [
                    'id' => (int) $r->id,
                    'label' => $r->name.($r->code ? " ({$r->code})" : ''),
                ]);
        }

        if ($type === 'item') {
            $query = DB::table('product_variants as pv')
                ->join('products as p', 'p.id', '=', 'pv.product_id')
                ->where('pv.merchant_id', $merchantId)
                ->where('p.merchant_id', $merchantId)
                ->whereExists(function ($q) use ($merchantId, $statuses) {
                    $q->selectRaw('1')
                        ->from('purchase_request_items as pri')
                        ->join('purchase_requests as pr', 'pr.id', '=', 'pri.purchase_request_id')
                        ->whereColumn('pri.product_variant_id', 'pv.id')
                        ->where('pr.merchant_id', $merchantId)
                        ->whereIn('pr.status', $statuses)
                        ->whereRaw('pri.base_quantity > pri.ordered_base_quantity');
                });

            if ($term !== '') {
                $query->where(function ($q) use ($like) {
                    $q->whereRaw('LOWER(pv.sku) LIKE ?', [$like])
                        ->orWhereRaw("LOWER(COALESCE(pv.name, '')) LIKE ?", [$like])
                        ->orWhereRaw('LOWER(p.name) LIKE ?', [$like]);
                });
            }

            return $query
                ->orderBy('p.name')
                ->orderBy('pv.sku')
                ->limit(30)
                ->get(['pv.id', 'p.name as product_name', 'pv.name as variant_name', 'pv.sku'])
                ->map(fn ($r) => [
                    'id' => (int) $r->id,
                    'label' => $r->product_name.($r->variant_name ? " / {$r->variant_name}" : '')." · SKU {$r->sku}",
                ]);
        }

        return collect();
    }

    // -------------------------------------------------------
    // Siklus dokumen
    // -------------------------------------------------------

    public function create(array $data, array $lines): PurchaseRequest
    {
        $this->assertEnabled();

        return DB::transaction(function () use ($data, $lines) {
            $warehouseId = (int) $data['warehouse_id'];
            $branchId = isset($data['branch_id']) && $data['branch_id'] !== '' ? (int) $data['branch_id'] : null;
            $this->assertWarehouse($warehouseId, $branchId);
            $items = $this->prepareItems($lines, $warehouseId, $branchId);

            $request = new PurchaseRequest();
            $request->fill(array_merge(
                Arr::only($data, self::HEADER_FIELDS),
                ['source' => $this->source($data), 'document_number' => $this->numbers->generate('purchase_request')],
            ));
            $request->save();
            $request->items()->createMany($items);

            return $request->load('items');
        });
    }

    /** Hanya draft atau perlu revisi; item diganti seluruhnya. */
    public function update(int|PurchaseRequest $request, array $data, array $lines): PurchaseRequest
    {
        $this->assertEnabled();

        return DB::transaction(function () use ($request, $data, $lines) {
            $request = $this->lock($request);

            if (! $request->status->isEditable()) {
                throw new PurchaseRuleException('Hanya Purchase Request berstatus draft atau perlu revisi yang dapat diubah.');
            }

            $warehouseId = (int) $data['warehouse_id'];
            $branchId = isset($data['branch_id']) && $data['branch_id'] !== '' ? (int) $data['branch_id'] : null;
            $this->assertWarehouse($warehouseId, $branchId);
            $items = $this->prepareItems($lines, $warehouseId, $branchId);

            $headerData = Arr::only($data, self::HEADER_FIELDS);
            if (array_key_exists('source', $data) && $data['source'] !== null && $data['source'] !== '') {
                $headerData['source'] = $this->source($data);
            }

            $request->fill($headerData)->save();
            $request->items()->delete();
            $request->items()->createMany($items);

            return $request->load('items');
        });
    }

    public function delete(int|PurchaseRequest $request): void
    {
        $this->assertEnabled();

        DB::transaction(function () use ($request) {
            $request = $this->lock($request);

            if ($request->status !== PurchaseRequestStatus::Draft) {
                throw new PurchaseRuleException('Hanya Purchase Request berstatus draft yang dapat dihapus. PR lain harus dibatalkan atau ditutup.');
            }

            $request->delete(); // soft delete
        });
    }

    public function submit(int|PurchaseRequest $request): PurchaseRequest
    {
        $this->assertEnabled();

        return DB::transaction(function () use ($request) {
            $request = $this->lock($request);

            if (! $request->status->canSubmit()) {
                throw new PurchaseRuleException('Hanya Purchase Request berstatus draft atau perlu revisi yang dapat diajukan.');
            }
            if (! $request->items()->exists()) {
                throw new PurchaseRuleException('Purchase Request tanpa item tidak dapat diajukan.');
            }

            $estimatedTotal = $this->calculateEstimatedTotal($request);

            $this->approvals->initiateApproval(
                \Modules\Purchase\Models\PurchaseApprovalRule::DOC_PURCHASE_REQUEST,
                (int) $request->id,
                $estimatedTotal,
                $request->branch_id !== null ? (int) $request->branch_id : null,
            );

            $request->forceFill([
                'status' => PurchaseRequestStatus::Submitted,
                'submitted_at' => now(),
                'submitted_by' => auth('merchant')->id(),
                'revision_notes' => null,
            ])->save();

            return $request;
        });
    }

    public function approve(int|PurchaseRequest $request, ?string $notes = null): PurchaseRequest
    {
        $this->assertEnabled();

        return DB::transaction(function () use ($request, $notes) {
            $request = $this->lock($request);

            if (! $request->status->canDecide()) {
                throw new PurchaseRuleException('Hanya Purchase Request yang sudah diajukan yang dapat disetujui.');
            }

            // Pemisahan tugas: pembuat, pengubah terakhir, maupun pengaju tidak boleh menyetujui PR sendiri.
            $separateApprover = $this->settings->get()->separateApprover;
            $approverId = auth('merchant')->id();
            foreach (array_unique(array_filter([$request->created_by, $request->submitted_by, $request->updated_by])) as $makerId) {
                SeparationOfDuties::assertApprover($separateApprover, $makerId, $approverId, 'PR');
            }

            if ($this->approvals->hasActivePendingStep(
                \Modules\Purchase\Models\PurchaseApprovalRule::DOC_PURCHASE_REQUEST,
                (int) $request->id
            )) {
                $result = $this->approvals->approveCurrentStep(
                    \Modules\Purchase\Models\PurchaseApprovalRule::DOC_PURCHASE_REQUEST,
                    (int) $request->id,
                    $notes,
                );

                if (! $result['fully_approved']) {
                    return $request;
                }
            }

            $request->forceFill([
                'status' => PurchaseRequestStatus::Approved,
                'approved_at' => now(),
                'approved_by' => auth('merchant')->id(),
            ])->save();

            return $request;
        });
    }

    public function reject(int|PurchaseRequest $request, string $reason): PurchaseRequest
    {
        $this->assertEnabled();

        return DB::transaction(function () use ($request, $reason) {
            $request = $this->lock($request);

            if (! $request->status->canDecide()) {
                throw new PurchaseRuleException('Hanya Purchase Request yang sudah diajukan yang dapat ditolak.');
            }

            if ($this->approvals->hasActivePendingStep(
                \Modules\Purchase\Models\PurchaseApprovalRule::DOC_PURCHASE_REQUEST,
                (int) $request->id,
            )) {
                $this->approvals->decideNegativeOnCurrentStep(
                    \Modules\Purchase\Models\PurchaseApprovalRule::DOC_PURCHASE_REQUEST,
                    (int) $request->id,
                    \Modules\Purchase\Models\PurchaseApprovalStep::STATUS_REJECTED,
                    $reason,
                );
            }

            $request->forceFill([
                'status' => PurchaseRequestStatus::Rejected,
                'rejected_at' => now(),
                'rejected_by' => auth('merchant')->id(),
                'reject_reason' => $reason,
            ])->save();

            return $request;
        });
    }

    public function requestRevision(int|PurchaseRequest $request, string $reason): PurchaseRequest
    {
        $this->assertEnabled();

        return DB::transaction(function () use ($request, $reason) {
            $request = $this->lock($request);

            if (! $request->status->canDecide()) {
                throw new PurchaseRuleException('Hanya Purchase Request yang sudah diajukan yang dapat diminta revisi.');
            }

            if ($this->approvals->hasActivePendingStep(
                \Modules\Purchase\Models\PurchaseApprovalRule::DOC_PURCHASE_REQUEST,
                (int) $request->id,
            )) {
                $this->approvals->decideNegativeOnCurrentStep(
                    \Modules\Purchase\Models\PurchaseApprovalRule::DOC_PURCHASE_REQUEST,
                    (int) $request->id,
                    \Modules\Purchase\Models\PurchaseApprovalStep::STATUS_REVISION_REQUESTED,
                    $reason,
                );
            }

            $request->forceFill([
                'status' => PurchaseRequestStatus::RevisionRequested,
                'revision_notes' => $reason,
            ])->save();

            return $request;
        });
    }

    private function calculateEstimatedTotal(PurchaseRequest $request): string
    {
        $items = $request->items()->get(['unit_quantity', 'estimated_unit_price']);
        $total = '0.00';

        foreach ($items as $item) {
            if ($item->estimated_unit_price !== null) {
                $line = bcmul((string) $item->unit_quantity, (string) $item->estimated_unit_price, 4);
                $total = bcadd($total, $line, 4);
            }
        }

        return number_format((float) $total, 2, '.', '');
    }

    public function cancel(int|PurchaseRequest $request, string $reason): PurchaseRequest
    {
        $this->assertEnabled();

        return DB::transaction(function () use ($request, $reason) {
            $request = $this->lock($request);

            if (! $request->status->canBeCancelled()) {
                throw new PurchaseRuleException('Purchase Request pada status ini tidak dapat dibatalkan.');
            }
            // Sudah ada qty yang dipesan: PR harus DITUTUP (close), bukan dibatalkan.
            if ($request->items()->where('ordered_base_quantity', '>', 0)->exists()) {
                throw new PurchaseRuleException('PR sudah dipesan sebagian. Gunakan Tutup PR, bukan Batalkan.');
            }

            if ($request->status === PurchaseRequestStatus::Submitted) {
                $this->approvals->cancelActiveSteps(
                    \Modules\Purchase\Models\PurchaseApprovalRule::DOC_PURCHASE_REQUEST,
                    (int) $request->id,
                );
            }

            $request->forceFill([
                'status' => PurchaseRequestStatus::Cancelled,
                'cancelled_at' => now(),
                'cancelled_by' => auth('merchant')->id(),
                'cancel_reason' => $reason,
            ])->save();

            return $request;
        });
    }

    /** Tutup manual PR yang sisanya tidak akan dipesan. */
    public function close(int|PurchaseRequest $request): PurchaseRequest
    {
        $this->assertEnabled();

        return DB::transaction(function () use ($request) {
            $request = $this->lock($request);

            if (! $request->status->canBeClosed()) {
                throw new PurchaseRuleException('Hanya PR yang disetujui atau dipesan sebagian yang dapat ditutup.');
            }

            $request->forceFill([
                'status' => PurchaseRequestStatus::Closed,
                'closed_at' => now(),
                'closed_by' => auth('merchant')->id(),
            ])->save();

            return $request;
        });
    }

    // -------------------------------------------------------
    // Konversi ke PO
    // -------------------------------------------------------

    /**
     * @return Collection<int,PurchaseOrder>
     */
    public function convertToOrders(array $groups): Collection
    {
        $this->assertEnabled();

        if ($groups === []) {
            throw ValidationException::withMessages(['groups' => 'Pilih minimal satu item untuk dijadikan PO.']);
        }

        return DB::transaction(function () use ($groups) {
            $itemIds = [];
            foreach ($groups as $group) {
                foreach ($group['items'] ?? [] as $entry) {
                    $itemIds[] = (int) $entry['purchase_request_item_id'];
                }
            }
            $itemIds = array_values(array_unique($itemIds));
            if ($itemIds === []) {
                throw ValidationException::withMessages(['groups' => 'Pilih minimal satu item untuk dijadikan PO.']);
            }

            $found = PurchaseRequestItem::query()->whereIn('id', $itemIds)->get(['id', 'purchase_request_id']);
            if ($found->count() !== count($itemIds)) {
                throw new PurchaseRuleException('Ada item Purchase Request yang tidak ditemukan.');
            }
            $requests = PurchaseRequest::query()
                ->whereIn('id', $found->pluck('purchase_request_id')->unique()->sort()->values())
                ->orderBy('id')->lockForUpdate()->get();
            $items = PurchaseRequestItem::query()->whereIn('id', $itemIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

            if ($items->count() !== count($itemIds)) {
                throw new PurchaseRuleException('Ada item Purchase Request yang tidak ditemukan atau telah diubah bersamaan.');
            }

            foreach ($requests as $request) {
                if (! $request->status->canConvert()) {
                    throw new PurchaseRuleException("PR {$request->document_number} belum disetujui atau sudah tidak dapat dipesan.");
                }
            }

            $requestsById = $requests->keyBy('id');

            $planned = [];
            $prepared = [];
            foreach ($groups as $g => $group) {
                $prepared[$g] = $this->prepareGroup($g, $group, $items, $requestsById, $planned);
            }

            foreach ($planned as $itemId => $qty) {
                if (bccomp($qty, (string) $items->get($itemId)->remaining_base_quantity, 4) > 0) {
                    throw new PurchaseRuleException("Qty yang dipesan melebihi sisa permintaan pada item PR #{$itemId}.");
                }
            }

            $orders = collect();
            $allocations = [];

            foreach ($prepared as $p) {
                $order = $this->orders->create($p['header'], $p['lines']);

                $orderItems = $order->items->sortBy('id')->values();
                foreach ($p['allocations'] as $a) {
                    $allocations[] = [
                        'purchase_request_item_id' => $a['purchase_request_item_id'],
                        'purchase_order_item_id' => $orderItems[$a['line_index']]->id,
                        'base_quantity' => $a['base_quantity'],
                    ];
                }

                $orders->push($order);
            }

            $this->links->link($allocations);

            return $orders;
        });
    }

    private function prepareGroup(int|string $g, array $group, Collection $items, Collection $requestsById, array &$planned): array
    {
        $entries = array_values($group['items'] ?? []);
        if ($entries === []) {
            throw ValidationException::withMessages(["groups.{$g}.items" => 'Setiap PO harus memiliki minimal satu item.']);
        }

        $groupWarehouseId = (int) $group['warehouse_id'];
        $groupBranchId = isset($group['branch_id']) && $group['branch_id'] !== '' ? (int) $group['branch_id'] : null;

        $this->assertSupplier((int) $group['supplier_id'], "groups.{$g}.supplier_id");
        $this->assertWarehouse($groupWarehouseId, $groupBranchId, "groups.{$g}.");

        $lines = [];
        $seenItems = [];
        foreach ($entries as $e => $entry) {
            $itemId = (int) $entry['purchase_request_item_id'];
            if (isset($seenItems[$itemId])) {
                throw ValidationException::withMessages(["groups.{$g}.items.{$e}.purchase_request_item_id" => 'Item PR yang sama dipilih dua kali dalam satu PO.']);
            }
            $seenItems[$itemId] = true;

            $prItem = $items->get($itemId);
            $pr = $requestsById->get($prItem->purchase_request_id);
            if ($pr !== null) {
                $prBranchId = $pr->branch_id !== null ? (int) $pr->branch_id : null;
                if ((int) $pr->warehouse_id !== $groupWarehouseId || $prBranchId !== $groupBranchId) {
                    throw ValidationException::withMessages([
                        "groups.{$g}.warehouse_id" => "Gudang atau cabang PO harus sama dengan tujuan pada PR {$pr->document_number}.",
                    ]);
                }
            }

            $lines[] = array_merge($entry, [
                'product_variant_id' => $prItem->product_variant_id,
                'unit_id' => $entry['unit_id'] ?? $prItem->unit_id,
            ]);
        }

        $resolved = $this->lineResolver->resolve($lines, '0');

        $poLines = [];
        $lineIndexByKey = [];
        $allocations = [];

        foreach ($entries as $e => $entry) {
            $qty = Numeric::string($entry['unit_quantity'] ?? null);
            if (! preg_match('/^\d+(\.\d{1,4})?$/', $qty) || bccomp($qty, '0', 4) <= 0) {
                throw ValidationException::withMessages(["groups.{$g}.items.{$e}.unit_quantity" => 'Jumlah harus angka lebih besar dari 0 (maksimal 4 desimal).']);
            }

            $itemId = (int) $entry['purchase_request_item_id'];
            $base = Quantity::toBase($qty, (string) $resolved[$e]['conversion_rate']);
            $planned[$itemId] = bcadd($planned[$itemId] ?? '0', $base, 4);

            $variantId = (int) $resolved[$e]['product_variant_id'];
            $unitId = (int) $resolved[$e]['unit_id'];
            $key = "{$variantId}:{$unitId}";

            $signature = [
                Numeric::string($entry['unit_price'] ?? null),
                (string) ($entry['discount_type'] ?? ''),
                Numeric::string($entry['discount_value'] ?? null),
                (string) ($entry['tax_rate'] ?? ''),
            ];

            if (! isset($lineIndexByKey[$key])) {
                $lineIndexByKey[$key] = count($poLines);
                $poLines[] = [
                    'product_variant_id' => $variantId,
                    'unit_id' => $unitId,
                    'unit_quantity' => $qty,
                    'unit_price' => $entry['unit_price'] ?? null,
                    'discount_type' => $entry['discount_type'] ?? null,
                    'discount_value' => $entry['discount_value'] ?? null,
                    'tax_rate' => $entry['tax_rate'] ?? null,
                    'notes' => $entry['notes'] ?? null,
                    '_signature' => $signature,
                ];
            } else {
                $index = $lineIndexByKey[$key];
                if ($poLines[$index]['_signature'] !== $signature) {
                    throw ValidationException::withMessages(["groups.{$g}.items.{$e}.unit_price" => 'Harga, diskon, atau pajak berbeda untuk produk yang sama dalam satu PO. Samakan atau pisahkan menjadi PO lain.']);
                }
                $poLines[$index]['unit_quantity'] = bcadd($poLines[$index]['unit_quantity'], $qty, 4);
            }

            $allocations[] = [
                'purchase_request_item_id' => $itemId,
                'line_index' => $lineIndexByKey[$key],
                'base_quantity' => $base,
            ];
        }

        $poLines = array_map(static fn (array $line): array => Arr::except($line, ['_signature']), $poLines);

        return [
            'header' => Arr::only($group, [
                'branch_id', 'supplier_id', 'warehouse_id', 'order_date', 'expected_date', 'notes',
                'is_tax_inclusive', 'discount_type', 'discount_value',
            ]),
            'lines' => $poLines,
            'allocations' => $allocations,
        ];
    }

    private function prepareItems(array $lines, ?int $warehouseId = null, ?int $branchId = null): array
    {
        if ($lines === []) {
            throw ValidationException::withMessages(['items' => 'Purchase Request harus memiliki minimal satu item.']);
        }

        $lines = array_values($lines);
        $resolved = $this->lineResolver->resolve($lines, '0');
        $this->assertSuppliers($lines);

        $variantIds = array_values(array_unique(array_map(
            static fn (array $line): int => (int) $line['product_variant_id'],
            $resolved
        )));

        $this->assertItemsAllowedByScope($variantIds, $warehouseId, $branchId);

        $stocksByVariant = ($warehouseId !== null && $warehouseId > 0 && $variantIds !== [])
            ? DB::table('warehouse_stocks')
                ->where('merchant_id', $this->requireMerchant())
                ->where('warehouse_id', $warehouseId)
                ->whereIn('product_variant_id', $variantIds)
                ->pluck('quantity', 'product_variant_id')
            : collect();

        $rows = [];
        $seen = [];
        foreach ($resolved as $i => $line) {
            $qty = Numeric::string($line['unit_quantity'] ?? null);
            if (! preg_match('/^\d+(\.\d{1,4})?$/', $qty) || bccomp($qty, '0', 4) <= 0) {
                throw ValidationException::withMessages(["items.{$i}.unit_quantity" => 'Jumlah harus angka lebih besar dari 0 (maksimal 4 desimal).']);
            }

            $variantId = (int) $line['product_variant_id'];
            if (isset($seen[$variantId])) {
                throw ValidationException::withMessages(["items.{$i}.product_variant_id" => 'Produk tersebut sudah ada pada baris lain.']);
            }
            $seen[$variantId] = true;

            $rawStock = $stocksByVariant->get($variantId);
            $onHandSnapshot = $rawStock !== null ? Numeric::string($rawStock, '0.0000') : '0.0000';

            $rows[] = [
                'product_variant_id' => $variantId,
                'unit_id' => (int) $line['unit_id'],
                'unit_quantity' => $qty,
                'conversion_rate' => Numeric::string($line['conversion_rate']),
                'base_quantity' => Quantity::toBase($qty, Numeric::string($line['conversion_rate'])),
                'on_hand_base_quantity' => $onHandSnapshot,
                'suggested_supplier_id' => isset($line['suggested_supplier_id']) && (int) $line['suggested_supplier_id'] > 0
                    ? (int) $line['suggested_supplier_id']
                    : null,
                'estimated_unit_price' => $this->optionalAmount($line['estimated_unit_price'] ?? null, "items.{$i}.estimated_unit_price"),
                'notes' => $line['notes'] ?? null,
            ];
        }

        return $rows;
    }

    private function optionalAmount(mixed $value, string $field): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        $amount = Numeric::string($value);
        if (! preg_match('/^\d+(\.\d{1,4})?$/', $amount)) {
            throw ValidationException::withMessages([$field => 'Nilai harus angka tidak negatif (maksimal 4 desimal).']);
        }

        return $amount;
    }

    private function source(array $data): PurchaseRequestSource
    {
        return PurchaseRequestSource::tryFrom((string) ($data['source'] ?? 'manual'))
            ?? throw ValidationException::withMessages(['source' => 'Sumber Purchase Request tidak valid.']);
    }

    private function assertWarehouse(int $warehouseId, mixed $branchId, string $fieldPrefix = ''): void
    {
        $merchantId = $this->requireMerchant();

        $exists = DB::table('warehouses')
            ->where('merchant_id', $merchantId)
            ->where('id', $warehouseId)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->exists();

        if (! $exists) {
            throw ValidationException::withMessages(["{$fieldPrefix}warehouse_id" => 'Gudang tidak aktif atau bukan bagian dari merchant ini.']);
        }

        if ($branchId !== null && $branchId !== '') {
            $linked = DB::table('branch_warehouses as bw')
                ->join('branches as b', 'b.id', '=', 'bw.branch_id')
                ->where('bw.merchant_id', $merchantId)
                ->where('b.merchant_id', $merchantId)
                ->where('bw.warehouse_id', $warehouseId)
                ->where('bw.branch_id', (int) $branchId)
                ->where('bw.is_active', true)
                ->where('b.is_active', true)
                ->whereNull('b.deleted_at')
                ->exists();

            if (! $linked) {
                throw ValidationException::withMessages(["{$fieldPrefix}branch_id" => 'Cabang tidak aktif atau tidak terhubung dengan gudang yang dipilih.']);
            }
        }
    }

    private function assertSupplier(int $supplierId, string $field): void
    {
        $exists = DB::table('suppliers')
            ->where('merchant_id', $this->requireMerchant())
            ->where('id', $supplierId)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->exists();

        if (! $exists) {
            throw ValidationException::withMessages([$field => 'Supplier tidak aktif atau tidak ditemukan.']);
        }
    }

    private function assertSuppliers(array $lines): void
    {
        $ids = collect($lines)->pluck('suggested_supplier_id')->filter()->map(fn ($id) => (int) $id)->unique();
        if ($ids->isEmpty()) {
            return;
        }

        $valid = DB::table('suppliers')
            ->where('merchant_id', $this->requireMerchant())
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->whereIn('id', $ids)
            ->pluck('id')
            ->map(fn ($id) => (int) $id);

        foreach ($lines as $i => $line) {
            $id = (int) ($line['suggested_supplier_id'] ?? 0);
            if ($id > 0 && ! $valid->contains($id)) {
                throw ValidationException::withMessages(["items.{$i}.suggested_supplier_id" => 'Supplier tidak aktif atau tidak ditemukan.']);
            }
        }
    }

    private function assertEnabled(): void
    {
        if (! $this->settings->get()->requestEnabled) {
            throw new PurchaseRuleException('Fitur Purchase Request belum diaktifkan untuk merchant ini.');
        }
    }

    private function lock(int|PurchaseRequest $request): PurchaseRequest
    {
        $this->requireMerchant();
        $id = $request instanceof PurchaseRequest ? $request->getKey() : $request;

        return PurchaseRequest::query()->lockForUpdate()->findOrFail($id);
    }

    /**
     * Resolusi kebijakan cakupan produk PR berdasarkan setting merchant `purchase.pr_product_scope`:
     * - all            : bebas semua produk stok aktif (katalog cabang hanya untuk prioritas & badge)
     * - branch_soft    : PR gudang bebas; PR cabang default katalog cabang + non-jual (bisa override via include_unassigned)
     * - branch_strict  : PR gudang bebas; PR cabang KETAT katalog cabang + non-jual (divalidasi di dropdown & server)
     * - warehouse_type : distribution_center bebas; storage mengikuti katalog cabang (branch_id atau cabang terhubung)
     *
     * @return array{scope: string, warehouse_type: ?string, catalog_branch_ids: list<int>, should_filter: bool, strict_enforce: bool}
     */
    private function resolveScopeContext(?int $warehouseId, ?int $branchId, bool $includeUnassigned = false): array
    {
        $merchantId = $this->requireMerchant();
        $scope = $this->settings->get()->prProductScope;

        $warehouseType = null;
        if ($warehouseId !== null && $warehouseId > 0) {
            $warehouseType = DB::table('warehouses')
                ->where('merchant_id', $merchantId)
                ->where('id', $warehouseId)
                ->value('type');
            $warehouseType = is_string($warehouseType) && $warehouseType !== '' ? $warehouseType : 'storage';
        }

        $catalogBranchIds = [];
        if ($branchId !== null && $branchId > 0) {
            $catalogBranchIds = [$branchId];
        } elseif ($scope === 'warehouse_type' && $warehouseType !== 'distribution_center' && $warehouseId !== null && $warehouseId > 0) {
            $catalogBranchIds = DB::table('branch_warehouses')
                ->where('merchant_id', $merchantId)
                ->where('warehouse_id', $warehouseId)
                ->where('is_active', true)
                ->pluck('branch_id')
                ->map(fn ($id) => (int) $id)
                ->all();
        }

        $shouldFilter = match ($scope) {
            'all' => false,
            'branch_soft' => $branchId !== null && $branchId > 0 && ! $includeUnassigned,
            'branch_strict' => $branchId !== null && $branchId > 0,
            'warehouse_type' => $warehouseType !== 'distribution_center' && $catalogBranchIds !== [],
            default => $branchId !== null && $branchId > 0 && ! $includeUnassigned,
        };

        $strictEnforce = match ($scope) {
            'branch_strict' => $branchId !== null && $branchId > 0,
            'warehouse_type' => $warehouseType !== 'distribution_center' && $catalogBranchIds !== [],
            default => false,
        };

        return [
            'scope' => $scope,
            'warehouse_type' => $warehouseType,
            'catalog_branch_ids' => $catalogBranchIds,
            'should_filter' => $shouldFilter,
            'strict_enforce' => $strictEnforce,
        ];
    }

    /**
     * @param list<int> $variantIds
     */
    private function assertItemsAllowedByScope(array $variantIds, ?int $warehouseId, ?int $branchId): void
    {
        if ($variantIds === [] || ($warehouseId === null && $branchId === null)) {
            return;
        }

        $scopeCtx = $this->resolveScopeContext($warehouseId, $branchId, false);
        if (! $scopeCtx['strict_enforce'] || $scopeCtx['catalog_branch_ids'] === []) {
            return;
        }

        $merchantId = $this->requireMerchant();
        $sellableVariantIds = DB::table('product_variants as pv')
            ->join('products as p', 'p.id', '=', 'pv.product_id')
            ->where('pv.merchant_id', $merchantId)
            ->where('p.merchant_id', $merchantId)
            ->whereIn('pv.id', $variantIds)
            ->where('p.can_be_sold', true)
            ->pluck('pv.id')
            ->map(fn ($id) => (int) $id)
            ->all();

        if ($sellableVariantIds === []) {
            return;
        }

        $allowedIds = DB::table('branch_active_products')
            ->where('merchant_id', $merchantId)
            ->whereIn('branch_id', $scopeCtx['catalog_branch_ids'])
            ->whereIn('product_variant_id', $sellableVariantIds)
            ->pluck('product_variant_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $disallowed = array_values(array_diff($sellableVariantIds, $allowedIds));
        if ($disallowed !== []) {
            throw new PurchaseRuleException(
                'Terdapat produk jual yang tidak terdaftar pada katalog cabang sesuai kebijakan cakupan produk PR merchant.'
            );
        }
    }

    private function requireMerchant(): int
    {
        abort_unless(MerchantContext::check(), 403, 'Merchant context is required.');

        return (int) MerchantContext::id();
    }
}
