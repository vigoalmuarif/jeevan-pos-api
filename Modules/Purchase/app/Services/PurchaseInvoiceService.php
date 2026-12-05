<?php

namespace Modules\Purchase\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Modules\Core\Helpers\MerchantContext;
use Modules\Core\Support\DataTableConfig;
use Modules\Core\Support\ServerSideTable;
use Modules\Purchase\Enums\DocumentStatus;
use Modules\Purchase\Enums\PaymentMethod;
use Modules\Purchase\Enums\PaymentStatus;
use Modules\Purchase\Enums\SettlementMethod;
use Modules\Purchase\Exceptions\PurchaseRuleException;
use Modules\Purchase\Models\GoodsReceipt;
use Modules\Purchase\Models\PurchaseInvoice;
use Modules\Purchase\Models\PurchaseReturn;
use Modules\Purchase\Support\DueDate;
use Modules\Purchase\Support\Numeric;
use Modules\Purchase\Support\PurchaseInvoiceTotals;
use Spatie\QueryBuilder\AllowedFilter;

/**
 * Faktur pembelian = tagihan supplier atas satu atau beberapa goods receipt (dasar hutang).
 * Tidak menggerakkan stok.
 *
 * Format input (sudah tervalidasi Form Request):
 *   $data : supplier_id, supplier_invoice_number, invoice_date, due_date?, rounding_amount?,
 *           notes?, branch_id?
 *   $goodsReceiptIds : list<int> penerimaan yang ditagih
 *
 * Aturan inti:
 *  - Hanya GR berstatus posted, belum difakturkan, dan milik supplier yang sama.
 *  - GR langsung DIKAITKAN saat faktur dibuat (draft), bukan saat diposting: sejak itu GR
 *    tidak bisa masuk faktur lain dan tidak bisa di-void. Kaitan dilepas saat draft dihapus
 *    atau faktur di-void.
 *  - Nilai faktur adalah SNAPSHOT dari GR; faktur tidak menghitung ulang diskon/pajak.
 *  - Jatuh tempo kosong diisi otomatis dari tempo pembayaran supplier.
 *  - Semua perubahan berjalan dalam DB::transaction() dengan kunci baris (lockForUpdate).
 *  - Method ubah data menerima id ATAU model (mengikuti service Inventory yang berbasis id).
 */
class PurchaseInvoiceService
{
    /** Kolom header yang boleh berasal dari input user. */
    private const HEADER_FIELDS = [
        'branch_id', 'invoice_type', 'supplier_id', 'supplier_invoice_number',
        'tax_invoice_number', 'tax_invoice_date', 'withholding_tax_type',
        'invoice_date', 'due_date', 'notes',
    ];

    /** Kolom tempo pembayaran (hari) pada tabel suppliers. SESUAIKAN bila namanya berbeda. */
    private const SUPPLIER_TERM_COLUMN = 'payment_term_days';

    public function __construct(
        private readonly PurchaseDocumentNumberService $numbers,
        private readonly PurchasePaymentService $payments,
        private readonly PurchaseSettingsResolver $settings,
    ) {}

    // -------------------------------------------------------
    // Baca
    // -------------------------------------------------------

    public function getPaginated(Request $request): LengthAwarePaginator
    {
        $merchantId = $this->requireMerchant();
        $today = $this->merchantToday();

        // Overdue DIHITUNG, tidak disimpan: faktur posted, belum lunas, dan lewat jatuh tempo
        // menurut zona waktu merchant (DEC-06).
        $overdue = AllowedFilter::callback('overdue', function (Builder $query, mixed $value) use ($today) {
            if (! filter_var($value, FILTER_VALIDATE_BOOLEAN)) {
                return;
            }

            $query->where('purchase_invoices.status', DocumentStatus::Posted->value)
                ->where('purchase_invoices.payment_status', '!=', PaymentStatus::Paid->value)
                ->whereDate('purchase_invoices.due_date', '<', $today);
        });

        $config = new DataTableConfig(
            allowedFields: [
                'id',
                'document_number',
                'invoice_type',
                'supplier_invoice_number',
                'supplier_id',
                'supplier_name',
                'invoice_date',
                'due_date',
                'status',
                'payment_status',
                'grand_total',
                'paid_amount',
                'balance_amount',
                'is_overdue',
                'created_at',
            ],
            allowedFilters: [
                AllowedFilter::exact('supplier_id', 'purchase_invoices.supplier_id'),
                AllowedFilter::exact('invoice_type', 'purchase_invoices.invoice_type'),
                AllowedFilter::exact('status', 'purchase_invoices.status'),
                AllowedFilter::exact('payment_status', 'purchase_invoices.payment_status'),
                $overdue,
                AllowedFilter::callback('invoice_date_from', fn(Builder $q, mixed $v) => $q->whereDate('purchase_invoices.invoice_date', '>=', $v)),
                AllowedFilter::callback('invoice_date_to', fn(Builder $q, mixed $v) => $q->whereDate('purchase_invoices.invoice_date', '<=', $v)),
            ],
            allowedSorts: [
                'purchase_invoices.document_number',
                'purchase_invoices.invoice_date',
                'purchase_invoices.due_date',
                'purchase_invoices.grand_total',
                'purchase_invoices.balance_amount',
                'suppliers.name',
            ],
            searchableColumns: ['purchase_invoices.document_number', 'purchase_invoices.supplier_invoice_number', 'suppliers.name'],
            defaultSort: '-purchase_invoices.invoice_date',
        );

        // Soft delete faktur diterapkan otomatis oleh model; supplier yang sudah dihapus tetap
        // ditampilkan karena fakturnya adalah catatan hutang yang harus tetap terlihat.
        $query = PurchaseInvoice::query()
            ->join('suppliers', 'suppliers.id', '=', 'purchase_invoices.supplier_id')
            ->where('purchase_invoices.merchant_id', $merchantId)
            ->where('suppliers.merchant_id', $merchantId)
            ->select([
                'purchase_invoices.id',
                'purchase_invoices.document_number',
                'purchase_invoices.invoice_type',
                'purchase_invoices.supplier_invoice_number',
                'purchase_invoices.supplier_id',
                'suppliers.name as supplier_name',
                'purchase_invoices.invoice_date',
                'purchase_invoices.due_date',
                'purchase_invoices.status',
                'purchase_invoices.payment_status',
                'purchase_invoices.grand_total',
                'purchase_invoices.paid_amount',
                'purchase_invoices.balance_amount',
                'purchase_invoices.created_at',
            ])
            ->selectRaw(
                "(purchase_invoices.status = 'posted' and purchase_invoices.payment_status <> 'paid' and purchase_invoices.due_date is not null and purchase_invoices.due_date < ?) as is_overdue",
                [$today]
            );

        return ServerSideTable::paginate($query, $config, $request);
    }

    /**
     * Detail faktur: header, baris (snapshot, memuat nomor penerimaannya), dan riwayat pembayaran.
     * Baris dibaca dari purchase_invoice_items (bukan dari goods_receipts) agar faktur yang
     * sudah di-void tetap menampilkan isinya walaupun kaitan GR sudah dilepas.
     */
    public function findForCurrentMerchant(int $id): array
    {
        $merchantId = $this->requireMerchant();
        $invoice = PurchaseInvoice::query()
            ->where('merchant_id', $merchantId)
            ->with([
                'creator:id,name',
                'updater:id,name',
                'poster:id,name',
                'voider:id,name',
            ])
            ->findOrFail($id);

        $supplier = DB::table('suppliers')
            ->where('merchant_id', $merchantId)
            ->where('id', $invoice->supplier_id)
            ->first(['id', 'name']);

        $items = DB::table('purchase_invoice_items as item')
            ->leftJoin('goods_receipts as gr', 'gr.id', '=', 'item.goods_receipt_id')
            ->leftJoin('product_variants as pv', 'pv.id', '=', 'item.product_variant_id')
            ->leftJoin('products as p', 'p.id', '=', 'pv.product_id')
            ->leftJoin('units as u', 'u.id', '=', 'item.unit_id')
            ->where('item.merchant_id', $merchantId)
            ->where('item.purchase_invoice_id', $invoice->id)
            ->select([
                'item.id',
                'item.goods_receipt_id',
                'gr.document_number as goods_receipt_number',
                'gr.receipt_date',
                'p.name as product_name',
                'pv.name as variant_name',
                'pv.sku',
                'u.name as unit_name',
                'item.description',
                'item.expense_category',
                'item.unit_quantity',
                'item.unit_price',
                'item.receipt_unit_price',
                'item.price_variance_amount',
                'item.discount_amount',
                'item.allocated_discount_amount',
                'item.tax_rate',
                'item.tax_amount',
                'item.subtotal',
                'item.line_total',
            ])
            ->orderBy('gr.receipt_date')->orderBy('item.goods_receipt_id')->orderBy('item.id')
            ->get();

        $payments = DB::table('purchase_payment_allocations as alloc')
            ->join('purchase_payments as pay', 'pay.id', '=', 'alloc.purchase_payment_id')
            ->where('alloc.merchant_id', $merchantId)
            ->where('alloc.purchase_invoice_id', $invoice->id)
            ->select([
                'pay.id',
                'pay.document_number',
                'pay.payment_date',
                'pay.payment_method',
                'pay.reference_number',
                'pay.status',
                'alloc.amount',
            ])
            ->orderBy('pay.payment_date')->orderBy('pay.id')
            ->get();

        $receiptIds = $items->pluck('goods_receipt_id')->unique()->filter()->values();

        $returns = DB::table('purchase_returns as pr')
            ->leftJoin('goods_receipts as gr', 'gr.id', '=', 'pr.goods_receipt_id')
            ->leftJoin('purchase_payments as pay', 'pay.id', '=', 'pr.purchase_payment_id')
            ->where('pr.merchant_id', $merchantId)
            ->whereNull('pr.deleted_at')
            ->where(function ($query) use ($invoice, $receiptIds) {
                $query->where('pr.purchase_invoice_id', $invoice->id);
                if ($receiptIds->isNotEmpty()) {
                    $query->orWhereIn('pr.goods_receipt_id', $receiptIds);
                }
            })
            ->select([
                'pr.id',
                'pr.document_number',
                'pr.return_date',
                'pr.status',
                'pr.settlement_method',
                'pr.reason_code',
                'pr.grand_total',
                'pr.goods_receipt_id',
                'gr.document_number as goods_receipt_number',
                'pr.purchase_payment_id',
                'pay.document_number as payment_document_number',
                'pay.amount as deducted_amount',
            ])
            ->orderByDesc('pr.return_date')->orderByDesc('pr.id')
            ->get();

        $returnIds = $returns->pluck('id')->all();
        $returnItems = empty($returnIds)
            ? collect()
            : DB::table('purchase_return_items as pri')
                ->join('product_variants as pv', 'pv.id', '=', 'pri.product_variant_id')
                ->join('products as p', 'p.id', '=', 'pv.product_id')
                ->join('units as u', 'u.id', '=', 'pri.unit_id')
                ->where('pri.merchant_id', $merchantId)
                ->whereIn('pri.purchase_return_id', $returnIds)
                ->select([
                    'pri.id',
                    'pri.purchase_return_id',
                    'pri.goods_receipt_item_id',
                    'pri.product_variant_id',
                    'p.name as product_name',
                    'pv.name as variant_name',
                    'pv.sku',
                    'u.name as unit_name',
                    'pri.unit_quantity',
                    'pri.unit_price',
                    'pri.subtotal',
                    'pri.tax_amount',
                    'pri.line_total',
                    'pri.reason',
                ])
                ->orderBy('pri.id')
                ->get();

        $returnItemsByReturnId = $returnItems->groupBy('purchase_return_id');

        $returns = $returns->map(function ($ret) use ($returnItemsByReturnId) {
            $ret->items = $returnItemsByReturnId->get($ret->id, collect())->values();
            return $ret;
        });

        return [
            'id' => $invoice->id,
            'document_number' => $invoice->document_number,
            'invoice_type' => $invoice->invoice_type ?? 'goods',
            'supplier_id' => $invoice->supplier_id,
            'supplier_name' => $supplier?->name,
            'branch_id' => $invoice->branch_id,
            'supplier_invoice_number' => $invoice->supplier_invoice_number,
            'tax_invoice_number' => $invoice->tax_invoice_number,
            'tax_invoice_date' => $invoice->tax_invoice_date,
            'invoice_date' => $invoice->invoice_date,
            'due_date' => $invoice->due_date,
            'status' => $invoice->status,
            'payment_status' => $invoice->payment_status,
            'is_overdue' => $invoice->status === DocumentStatus::Posted
                && $invoice->payment_status !== PaymentStatus::Paid
                && $invoice->due_date !== null
                && $invoice->due_date->toDateString() < $this->merchantToday(),
            'items_subtotal' => $invoice->items_subtotal,
            'discount_amount' => $invoice->discount_amount,
            'tax_amount' => $invoice->tax_amount,
            'withholding_tax_type' => $invoice->withholding_tax_type,
            'withholding_tax_rate' => $invoice->withholding_tax_rate ?? '0.00',
            'withholding_tax_amount' => $invoice->withholding_tax_amount ?? '0.0000',
            'rounding_amount' => $invoice->rounding_amount,
            'price_variance_total' => $invoice->price_variance_total ?? '0.0000',
            'matching_status' => $invoice->matching_status ?? 'matched',
            'grand_total' => $invoice->grand_total,
            'paid_amount' => $invoice->paid_amount,
            'balance_amount' => $invoice->balance_amount,
            'notes' => $invoice->notes,
            'posted_at' => $invoice->posted_at,
            'posted_by_name' => $invoice->poster?->name,
            'voided_at' => $invoice->voided_at,
            'voided_by_name' => $invoice->voider?->name,
            'void_reason' => $invoice->void_reason,
            'created_by_name' => $invoice->creator?->name,
            'updated_by_name' => $invoice->updater?->name,
            'created_at' => $invoice->created_at,
            'updated_at' => $invoice->updated_at,
            'receipts' => $items->filter(fn($i) => $i->goods_receipt_id !== null)->unique('goods_receipt_id')->map(fn($i) => [
                'id' => $i->goods_receipt_id,
                'document_number' => $i->goods_receipt_number,
                'receipt_date' => $i->receipt_date,
            ])->values(),
            'items' => $items,
            'payments' => $payments,
            'returns' => $returns,
        ];
    }

    /** Penerimaan yang siap difakturkan untuk satu supplier (bahan pilihan pada form faktur). */
    public function invoiceableReceipts(int $supplierId): Collection
    {
        $this->requireMerchant();

        return GoodsReceipt::query()
            ->uninvoiced()
            ->where('supplier_id', $supplierId)
            ->with('warehouse:id,name')
            ->orderBy('receipt_date')
            ->orderBy('id')
            ->limit(100)
            ->get([
                'id',
                'document_number',
                'receipt_date',
                'delivery_note_number',
                'warehouse_id',
                'items_subtotal',
                'discount_amount',
                'tax_amount',
                'grand_total'
            ])
            ->map(fn(GoodsReceipt $r) => [
                'id' => $r->id,
                'document_number' => $r->document_number,
                'receipt_date' => $r->receipt_date,
                'delivery_note_number' => $r->delivery_note_number,
                'warehouse_name' => $r->warehouse?->name,
                'items_subtotal' => $r->items_subtotal,
                'discount_amount' => $r->discount_amount,
                'tax_amount' => $r->tax_amount,
                'grand_total' => $r->grand_total,
            ]);
    }

    // -------------------------------------------------------
    // Tulis
    // -------------------------------------------------------

    /**
     * @param list<int> $goodsReceiptIds
     */
    public function create(array $data, array $goodsReceiptIds = []): PurchaseInvoice
    {
        $merchantId = $this->requireMerchant();

        if (($data['invoice_type'] ?? 'goods') === 'expense') {
            return $this->createExpenseInvoice($data);
        }

        return DB::transaction(function () use ($merchantId, $data, $goodsReceiptIds) {
            $ids = array_values(array_unique(array_map('intval', $goodsReceiptIds)));
            if ($ids === []) {
                throw new PurchaseRuleException('Pilih minimal satu penerimaan barang untuk difakturkan.');
            }

            // GR dikunci berurutan id (mencegah deadlock) dan HANYA yang memenuhi syarat.
            // Dua orang yang memfakturkan GR yang sama bersamaan: yang kedua menunggu, lalu
            // tidak lagi menemukan GR itu karena sudah terkait ke faktur pertama.
            $receipts = GoodsReceipt::query()
                ->uninvoiced()
                ->where('supplier_id', (int) $data['supplier_id'])
                ->whereIn('id', $ids)
                ->orderBy('id')
                ->lockForUpdate()
                ->with('items')
                ->get();

            if ($receipts->count() !== count($ids)) {
                throw new PurchaseRuleException(
                    'Sebagian penerimaan tidak dapat difakturkan: belum diposting, sudah difakturkan, atau milik supplier lain.'
                );
            }

            $overridesByGrItemId = [];
            foreach ($data['item_price_overrides'] ?? [] as $override) {
                $overridesByGrItemId[(int) $override['goods_receipt_item_id']] = Numeric::string($override['unit_price']);
            }

            $tolerancePercent = $this->settings->get()->priceVarianceTolerancePercent;
            $roundingStr = Numeric::string($data['rounding_amount'] ?? null);
            $rows = [];
            $itemsSubtotalSum = '0.0000';
            $discountSum = '0.0000';
            $taxSum = '0.0000';
            $varianceTotal = '0.0000';
            $hasVariance = false;
            $exceededTolerance = false;

            foreach ($receipts as $receipt) {
                foreach ($receipt->items as $item) {
                    $grUnitPrice = bcadd((string) $item->unit_price, '0', 4);
                    $grSubtotal = bcadd((string) $item->subtotal, '0', 4);
                    $grTax = bcadd((string) $item->tax_amount, '0', 4);
                    $grLineTotal = bcadd((string) $item->line_total, '0', 4);
                    $allocDisc = bcadd((string) $item->allocated_discount_amount, '0', 4);
                    $itemDisc = bcadd((string) $item->discount_amount, '0', 4);

                    if (isset($overridesByGrItemId[$item->id]) && bccomp($overridesByGrItemId[$item->id], $grUnitPrice, 4) !== 0) {
                        $invoicedPrice = bcadd($overridesByGrItemId[$item->id], '0', 4);
                        $grossNew = $this->roundHalfUp(bcmul((string) $item->unit_quantity, $invoicedPrice, 10));

                        if ($receipt->is_tax_inclusive) {
                            // itemDisc & allocDisc sudah disimpan dalam basis eksklusif pajak oleh PurchaseCalculator.
                            // Konversi grossNew (inklusif) ke eksklusif terlebih dahulu agar diskon tidak terkena ekstraksi pajak dua kali.
                            $divisor = bcadd('1', bcdiv((string) $item->tax_rate, '100', 10), 10);
                            $grossNewEx = $this->roundHalfUp(bcdiv($grossNew, $divisor, 10));
                            $subtotal = bcsub(bcsub($grossNewEx, $itemDisc, 4), $allocDisc, 4);
                            if (bccomp($subtotal, '0', 4) < 0) {
                                $subtotal = '0.0000';
                            }
                            $taxAmount = $this->roundHalfUp(bcdiv(bcmul($subtotal, (string) $item->tax_rate, 10), '100', 10));
                            $lineTotal = bcadd($subtotal, $taxAmount, 4);
                        } else {
                            $netAfterDisc = bcsub(bcsub($grossNew, $itemDisc, 4), $allocDisc, 4);
                            if (bccomp($netAfterDisc, '0', 4) < 0) {
                                $netAfterDisc = '0.0000';
                            }
                            $subtotal = $netAfterDisc;
                            $taxAmount = $this->roundHalfUp(bcdiv(bcmul($subtotal, (string) $item->tax_rate, 10), '100', 10));
                            $lineTotal = bcadd($subtotal, $taxAmount, 4);
                        }

                        $variance = bcsub($subtotal, $grSubtotal, 4);
                        if (bccomp($variance, '0', 4) !== 0) {
                            $hasVariance = true;
                            $absVar = bccomp($variance, '0', 4) < 0 ? bcmul($variance, '-1', 4) : $variance;
                            $pct = bccomp($grSubtotal, '0', 4) > 0
                                ? bcdiv(bcmul($absVar, '100', 10), $grSubtotal, 4)
                                : '100.0000';
                            if (bccomp($pct, $tolerancePercent, 4) > 0) {
                                $exceededTolerance = true;
                            }
                        }
                    } else {
                        $invoicedPrice = $grUnitPrice;
                        $subtotal = $grSubtotal;
                        $taxAmount = $grTax;
                        $lineTotal = $grLineTotal;
                        $variance = '0.0000';
                    }

                    $rows[] = [
                        'goods_receipt_id' => $receipt->id,
                        'goods_receipt_item_id' => $item->id,
                        'product_variant_id' => $item->product_variant_id,
                        'unit_id' => $item->unit_id,
                        'unit_quantity' => (string) $item->unit_quantity,
                        'unit_price' => $invoicedPrice,
                        'receipt_unit_price' => $grUnitPrice,
                        'price_variance_amount' => $variance,
                        'discount_amount' => $itemDisc,
                        'allocated_discount_amount' => $allocDisc,
                        'tax_rate' => (string) $item->tax_rate,
                        'tax_amount' => $taxAmount,
                        'subtotal' => $subtotal,
                        'line_total' => $lineTotal,
                    ];

                    $itemsSubtotalSum = bcadd($itemsSubtotalSum, bcadd($subtotal, $allocDisc, 4), 4);
                    $discountSum = bcadd($discountSum, $allocDisc, 4);
                    $taxSum = bcadd($taxSum, $taxAmount, 4);
                    $varianceTotal = bcadd($varianceTotal, $variance, 4);
                }
            }

            if ($overridesByGrItemId === []) {
                $totals = PurchaseInvoiceTotals::fromReceipts($receipts, $roundingStr);
                $totals['price_variance_total'] = '0.0000';
                $totals['matching_status'] = 'matched';
            } else {
                $roundingFormatted = bcadd($roundingStr, '0', 4);
                $grandTotal = bcadd(bcadd(bcsub($itemsSubtotalSum, $discountSum, 4), $taxSum, 4), $roundingFormatted, 4);
                if (bccomp($grandTotal, '0', 4) < 0) {
                    throw new PurchaseRuleException('Total faktur tidak boleh bernilai negatif.');
                }
                $totals = [
                    'items_subtotal' => $itemsSubtotalSum,
                    'discount_amount' => $discountSum,
                    'tax_amount' => $taxSum,
                    'rounding_amount' => $roundingFormatted,
                    'price_variance_total' => $varianceTotal,
                    'matching_status' => ! $hasVariance
                        ? 'matched'
                        : ($exceededTolerance ? 'variance_exceeded' : 'variance_within_tolerance'),
                    'grand_total' => $grandTotal,
                ];
            }

            $totals = $this->applyWithholdingTax($totals, $data);

            // Jatuh tempo kosong -> tanggal faktur + tempo pembayaran supplier (tetap boleh diubah user).
            if (empty($data['due_date'])) {
                $data['due_date'] = $this->defaultDueDate($data);
            }

            $invoice = new PurchaseInvoice();
            $invoice->fill(array_merge(
                Arr::only($data, self::HEADER_FIELDS),
                $totals,
                ['document_number' => $this->numbers->generate('purchase_invoice')],
            ));
            $this->saveOrExplain($invoice);
            $invoice->items()->createMany($rows);

            // Kaitkan GR (query builder: kolom ini sengaja tidak fillable di model).
            GoodsReceipt::query()
                ->where('merchant_id', $merchantId)
                ->whereIn('id', $ids)
                ->update(['purchase_invoice_id' => $invoice->id]);

            return $invoice->load('items');
        });
    }

    /**
     * Ubah header draft (nomor faktur supplier, tanggal, jatuh tempo, pembulatan, catatan).
     * Himpunan penerimaan tidak dapat diubah; hapus draft lalu buat ulang bila perlu.
     */
    public function update(int|PurchaseInvoice $invoice, array $data): PurchaseInvoice
    {
        $this->requireMerchant();

        return DB::transaction(function () use ($invoice, $data) {
            $invoice = $this->lock($invoice);

            if (! $invoice->status->isEditable()) {
                throw new PurchaseRuleException('Hanya faktur berstatus draft yang dapat diubah.');
            }

            $rounding = array_key_exists('rounding_amount', $data)
                ? bcadd(Numeric::string($data['rounding_amount']), '0', 4)
                : bcadd(Numeric::string($invoice->rounding_amount), '0', 4);

            // Total dihitung ulang dari snapshot purchase_invoice_items agar hasil 3-Way Matching
            // (item_price_overrides) tidak tertimpa kembali oleh nilai GR asli.
            $existingItems = $invoice->items()->get();
            if (($invoice->invoice_type ?? 'goods') === 'expense' || $existingItems->isNotEmpty()) {
                $itemsSub = '0.0000';
                $discountSum = '0.0000';
                $taxSum = '0.0000';
                foreach ($existingItems as $it) {
                    $alloc = bcadd((string) ($it->allocated_discount_amount ?? '0'), '0', 4);
                    $itemsSub = bcadd($itemsSub, bcadd((string) $it->subtotal, $alloc, 4), 4);
                    $discountSum = bcadd($discountSum, $alloc, 4);
                    $taxSum = bcadd($taxSum, (string) $it->tax_amount, 4);
                }
                $grand = bcadd(bcadd(bcsub($itemsSub, $discountSum, 4), $taxSum, 4), $rounding, 4);
                if (bccomp($grand, '0', 4) < 0) {
                    throw new PurchaseRuleException('Total faktur tidak boleh bernilai negatif.');
                }
                $totals = [
                    'items_subtotal' => $itemsSub,
                    'discount_amount' => $discountSum,
                    'tax_amount' => $taxSum,
                    'rounding_amount' => $rounding,
                    'grand_total' => $grand,
                ];
            } else {
                $totals = PurchaseInvoiceTotals::fromReceipts(
                    $invoice->goodsReceipts()->get(),
                    $rounding
                );
            }

            // Rekalkulasi PPh secara akurat: jangan warisi withholding_tax_amount lama jika type/rate diubah.
            $whtInput = $data;
            $typeCleared = array_key_exists('withholding_tax_type', $data)
                && ($data['withholding_tax_type'] === null || $data['withholding_tax_type'] === '');
            if ($typeCleared) {
                $whtInput['withholding_tax_rate'] = '0';
                $whtInput['withholding_tax_amount'] = '0';
            } elseif (array_key_exists('withholding_tax_rate', $data) && ! array_key_exists('withholding_tax_amount', $data)) {
                $whtInput['withholding_tax_amount'] = null;
            } else {
                $whtInput = array_merge([
                    'withholding_tax_rate' => $invoice->withholding_tax_rate,
                    'withholding_tax_amount' => $invoice->withholding_tax_amount,
                ], $data);
            }
            $totals = $this->applyWithholdingTax($totals, $whtInput);

            // supplier_id & invoice_type tidak boleh berubah pada draft faktur eksisting.
            $invoice->fill(array_merge(Arr::except(Arr::only($data, self::HEADER_FIELDS), ['supplier_id', 'invoice_type']), $totals));
            $this->saveOrExplain($invoice);

            return $invoice->load('items');
        });
    }

    public function delete(int|PurchaseInvoice $invoice): void
    {
        DB::transaction(function () use ($invoice) {
            $invoice = $this->lock($invoice);

            if (! $invoice->status->isEditable()) {
                throw new PurchaseRuleException('Hanya draft yang dapat dihapus. Faktur yang sudah diposting dibatalkan (void).');
            }

            $this->releaseReceipts($invoice); // GR boleh difakturkan ulang
            $invoice->delete();               // soft delete
        });
    }

    public function post(int|PurchaseInvoice $invoice): PurchaseInvoice
    {
        return DB::transaction(function () use ($invoice) {
            $invoice = $this->lock($invoice);

            if (! $invoice->status->canPost()) {
                throw new PurchaseRuleException('Hanya faktur berstatus draft yang dapat diposting.');
            }

            // GR terkait tidak mungkin di-void selama terkait faktur, tetapi dipastikan lagi:
            // kunci GR lebih dulu (orderBy id) agar konsisten dengan PurchaseReturnService::loadReceiptForReturn().
            $isExpense = ($invoice->invoice_type ?? 'goods') === 'expense';
            $receipts = $isExpense ? collect() : $invoice->goodsReceipts()->orderBy('id')->lockForUpdate()->get();
            if (! $isExpense && ($receipts->isEmpty() || $receipts->contains(fn(GoodsReceipt $r) => $r->status !== DocumentStatus::Posted))) {
                throw new PurchaseRuleException('Faktur hanya boleh menagih penerimaan yang sudah diposting.');
            }
            if ($isExpense && ! $invoice->items()->exists()) {
                throw new PurchaseRuleException('Faktur biaya/jasa tanpa rincian item tidak dapat diposting.');
            }

            if (
                $this->settings->get()->blockInvoiceOnVarianceExceeded
                && ($invoice->matching_status ?? 'matched') === 'variance_exceeded'
            ) {
                throw new PurchaseRuleException(
                    'Faktur tidak dapat diposting karena selisih harga (Price Variance) melebihi batas toleransi 3-Way Matching merchant.'
                );
            }

            $isZeroTotal = bccomp((string) $invoice->grand_total, '0', 4) === 0;
            $invoice->forceFill([
                'status' => DocumentStatus::Posted,
                'payment_status' => $isZeroTotal ? PaymentStatus::Paid : PaymentStatus::Unpaid,
                'posted_at' => now(),
                'posted_by' => auth('merchant')->id(),
            ])->save();

            // Otomatis terapkan retur pembelian yang sudah posted untuk GR terkait (jika ada)
            $receiptIds = $receipts->pluck('id');
            $pendingReturns = PurchaseReturn::query()
                ->whereIn('goods_receipt_id', $receiptIds)
                ->where('status', DocumentStatus::Posted)
                ->where('settlement_method', SettlementMethod::InvoiceDeduction)
                ->whereNull('purchase_payment_id')
                ->lockForUpdate()
                ->get();

            foreach ($pendingReturns as $return) {
                $return->purchase_invoice_id = $invoice->id;
                $balance = (string) $invoice->fresh()->balance_amount;

                if (bccomp($balance, '0', 4) > 0) {
                    $deductAmount = bccomp((string) $return->grand_total, $balance, 4) > 0
                        ? $balance
                        : (string) $return->grand_total;

                    if (bccomp($deductAmount, '0', 4) > 0) {
                        $payment = $this->payments->create(
                            [
                                'supplier_id' => $return->supplier_id,
                                'payment_date' => $return->return_date?->toDateString() ?? today()->toDateString(),
                                'payment_method' => PaymentMethod::DebitNote->value,
                                'reference_number' => $return->document_number,
                                'notes' => "Pemotongan faktur dari Retur Pembelian {$return->document_number}",
                            ],
                            [
                                [
                                    'purchase_invoice_id' => $invoice->id,
                                    'amount' => $deductAmount,
                                ],
                            ],
                            allowSystemDebitNote: true,
                        );
                        $return->purchase_payment_id = $payment->id;
                    }
                }
                $return->save();
            }

            return $invoice;
        });
    }

    /**
     * Void faktur. Ditolak bila sudah ada pembayaran aktif (paid_amount > 0): pembayaran harus
     * dibatalkan lebih dulu, supaya hutang dan kas tidak saling bertentangan.
     */
    public function void(int|PurchaseInvoice $invoice, string $reason): PurchaseInvoice
    {
        return DB::transaction(function () use ($invoice, $reason) {
            $invoice = $this->lock($invoice);

            if (! $invoice->status->canVoid()) {
                throw new PurchaseRuleException('Hanya faktur yang sudah diposting yang dapat di-void.');
            }
            if (bccomp((string) $invoice->paid_amount, '0', 4) > 0) {
                throw new PurchaseRuleException('Faktur sudah memiliki pembayaran. Batalkan pembayarannya terlebih dahulu.');
            }

            $this->releaseReceipts($invoice);

            $invoice->forceFill([
                'status' => DocumentStatus::Voided,
                'voided_at' => now(),
                'voided_by' => auth('merchant')->id(),
                'void_reason' => $reason,
            ])->save();

            return $invoice;
        });
    }

    // -------------------------------------------------------
    // Private helpers
    // -------------------------------------------------------

    /** Lepas kaitan GR -> faktur agar penerimaan dapat difakturkan lagi (atau di-void). */
    private function releaseReceipts(PurchaseInvoice $invoice): void
    {
        $invoice->goodsReceipts()->update(['purchase_invoice_id' => null]);
    }

    /** Tanggal faktur + tempo pembayaran supplier; null bila supplier tidak punya tempo. */
    private function defaultDueDate(array $data): ?string
    {
        $days = DB::table('suppliers')
            ->where('merchant_id', $this->requireMerchant())
            ->where('id', (int) $data['supplier_id'])
            ->value(self::SUPPLIER_TERM_COLUMN);

        return DueDate::fromTerm((string) $data['invoice_date'], $days);
    }

    /**
     * Nomor faktur supplier yang sama dicegah partial unique index. Pelanggarannya diubah
     * menjadi pesan yang dapat dipahami user; pelanggaran lain dilempar apa adanya.
     */
    private function saveOrExplain(PurchaseInvoice $invoice): void
    {
        try {
            $invoice->save();
        } catch (UniqueConstraintViolationException $e) {
            if (str_contains($e->getMessage(), 'purchase_invoices_supplier_number_unique')) {
                throw new PurchaseRuleException('Nomor faktur supplier ini sudah tercatat untuk supplier tersebut.');
            }

            throw $e;
        }
    }

    /** Kunci baris dan baca ulang (status model dari pemanggil bisa sudah basi). */
    private function lock(int|PurchaseInvoice $invoice): PurchaseInvoice
    {
        $merchantId = $this->requireMerchant();
        $id = $invoice instanceof PurchaseInvoice ? $invoice->getKey() : $invoice;

        return PurchaseInvoice::query()
            ->where('merchant_id', $merchantId)
            ->lockForUpdate()
            ->findOrFail($id);
    }

    private function requireMerchant(): int
    {
        abort_unless(MerchantContext::check(), 403, 'Merchant context is required.');

        return (int) MerchantContext::id();
    }

    /** Tanggal hari ini (Y-m-d) menurut zona waktu merchant (DEC-06). */
    private function merchantToday(): string
    {
        $merchant = MerchantContext::get();
        $timezone = data_get($merchant?->metadata ?? [], 'timezone')
            ?: ($merchant?->timezone ?? null)
            ?: config('app.timezone', 'Asia/Jakarta');

        return now($timezone)->toDateString();
    }

    private function roundHalfUp(string $value): string
    {
        $half = '0.00005';

        return bccomp($value, '0', 10) >= 0
            ? bcadd($value, $half, 4)
            : bcsub($value, $half, 4);
    }

    /**
     * Hitung potongan PPh (Withholding Tax) dari DPP (items_subtotal - discount_amount)
     * dan kurangkan dari grand_total sehingga sisa hutang ke supplier (balance_amount) tepat.
     */
    private function applyWithholdingTax(array $totals, array $data): array
    {
        $dpp = bcsub((string) $totals['items_subtotal'], (string) $totals['discount_amount'], 4);
        $rate = Numeric::string($data['withholding_tax_rate'] ?? null);

        if (isset($data['withholding_tax_amount']) && $data['withholding_tax_amount'] !== '' && $data['withholding_tax_amount'] !== null) {
            $whtAmount = $this->roundHalfUp(Numeric::string($data['withholding_tax_amount']));
        } elseif (bccomp($rate, '0', 4) > 0 && bccomp($dpp, '0', 4) > 0) {
            $whtAmount = $this->roundHalfUp(bcdiv(bcmul($dpp, $rate, 10), '100', 10));
        } else {
            $whtAmount = '0.0000';
        }

        if (bccomp($whtAmount, '0', 4) < 0) {
            throw new PurchaseRuleException('Nominal potongan PPh tidak boleh negatif.');
        }

        $newGrand = bcsub((string) $totals['grand_total'], $whtAmount, 4);
        if (bccomp($newGrand, '0', 4) < 0) {
            throw new PurchaseRuleException('Potongan PPh melebihi total tagihan faktur.');
        }

        $totals['withholding_tax_rate'] = bcadd($rate, '0', 2);
        $totals['withholding_tax_amount'] = $whtAmount;
        $totals['grand_total'] = $newGrand;

        return $totals;
    }

    /**
     * Buat Faktur Pembelian Non-Stok / Expense Bill (jasa, utilitas, sewa, ekspedisi, dll.)
     * tanpa perlu Goods Receipt dan tanpa memengaruhi stok persediaan.
     */
    private function createExpenseInvoice(array $data): PurchaseInvoice
    {
        $this->requireMerchant();

        return DB::transaction(function () use ($data) {
            $expenseItems = array_values($data['expense_items'] ?? []);
            if ($expenseItems === []) {
                throw new PurchaseRuleException('Tambahkan minimal satu rincian biaya/jasa untuk faktur non-stok.');
            }

            $rows = [];
            $itemsSubtotalSum = '0.0000';
            $taxSum = '0.0000';

            foreach ($expenseItems as $line) {
                $qty = bcadd(Numeric::string($line['unit_quantity'] ?? '1'), '0', 4);
                $price = bcadd(Numeric::string($line['unit_price'] ?? '0'), '0', 4);
                $taxRate = bcadd(Numeric::string($line['tax_rate'] ?? '0'), '0', 2);

                $subtotal = $this->roundHalfUp(bcmul($qty, $price, 10));
                $taxAmount = $this->roundHalfUp(bcdiv(bcmul($subtotal, $taxRate, 10), '100', 10));
                $lineTotal = bcadd($subtotal, $taxAmount, 4);

                $rows[] = [
                    'goods_receipt_id' => null,
                    'goods_receipt_item_id' => null,
                    'product_variant_id' => null,
                    'unit_id' => null,
                    'description' => trim((string) ($line['description'] ?? 'Biaya / Jasa')),
                    'expense_category' => ! empty($line['expense_category']) ? trim((string) $line['expense_category']) : 'other',
                    'unit_quantity' => $qty,
                    'unit_price' => $price,
                    'receipt_unit_price' => $price,
                    'price_variance_amount' => '0.0000',
                    'discount_amount' => '0.0000',
                    'allocated_discount_amount' => '0.0000',
                    'tax_rate' => $taxRate,
                    'tax_amount' => $taxAmount,
                    'subtotal' => $subtotal,
                    'line_total' => $lineTotal,
                ];

                $itemsSubtotalSum = bcadd($itemsSubtotalSum, $subtotal, 4);
                $taxSum = bcadd($taxSum, $taxAmount, 4);
            }

            $rounding = bcadd(Numeric::string($data['rounding_amount'] ?? null), '0', 4);
            $grandTotal = bcadd(bcadd($itemsSubtotalSum, $taxSum, 4), $rounding, 4);
            if (bccomp($grandTotal, '0', 4) < 0) {
                throw new PurchaseRuleException('Total faktur tidak boleh bernilai negatif.');
            }

            $totals = $this->applyWithholdingTax([
                'items_subtotal' => $itemsSubtotalSum,
                'discount_amount' => '0.0000',
                'tax_amount' => $taxSum,
                'rounding_amount' => $rounding,
                'price_variance_total' => '0.0000',
                'matching_status' => 'matched',
                'grand_total' => $grandTotal,
            ], $data);

            if (empty($data['due_date'])) {
                $data['due_date'] = $this->defaultDueDate($data);
            }

            $invoice = new PurchaseInvoice();
            $invoice->fill(array_merge(
                Arr::only($data, self::HEADER_FIELDS),
                $totals,
                [
                    'invoice_type' => 'expense',
                    'document_number' => $this->numbers->generate('purchase_invoice'),
                ],
            ));
            $this->saveOrExplain($invoice);
            $invoice->items()->createMany($rows);

            return $invoice->load('items');
        });
    }
}
