<?php

namespace Modules\Purchase\Services;

use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;
use Modules\Core\Helpers\MerchantContext;
use Modules\Core\Support\DataTableConfig;
use Modules\Core\Support\ServerSideTable;
use Modules\ExtPurchaseRequest\Services\PurchaseRequestOrderLinker;
use Modules\Purchase\Enums\PurchaseOrderStatus;
use Modules\Purchase\Exceptions\PurchaseRuleException;
use Modules\Purchase\Models\PurchaseOrder;
use Modules\Purchase\Support\SeparationOfDuties;
use Spatie\QueryBuilder\AllowedFilter;

/**
 * Siklus hidup Purchase Order: create/update/delete draft, approve, cancel, close,
 * serta pencatatan penerimaan barang (dipanggil GoodsReceiptService).
 *
 * Format input (sudah tervalidasi Form Request):
 *   $data  : branch_id?, supplier_id, warehouse_id, order_date, expected_date?, notes?,
 *            is_tax_inclusive?, discount_type?, discount_value?
 *   $lines : list of [product_variant_id, unit_id, unit_quantity, unit_price,
 *            discount_type?, discount_value?, tax_rate? (null = default), notes?]
 *
 * Semua method yang mengubah data berjalan dalam DB::transaction() dan MENGUNCI baris PO
 * (lockForUpdate) sebelum memeriksa status, sehingga dua aksi bersamaan tidak lolos keduanya.
 */
class PurchaseOrderService
{
    /** Kolom header yang boleh berasal dari input user. */
    private const HEADER_FIELDS = ['branch_id', 'supplier_id', 'warehouse_id', 'order_date', 'expected_date', 'notes'];

    public function __construct(
        private readonly PurchaseDocumentPreparer $preparer,
        private readonly PurchaseDocumentNumberService $numbers,
        private readonly PurchaseSettingsResolver $settings,
        private readonly PurchaseRequestOrderLinker $requestLinks,
        private readonly PurchaseApprovalService $approvals,
    ) {}

    public function getPaginated(Request $request): LengthAwarePaginator
    {
        $this->requireMerchant();

        $config = new DataTableConfig(
            allowedFilters: [
                AllowedFilter::exact('status'),
                AllowedFilter::exact('supplier_id'),
                AllowedFilter::exact('warehouse_id'),
                AllowedFilter::exact('branch_id'),
            ],
            allowedSorts: ['document_number', 'order_date', 'expected_date', 'grand_total', 'created_at'],
            searchableColumns: ['document_number'],
            defaultSort: '-order_date',
        );

        return ServerSideTable::paginate(
            PurchaseOrder::query()
                ->with(['supplier:id,name,code', 'warehouse:id,name,code', 'branch:id,name'])
                ->withCount('items'),
            $config,
            $request
        );
    }

    public function find(int $id): PurchaseOrder
    {
        $this->requireMerchant();

        $order = PurchaseOrder::query()
            ->with([
                'supplier:id,name,code,payment_term_days,phone,email',
                'warehouse:id,name,code',
                'branch:id,name',
                'items.productVariant.product:id,name',
                'items.unit:id,name,code',
                'items.requestLinks.requestItem.purchaseRequest:id,document_number,request_date',
                'goodsReceipts:id,purchase_order_id,document_number,status,receipt_date',
                'creator:id,name',
                'updater:id,name',
                'submitter:id,name',
                'approver:id,name',
                'rejecter:id,name',
                'canceller:id,name',
            ])
            ->findOrFail($id);

        $this->attachAvailableUnits($order);

        return $order;
    }

    private function attachAvailableUnits(PurchaseOrder $order): void
    {
        $variantIds = $order->items->pluck('product_variant_id')->filter()->unique()->values()->all();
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

        $productIds = $order->items
            ->map(fn ($item) => $item->productVariant?->product_id)
            ->filter()
            ->unique()
            ->values()
            ->all();

        $catalogSuppliersByProduct = ($productIds !== [] && \Illuminate\Support\Facades\Schema::hasTable('product_supplier'))
            ? DB::table('product_supplier')
                ->where('merchant_id', $merchantId)
                ->whereIn('product_id', $productIds)
                ->get(['product_id', 'supplier_id'])
                ->groupBy('product_id')
                ->map(fn ($rows) => $rows->pluck('supplier_id')->map(fn ($id) => (int) $id)->unique()->values()->all())
            : collect();

        foreach ($order->items as $item) {
            $units = ($unitsByVariant->get($item->product_variant_id) ?? collect())->map(fn ($u) => [
                'unit_id' => (int) $u->unit_id,
                'unit_name' => $u->unit_name,
                'unit_code' => $u->unit_code,
                'conversion_rate' => (float) $u->conversion_rate,
                'is_base' => (bool) $u->is_base,
                'unit_cost' => $u->unit_cost !== null ? (float) $u->unit_cost : 0.0,
            ])->values()->all();

            $item->setAttribute('available_units', $units);
            $productId = $item->productVariant?->product_id;
            $item->setAttribute('catalog_supplier_ids', $productId ? ($catalogSuppliersByProduct->get($productId) ?? []) : []);
        }
    }

    public function getOptions(): array
    {
        $merchantId = MerchantContext::id();
        abort_unless($merchantId, 403, 'Merchant context is required.');

        $suppliers = DB::table('suppliers')
            ->where('merchant_id', $merchantId)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->orderBy('name')
            ->get(['id', 'name', 'code', 'payment_term_days']);

        $warehouses = DB::table('warehouses')
            ->where('merchant_id', $merchantId)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->orderBy('name')
            ->get(['id', 'name', 'code']);

        $branches = DB::table('branches')
            ->where('merchant_id', $merchantId)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->orderBy('name')
            ->get(['id', 'name', 'code']);

        $settings = $this->settings->get();

        return [
            'suppliers' => $suppliers,
            'warehouses' => $warehouses,
            'branches' => $branches,
            'settings' => [
                'default_tax_rate' => $settings->defaultTaxRate,
                'tax_in_cost' => $settings->taxInCost,
                'prices_include_tax' => $settings->pricesIncludeTax,
                'require_po' => $settings->requirePo,
                'separate_approver' => $settings->separateApprover,
            ],
        ];
    }

    public function getReceivable(?int $supplierId = null): Collection
    {
        $this->requireMerchant();

        $query = PurchaseOrder::query()
            ->whereIn('status', [PurchaseOrderStatus::Approved, PurchaseOrderStatus::PartiallyReceived])
            ->with([
                'supplier:id,name,code,payment_term_days',
                'warehouse:id,name,code',
                'branch:id,name',
                'items.productVariant.product:id,name',
                'items.unit:id,name,code',
            ]);

        if ($supplierId !== null) {
            $query->where('supplier_id', $supplierId);
        }

        return $query->orderByDesc('order_date')->limit(100)->get();
    }

    public function create(array $data, array $lines): PurchaseOrder
    {
        $this->requireMerchant();
        $this->assertWarehouseBranchLink((int) $data['warehouse_id'], $data['branch_id'] ?? null);

        return DB::transaction(function () use ($data, $lines) {
            $prepared = $this->preparer->prepare($data, $lines, forReceipt: false);

            $order = new PurchaseOrder();
            $order->fill(array_merge(
                Arr::only($data, self::HEADER_FIELDS),
                $prepared->header,
                ['document_number' => $this->numbers->generate('purchase_order')],
            ));
            $order->save();
            $order->items()->createMany($prepared->items);

            return $order->load('items');
        });
    }

    /** Hanya draft yang boleh diubah; item diganti seluruhnya (belum ada transaksi yang merujuknya). */
    public function update(PurchaseOrder $order, array $data, array $lines): PurchaseOrder
    {
        $this->requireMerchant();
        $this->assertWarehouseBranchLink((int) $data['warehouse_id'], $data['branch_id'] ?? null);

        return DB::transaction(function () use ($order, $data, $lines) {
            $order = $this->lock($order);

            if (! $order->status->isEditable()) {
                throw new PurchaseRuleException('Hanya PO berstatus draft yang dapat diubah.');
            }

            // PO hasil konversi PR: gudang/cabang/item/qty terkunci agar pembukuan qty PR utuh,
            // tetapi supplier & syarat komersial (harga, diskon, pajak, tanggal, catatan) dapat diubah in-place selama Draft.
            if ($this->requestLinks->hasLinks($order)) {
                return $this->updatePrLinkedCommercialTerms($order, $data, $lines);
            }

            $prepared = $this->preparer->prepare($data, $lines, forReceipt: false);

            $order->fill(array_merge(Arr::only($data, self::HEADER_FIELDS), $prepared->header))->save();
            $order->items()->delete();
            $order->items()->createMany($prepared->items);

            return $order->load('items');
        });
    }

    public function delete(PurchaseOrder $order): void
    {
        DB::transaction(function () use ($order) {
            $order = $this->lock($order);

            if (! $order->status->isEditable()) {
                throw new PurchaseRuleException('Hanya PO berstatus draft yang dapat dihapus. PO lain dibatalkan atau ditutup.');
            }

            event(new \Modules\Purchase\Events\PurchaseOrderDeleted($order));

            $order->delete(); // soft delete
        });
    }

    /**
     * Ajukan PO untuk persetujuan.
     * - Jika merchant memiliki aturan approval aktif yang cocok dengan nominal PO -> status menjadi PendingApproval.
     * - Jika tidak ada aturan yang cocok -> langsung Approved (1-klik backward compatible).
     */
    public function submit(PurchaseOrder $order): PurchaseOrder
    {
        return DB::transaction(function () use ($order) {
            $order = $this->lock($order);

            if (! $order->status->canSubmit()) {
                throw new PurchaseRuleException('Hanya PO berstatus draft atau perlu revisi yang dapat diajukan.');
            }
            if (! $order->items()->exists()) {
                throw new PurchaseRuleException('PO tanpa item tidak dapat diajukan.');
            }

            $init = $this->approvals->initiateApproval(
                \Modules\Purchase\Models\PurchaseApprovalRule::DOC_PURCHASE_ORDER,
                (int) $order->id,
                (string) $order->grand_total,
                $order->branch_id !== null ? (int) $order->branch_id : null,
            );

            if ($init['has_rules']) {
                $order->forceFill([
                    'status' => PurchaseOrderStatus::PendingApproval,
                    'submitted_at' => now(),
                    'submitted_by' => auth('merchant')->id(),
                    'revision_notes' => null,
                ])->save();

                return $order;
            }

            // Tanpa approval matrix: hanya user berwenang approve (atau owner) yang boleh langsung meloloskan PO.
            // Jika separate_approver aktif dan pengaju adalah pembuat/pengubah PO, masukkan ke antrean PendingApproval
            // agar approver lain dapat menyetujuinya (jangan lempar 422 saat submit).
            $user = auth('merchant')->user();
            $currentUserId = auth('merchant')->id();
            $hasRbacTables = \Illuminate\Support\Facades\Schema::hasTable('roles')
                && \Illuminate\Support\Facades\Schema::hasTable('permissions');
            $canDirectApprove = ! $hasRbacTables
                || ($user !== null && ($user->hasRole('owner') || $user->can('purchase.order.approve')));

            $makerIds = array_unique(array_filter([
                $order->created_by,
                $order->updated_by,
            ]));
            $blockedBySoD = $this->settings->get()->separateApprover
                && $currentUserId !== null
                && in_array((int) $currentUserId, array_map('intval', $makerIds), true);

            if (! $canDirectApprove || $blockedBySoD) {
                $order->forceFill([
                    'status' => PurchaseOrderStatus::PendingApproval,
                    'submitted_at' => now(),
                    'submitted_by' => $currentUserId,
                    'revision_notes' => null,
                ])->save();

                return $order;
            }

            $this->assertSeparationOfDuties($order);

            $order->forceFill([
                'status' => PurchaseOrderStatus::Approved,
                'submitted_at' => now(),
                'submitted_by' => $currentUserId,
                'approved_at' => now(),
                'approved_by' => $currentUserId,
                'revision_notes' => null,
            ])->save();

            return $order;
        });
    }

    public function approve(PurchaseOrder $order, ?string $notes = null): PurchaseOrder
    {
        return DB::transaction(function () use ($order, $notes) {
            $order = $this->lock($order);

            if ($order->status->canSubmit()) {
                $this->assertSeparationOfDuties($order);

                return $this->submit($order);
            }

            if (! $order->status->canDecide()) {
                throw new PurchaseRuleException('Hanya PO berstatus draft, perlu revisi, atau menunggu persetujuan yang dapat disetujui.');
            }
            if (! $order->items()->exists()) {
                throw new PurchaseRuleException('PO tanpa item tidak dapat disetujui.');
            }

            $this->assertSeparationOfDuties($order);

            if ($this->approvals->hasActivePendingStep(
                \Modules\Purchase\Models\PurchaseApprovalRule::DOC_PURCHASE_ORDER,
                (int) $order->id,
            )) {
                $result = $this->approvals->approveCurrentStep(
                    \Modules\Purchase\Models\PurchaseApprovalRule::DOC_PURCHASE_ORDER,
                    (int) $order->id,
                    $notes,
                );

                if (! $result['fully_approved']) {
                    return $order;
                }
            }

            $order->forceFill([
                'status' => PurchaseOrderStatus::Approved,
                'approved_at' => now(),
                'approved_by' => auth('merchant')->id(),
            ])->save();

            return $order;
        });
    }

    public function reject(PurchaseOrder $order, string $reason): PurchaseOrder
    {
        return DB::transaction(function () use ($order, $reason) {
            $order = $this->lock($order);

            if (! $order->status->canDecide()) {
                throw new PurchaseRuleException('Hanya PO berstatus menunggu persetujuan yang dapat ditolak.');
            }

            if ($this->approvals->hasActivePendingStep(
                \Modules\Purchase\Models\PurchaseApprovalRule::DOC_PURCHASE_ORDER,
                (int) $order->id,
            )) {
                $this->approvals->decideNegativeOnCurrentStep(
                    \Modules\Purchase\Models\PurchaseApprovalRule::DOC_PURCHASE_ORDER,
                    (int) $order->id,
                    \Modules\Purchase\Models\PurchaseApprovalStep::STATUS_REJECTED,
                    $reason,
                );
            }

            $order->forceFill([
                'status' => PurchaseOrderStatus::Rejected,
                'rejected_at' => now(),
                'rejected_by' => auth('merchant')->id(),
                'reject_reason' => $reason,
            ])->save();

            event(new \Modules\Purchase\Events\PurchaseOrderCancelled($order, $reason));

            return $order;
        });
    }

    public function requestRevision(PurchaseOrder $order, string $reason): PurchaseOrder
    {
        return DB::transaction(function () use ($order, $reason) {
            $order = $this->lock($order);

            if (! $order->status->canDecide()) {
                throw new PurchaseRuleException('Hanya PO berstatus menunggu persetujuan yang dapat diminta revisi.');
            }

            if ($this->approvals->hasActivePendingStep(
                \Modules\Purchase\Models\PurchaseApprovalRule::DOC_PURCHASE_ORDER,
                (int) $order->id,
            )) {
                $this->approvals->decideNegativeOnCurrentStep(
                    \Modules\Purchase\Models\PurchaseApprovalRule::DOC_PURCHASE_ORDER,
                    (int) $order->id,
                    \Modules\Purchase\Models\PurchaseApprovalStep::STATUS_REVISION_REQUESTED,
                    $reason,
                );
            }

            $order->forceFill([
                'status' => PurchaseOrderStatus::RevisionRequested,
                'revision_notes' => $reason,
            ])->save();

            return $order;
        });
    }

    public function cancel(PurchaseOrder $order, string $reason): PurchaseOrder
    {
        return DB::transaction(function () use ($order, $reason) {
            $order = $this->lock($order);

            if (! $order->status->canBeCancelled()) {
                throw new PurchaseRuleException('PO pada status ini tidak dapat dibatalkan.');
            }
            // Setelah ada barang diterima, PO harus DITUTUP (close), bukan dibatalkan.
            if ($order->items()->where('received_base_quantity', '>', 0)->exists()) {
                throw new PurchaseRuleException('PO sudah memiliki penerimaan barang. Gunakan Tutup PO, bukan Batalkan.');
            }
            // Draft penerimaan yang masih menunjuk PO ini akan gagal diposting; minta dihapus dulu.
            if ($order->goodsReceipts()->where('status', 'draft')->exists()) {
                throw new PurchaseRuleException('Masih ada draft penerimaan barang untuk PO ini. Hapus drafnya terlebih dahulu.');
            }

            $this->approvals->cancelActiveSteps(
                \Modules\Purchase\Models\PurchaseApprovalRule::DOC_PURCHASE_ORDER,
                (int) $order->id,
            );

            $order->forceFill([
                'status' => PurchaseOrderStatus::Cancelled,
                'cancelled_at' => now(),
                'cancelled_by' => auth('merchant')->id(),
                'cancel_reason' => $reason,
            ])->save();

            event(new \Modules\Purchase\Events\PurchaseOrderCancelled($order, $reason));

            return $order;
        });
    }

    /** Tutup manual PO yang sisa barangnya tidak akan dikirim supplier. */
    public function close(PurchaseOrder $order): PurchaseOrder
    {
        return DB::transaction(function () use ($order) {
            $order = $this->lock($order);

            if (! $order->status->canBeClosed()) {
                throw new PurchaseRuleException('Hanya PO yang disetujui atau diterima sebagian yang dapat ditutup.');
            }

            if ($order->goodsReceipts()->where('status', 'draft')->exists()) {
                throw new PurchaseRuleException('Masih ada draft penerimaan barang untuk PO ini. Hapus atau posting drafnya terlebih dahulu.');
            }

            $hasReceived = $order->items()->where('received_base_quantity', '>', 0)->exists();

            $order->forceFill(['status' => PurchaseOrderStatus::Closed])->save();

            // Jika PO ditutup saat 0 diterima, lepaskan link PR agar sisa qty PR tidak terkunci permanen.
            if (! $hasReceived) {
                event(new \Modules\Purchase\Events\PurchaseOrderCancelled($order, 'PO ditutup sebelum ada penerimaan barang.'));
            }

            return $order;
        });
    }

    /**
     * Catat penerimaan: tambahkan qty (satuan dasar) yang diterima per item PO.
     * Dipanggil GoodsReceiptService::post() DI DALAM transaksinya.
     *
     * @param array<int,string> $baseQtyByItemId id item PO => qty satuan dasar
     */
    public function applyReceipt(PurchaseOrder $order, array $baseQtyByItemId): void
    {
        $this->adjustReceived($order, $baseQtyByItemId, add: true);
    }

    /**
     * Batalkan pencatatan penerimaan (saat goods receipt di-void).
     *
     * @param array<int,string> $baseQtyByItemId
     */
    public function revertReceipt(PurchaseOrder $order, array $baseQtyByItemId): void
    {
        $this->adjustReceived($order, $baseQtyByItemId, add: false);
    }

    private function adjustReceived(PurchaseOrder $order, array $baseQtyByItemId, bool $add): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('PurchaseOrderService::adjustReceived() harus dipanggil di dalam DB::transaction().');
        }

        $order = $this->lock($order);

        // Menerima barang hanya untuk PO yang masih terbuka. Membatalkan penerimaan (void)
        // tetap boleh pada PO yang sudah ditutup, agar data tidak terkunci.
        if ($add && ! $order->status->canReceive()) {
            throw new PurchaseRuleException('PO pada status ini tidak dapat menerima barang.');
        }

        // Item dikunci berurutan (id ASC) agar bebas deadlock dan dua penerimaan bersamaan tidak lolos.
        $items = $order->items()->orderBy('id')->lockForUpdate()->get()->keyBy('id');

        foreach ($baseQtyByItemId as $itemId => $qty) {
            $item = $items->get((int) $itemId)
                ?? throw new PurchaseRuleException("Item PO #{$itemId} tidak ditemukan.");

            $new = $add
                ? bcadd((string) $item->received_base_quantity, $qty, 4)
                : bcsub((string) $item->received_base_quantity, $qty, 4);

            if (bccomp($new, '0', 4) < 0) {
                throw new PurchaseRuleException("Qty diterima item PO #{$itemId} tidak boleh negatif.");
            }
            if (bccomp($new, (string) $item->base_quantity, 4) > 0) {
                throw new PurchaseRuleException("Penerimaan melebihi jumlah yang dipesan pada item PO #{$itemId}.");
            }

            $item->forceFill(['received_base_quantity' => $new])->save();
        }

        $this->syncStatus($order, $items);
    }

    /**
     * Status PO TURUNAN dari data penerimaan (bukan diisi manual):
     *   semua item terpenuhi -> Received; ada yang diterima -> PartiallyReceived; belum ada -> Approved.
     * Hanya berlaku untuk PO terbuka; Closed/Cancelled/Draft tidak diubah.
     *
     * @param Collection<int,\Modules\Purchase\Models\PurchaseOrderItem> $items
     */
    private function syncStatus(PurchaseOrder $order, Collection $items): void
    {
        if (! in_array($order->status, [
            PurchaseOrderStatus::Approved,
            PurchaseOrderStatus::PartiallyReceived,
            PurchaseOrderStatus::Received,
        ], true)) {
            return;
        }

        $anyReceived = $items->contains(fn($i) => bccomp((string) $i->received_base_quantity, '0', 4) > 0);
        $allReceived = $items->every(fn($i) => bccomp((string) $i->received_base_quantity, (string) $i->base_quantity, 4) >= 0);

        $status = match (true) {
            $allReceived => PurchaseOrderStatus::Received,
            $anyReceived => PurchaseOrderStatus::PartiallyReceived,
            default => PurchaseOrderStatus::Approved,
        };

        if ($status !== $order->status) {
            $order->forceFill(['status' => $status])->save();
        }
    }

    /**
     * Kunci baris PO dan baca ULANG dari database: status di model yang dikirim pemanggil
     * bisa sudah basi. MerchantScope membuat PO merchant lain tidak ditemukan.
     */
    private function updatePrLinkedCommercialTerms(PurchaseOrder $order, array $data, array $lines): PurchaseOrder
    {
        $incomingBranchId = isset($data['branch_id']) && $data['branch_id'] !== '' ? (int) $data['branch_id'] : null;
        if (
            (int) $data['warehouse_id'] !== (int) $order->warehouse_id
            || $incomingBranchId !== ($order->branch_id !== null ? (int) $order->branch_id : null)
        ) {
            throw new PurchaseRuleException('Gudang dan cabang pada PO dari Purchase Request tidak dapat diubah. Hapus draft lalu konversi ulang dari PR.');
        }

        // Validasi supplier baru bila diubah pada Draft PO hasil konversi PR
        $incomingSupplierId = (int) $data['supplier_id'];
        if ($incomingSupplierId !== (int) $order->supplier_id) {
            $supplierValid = DB::table('suppliers')
                ->where('merchant_id', $this->requireMerchant())
                ->where('id', $incomingSupplierId)
                ->where('is_active', true)
                ->whereNull('deleted_at')
                ->exists();
            if (! $supplierValid) {
                throw ValidationException::withMessages([
                    'supplier_id' => 'Supplier tidak aktif atau tidak ditemukan.',
                ]);
            }
        }

        $existingItems = $order->items()->orderBy('id')->lockForUpdate()->get();
        if (count($lines) !== $existingItems->count()) {
            throw new PurchaseRuleException('Jumlah baris item pada PO dari Purchase Request tidak dapat ditambah atau dihapus. Hapus draft lalu konversi ulang dari PR.');
        }

        $existingById = $existingItems->keyBy('id');
        $matchedExisting = [];
        $normalizedLines = [];

        foreach (array_values($lines) as $idx => $line) {
            $existing = isset($line['id']) && (int) $line['id'] > 0
                ? $existingById->get((int) $line['id'])
                : $existingItems->get($idx);

            if (! $existing || isset($matchedExisting[$existing->id])) {
                throw new PurchaseRuleException('Struktur item pada PO dari Purchase Request tidak valid atau duplikat.');
            }
            $matchedExisting[$existing->id] = true;

            if (
                (int) $line['product_variant_id'] !== (int) $existing->product_variant_id
                || (int) $line['unit_id'] !== (int) $existing->unit_id
                || bccomp((string) $line['unit_quantity'], (string) $existing->unit_quantity, 4) !== 0
            ) {
                throw new PurchaseRuleException('Produk, satuan, dan jumlah item pada PO dari Purchase Request tidak dapat diubah. Hanya harga beli, diskon, pajak, tanggal, dan catatan yang dapat disesuaikan.');
            }

            $normalizedLines[] = array_merge($line, [
                'product_variant_id' => (int) $existing->product_variant_id,
                'unit_id' => (int) $existing->unit_id,
                'unit_quantity' => (string) $existing->unit_quantity,
            ]);
        }

        $prepared = $this->preparer->prepare($data, $normalizedLines, forReceipt: false);

        $order->fill(array_merge(
            Arr::only($data, ['supplier_id', 'order_date', 'expected_date', 'notes']),
            $prepared->header,
        ))->save();

        foreach (array_values($lines) as $idx => $line) {
            $existing = isset($line['id']) && (int) $line['id'] > 0
                ? $existingById->get((int) $line['id'])
                : $existingItems->get($idx);
            $calc = $prepared->items[$idx];

            $existing->forceFill([
                'unit_price' => $calc['unit_price'],
                'discount_type' => $calc['discount_type'],
                'discount_value' => $calc['discount_value'],
                'discount_amount' => $calc['discount_amount'],
                'allocated_discount_amount' => $calc['allocated_discount_amount'],
                'subtotal' => $calc['subtotal'],
                'tax_rate' => $calc['tax_rate'],
                'tax_amount' => $calc['tax_amount'],
                'line_total' => $calc['line_total'],
                'notes' => $calc['notes'] ?? null,
            ])->save();
        }

        return $order->load('items');
    }

    private function lock(PurchaseOrder $order): PurchaseOrder
    {
        $this->requireMerchant();

        return PurchaseOrder::query()->lockForUpdate()->findOrFail($order->getKey());
    }

    private function requireMerchant(): int
    {
        $id = MerchantContext::id();
        abort_unless($id !== null, 403, 'Merchant context is required.');

        return $id;
    }

    private function assertSeparationOfDuties(PurchaseOrder $order): void
    {
        $separateApprover = $this->settings->get()->separateApprover;
        $approverId = auth('merchant')->id();
        foreach (array_unique(array_filter([$order->created_by, $order->submitted_by, $order->updated_by])) as $makerId) {
            SeparationOfDuties::assertApprover($separateApprover, $makerId, $approverId, 'Purchase Order');
        }
    }

    private function assertWarehouseBranchLink(int $warehouseId, mixed $branchId): void
    {
        if ($branchId === null || $branchId === '') {
            return;
        }
        $merchantId = $this->requireMerchant();
        if (! \Illuminate\Support\Facades\Schema::hasTable('branch_warehouses')) {
            return;
        }

        $hasAnyLinks = DB::table('branch_warehouses')
            ->where('merchant_id', $merchantId)
            ->where('is_active', true)
            ->exists();
        if (! $hasAnyLinks) {
            return;
        }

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
            throw ValidationException::withMessages([
                'branch_id' => 'Cabang tidak aktif atau tidak terhubung dengan gudang yang dipilih.',
            ]);
        }
    }
}
