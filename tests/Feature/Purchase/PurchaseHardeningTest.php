<?php

namespace Tests\Feature\Purchase;

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Modules\Core\Helpers\MerchantContext;
use Modules\ExtPurchaseRequest\Enums\PurchaseRequestStatus;
use Modules\ExtPurchaseRequest\Services\PurchaseRequestService;
use Modules\Merchant\Http\Middleware\CheckModuleAccess;
use Modules\Merchant\Models\Merchant;
use Modules\Merchant\Services\ModuleEntitlementService;
use Modules\Purchase\Enums\DiscountType;
use Modules\Purchase\Enums\DocumentStatus;
use Modules\Purchase\Enums\PaymentMethod;
use Modules\Purchase\Enums\PaymentStatus;
use Modules\Purchase\Enums\PurchaseOrderStatus;
use Modules\Purchase\Enums\ReturnReason;
use Modules\Purchase\Enums\SettlementMethod;
use Modules\Purchase\Exceptions\PurchaseRuleException;
use Modules\Purchase\Services\GoodsReceiptService;
use Modules\Purchase\Services\PurchaseApAgingService;
use Modules\Purchase\Services\PurchaseAttachmentService;
use Modules\Purchase\Services\PurchaseInvoiceService;
use Modules\Purchase\Services\PurchaseOrderService;
use Modules\Purchase\Services\PurchasePaymentService;
use Modules\Purchase\Services\PurchasePdfService;
use Modules\Purchase\Services\PurchaseReturnService;
use Modules\Purchase\Services\SupplierCatalogService;
use Modules\Purchase\Services\SupplierCreditService;
use Modules\User\Models\User;
use Tests\TestCase;

class PurchaseHardeningTest extends TestCase
{
    private Merchant $merchantA;
    private Merchant $merchantB;
    private User $userA1;
    private User $userA2;

    protected function setUp(): void
    {
        parent::setUp();
        MerchantContext::clear();

        if (DB::getDriverName() !== 'sqlite' || DB::connection()->getDatabaseName() !== ':memory:') {
            $this->markTestSkipped('These tests require the isolated in-memory SQLite database from phpunit.xml.');
        }

        $this->createSchema();
        $this->seedFixtures();
    }

    protected function tearDown(): void
    {
        MerchantContext::clear();
        parent::tearDown();
    }

    public function test_end_to_end_p2p_lifecycle_and_partial_receipts_and_payments(): void
    {
        $this->actingAs($this->userA1, 'merchant');

        $poService = app(PurchaseOrderService::class);
        $grService = app(GoodsReceiptService::class);
        $invService = app(PurchaseInvoiceService::class);
        $payService = app(PurchasePaymentService::class);

        // 1. Create & Approve PO (default separate_approver = false allows creator to approve)
        $po = $poService->create(
            [
                'branch_id' => 1,
                'supplier_id' => 1,
                'warehouse_id' => 1,
                'order_date' => '2026-11-01',
                'is_tax_inclusive' => false,
            ],
            [
                [
                    'product_variant_id' => 1,
                    'unit_id' => 1,
                    'unit_quantity' => '10',
                    'unit_price' => '1000',
                    'tax_rate' => '11',
                ],
            ]
        );
        $this->assertSame(PurchaseOrderStatus::Draft, $po->status);

        $po = $poService->approve($po);
        $this->assertSame(PurchaseOrderStatus::Approved, $po->status);

        $poItemId = $po->items()->firstOrFail()->id;

        // 2. Partial Goods Receipt (4 of 10)
        $gr1 = $grService->create(
            [
                'branch_id' => 1,
                'purchase_order_id' => $po->id,
                'supplier_id' => 1,
                'warehouse_id' => 1,
                'receipt_date' => '2026-11-02',
                'is_tax_inclusive' => false,
            ],
            [
                [
                    'purchase_order_item_id' => $poItemId,
                    'product_variant_id' => 1,
                    'unit_id' => 1,
                    'unit_quantity' => '4',
                    'unit_price' => '1000',
                    'tax_rate' => '11',
                ],
            ]
        );
        $grService->post($gr1);

        $this->assertSame(PurchaseOrderStatus::PartiallyReceived, $po->fresh()->status);
        $this->assertSame(4.0, (float) DB::table('warehouse_stocks')->where('merchant_id', 1)->value('quantity'));

        // 3. Remaining Goods Receipt (6 of 10)
        $gr2 = $grService->create(
            [
                'branch_id' => 1,
                'purchase_order_id' => $po->id,
                'supplier_id' => 1,
                'warehouse_id' => 1,
                'receipt_date' => '2026-11-03',
                'is_tax_inclusive' => false,
            ],
            [
                [
                    'purchase_order_item_id' => $poItemId,
                    'product_variant_id' => 1,
                    'unit_id' => 1,
                    'unit_quantity' => '6',
                    'unit_price' => '1000',
                    'tax_rate' => '11',
                ],
            ]
        );
        $grService->post($gr2);

        $this->assertSame(PurchaseOrderStatus::Received, $po->fresh()->status);
        $this->assertSame(10.0, (float) DB::table('warehouse_stocks')->where('merchant_id', 1)->value('quantity'));

        // 4. Multi-GR Invoice Consolidation
        $invoice = $invService->create(
            [
                'branch_id' => 1,
                'supplier_id' => 1,
                'supplier_invoice_number' => 'SUP-INV-001',
                'invoice_date' => '2026-11-04',
            ],
            [$gr1->id, $gr2->id]
        );
        $invService->post($invoice);
        $invoice->refresh();

        $this->assertSame('11100.0000', (string) $invoice->grand_total);
        $this->assertSame(PaymentStatus::Unpaid, $invoice->payment_status);

        // 5. Partial Payment then Full Payment
        $pay1 = $payService->create(
            [
                'supplier_id' => 1,
                'payment_date' => '2026-11-05',
                'payment_method' => PaymentMethod::Transfer->value,
                'reference_number' => 'TRF-001',
            ],
            [['purchase_invoice_id' => $invoice->id, 'amount' => '5000']]
        );
        $invoice->refresh();
        $this->assertSame(PaymentStatus::Partial, $invoice->payment_status);
        $this->assertSame('6100.0000', (string) $invoice->balance_amount);

        $payService->create(
            [
                'supplier_id' => 1,
                'payment_date' => '2026-11-06',
                'payment_method' => PaymentMethod::Transfer->value,
                'reference_number' => 'TRF-002',
            ],
            [['purchase_invoice_id' => $invoice->id, 'amount' => '6100']]
        );
        $invoice->refresh();
        $this->assertSame(PaymentStatus::Paid, $invoice->payment_status);
        $this->assertSame('0.0000', (string) $invoice->balance_amount);

        // Voiding a normal payment restores balance cleanly
        $payService->void($pay1->id, 'Salah nominal');
        $invoice->refresh();
        $this->assertSame(PaymentStatus::Partial, $invoice->payment_status);
        $this->assertSame('5000.0000', (string) $invoice->balance_amount);
    }

    public function test_separation_of_duties_enforced_when_enabled_for_po_and_pr(): void
    {
        // Enable separate_approver & request_enabled on Merchant A
        DB::table('merchants')->where('id', 1)->update([
            'metadata' => json_encode([
                'purchase' => [
                    'separate_approver' => true,
                    'request_enabled' => true,
                ],
            ]),
        ]);
        $this->merchantA = Merchant::query()->findOrFail(1);
        MerchantContext::set($this->merchantA);

        $poService = app(PurchaseOrderService::class);
        $prService = app(PurchaseRequestService::class);

        // User 1 creates PO & PR
        $this->actingAs($this->userA1, 'merchant');
        $po = $poService->create(
            [
                'supplier_id' => 1,
                'warehouse_id' => 1,
                'order_date' => '2026-11-01',
            ],
            [[
                'product_variant_id' => 1,
                'unit_id' => 1,
                'unit_quantity' => '5',
                'unit_price' => '1000',
            ]]
        );

        $pr = $prService->create(
            [
                'warehouse_id' => 1,
                'request_date' => '2026-11-01',
            ],
            [[
                'product_variant_id' => 1,
                'unit_id' => 1,
                'unit_quantity' => '5',
            ]]
        );
        $prService->submit($pr);

        // Same user (User 1) CANNOT approve PO
        try {
            $poService->approve($po);
            $this->fail('Expected PurchaseRuleException when creator approves own PO with separate_approver=true.');
        } catch (PurchaseRuleException $e) {
            $this->assertStringContainsString('Pemisahan tugas', $e->getMessage());
        }

        // Same user (User 1) CANNOT approve PR
        try {
            $prService->approve($pr);
            $this->fail('Expected PurchaseRuleException when creator approves own PR with separate_approver=true.');
        } catch (PurchaseRuleException $e) {
            $this->assertStringContainsString('Pemisahan tugas', $e->getMessage());
        }

        // Different user (User 2) CAN approve both PO & PR
        $this->actingAs($this->userA2, 'merchant');
        $this->assertSame(PurchaseOrderStatus::Approved, $poService->approve($po)->status);
        $this->assertSame(PurchaseRequestStatus::Approved, $prService->approve($pr)->status);
    }

    public function test_goods_receipt_void_is_blocked_when_purchase_return_exists(): void
    {
        $this->actingAs($this->userA1, 'merchant');
        $grService = app(GoodsReceiptService::class);
        $retService = app(PurchaseReturnService::class);

        $gr = $grService->create(
            [
                'supplier_id' => 1,
                'warehouse_id' => 1,
                'receipt_date' => '2026-11-02',
            ],
            [[
                'product_variant_id' => 1,
                'unit_id' => 1,
                'unit_quantity' => '10',
                'unit_price' => '1000',
                'tax_rate' => '0',
            ]]
        );
        $gr = $grService->post($gr);
        $grItemId = $gr->items()->firstOrFail()->id;

        // Create Draft Return
        $return = $retService->create(
            [
                'goods_receipt_id' => $gr->id,
                'return_date' => '2026-11-03',
                'settlement_method' => SettlementMethod::InvoiceDeduction->value,
                'reason_code' => ReturnReason::Damaged->value,
            ],
            [[
                'goods_receipt_item_id' => $grItemId,
                'unit_quantity' => '2',
            ]]
        );

        // Attempt to void GR while Draft Return exists -> MUST FAIL
        try {
            $grService->void($gr, 'Coba void saat ada draft retur');
            $this->fail('Expected PurchaseRuleException when voiding GR with active draft return.');
        } catch (PurchaseRuleException $e) {
            $this->assertStringContainsString('retur pembelian aktif', $e->getMessage());
        }

        // Post Return -> Attempt to void GR -> MUST STILL FAIL
        $retService->post($return);
        try {
            $grService->void($gr, 'Coba void saat ada posted retur');
            $this->fail('Expected PurchaseRuleException when voiding GR with posted return.');
        } catch (PurchaseRuleException $e) {
            $this->assertStringContainsString('retur pembelian aktif', $e->getMessage());
        }

        // Void Return first -> Now GR void MUST SUCCEED
        $retService->void($return, 'Batal retur');
        $voidedGr = $grService->void($gr, 'Sekarang aman di-void');
        $this->assertSame(DocumentStatus::Voided, $voidedGr->status);
        $this->assertSame(0.0, (float) DB::table('warehouse_stocks')->where('merchant_id', 1)->value('quantity'));
    }

    public function test_debit_note_payment_cannot_be_voided_directly_but_voids_with_return(): void
    {
        $this->actingAs($this->userA1, 'merchant');
        $grService = app(GoodsReceiptService::class);
        $invService = app(PurchaseInvoiceService::class);
        $retService = app(PurchaseReturnService::class);
        $payService = app(PurchasePaymentService::class);

        $gr = $grService->post($grService->create(
            [
                'supplier_id' => 1,
                'warehouse_id' => 1,
                'receipt_date' => '2026-11-02',
            ],
            [[
                'product_variant_id' => 1,
                'unit_id' => 1,
                'unit_quantity' => '10',
                'unit_price' => '1000',
                'tax_rate' => '0',
            ]]
        ));
        $grItemId = $gr->items()->firstOrFail()->id;

        $invoice = $invService->post($invService->create(
            [
                'supplier_id' => 1,
                'supplier_invoice_number' => 'SUP-DN-001',
                'invoice_date' => '2026-11-02',
            ],
            [$gr->id]
        ));

        $return = $retService->post($retService->create(
            [
                'goods_receipt_id' => $gr->id,
                'return_date' => '2026-11-03',
                'settlement_method' => SettlementMethod::InvoiceDeduction->value,
                'reason_code' => ReturnReason::Damaged->value,
            ],
            [[
                'goods_receipt_item_id' => $grItemId,
                'unit_quantity' => '4',
            ]]
        ));

        $this->assertNotNull($return->purchase_payment_id);
        $this->assertSame('6000.0000', (string) $invoice->fresh()->balance_amount);

        // Direct void of Debit Note payment MUST BE BLOCKED
        try {
            $payService->void($return->purchase_payment_id, 'Void paksa debit note');
            $this->fail('Expected PurchaseRuleException when directly voiding a DebitNote payment.');
        } catch (PurchaseRuleException $e) {
            $this->assertStringContainsString('Debit Note', $e->getMessage());
        }

        // Voiding via PurchaseReturnService::void() MUST SUCCEED and restore invoice balance
        $retService->void($return, 'Retur dibatalkan');
        $this->assertSame('10000.0000', (string) $invoice->fresh()->balance_amount);
        $this->assertSame(PaymentStatus::Unpaid, $invoice->fresh()->payment_status);
    }

    public function test_purchase_return_accurately_handles_discounts_and_tax_inclusive_gr(): void
    {
        $this->actingAs($this->userA1, 'merchant');
        $grService = app(GoodsReceiptService::class);
        $retService = app(PurchaseReturnService::class);

        // GR with is_tax_inclusive = true, 10% item discount, and Rp 500 header discount
        // 10 pcs @ 1110 = 11100 gross -> -10% item disc (1110) = 9990 -> -500 header disc = 9490 net (inclusive of 11% tax)
        $gr = $grService->post($grService->create(
            [
                'supplier_id' => 1,
                'warehouse_id' => 1,
                'receipt_date' => '2026-11-02',
                'is_tax_inclusive' => true,
                'discount_type' => DiscountType::Amount->value,
                'discount_value' => '500',
            ],
            [[
                'product_variant_id' => 1,
                'unit_id' => 1,
                'unit_quantity' => '10',
                'unit_price' => '1110',
                'discount_type' => DiscountType::Percent->value,
                'discount_value' => '10',
                'tax_rate' => '11',
            ]]
        ));

        $this->assertSame('9490.0000', (string) $gr->grand_total);
        $grItem = $gr->items()->firstOrFail();

        // Full return of all 10 pcs MUST equal exact GR grand_total (no double-tax, no ignoring discounts!)
        $fullReturn = $retService->create(
            [
                'goods_receipt_id' => $gr->id,
                'return_date' => '2026-11-03',
                'settlement_method' => SettlementMethod::InvoiceDeduction->value,
                'reason_code' => ReturnReason::WrongItem->value,
            ],
            [[
                'goods_receipt_item_id' => $grItem->id,
                'unit_quantity' => '10',
            ]]
        );

        $this->assertSame((string) $gr->grand_total, (string) $fullReturn->grand_total);
        $this->assertSame((string) $grItem->subtotal, (string) $fullReturn->subtotal);
        $this->assertSame((string) $grItem->tax_amount, (string) $fullReturn->tax_amount);

        // Delete draft and test 50% partial return (5 pcs) -> must be exact half (4745.0000)
        $retService->delete($fullReturn);
        $halfReturn = $retService->create(
            [
                'goods_receipt_id' => $gr->id,
                'return_date' => '2026-11-03',
                'settlement_method' => SettlementMethod::InvoiceDeduction->value,
                'reason_code' => ReturnReason::Damaged->value,
            ],
            [[
                'goods_receipt_item_id' => $grItem->id,
                'unit_quantity' => '5',
            ]]
        );

        $this->assertSame('4745.0000', (string) $halfReturn->grand_total);
    }

    public function test_cross_merchant_isolation_blocks_access_to_other_merchants_documents(): void
    {
        $this->actingAs($this->userA1, 'merchant');
        $poService = app(PurchaseOrderService::class);
        $grService = app(GoodsReceiptService::class);

        $poA = $poService->create(
            ['supplier_id' => 1, 'warehouse_id' => 1, 'order_date' => '2026-11-01'],
            [['product_variant_id' => 1, 'unit_id' => 1, 'unit_quantity' => '5', 'unit_price' => '1000']]
        );
        $grA = $grService->create(
            ['supplier_id' => 1, 'warehouse_id' => 1, 'receipt_date' => '2026-11-01'],
            [['product_variant_id' => 1, 'unit_id' => 1, 'unit_quantity' => '5', 'unit_price' => '1000']]
        );

        // Switch context to Merchant B
        MerchantContext::set($this->merchantB);

        $this->assertThrows(fn () => $poService->find($poA->id), ModelNotFoundException::class);
        $this->assertThrows(fn () => $grService->find($grA->id), ModelNotFoundException::class);
    }

    public function test_module_entitlement_middleware_denies_when_purchase_module_disabled(): void
    {
        $mockEntitlement = $this->createMock(ModuleEntitlementService::class);
        $mockEntitlement->method('isEntitled')->willReturnCallback(
            fn (Merchant $m, string $code) => $m->id === 1 && $code === 'purchase'
        );
        $this->app->instance(ModuleEntitlementService::class, $mockEntitlement);

        $middleware = new CheckModuleAccess();

        // Merchant A (entitled) -> passes with 200
        MerchantContext::set($this->merchantA);
        $okResponse = $middleware->handle(
            Request::create('/api/purchase/orders', 'GET'),
            fn () => response()->json(['ok' => true], 200),
            'purchase'
        );
        $this->assertSame(200, $okResponse->getStatusCode());

        // Merchant B (not entitled) -> denied with 403 MODULE_NOT_ENTITLED
        MerchantContext::set($this->merchantB);
        $deniedResponse = $middleware->handle(
            Request::create('/api/purchase/orders', 'GET'),
            fn () => response()->json(['ok' => true], 200),
            'purchase'
        );
        $this->assertSame(403, $deniedResponse->getStatusCode());
        $this->assertStringContainsString('MODULE_NOT_ENTITLED', $deniedResponse->getContent());
    }

    public function test_pdf_service_renders_valid_pdf_for_all_five_purchase_documents(): void
    {
        $this->actingAs($this->userA1, 'merchant');

        $poService = app(PurchaseOrderService::class);
        $grService = app(GoodsReceiptService::class);
        $invService = app(PurchaseInvoiceService::class);
        $retService = app(PurchaseReturnService::class);
        $payService = app(PurchasePaymentService::class);
        $pdfService = app(PurchasePdfService::class);

        $po = $poService->approve($poService->create(
            ['branch_id' => 1, 'supplier_id' => 1, 'warehouse_id' => 1, 'order_date' => '2026-11-01'],
            [['product_variant_id' => 1, 'unit_id' => 1, 'unit_quantity' => '10', 'unit_price' => '1000', 'tax_rate' => '11']]
        ));
        $poItemId = $po->items()->firstOrFail()->id;

        $gr = $grService->post($grService->create(
            ['branch_id' => 1, 'purchase_order_id' => $po->id, 'supplier_id' => 1, 'warehouse_id' => 1, 'receipt_date' => '2026-11-02', 'delivery_note_number' => 'SJ-001'],
            [['purchase_order_item_id' => $poItemId, 'product_variant_id' => 1, 'unit_id' => 1, 'unit_quantity' => '10', 'unit_price' => '1000', 'tax_rate' => '11']]
        ));
        $grItemId = $gr->items()->firstOrFail()->id;

        $invoice = $invService->post($invService->create(
            ['branch_id' => 1, 'supplier_id' => 1, 'supplier_invoice_number' => 'SUP-PDF-001', 'invoice_date' => '2026-11-03'],
            [$gr->id]
        ));

        $return = $retService->post($retService->create(
            ['goods_receipt_id' => $gr->id, 'return_date' => '2026-11-04', 'settlement_method' => SettlementMethod::InvoiceDeduction->value, 'reason_code' => ReturnReason::Damaged->value],
            [['goods_receipt_item_id' => $grItemId, 'unit_quantity' => '2']]
        ));

        $payment = $payService->create(
            ['supplier_id' => 1, 'payment_date' => '2026-11-05', 'payment_method' => PaymentMethod::Transfer->value, 'reference_number' => 'TRF-PDF-01'],
            [['purchase_invoice_id' => $invoice->id, 'amount' => '2000']]
        );

        foreach ([
            $pdfService->purchaseOrder($po->id),
            $pdfService->goodsReceipt($gr->id),
            $pdfService->purchaseInvoice($invoice->id),
            $pdfService->purchaseReturn($return->id),
            $pdfService->purchasePayment($payment->id),
        ] as [$pdf, $filename]) {
            $response = $pdfService->toResponse($pdf, $filename, download: true);
            $this->assertSame(200, $response->getStatusCode());
            $this->assertStringStartsWith('%PDF-', $response->getContent());
            $this->assertStringContainsString('attachment', (string) $response->headers->get('Content-Disposition'));
            $this->assertStringEndsWith('.pdf', $filename);
        }
    }

    public function test_supplier_catalog_pricing_precedence_and_auto_update_on_gr_post(): void
    {
        $this->actingAs($this->userA1, 'merchant');
        $catalogService = app(SupplierCatalogService::class);
        $grService = app(GoodsReceiptService::class);

        // 1. Register product 1 in Supplier 1 catalog (no contract price yet, MOQ 5, lead time 3 days)
        $entry = $catalogService->upsert(1, [
            'product_id' => 1,
            'supplier_sku' => 'SUP-SKU-001',
            'min_order_qty' => '5',
            'lead_time_days' => 3,
            'is_preferred' => true,
        ]);
        $this->assertSame('SUP-SKU-001', $entry->supplier_sku);
        $this->assertSame(3, (int) $entry->lead_time_days);

        // Without contract/last_purchase, searchProductUnits falls back to master_cost (1000)
        $options1 = $grService->searchProductUnits('SKU-1', 1);
        $this->assertSame('master_cost', $options1[0]['units'][0]['price_source']);
        $this->assertSame(1000.0, (float) $options1[0]['units'][0]['suggested_unit_price']);

        // 2. Post GR at unit_price = 1250 -> last_purchase_price auto-updates to 1250
        $grService->post($grService->create(
            ['supplier_id' => 1, 'warehouse_id' => 1, 'receipt_date' => '2026-11-10'],
            [['product_variant_id' => 1, 'unit_id' => 1, 'unit_quantity' => '10', 'unit_price' => '1250', 'tax_rate' => '0']]
        ));

        $options2 = $grService->searchProductUnits('SKU-1', 1);
        $this->assertSame('last_purchase', $options2[0]['units'][0]['price_source']);
        $this->assertSame(1250.0, (float) $options2[0]['units'][0]['suggested_unit_price']);
        $this->assertSame(1250.0, (float) $options2[0]['supplier_catalog']['last_purchase_price']);

        // 3. Set contract_price = 1150 -> contract_price takes precedence over last_purchase_price
        $catalogService->upsert(1, [
            'product_id' => 1,
            'supplier_sku' => 'SUP-SKU-001',
            'contract_price' => '1150',
            'min_order_qty' => '5',
            'lead_time_days' => 3,
            'is_preferred' => true,
        ]);

        $options3 = $grService->searchProductUnits('SKU-1', 1);
        $this->assertSame('contract', $options3[0]['units'][0]['price_source']);
        $this->assertSame(1150.0, (float) $options3[0]['units'][0]['suggested_unit_price']);
    }

    public function test_low_stock_suggestions_respects_on_order_po_and_supplier_moq_and_price(): void
    {
        $this->actingAs($this->userA1, 'merchant');
        $prService = app(PurchaseRequestService::class);
        $poService = app(PurchaseOrderService::class);
        $catalogService = app(SupplierCatalogService::class);

        // Threshold: min = 10, max = 25; current stock = 4
        DB::table('warehouse_stocks')->insert([
            'merchant_id' => 1,
            'warehouse_id' => 1,
            'product_variant_id' => 1,
            'quantity' => 4,
            'avg_cost' => 1000,
        ]);
        DB::table('warehouse_stock_thresholds')->insert([
            'merchant_id' => 1,
            'warehouse_id' => 1,
            'product_variant_id' => 1,
            'min_quantity' => 10,
            'max_quantity' => 25,
            'is_active' => true,
        ]);

        // Preferred supplier with contract price 1200 and MOQ 30 (> target 21)
        $catalogService->upsert(1, [
            'product_id' => 1,
            'contract_price' => '1200',
            'min_order_qty' => '30',
            'is_preferred' => true,
        ]);

        // Case 1: No open PO -> effective_stock = 4 < 10 -> suggested_qty = max(25-4, 30) = 30
        $suggestions = $prService->getLowStockSuggestions(1);
        $this->assertCount(1, $suggestions);
        $this->assertSame(4.0, (float) $suggestions[0]['on_hand_stock']);
        $this->assertSame(0.0, (float) $suggestions[0]['on_order_stock']);
        $this->assertSame(30.0, (float) $suggestions[0]['suggested_quantity']);
        $this->assertSame(1, $suggestions[0]['suggested_supplier_id']);
        $this->assertSame(1200.0, (float) $suggestions[0]['estimated_unit_price']);

        // Case 2: Approved open PO for 8 pcs -> effective_stock = 4 + 8 = 12 >= 10 -> no longer suggested!
        $poService->approve($poService->create(
            ['supplier_id' => 1, 'warehouse_id' => 1, 'order_date' => '2026-11-12'],
            [['product_variant_id' => 1, 'unit_id' => 1, 'unit_quantity' => '8', 'unit_price' => '1200']]
        ));

        $afterOpenPo = $prService->getLowStockSuggestions(1);
        $this->assertCount(0, $afterOpenPo);
    }

    public function test_ap_aging_buckets_and_supplier_statement_running_balance(): void
    {
        $this->actingAs($this->userA1, 'merchant');
        $agingService = app(PurchaseApAgingService::class);
        $asOf = '2026-11-28';

        // Insert 5 posted invoices across all 5 aging buckets relative to 2026-11-28:
        // 1. current (due 2026-12-05): 1000
        // 2. 1-30 days (due 2026-11-10 -> 18 days): 2000
        // 3. 31-60 days (due 2026-10-15 -> 44 days): 3000
        // 4. 61-90 days (due 2026-09-15 -> 74 days): 4000
        // 5. >90 days (due 2026-08-01 -> 119 days): 5000 (paid 1500 -> balance 3500)
        $rows = [
            ['PI-AG-1', 'SUP-AG-1', '2026-11-20', '2026-12-05', 1000, 0, 'unpaid'],
            ['PI-AG-2', 'SUP-AG-2', '2026-10-25', '2026-11-10', 2000, 0, 'unpaid'],
            ['PI-AG-3', 'SUP-AG-3', '2026-10-01', '2026-10-15', 3000, 0, 'unpaid'],
            ['PI-AG-4', 'SUP-AG-4', '2026-09-01', '2026-09-15', 4000, 0, 'unpaid'],
            ['PI-AG-5', 'SUP-AG-5', '2026-07-15', '2026-08-01', 5000, 1500, 'partial'],
        ];
        foreach ($rows as [$doc, $supNo, $invDate, $dueDate, $total, $paid, $payStatus]) {
            DB::table('purchase_invoices')->insert([
                'merchant_id' => 1,
                'supplier_id' => 1,
                'document_number' => $doc,
                'supplier_invoice_number' => $supNo,
                'invoice_date' => $invDate,
                'due_date' => $dueDate,
                'status' => 'posted',
                'items_subtotal' => $total,
                'grand_total' => $total,
                'paid_amount' => $paid,
                'payment_status' => $payStatus,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        // Corresponding posted payment of 1500 on 2026-08-10 for supplier statement
        DB::table('purchase_payments')->insert([
            'merchant_id' => 1,
            'document_number' => 'PAY-AG-1',
            'supplier_id' => 1,
            'payment_date' => '2026-08-10',
            'payment_method' => 'transfer',
            'amount' => 1500,
            'status' => 'posted',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $summary = $agingService->summary(asOfDate: $asOf);
        $this->assertSame('1000.0000', $summary['totals']['current']);
        $this->assertSame('2000.0000', $summary['totals']['days_1_30']);
        $this->assertSame('3000.0000', $summary['totals']['days_31_60']);
        $this->assertSame('4000.0000', $summary['totals']['days_61_90']);
        $this->assertSame('3500.0000', $summary['totals']['over_90']);
        $this->assertSame('12500.0000', $summary['totals']['overdue_total']);
        $this->assertSame('13500.0000', $summary['totals']['total_payable']);
        $this->assertSame(5, $summary['totals']['invoice_count']);

        $statement = $agingService->supplierStatement(1);
        $this->assertSame('15000.0000', $statement['total_invoiced']);
        $this->assertSame('1500.0000', $statement['total_paid']);
        $this->assertSame('13500.0000', $statement['closing_balance']);
        $this->assertCount(6, $statement['entries']);
        $this->assertSame('13500.0000', $statement['entries'][5]['running_balance']);
    }

    public function test_supplier_credit_balance_from_return_and_down_payment_and_payment_usage(): void
    {
        $this->actingAs($this->userA1, 'merchant');
        $grService = app(GoodsReceiptService::class);
        $invService = app(PurchaseInvoiceService::class);
        $retService = app(PurchaseReturnService::class);
        $payService = app(PurchasePaymentService::class);
        $creditService = app(SupplierCreditService::class);

        // 1. Post GR (10 pcs @ 1000 = 10000) & Invoice
        $gr = $grService->post($grService->create(
            ['supplier_id' => 1, 'warehouse_id' => 1, 'receipt_date' => '2026-11-10'],
            [['product_variant_id' => 1, 'unit_id' => 1, 'unit_quantity' => '10', 'unit_price' => '1000', 'tax_rate' => '0']]
        ));
        $grItemId = $gr->items()->firstOrFail()->id;

        $invoice = $invService->post($invService->create(
            ['supplier_id' => 1, 'supplier_invoice_number' => 'SUP-CR-001', 'invoice_date' => '2026-11-10'],
            [$gr->id]
        ));

        // 2. Post Return (3 pcs = 3000) with settlement_method = credit_balance -> balance = 3000
        $return = $retService->post($retService->create(
            [
                'goods_receipt_id' => $gr->id,
                'return_date' => '2026-11-11',
                'settlement_method' => SettlementMethod::CreditBalance->value,
                'reason_code' => ReturnReason::Damaged->value,
            ],
            [['goods_receipt_item_id' => $grItemId, 'unit_quantity' => '3']]
        ));
        $this->assertSame('3000.0000', $creditService->getBalance(1));

        // 3. Record Down Payment 2000 -> balance = 5000
        $creditService->recordDownPayment(1, [
            'payment_date' => '2026-11-12',
            'payment_method' => 'transfer',
            'amount' => '2000',
            'reference_number' => 'DP-001',
        ]);
        $this->assertSame('5000.0000', $creditService->getBalance(1));

        // 4. Pay Invoice using SupplierCredit = 4000 -> balance = 1000, invoice balance = 6000
        $creditPayment = $payService->create(
            [
                'supplier_id' => 1,
                'payment_date' => '2026-11-13',
                'payment_method' => PaymentMethod::SupplierCredit->value,
            ],
            [['purchase_invoice_id' => $invoice->id, 'amount' => '4000']]
        );
        $this->assertSame('1000.0000', $creditService->getBalance(1));
        $this->assertSame('6000.0000', (string) $invoice->fresh()->balance_amount);

        // 5. Attempting to void the 3000 return while only 1000 credit remains MUST BE BLOCKED
        try {
            $retService->void($return, 'Coba void saat saldo sudah terpakai');
            $this->fail('Expected PurchaseRuleException when voiding credit_balance return whose credit was spent.');
        } catch (PurchaseRuleException $e) {
            $this->assertStringContainsString('Saldo kredit/deposit supplier tidak mencukupi', $e->getMessage());
        }

        // 6. Void the SupplierCredit payment -> balance restored to 5000 -> now voiding Return SUCCEEDS (balance = 2000)
        $payService->void($creditPayment->id, 'Batal pakai saldo');
        $this->assertSame('5000.0000', $creditService->getBalance(1));

        $retService->void($return, 'Sekarang aman di-void');
        $this->assertSame('2000.0000', $creditService->getBalance(1));
    }

    public function test_purchase_attachments_upload_download_delete_and_cross_merchant_isolation(): void
    {
        Storage::fake('local');
        $this->actingAs($this->userA1, 'merchant');

        $grService = app(GoodsReceiptService::class);
        $attachService = app(PurchaseAttachmentService::class);

        $gr = $grService->create(
            ['supplier_id' => 1, 'warehouse_id' => 1, 'receipt_date' => '2026-11-15'],
            [['product_variant_id' => 1, 'unit_id' => 1, 'unit_quantity' => '5', 'unit_price' => '1000']]
        );

        $file = UploadedFile::fake()->create('surat-jalan.pdf', 120, 'application/pdf');
        $uploaded = $attachService->upload('goods_receipt', $gr->id, $file, 'Surat Jalan Supplier');

        $this->assertSame('Surat Jalan Supplier', $uploaded->label);
        $this->assertSame('surat-jalan.pdf', $uploaded->original_name);

        $listed = $attachService->list('goods_receipt', $gr->id);
        $this->assertCount(1, $listed);

        $storedPath = (string) DB::table('purchase_attachments')->where('id', $uploaded->id)->value('path');
        Storage::disk('local')->assertExists($storedPath);

        // Merchant A can download
        $download = $attachService->download((int) $uploaded->id);
        $this->assertSame(200, $download->getStatusCode());

        // Merchant B CANNOT list, download, or delete Merchant A's attachment
        MerchantContext::set($this->merchantB);
        $this->assertThrows(fn () => $attachService->list('goods_receipt', $gr->id), \Symfony\Component\HttpKernel\Exception\NotFoundHttpException::class);
        $this->assertThrows(fn () => $attachService->download((int) $uploaded->id), \Symfony\Component\HttpKernel\Exception\NotFoundHttpException::class);
        $this->assertThrows(fn () => $attachService->delete((int) $uploaded->id), \Symfony\Component\HttpKernel\Exception\NotFoundHttpException::class);

        // Switch back to Merchant A and delete -> removes both DB row & file
        MerchantContext::set($this->merchantA);
        $attachService->delete((int) $uploaded->id);
        Storage::disk('local')->assertMissing($storedPath);
        $this->assertCount(0, $attachService->list('goods_receipt', $gr->id));
    }

    public function test_three_way_matching_price_variance_and_tolerance_blocking(): void
    {
        $this->actingAs($this->userA1, 'merchant');
        $grService = app(GoodsReceiptService::class);
        $invService = app(PurchaseInvoiceService::class);

        // Configure tolerance = 5%, block on exceeded = true
        DB::table('merchants')->where('id', 1)->update([
            'metadata' => json_encode([
                'purchase' => [
                    'price_variance_tolerance_percent' => '5',
                    'block_invoice_on_variance_exceeded' => true,
                ],
            ]),
        ]);
        $this->merchantA = Merchant::query()->findOrFail(1);
        MerchantContext::set($this->merchantA);

        // 1. GR 10 pcs @ 1000 = 10000 (0% tax)
        $gr1 = $grService->post($grService->create(
            ['supplier_id' => 1, 'warehouse_id' => 1, 'receipt_date' => '2026-11-16'],
            [['product_variant_id' => 1, 'unit_id' => 1, 'unit_quantity' => '10', 'unit_price' => '1000', 'tax_rate' => '0']]
        ));
        $gr1ItemId = $gr1->items()->firstOrFail()->id;

        // 2. Invoice with +3% price override (1030) -> variance = +300 (within 5% tolerance) -> post SUCCEEDS
        $invOk = $invService->create(
            [
                'supplier_id' => 1,
                'supplier_invoice_number' => 'SUP-3WM-OK',
                'invoice_date' => '2026-11-16',
                'item_price_overrides' => [
                    ['goods_receipt_item_id' => $gr1ItemId, 'unit_price' => '1030'],
                ],
            ],
            [$gr1->id]
        );
        $this->assertSame('variance_within_tolerance', $invOk->matching_status);
        $this->assertSame('300.0000', (string) $invOk->price_variance_total);
        $this->assertSame('10300.0000', (string) $invOk->grand_total);
        $this->assertSame(DocumentStatus::Posted, $invService->post($invOk)->status);

        // 3. Second GR 10 pcs @ 1000, invoice override +10% (1100) -> variance_exceeded -> post BLOCKED
        $gr2 = $grService->post($grService->create(
            ['supplier_id' => 1, 'warehouse_id' => 1, 'receipt_date' => '2026-11-17'],
            [['product_variant_id' => 1, 'unit_id' => 1, 'unit_quantity' => '10', 'unit_price' => '1000', 'tax_rate' => '0']]
        ));
        $gr2ItemId = $gr2->items()->firstOrFail()->id;

        $invBlocked = $invService->create(
            [
                'supplier_id' => 1,
                'supplier_invoice_number' => 'SUP-3WM-FAIL',
                'invoice_date' => '2026-11-17',
                'item_price_overrides' => [
                    ['goods_receipt_item_id' => $gr2ItemId, 'unit_price' => '1100'],
                ],
            ],
            [$gr2->id]
        );
        $this->assertSame('variance_exceeded', $invBlocked->matching_status);
        $this->assertSame('1000.0000', (string) $invBlocked->price_variance_total);

        $this->assertThrows(
            fn () => $invService->post($invBlocked),
            PurchaseRuleException::class
        );
    }

    public function test_goods_receipt_landed_cost_updates_moving_average_hpp_and_reverts_on_void(): void
    {
        $this->actingAs($this->userA1, 'merchant');
        $grService = app(GoodsReceiptService::class);

        // GR 10 pcs @ 1000 + Landed Cost Rp 2000 (ongkir) -> cost_amount = 12000, unit_cost = 1200, supplier grand_total = 10000
        $gr = $grService->post($grService->create(
            [
                'supplier_id' => 1,
                'warehouse_id' => 1,
                'receipt_date' => '2026-11-18',
                'landed_cost_amount' => '2000',
                'landed_cost_allocation_method' => 'value',
                'landed_cost_notes' => 'Ongkir ekspedisi kargo',
            ],
            [[
                'product_variant_id' => 1,
                'unit_id' => 1,
                'unit_quantity' => '10',
                'unit_price' => '1000',
                'tax_rate' => '0',
            ]]
        ));

        $this->assertSame('10000.0000', (string) $gr->grand_total);
        $this->assertSame('2000.0000', (string) $gr->landed_cost_amount);
        $item = $gr->items()->firstOrFail();
        $this->assertSame('2000.0000', (string) $item->allocated_landed_cost);
        $this->assertSame('1200.0000', (string) $item->unit_cost);

        // Moving average HPP in warehouse_stocks MUST be 1200.0000
        $this->assertSame(1200.0, (float) DB::table('warehouse_stocks')->where('merchant_id', 1)->value('avg_cost'));

        // Voiding GR cleanly reverts stock & avg_cost back to 0
        $grService->void($gr, 'Batal penerimaan');
        $this->assertSame(0.0, (float) DB::table('warehouse_stocks')->where('merchant_id', 1)->value('quantity'));
        $this->assertSame(0.0, (float) DB::table('warehouse_stocks')->where('merchant_id', 1)->value('avg_cost'));
    }

    public function test_purchase_invoice_nsfp_and_withholding_tax_pph23(): void
    {
        $this->actingAs($this->userA1, 'merchant');
        $grService = app(GoodsReceiptService::class);
        $invService = app(PurchaseInvoiceService::class);

        // GR 10 pcs @ 1000 + PPN 11% -> DPP = 10000, PPN = 1100, GR Total = 11100
        $gr = $grService->post($grService->create(
            ['supplier_id' => 1, 'warehouse_id' => 1, 'receipt_date' => '2026-11-19'],
            [['product_variant_id' => 1, 'unit_id' => 1, 'unit_quantity' => '10', 'unit_price' => '1000', 'tax_rate' => '11']]
        ));

        // Invoice with NSFP + PPh 23 (2% of DPP 10000 = 200) -> net payable = 11100 - 200 = 10900
        $invoice = $invService->post($invService->create(
            [
                'supplier_id' => 1,
                'supplier_invoice_number' => 'SUP-PPH-001',
                'tax_invoice_number' => '010.001-26.12345678',
                'tax_invoice_date' => '2026-11-19',
                'withholding_tax_type' => 'pph_23',
                'withholding_tax_rate' => '2',
                'invoice_date' => '2026-11-19',
            ],
            [$gr->id]
        ));

        $invoice->refresh();
        $this->assertSame('010.001-26.12345678', $invoice->tax_invoice_number);
        $this->assertSame('pph_23', $invoice->withholding_tax_type);
        $this->assertSame('2.00', (string) $invoice->withholding_tax_rate);
        $this->assertSame('200.0000', (string) $invoice->withholding_tax_amount);
        $this->assertSame('10900.0000', (string) $invoice->grand_total);
        $this->assertSame('10900.0000', (string) $invoice->balance_amount);
    }

    public function test_purchase_settings_resolver_and_update_persists_to_merchant_metadata(): void
    {
        $this->actingAs($this->userA1, 'merchant');
        $controller = app(\Modules\Purchase\Http\Controllers\PurchaseSettingsController::class);

        $before = $controller->show()->getData(true);
        $this->assertFalse($before['data']['separate_approver']);
        $this->assertSame(5, (int) $before['data']['price_variance_tolerance_percent']);

        $request = \Modules\Purchase\Http\Requests\UpdatePurchaseSettingsRequest::create('/api/purchase/settings', 'PUT', [
            'default_tax_rate' => 12,
            'tax_in_cost' => true,
            'prices_include_tax' => true,
            'request_enabled' => true,
            'separate_approver' => true,
            'require_po' => true,
            'price_variance_tolerance_percent' => 3.5,
            'block_invoice_on_variance_exceeded' => true,
            'print' => [
                'paper_size' => 'a5',
                'orientation' => 'landscape',
                'company_name' => 'PT Jeevan Enterprise',
                'tax_number' => '01.234.567.8-901.000',
            ],
        ]);
        $request->setContainer($this->app)->validateResolved();

        $after = $controller->update($request)->getData(true);
        $this->assertTrue($after['data']['separate_approver']);
        $this->assertTrue($after['data']['require_po']);
        $this->assertSame(3.5, (float) $after['data']['price_variance_tolerance_percent']);
        $this->assertSame('a5', $after['data']['print']['paper_size']);
        $this->assertSame('PT Jeevan Enterprise', $after['data']['print']['company_name']);
    }

    public function test_purchase_analytics_vendor_scorecard_otif_lead_time_and_return_rate(): void
    {
        $this->actingAs($this->userA1, 'merchant');
        $poService = app(PurchaseOrderService::class);
        $grService = app(GoodsReceiptService::class);
        $invService = app(PurchaseInvoiceService::class);
        $retService = app(PurchaseReturnService::class);
        $analytics = app(\Modules\Purchase\Services\PurchaseAnalyticsService::class);

        // PO ordered 2026-11-01, expected 2026-11-05
        $po = $poService->approve($poService->create(
            [
                'supplier_id' => 1,
                'warehouse_id' => 1,
                'order_date' => '2026-11-01',
                'expected_date' => '2026-11-05',
            ],
            [['product_variant_id' => 1, 'unit_id' => 1, 'unit_quantity' => '10', 'unit_price' => '1000', 'tax_rate' => '0']]
        ));
        $poItemId = $po->items()->firstOrFail()->id;

        // GR received 2026-11-04 (on-time! lead time = 3 days)
        $gr = $grService->post($grService->create(
            [
                'purchase_order_id' => $po->id,
                'supplier_id' => 1,
                'warehouse_id' => 1,
                'receipt_date' => '2026-11-04',
            ],
            [['purchase_order_item_id' => $poItemId, 'product_variant_id' => 1, 'unit_id' => 1, 'unit_quantity' => '10', 'unit_price' => '1000', 'tax_rate' => '0']]
        ));
        $grItemId = $gr->items()->firstOrFail()->id;

        // Invoice 10000
        $invService->post($invService->create(
            ['supplier_id' => 1, 'supplier_invoice_number' => 'SUP-ANA-001', 'invoice_date' => '2026-11-04'],
            [$gr->id]
        ));

        // Return 1 pcs (1000 = 10% return rate)
        $retService->post($retService->create(
            [
                'goods_receipt_id' => $gr->id,
                'return_date' => '2026-11-05',
                'settlement_method' => SettlementMethod::InvoiceDeduction->value,
                'reason_code' => ReturnReason::Damaged->value,
            ],
            [['goods_receipt_item_id' => $grItemId, 'unit_quantity' => '1']]
        ));

        $data = $analytics->overview('2026-11-01', '2026-11-30');
        $this->assertSame('10000.0000', $data['kpis']['total_spend']);
        $this->assertSame('1000.0000', $data['kpis']['total_returns']);
        $this->assertSame(10.0, $data['kpis']['return_rate_percent']);

        $this->assertCount(1, $data['vendors']);
        $vendor = $data['vendors'][0];
        $this->assertSame(100.0, $vendor['on_time_delivery_rate']);
        $this->assertSame(3.0, $vendor['avg_lead_time_days']);
        $this->assertSame(10.0, $vendor['return_rate_percent']);
        $this->assertSame('A', $vendor['grade']);

        $this->assertCount(1, $data['top_products']);
        $this->assertSame('10000.0000', $data['top_products'][0]['total_spend']);
    }

    public function test_multi_level_approval_matrix_for_po_and_pr_with_revision_and_rejection(): void
    {
        $this->actingAs($this->userA1, 'merchant');
        $approvals = app(\Modules\Purchase\Services\PurchaseApprovalService::class);
        $poService = app(PurchaseOrderService::class);
        $prService = app(PurchaseRequestService::class);

        // Aktifkan PR di metadata merchant
        $this->merchantA->update([
            'metadata' => [
                'inventory' => ['allow_negative_stock' => false],
                'purchase' => ['request_enabled' => true, 'separate_approver' => false],
            ],
        ]);
        MerchantContext::set($this->merchantA->fresh());

        // Buat 2 aturan PO:
        // Level 1: semua nominal (min/max opsional = null) -> userA1
        // Level 2: nominal >= 5.000.000 (max = null) -> userA2
        $approvals->createRule([
            'document_type' => \Modules\Purchase\Models\PurchaseApprovalRule::DOC_PURCHASE_ORDER,
            'level' => 1,
            'name' => 'Approval Supervisor',
            'min_amount' => null,
            'max_amount' => null,
            'user_id' => $this->userA1->id,
            'is_active' => true,
        ]);
        $approvals->createRule([
            'document_type' => \Modules\Purchase\Models\PurchaseApprovalRule::DOC_PURCHASE_ORDER,
            'level' => 2,
            'name' => 'Approval Manager',
            'min_amount' => 5000000,
            'max_amount' => null,
            'user_id' => $this->userA2->id,
            'is_active' => true,
        ]);

        // PO bernilai 6.000.000 -> kena 2 level (Lv.1 & Lv.2)
        $po = $poService->create(
            ['supplier_id' => 1, 'warehouse_id' => 1, 'order_date' => '2026-11-10'],
            [['product_variant_id' => 1, 'unit_id' => 1, 'unit_quantity' => '6000', 'unit_price' => '1000', 'tax_rate' => '0']]
        );
        $po = $poService->submit($po);
        $this->assertSame(\Modules\Purchase\Enums\PurchaseOrderStatus::PendingApproval, $po->status);

        // Lv.1 disetujui oleh userA1 -> tetap PendingApproval (menunggu Lv.2)
        $po = $poService->approve($po, 'OK dari supervisor');
        $this->assertSame(\Modules\Purchase\Enums\PurchaseOrderStatus::PendingApproval, $po->status);

        // userA1 mencoba approve Lv.2 (padahal Lv.2 milik userA2) -> DITOLAK
        try {
            $poService->approve($po);
            $this->fail('User bukan approver Level 2 tidak boleh menyetujui.');
        } catch (PurchaseRuleException $e) {
            $this->assertStringContainsString('Level 2', $e->getMessage());
        }

        // userA2 meminta revisi -> status menjadi RevisionRequested & dapat diedit
        $this->actingAs($this->userA2, 'merchant');
        $po = $poService->requestRevision($po, 'Kurangi qty jadi 4000 agar di bawah 5 juta');
        $this->assertSame(\Modules\Purchase\Enums\PurchaseOrderStatus::RevisionRequested, $po->status);
        $this->assertSame('Kurangi qty jadi 4000 agar di bawah 5 juta', $po->revision_notes);

        // userA1 merevisi PO menjadi 4.000.000 (sekarang hanya kena Lv.1!) lalu ajukan ulang
        $this->actingAs($this->userA1, 'merchant');
        $po = $poService->update(
            $po,
            ['supplier_id' => 1, 'warehouse_id' => 1, 'order_date' => '2026-11-10'],
            [['product_variant_id' => 1, 'unit_id' => 1, 'unit_quantity' => '4000', 'unit_price' => '1000', 'tax_rate' => '0']]
        );
        $po = $poService->submit($po);
        $this->assertSame(\Modules\Purchase\Enums\PurchaseOrderStatus::PendingApproval, $po->status);
        $po = $poService->approve($po, 'Revisi sudah sesuai');
        $this->assertSame(\Modules\Purchase\Enums\PurchaseOrderStatus::Approved, $po->status);

        // Cek riwayat cycle 1 & cycle 2 tersimpan
        $summary = $approvals->getDocumentApprovalSummary('purchase_order', $po->id);
        $this->assertCount(3, $summary['approval_steps']); // 2 step cycle 1 + 1 step cycle 2

        // Uji Rejection PO -> status final Rejected
        $po2 = $poService->submit($poService->create(
            ['supplier_id' => 1, 'warehouse_id' => 1, 'order_date' => '2026-11-11'],
            [['product_variant_id' => 1, 'unit_id' => 1, 'unit_quantity' => '100', 'unit_price' => '1000', 'tax_rate' => '0']]
        ));
        $po2 = $poService->reject($po2, 'Budget ditangguhkan');
        $this->assertSame(\Modules\Purchase\Enums\PurchaseOrderStatus::Rejected, $po2->status);
        $this->assertSame('Budget ditangguhkan', $po2->reject_reason);

        // Uji PR dengan 1 rule + Request Revision -> edit -> submit ulang -> approve
        $approvals->createRule([
            'document_type' => \Modules\Purchase\Models\PurchaseApprovalRule::DOC_PURCHASE_REQUEST,
            'level' => 1,
            'name' => 'Approval PR Manager',
            'min_amount' => null,
            'max_amount' => null,
            'user_id' => $this->userA2->id,
            'is_active' => true,
        ]);

        $pr = $prService->create(
            ['warehouse_id' => 1, 'request_date' => '2026-11-12'],
            [['product_variant_id' => 1, 'unit_id' => 1, 'unit_quantity' => '5', 'estimated_unit_price' => '1000']]
        );
        $pr = $prService->submit($pr);
        $this->assertSame(\Modules\ExtPurchaseRequest\Enums\PurchaseRequestStatus::Submitted, $pr->status);

        $this->actingAs($this->userA2, 'merchant');
        $pr = $prService->requestRevision($pr, 'Lengkapi estimasi kebutuhan');
        $this->assertSame(\Modules\ExtPurchaseRequest\Enums\PurchaseRequestStatus::RevisionRequested, $pr->status);

        $this->actingAs($this->userA1, 'merchant');
        $pr = $prService->update(
            $pr,
            ['warehouse_id' => 1, 'request_date' => '2026-11-12', 'notes' => 'Sudah dilengkapi'],
            [['product_variant_id' => 1, 'unit_id' => 1, 'unit_quantity' => '8', 'estimated_unit_price' => '1000']]
        );
        $pr = $prService->submit($pr);

        $this->actingAs($this->userA2, 'merchant');
        $pr = $prService->approve($pr, 'Disetujui');
        $this->assertSame(\Modules\ExtPurchaseRequest\Enums\PurchaseRequestStatus::Approved, $pr->status);
    }

    public function test_goods_receipt_multi_expiry_split_batch_fefo_deduction_and_monitoring(): void
    {
        $this->actingAs($this->userA1, 'merchant');
        $grService = app(GoodsReceiptService::class);
        $stockService = app(\Modules\Inventory\Services\StockService::class);
        $batchService = app(\Modules\Inventory\Services\StockBatchService::class);

        // Aktifkan track_expiry pada Produk 1 -> GR tanpa expiry harus ditolak saat Post
        DB::table('products')->where('id', 1)->update(['track_expiry' => true]);
        $grNoExpiry = $grService->create(
            ['supplier_id' => 1, 'warehouse_id' => 1, 'receipt_date' => '2026-11-28'],
            [['product_variant_id' => 1, 'unit_id' => 1, 'unit_quantity' => '10', 'unit_price' => '1000', 'tax_rate' => '0']]
        );
        try {
            $grService->post($grNoExpiry);
            $this->fail('Produk dengan track_expiry = true wajib ditolak bila tanpa batch/expiry.');
        } catch (PurchaseRuleException $e) {
            $this->assertStringContainsString('kedaluwarsa', $e->getMessage());
        }

        // Validasi qty batch mismatch (6 + 3 != 10)
        try {
            $grService->create(
                ['supplier_id' => 1, 'warehouse_id' => 1, 'receipt_date' => '2026-11-28'],
                [[
                    'product_variant_id' => 1,
                    'unit_id' => 1,
                    'unit_quantity' => '10',
                    'unit_price' => '1000',
                    'tax_rate' => '0',
                    'batches' => [
                        ['batch_number' => 'LOT-A', 'expiry_date' => '2027-01-15', 'unit_quantity' => '6'],
                        ['batch_number' => 'LOT-B', 'expiry_date' => '2027-06-20', 'unit_quantity' => '3'],
                    ],
                ]]
            );
            $this->fail('Total qty batch yang tidak sama dengan qty diterima wajib ditolak.');
        } catch (PurchaseRuleException $e) {
            $this->assertStringContainsString('Total kuantitas batch', $e->getMessage());
        }

        // 1 item GR di-split ke 2 expiry berbeda (6 pcs Exp dekat + 4 pcs Exp jauh, batch ke-2 auto-generate)
        $expNear = now()->addDays(15)->toDateString();
        $expFar = now()->addDays(120)->toDateString();

        $gr = $grService->post($grService->create(
            ['supplier_id' => 1, 'warehouse_id' => 1, 'receipt_date' => '2026-11-28'],
            [[
                'product_variant_id' => 1,
                'unit_id' => 1,
                'unit_quantity' => '10',
                'unit_price' => '1000',
                'tax_rate' => '0',
                'batches' => [
                    ['batch_number' => 'LOT-NEAR', 'expiry_date' => $expNear, 'unit_quantity' => '6'],
                    ['batch_number' => '', 'expiry_date' => $expFar, 'unit_quantity' => '4'],
                ],
            ]]
        ));

        $itemBatches = $gr->items()->firstOrFail()->batches()->orderBy('id')->get();
        $this->assertCount(2, $itemBatches);
        $this->assertSame('LOT-NEAR', $itemBatches[0]->batch_number);
        $this->assertStringContainsString('-L1-B2', $itemBatches[1]->batch_number);

        // Cek monitoring sebelum pemotongan: 1 kritis (<= 30 hari) + 1 aman (> 90 hari)
        $monBefore = $batchService->monitoring();
        $this->assertSame(1, $monBefore['summary']['expiring_30_count']);
        $this->assertSame(1, $monBefore['summary']['safe_count']);

        // Simulasikan pengeluaran stok 8 pcs (misal penjualan POS) -> FEFO harus habiskan 6 pcs expNear dulu, lalu 2 pcs expFar!
        DB::transaction(function () use ($stockService) {
            $stockService->recordMutation(
                warehouseId: 1,
                productVariantId: 1,
                baseQuantity: -8,
                mutationType: 'sale',
                referenceType: 'sale',
                referenceId: 99,
            );
        });

        $nearBatch = \Modules\Inventory\Models\StockBatch::query()->whereDate('expiry_date', $expNear)->firstOrFail();
        $farBatch = \Modules\Inventory\Models\StockBatch::query()->whereDate('expiry_date', $expFar)->firstOrFail();
        $this->assertSame('0.0000', (string) $nearBatch->qty_remaining);
        $this->assertSame('2.0000', (string) $farBatch->qty_remaining);

        // Void GR harus diblokir karena batch sudah terpakai/terjual
        try {
            $grService->void($gr, 'Coba void setelah terjual');
            $this->fail('Void GR wajib diblokir saat batch sudah terpakai.');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertStringContainsString('tidak mencukupi', $e->getMessage());
        }
    }

    public function test_cash_refund_purchase_return_and_non_stock_expense_bill_flow(): void
    {
        $this->actingAs($this->userA1, 'merchant');
        $grService = app(GoodsReceiptService::class);
        $retService = app(PurchaseReturnService::class);
        $invService = app(PurchaseInvoiceService::class);
        $payService = app(PurchasePaymentService::class);

        // 1. Uji Retur Pembelian dengan cash_refund (GAP-PURCHASE-02 Fase 1)
        $gr = $grService->post($grService->create(
            ['supplier_id' => 1, 'warehouse_id' => 1, 'receipt_date' => '2026-11-28'],
            [['product_variant_id' => 1, 'unit_id' => 1, 'unit_quantity' => '10', 'unit_price' => '1000', 'tax_rate' => '0']]
        ));
        $grItemId = $gr->items()->firstOrFail()->id;

        $ret = $retService->create(
            [
                'goods_receipt_id' => $gr->id,
                'return_date' => '2026-11-28',
                'settlement_method' => SettlementMethod::CashRefund->value,
                'refund_method' => 'transfer',
                'refund_account_name' => 'BCA Operasional',
                'refund_reference_number' => 'TRF-REF-001',
                'refund_received_at' => '2026-11-28',
                'reason_code' => ReturnReason::Damaged->value,
            ],
            [['goods_receipt_item_id' => $grItemId, 'unit_quantity' => '2']]
        );
        $ret = $retService->post($ret);
        $this->assertSame('2000.0000', (string) $ret->refund_amount);
        $this->assertSame('transfer', $ret->refund_method);
        $this->assertSame('BCA Operasional', $ret->refund_account_name);

        $retVoided = $retService->void($ret, 'Salah input');
        $this->assertNull($retVoided->refund_amount);

        // 2. Uji Non-Stock / Expense Bill tanpa GR + PPh 23 + Pembayaran Penuh
        $expenseInv = $invService->create([
            'invoice_type' => 'expense',
            'supplier_id' => 1,
            'supplier_invoice_number' => 'EXP-JASA-001',
            'invoice_date' => '2026-11-28',
            'withholding_tax_type' => 'pph_23',
            'withholding_tax_rate' => 2,
            'expense_items' => [
                [
                    'description' => 'Jasa Pengiriman Ekspedisi',
                    'expense_category' => 'shipping',
                    'unit_quantity' => 1,
                    'unit_price' => 500000,
                    'tax_rate' => 11,
                ],
            ],
        ]);
        // DPP = 500.000, PPN 11% = 55.000, PPh 23 2% = 10.000 -> Net Payable = 545.000
        $this->assertSame('expense', $expenseInv->invoice_type);
        $this->assertSame('500000.0000', (string) $expenseInv->items_subtotal);
        $this->assertSame('55000.0000', (string) $expenseInv->tax_amount);
        $this->assertSame('10000.0000', (string) $expenseInv->withholding_tax_amount);
        $this->assertSame('545000.0000', (string) $expenseInv->grand_total);

        $invService->post($expenseInv->id);
        $detail = $invService->findForCurrentMerchant($expenseInv->id);
        $this->assertSame('expense', $detail['invoice_type']);
        $this->assertCount(0, $detail['receipts']);
        $this->assertCount(1, $detail['items']);
        $this->assertSame('Jasa Pengiriman Ekspedisi', $detail['items'][0]->description);

        // Lunasi Expense Bill
        $payService->create(
            [
                'supplier_id' => 1,
                'payment_date' => '2026-11-28',
                'payment_method' => PaymentMethod::Transfer->value,
                'reference_number' => 'PAY-EXP-001',
            ],
            [['purchase_invoice_id' => $expenseInv->id, 'amount' => '545000']]
        );
        $this->assertSame(\Modules\Purchase\Enums\PaymentStatus::Paid, $expenseInv->fresh()->payment_status);
    }

    public function test_non_po_goods_receipt_strips_foreign_purchase_order_item_id(): void
    {
        $this->actingAs($this->userA1, 'merchant');
        $grService = app(GoodsReceiptService::class);

        // GR tanpa PO dengan payload purchase_order_item_id ilegal -> wajib dipaksa null
        $gr = $grService->create(
            [
                'supplier_id' => 1,
                'warehouse_id' => 1,
                'receipt_date' => '2026-11-29',
            ],
            [[
                'purchase_order_item_id' => 999999,
                'product_variant_id' => 1,
                'unit_id' => 1,
                'unit_quantity' => '3',
                'unit_price' => '5000',
            ]]
        );

        $this->assertNull($gr->items->first()->purchase_order_item_id);
    }

    public function test_goods_receipt_resource_exposes_po_item_id_available_units_and_audit_names(): void
    {
        $this->actingAs($this->userA1, 'merchant');
        $poService = app(PurchaseOrderService::class);
        $grService = app(GoodsReceiptService::class);

        $po = $poService->create(
            [
                'supplier_id' => 1,
                'warehouse_id' => 1,
                'order_date' => '2026-11-29',
            ],
            [[
                'product_variant_id' => 1,
                'unit_id' => 1,
                'unit_quantity' => '5',
                'unit_price' => '5000',
            ]]
        );
        $po = $poService->approve($po);
        $poItemId = $po->items->first()->id;

        $gr = $grService->create(
            [
                'purchase_order_id' => $po->id,
                'supplier_id' => 1,
                'warehouse_id' => 1,
                'receipt_date' => '2026-11-29',
            ],
            [[
                'purchase_order_item_id' => $poItemId,
                'product_variant_id' => 1,
                'unit_id' => 1,
                'unit_quantity' => '5',
                'unit_price' => '5000',
            ]]
        );
        $grService->post($gr);

        $loaded = $grService->find($gr->id);
        $payload = (new \Modules\Purchase\Transformers\GoodsReceiptResource($loaded))->toArray(\Illuminate\Http\Request::create('/'));

        $this->assertSame($poItemId, $payload['items'][0]['purchase_order_item_id']);
        $this->assertNotEmpty($payload['items'][0]['available_units']);
        $this->assertSame($this->userA1->name, $payload['created_by_name']);
        $this->assertSame($this->userA1->name, $payload['posted_by_name']);
    }

    public function test_landed_cost_rejects_value_method_when_items_subtotal_is_zero(): void
    {
        $this->actingAs($this->userA1, 'merchant');
        $grService = app(GoodsReceiptService::class);

        try {
            $grService->create(
                [
                    'supplier_id' => 1,
                    'warehouse_id' => 1,
                    'receipt_date' => '2026-11-29',
                    'landed_cost_amount' => '10000',
                    'landed_cost_allocation_method' => 'value',
                ],
                [[
                    'product_variant_id' => 1,
                    'unit_id' => 1,
                    'unit_quantity' => '5',
                    'unit_price' => '0',
                ]]
            );
            $this->fail('Expected PurchaseCalculationException when landed_cost > 0 with method=value and subtotal=0.');
        } catch (\Modules\Purchase\Exceptions\PurchaseCalculationException $e) {
            $this->assertStringContainsString('metode quantity atau equal', $e->getMessage());
        }

        // Dengan metode quantity, landed cost 10000 untuk 5 pcs -> unit_cost = 2000
        $gr = $grService->create(
            [
                'supplier_id' => 1,
                'warehouse_id' => 1,
                'receipt_date' => '2026-11-29',
                'landed_cost_amount' => '10000',
                'landed_cost_allocation_method' => 'quantity',
            ],
            [[
                'product_variant_id' => 1,
                'unit_id' => 1,
                'unit_quantity' => '5',
                'unit_price' => '0',
            ]]
        );
        $this->assertSame('10000.0000', (string) $gr->items->first()->allocated_landed_cost);
        $this->assertSame('2000.0000', (string) $gr->items->first()->unit_cost);
    }

    public function test_invoice_update_preserves_three_way_matching_overrides_and_recalculates_pph(): void
    {
        $this->actingAs($this->userA1, 'merchant');
        $grService = app(GoodsReceiptService::class);
        $invService = app(PurchaseInvoiceService::class);

        $gr = $grService->create(
            [
                'supplier_id' => 1,
                'warehouse_id' => 1,
                'receipt_date' => '2026-11-29',
            ],
            [[
                'product_variant_id' => 1,
                'unit_id' => 1,
                'unit_quantity' => '10',
                'unit_price' => '10000',
                'tax_rate' => '0',
            ]]
        );
        $grService->post($gr);
        $grItemId = $gr->items->first()->id;

        // Buat faktur dengan 3-Way Matching override 10000 -> 12000 (subtotal = 120000)
        $invoice = $invService->create([
            'supplier_id' => 1,
            'supplier_invoice_number' => 'INV-SUP-3WM-001',
            'invoice_date' => '2026-11-29',
            'item_price_overrides' => [
                ['goods_receipt_item_id' => $grItemId, 'unit_price' => '12000'],
            ],
        ], [$gr->id]);

        $this->assertSame('120000.0000', (string) $invoice->items_subtotal);
        $this->assertSame('120000.0000', (string) $invoice->grand_total);

        // Update draft: tambah PPh 23 2% -> items_subtotal WAJIB tetap 120000 (tidak kembali ke 100000) & PPh = 2400
        $updated = $invService->update($invoice->id, [
            'withholding_tax_type' => 'pph23',
            'withholding_tax_rate' => '2',
            'notes' => 'Tambah potongan PPh 23',
        ]);

        $this->assertSame('120000.0000', (string) $updated->items_subtotal);
        $this->assertSame('2400.0000', (string) $updated->withholding_tax_amount);
        $this->assertSame('117600.0000', (string) $updated->grand_total);

        // Update draft lagi: matikan PPh -> withholding_tax_amount kembali 0 & grand_total kembali 120000
        $cleared = $invService->update($invoice->id, [
            'withholding_tax_type' => null,
            'withholding_tax_rate' => '0',
        ]);

        $this->assertSame('0.0000', (string) $cleared->withholding_tax_amount);
        $this->assertSame('120000.0000', (string) $cleared->grand_total);
    }

    public function test_invoice_price_override_on_tax_inclusive_gr_with_discount_avoids_double_tax_exclusion(): void
    {
        $this->actingAs($this->userA1, 'merchant');
        $grService = app(GoodsReceiptService::class);
        $invService = app(PurchaseInvoiceService::class);

        // GR inklusif pajak 11%: 1 pcs @ 11100, diskon item 10% (1110 inklusif -> 1000 eksklusif), subtotal = 9000, tax = 990
        $gr = $grService->create(
            [
                'supplier_id' => 1,
                'warehouse_id' => 1,
                'receipt_date' => '2026-11-29',
                'is_tax_inclusive' => true,
            ],
            [[
                'product_variant_id' => 1,
                'unit_id' => 1,
                'unit_quantity' => '1',
                'unit_price' => '11100',
                'discount_type' => 'percent',
                'discount_value' => '10',
                'tax_rate' => '11',
            ]]
        );
        $grService->post($gr);
        $grItemId = $gr->items->first()->id;

        // Override harga menjadi 12210 inklusif -> gross eksklusif 11000 - diskon eksklusif 1000 = 10000, tax = 1100, total = 11100
        $invoice = $invService->create([
            'supplier_id' => 1,
            'supplier_invoice_number' => 'INV-SUP-INC-001',
            'invoice_date' => '2026-11-29',
            'item_price_overrides' => [
                ['goods_receipt_item_id' => $grItemId, 'unit_price' => '12210'],
            ],
        ], [$gr->id]);

        $item = $invoice->items->first();
        $this->assertSame('10000.0000', (string) $item->subtotal);
        $this->assertSame('1100.0000', (string) $item->tax_amount);
        $this->assertSame('11100.0000', (string) $item->line_total);
        $this->assertSame('1000.0000', (string) $item->price_variance_amount);
    }

    public function test_zero_total_invoice_marks_paid_on_post_and_exposes_audit_names(): void
    {
        $this->actingAs($this->userA1, 'merchant');
        $grService = app(GoodsReceiptService::class);
        $invService = app(PurchaseInvoiceService::class);

        $gr = $grService->create(
            [
                'supplier_id' => 1,
                'warehouse_id' => 1,
                'receipt_date' => '2026-11-29',
            ],
            [[
                'product_variant_id' => 1,
                'unit_id' => 1,
                'unit_quantity' => '2',
                'unit_price' => '0',
                'tax_rate' => '0',
            ]]
        );
        $grService->post($gr);

        $invoice = $invService->create([
            'supplier_id' => 1,
            'supplier_invoice_number' => 'INV-SUP-ZERO-001',
            'invoice_date' => '2026-11-29',
        ], [$gr->id]);
        $posted = $invService->post($invoice->id);

        $this->assertSame(PaymentStatus::Paid, $posted->payment_status);

        $detail = $invService->findForCurrentMerchant($invoice->id);
        $this->assertSame($this->userA1->name, $detail['created_by_name']);
        $this->assertSame($this->userA1->name, $detail['posted_by_name']);
    }

    public function test_payment_rejects_external_debit_note_creation_via_service_and_request(): void
    {
        $this->actingAs($this->userA1, 'merchant');

        $invService = app(PurchaseInvoiceService::class);
        $payService = app(PurchasePaymentService::class);

        $invoice = $invService->create([
            'invoice_type' => 'expense',
            'supplier_id' => 1,
            'supplier_invoice_number' => 'INV-DN-GUARD-001',
            'invoice_date' => '2026-12-01',
            'expense_items' => [[
                'description' => 'Jasa Pengiriman',
                'expense_category' => 'freight',
                'unit_quantity' => '1',
                'unit_price' => '500000',
                'tax_rate' => '0',
            ]],
        ]);
        $invService->post($invoice->id);

        // 1. StorePurchasePaymentRequest menolak payment_method = debit_note
        $request = new \Modules\Purchase\Http\Requests\StorePurchasePaymentRequest();
        $validator = \Illuminate\Support\Facades\Validator::make([
            'supplier_id' => 1,
            'payment_date' => '2026-12-02',
            'payment_method' => PaymentMethod::DebitNote->value,
            'allocations' => [['purchase_invoice_id' => $invoice->id, 'amount' => '100000']],
        ], $request->rules());
        $this->assertTrue($validator->fails());
        $this->assertArrayHasKey('payment_method', $validator->errors()->toArray());

        // 2. Service juga menolak DebitNote tanpa flag allowSystemDebitNote: true
        try {
            $payService->create(
                [
                    'supplier_id' => 1,
                    'payment_date' => '2026-12-02',
                    'payment_method' => PaymentMethod::DebitNote->value,
                ],
                [['purchase_invoice_id' => $invoice->id, 'amount' => '100000']]
            );
            $this->fail('External DebitNote creation should have thrown PurchaseRuleException.');
        } catch (PurchaseRuleException $e) {
            $this->assertStringContainsString('Debit Note', $e->getMessage());
        }

        // 3. Pemanggilan internal dengan allowSystemDebitNote: true tetap diizinkan
        $systemPayment = $payService->create(
            [
                'supplier_id' => 1,
                'payment_date' => '2026-12-02',
                'payment_method' => PaymentMethod::DebitNote->value,
            ],
            [['purchase_invoice_id' => $invoice->id, 'amount' => '100000']],
            allowSystemDebitNote: true,
        );
        $this->assertSame(PaymentMethod::DebitNote, $systemPayment->payment_method);
    }

    public function test_payment_cross_merchant_isolation_and_explicit_context_guard(): void
    {
        $this->actingAs($this->userA1, 'merchant');

        $invService = app(PurchaseInvoiceService::class);
        $payService = app(PurchasePaymentService::class);

        $invoice = $invService->create([
            'invoice_type' => 'expense',
            'supplier_id' => 1,
            'supplier_invoice_number' => 'INV-ISO-PAY-001',
            'invoice_date' => '2026-12-01',
            'expense_items' => [[
                'description' => 'Biaya Sewa',
                'expense_category' => 'rent',
                'unit_quantity' => '1',
                'unit_price' => '1000000',
                'tax_rate' => '0',
            ]],
        ]);
        $invService->post($invoice->id);

        $payment = $payService->create(
            [
                'supplier_id' => 1,
                'payment_date' => '2026-12-02',
                'payment_method' => PaymentMethod::Transfer->value,
            ],
            [['purchase_invoice_id' => $invoice->id, 'amount' => '400000']]
        );

        // Switch ke Merchant B
        MerchantContext::set($this->merchantB);
        DB::table('suppliers')->insert([
            'id' => 99,
            'merchant_id' => 2,
            'name' => 'Supplier B',
            'code' => 'SUP-B',
            'is_active' => true,
        ]);

        // Merchant B tidak bisa membaca detail pembayaran Merchant A
        $this->expectException(ModelNotFoundException::class);
        try {
            $payService->findForCurrentMerchant($payment->id);
        } finally {
            // Merchant B tidak bisa mengalokasikan pembayaran ke faktur Merchant A
            try {
                $payService->create(
                    [
                        'supplier_id' => 99,
                        'payment_date' => '2026-12-02',
                        'payment_method' => PaymentMethod::Cash->value,
                    ],
                    [['purchase_invoice_id' => $invoice->id, 'amount' => '100000']]
                );
                $this->fail('Merchant B should not be able to pay Merchant A invoice.');
            } catch (PurchaseRuleException $e) {
                $this->assertStringContainsString('tidak ditemukan', $e->getMessage());
            }

            // Tanpa MerchantContext, void() wajib fail-closed (403)
            MerchantContext::clear();
            try {
                $payService->void($payment->id, 'Unauthorized call');
                $this->fail('void() without MerchantContext must abort 403.');
            } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
                $this->assertSame(403, $e->getStatusCode());
            }
            MerchantContext::set($this->merchantA);
        }
    }

    public function test_payment_audit_trail_multi_invoice_void_and_validation_guards(): void
    {
        $this->actingAs($this->userA1, 'merchant');

        $invService = app(PurchaseInvoiceService::class);
        $payService = app(PurchasePaymentService::class);

        $inv1 = $invService->create([
            'invoice_type' => 'expense',
            'supplier_id' => 1,
            'supplier_invoice_number' => 'INV-MULTI-001',
            'invoice_date' => '2026-12-01',
            'due_date' => '2026-12-02',
            'expense_items' => [['description' => 'Jasa A', 'expense_category' => 'service', 'unit_quantity' => '1', 'unit_price' => '300000', 'tax_rate' => '0']],
        ]);
        $inv2 = $invService->create([
            'invoice_type' => 'expense',
            'supplier_id' => 1,
            'supplier_invoice_number' => 'INV-MULTI-002',
            'invoice_date' => '2026-12-01',
            'due_date' => '2026-12-10',
            'expense_items' => [['description' => 'Jasa B', 'expense_category' => 'service', 'unit_quantity' => '1', 'unit_price' => '200000', 'tax_rate' => '0']],
        ]);
        $invService->post($inv1->id);
        $invService->post($inv2->id);

        // Overpayment ditolak
        try {
            $payService->create(
                ['supplier_id' => 1, 'payment_date' => '2026-12-03', 'payment_method' => PaymentMethod::Cash->value],
                [['purchase_invoice_id' => $inv1->id, 'amount' => '350000']]
            );
            $this->fail('Overpayment must be rejected.');
        } catch (PurchaseRuleException $e) {
            $this->assertStringContainsString('melebihi sisa hutang', $e->getMessage());
        }

        // Split payment ke 2 faktur sekaligus
        $payment = $payService->create(
            [
                'supplier_id' => 1,
                'payment_date' => '2026-12-03',
                'payment_method' => PaymentMethod::Transfer->value,
                'amount' => '450000',
            ],
            [
                ['purchase_invoice_id' => $inv1->id, 'amount' => '300000'],
                ['purchase_invoice_id' => $inv2->id, 'amount' => '150000'],
            ]
        );

        $this->assertSame(PaymentStatus::Paid, $inv1->fresh()->payment_status);
        $this->assertSame(PaymentStatus::Partial, $inv2->fresh()->payment_status);

        // Alasan void kosong ditolak
        try {
            $payService->void($payment->id, '   ');
            $this->fail('Blank void reason must be rejected.');
        } catch (PurchaseRuleException $e) {
            $this->assertStringContainsString('Alasan pembatalan', $e->getMessage());
        }

        // Void oleh User A2 mengembalikan status kedua faktur dan mengisi jejak audit
        $this->actingAs($this->userA2, 'merchant');
        $payService->void($payment->id, 'Salah nominal transfer');

        $this->assertSame(PaymentStatus::Unpaid, $inv1->fresh()->payment_status);
        $this->assertSame(PaymentStatus::Unpaid, $inv2->fresh()->payment_status);

        $detail = $payService->findForCurrentMerchant($payment->id);
        $this->assertSame($this->userA1->name, $detail['created_by_name']);
        $this->assertSame($this->userA2->name, $detail['voided_by_name']);
        $this->assertSame('Salah nominal transfer', $detail['void_reason']);
        $this->assertNotNull($detail['voided_at']);

        // PurchasePaymentIndexRequest menolak filter invalid
        $indexRequest = new \Modules\Purchase\Http\Requests\PurchasePaymentIndexRequest();
        $badValidator = \Illuminate\Support\Facades\Validator::make([
            'filter' => [
                'supplier_id' => 'bukan-angka',
                'status' => 'draft',
                'payment_date_from' => 'tanggal-ngawur',
            ],
        ], $indexRequest->rules());
        $this->assertTrue($badValidator->fails());
        $this->assertArrayHasKey('filter.supplier_id', $badValidator->errors()->toArray());
        $this->assertArrayHasKey('filter.status', $badValidator->errors()->toArray());
        $this->assertArrayHasKey('filter.payment_date_from', $badValidator->errors()->toArray());
    }

    private function seedFixtures(): void
    {
        DB::table('merchants')->insert([
            [
                'id' => 1,
                'name' => 'Merchant A',
                'status' => 'active',
                'metadata' => json_encode(['inventory' => ['allow_negative_stock' => false]]),
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => 2,
                'name' => 'Merchant B',
                'status' => 'active',
                'metadata' => json_encode(['inventory' => ['allow_negative_stock' => false]]),
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        DB::table('users')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'User A1', 'email' => 'a1@test.local', 'password' => 'secret'],
            ['id' => 2, 'merchant_id' => 1, 'name' => 'User A2', 'email' => 'a2@test.local', 'password' => 'secret'],
        ]);

        $this->merchantA = Merchant::query()->findOrFail(1);
        $this->merchantB = Merchant::query()->findOrFail(2);
        $this->userA1 = User::query()->findOrFail(1);
        $this->userA2 = User::query()->findOrFail(2);

        MerchantContext::set($this->merchantA);

        DB::table('branches')->insert(['id' => 1, 'merchant_id' => 1, 'name' => 'Cabang 1', 'code' => 'CB1', 'is_active' => true]);
        DB::table('warehouses')->insert(['id' => 1, 'merchant_id' => 1, 'name' => 'Gudang 1', 'code' => 'GD1', 'is_active' => true]);
        DB::table('branch_warehouses')->insert(['merchant_id' => 1, 'branch_id' => 1, 'warehouse_id' => 1, 'is_active' => true]);
        DB::table('suppliers')->insert(['id' => 1, 'merchant_id' => 1, 'name' => 'Supplier A', 'code' => 'SUP-A', 'payment_term_days' => 14, 'is_active' => true]);
        DB::table('products')->insert(['id' => 1, 'merchant_id' => 1, 'name' => 'Produk 1', 'type' => 'product', 'track_stock' => true, 'tax_rate' => 11, 'is_active' => true]);
        DB::table('product_variants')->insert(['id' => 1, 'merchant_id' => 1, 'product_id' => 1, 'name' => 'Varian 1', 'sku' => 'SKU-1', 'is_active' => true]);
        DB::table('units')->insert(['id' => 1, 'merchant_id' => null, 'name' => 'Pcs', 'code' => 'PCS', 'is_active' => true]);
        DB::table('product_variant_units')->insert([
            'merchant_id' => 1,
            'product_variant_id' => 1,
            'unit_id' => 1,
            'cost' => 1000,
            'is_active' => true,
        ]);
        DB::table('product_unit_conversions')->insert([
            'merchant_id' => 1,
            'product_id' => 1,
            'unit_id' => 1,
            'conversion_value' => 1,
            'is_base' => true,
        ]);
    }

    private function createSchema(): void
    {
        Schema::create('merchants', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('status')->default('active');
            $table->json('metadata')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('name');
            $table->string('email');
            $table->string('password');
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('branches', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('name');
            $table->string('code')->nullable();
            $table->string('type')->default('storage');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('warehouses', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('name');
            $table->string('code')->nullable();
            $table->string('type')->default('storage');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('branch_warehouses', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->boolean('is_primary')->default(false);
            $table->boolean('is_active')->default(true);
        });

        Schema::create('suppliers', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('name');
            $table->string('code')->nullable();
            $table->string('phone')->nullable();
            $table->string('email')->nullable();
            $table->integer('payment_term_days')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('name');
            $table->string('type')->default('product');
            $table->boolean('track_stock')->default(true);
            $table->boolean('track_expiry')->default(false);
            $table->boolean('can_be_sold')->default(true);
            $table->boolean('can_be_purchased')->default(true);
            $table->decimal('tax_rate', 5, 2)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('warehouse_stock_thresholds', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->decimal('min_quantity', 15, 4)->default(0);
            $table->decimal('max_quantity', 15, 4)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('branch_active_products', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('product_variant_id');
        });

        Schema::create('supplier_credit_balances', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('supplier_id');
            $table->decimal('balance', 18, 4)->default(0);
            $table->timestamp('last_mutated_at')->nullable();
            $table->timestamps();
            $table->unique(['merchant_id', 'supplier_id']);
        });

        Schema::create('supplier_credit_mutations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('supplier_id');
            $table->string('mutation_type', 40);
            $table->decimal('amount', 18, 4);
            $table->decimal('balance_before', 18, 4);
            $table->decimal('balance_after', 18, 4);
            $table->string('reference_type', 50)->nullable();
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->string('reference_number', 50)->nullable();
            $table->string('payment_method', 30)->nullable();
            $table->text('notes')->nullable();
            $table->timestamp('mutated_at')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('purchase_attachments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('document_type', 30);
            $table->unsignedBigInteger('document_id');
            $table->string('label', 120)->nullable();
            $table->string('original_name', 255);
            $table->string('disk', 30)->default('local');
            $table->string('path', 500);
            $table->string('mime_type', 100);
            $table->unsignedBigInteger('size_bytes');
            $table->unsignedBigInteger('uploaded_by')->nullable();
            $table->timestamps();
        });

        Schema::create('product_supplier', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('supplier_id');
            $table->string('supplier_sku', 100)->nullable();
            $table->decimal('contract_price', 18, 4)->nullable();
            $table->decimal('last_purchase_price', 18, 4)->nullable();
            $table->timestamp('last_purchased_at')->nullable();
            $table->decimal('min_order_qty', 15, 4)->nullable();
            $table->unsignedSmallInteger('lead_time_days')->nullable();
            $table->boolean('is_preferred')->default(false);
            $table->timestamps();
        });

        Schema::create('product_variants', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('product_id');
            $table->string('name')->nullable();
            $table->string('sku');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('units', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id')->nullable();
            $table->string('name');
            $table->string('code')->nullable();
            $table->string('type')->default('storage');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('product_variant_units', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->unsignedBigInteger('unit_id');
            $table->decimal('cost', 15, 2)->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('product_unit_conversions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('unit_id');
            $table->decimal('conversion_value', 15, 4)->default(1);
            $table->boolean('is_base')->default(false);
        });

        Schema::create('warehouse_stocks', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->decimal('quantity', 15, 4)->default(0);
            $table->decimal('avg_cost', 15, 4)->default(0);
            $table->timestamp('last_mutated_at')->nullable();
            $table->timestamps();
            $table->unique(['merchant_id', 'warehouse_id', 'product_variant_id']);
        });

        Schema::create('stock_mutations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->string('mutation_type', 50);
            $table->decimal('quantity', 15, 4);
            $table->decimal('quantity_before', 15, 4);
            $table->decimal('quantity_after', 15, 4);
            $table->decimal('unit_cost', 15, 4)->default(0);
            $table->decimal('total_cost', 18, 4)->default(0);
            $table->decimal('avg_cost_after', 15, 4)->default(0);
            $table->string('reference_type', 50)->nullable();
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->string('reference_number', 50)->nullable();
            $table->text('notes')->nullable();
            $table->timestamp('mutated_at')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('purchase_requests', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedBigInteger('warehouse_id');
            $table->string('document_number', 50);
            $table->string('source', 30)->default('manual');
            $table->date('request_date');
            $table->date('required_date')->nullable();
            $table->string('status', 30)->default('draft');
            $table->text('notes')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->unsignedBigInteger('submitted_by')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->unsignedBigInteger('approved_by')->nullable();
            $table->timestamp('rejected_at')->nullable();
            $table->unsignedBigInteger('rejected_by')->nullable();
            $table->string('reject_reason')->nullable();
            $table->text('revision_notes')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->unsignedBigInteger('cancelled_by')->nullable();
            $table->string('cancel_reason')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->unsignedBigInteger('closed_by')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('purchase_request_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('purchase_request_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->unsignedBigInteger('unit_id');
            $table->unsignedBigInteger('suggested_supplier_id')->nullable();
            $table->decimal('unit_quantity', 15, 4);
            $table->decimal('conversion_rate', 15, 4)->default(1);
            $table->decimal('base_quantity', 15, 4);
            $table->decimal('on_hand_base_quantity', 15, 4)->nullable();
            $table->decimal('ordered_base_quantity', 15, 4)->default(0);
            $table->decimal('estimated_unit_price', 18, 4)->nullable();
            $table->string('notes')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
        });

        Schema::create('purchase_request_order_links', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('purchase_request_item_id');
            $table->unsignedBigInteger('purchase_order_item_id');
            $table->decimal('base_quantity', 15, 4);
            $table->timestamps();
        });

        Schema::create('purchase_orders', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->string('document_number', 50);
            $table->string('invoice_type', 20)->default('goods');
            $table->unsignedBigInteger('supplier_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->date('order_date');
            $table->date('expected_date')->nullable();
            $table->string('status', 20)->default('draft');
            $table->boolean('is_tax_inclusive')->default(false);
            $table->decimal('items_subtotal', 18, 4)->default(0);
            $table->string('discount_type', 10)->nullable();
            $table->decimal('discount_value', 18, 4)->default(0);
            $table->decimal('discount_amount', 18, 4)->default(0);
            $table->decimal('tax_amount', 18, 4)->default(0);
            $table->decimal('grand_total', 18, 4)->default(0);
            $table->decimal('landed_cost_amount', 18, 4)->default(0);
            $table->string('landed_cost_allocation_method', 20)->default('value');
            $table->string('landed_cost_notes', 255)->nullable();
            $table->text('notes')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->unsignedBigInteger('submitted_by')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->unsignedBigInteger('approved_by')->nullable();
            $table->timestamp('rejected_at')->nullable();
            $table->unsignedBigInteger('rejected_by')->nullable();
            $table->string('reject_reason')->nullable();
            $table->text('revision_notes')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->unsignedBigInteger('cancelled_by')->nullable();
            $table->string('cancel_reason')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('purchase_order_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('purchase_order_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->unsignedBigInteger('unit_id');
            $table->decimal('unit_quantity', 15, 4);
            $table->decimal('conversion_rate', 15, 4)->default(1);
            $table->decimal('base_quantity', 15, 4);
            $table->decimal('received_base_quantity', 15, 4)->default(0);
            $table->decimal('unit_price', 18, 4)->default(0);
            $table->decimal('gross_amount', 18, 4)->default(0);
            $table->string('discount_type', 10)->nullable();
            $table->decimal('discount_value', 18, 4)->default(0);
            $table->decimal('discount_amount', 18, 4)->default(0);
            $table->decimal('allocated_discount_amount', 18, 4)->default(0);
            $table->decimal('tax_rate', 5, 2)->default(0);
            $table->decimal('tax_amount', 18, 4)->default(0);
            $table->decimal('subtotal', 18, 4)->default(0);
            $table->decimal('line_total', 18, 4)->default(0);
            $table->string('notes')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
        });

        Schema::create('goods_receipts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->string('document_number', 50);
            $table->unsignedBigInteger('purchase_order_id')->nullable();
            $table->unsignedBigInteger('purchase_invoice_id')->nullable();
            $table->unsignedBigInteger('supplier_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->date('receipt_date');
            $table->string('delivery_note_number', 50)->nullable();
            $table->string('status', 20)->default('draft');
            $table->boolean('is_tax_inclusive')->default(false);
            $table->boolean('tax_in_cost')->default(false);
            $table->decimal('items_subtotal', 18, 4)->default(0);
            $table->string('discount_type', 10)->nullable();
            $table->decimal('discount_value', 18, 4)->default(0);
            $table->decimal('discount_amount', 18, 4)->default(0);
            $table->decimal('tax_amount', 18, 4)->default(0);
            $table->decimal('grand_total', 18, 4)->default(0);
            $table->decimal('landed_cost_amount', 18, 4)->default(0);
            $table->string('landed_cost_allocation_method', 20)->default('value');
            $table->string('landed_cost_notes', 255)->nullable();
            $table->text('notes')->nullable();
            $table->timestamp('posted_at')->nullable();
            $table->unsignedBigInteger('posted_by')->nullable();
            $table->timestamp('voided_at')->nullable();
            $table->unsignedBigInteger('voided_by')->nullable();
            $table->string('void_reason')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('goods_receipt_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('goods_receipt_id');
            $table->unsignedBigInteger('purchase_order_item_id')->nullable();
            $table->unsignedBigInteger('product_variant_id');
            $table->unsignedBigInteger('unit_id');
            $table->decimal('unit_quantity', 15, 4);
            $table->decimal('conversion_rate', 15, 4)->default(1);
            $table->decimal('base_quantity', 15, 4);
            $table->decimal('unit_price', 18, 4)->default(0);
            $table->decimal('gross_amount', 18, 4)->default(0);
            $table->string('discount_type', 10)->nullable();
            $table->decimal('discount_value', 18, 4)->default(0);
            $table->decimal('discount_amount', 18, 4)->default(0);
            $table->decimal('allocated_discount_amount', 18, 4)->default(0);
            $table->decimal('tax_rate', 5, 2)->default(0);
            $table->decimal('tax_amount', 18, 4)->default(0);
            $table->decimal('subtotal', 18, 4)->default(0);
            $table->decimal('line_total', 18, 4)->default(0);
            $table->decimal('allocated_landed_cost', 18, 4)->default(0);
            $table->decimal('cost_amount', 18, 4)->default(0);
            $table->decimal('unit_cost', 18, 4)->default(0);
            $table->string('notes')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
        });

        Schema::create('purchase_invoices', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->string('document_number', 50);
            $table->string('invoice_type', 20)->default('goods');
            $table->unsignedBigInteger('supplier_id');
            $table->string('supplier_invoice_number', 50);
            $table->string('tax_invoice_number', 50)->nullable();
            $table->date('tax_invoice_date')->nullable();
            $table->date('invoice_date');
            $table->date('due_date')->nullable();
            $table->string('status', 20)->default('draft');
            $table->decimal('items_subtotal', 18, 4)->default(0);
            $table->decimal('discount_amount', 18, 4)->default(0);
            $table->decimal('tax_amount', 18, 4)->default(0);
            $table->string('withholding_tax_type', 20)->nullable();
            $table->decimal('withholding_tax_rate', 5, 2)->default(0);
            $table->decimal('withholding_tax_amount', 18, 4)->default(0);
            $table->decimal('rounding_amount', 18, 4)->default(0);
            $table->decimal('price_variance_total', 18, 4)->default(0);
            $table->string('matching_status', 30)->default('matched');
            $table->decimal('grand_total', 18, 4)->default(0);
            $table->decimal('paid_amount', 18, 4)->default(0);
            $table->decimal('balance_amount', 18, 4)->storedAs('grand_total - paid_amount');
            $table->string('payment_status', 10)->default('unpaid');
            $table->text('notes')->nullable();
            $table->timestamp('posted_at')->nullable();
            $table->unsignedBigInteger('posted_by')->nullable();
            $table->timestamp('voided_at')->nullable();
            $table->unsignedBigInteger('voided_by')->nullable();
            $table->string('void_reason')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('purchase_invoice_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('purchase_invoice_id');
            $table->unsignedBigInteger('goods_receipt_id')->nullable();
            $table->unsignedBigInteger('goods_receipt_item_id')->nullable();
            $table->unsignedBigInteger('product_variant_id')->nullable();
            $table->unsignedBigInteger('unit_id')->nullable();
            $table->string('description', 255)->nullable();
            $table->string('expense_category', 80)->nullable();
            $table->decimal('unit_quantity', 15, 4);
            $table->decimal('unit_price', 18, 4)->default(0);
            $table->decimal('receipt_unit_price', 18, 4)->nullable();
            $table->decimal('price_variance_amount', 18, 4)->default(0);
            $table->decimal('discount_amount', 18, 4)->default(0);
            $table->decimal('allocated_discount_amount', 18, 4)->default(0);
            $table->decimal('tax_rate', 5, 2)->default(0);
            $table->decimal('tax_amount', 18, 4)->default(0);
            $table->decimal('subtotal', 18, 4)->default(0);
            $table->decimal('line_total', 18, 4)->default(0);
            $table->timestamps();
        });

        Schema::create('purchase_payments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('document_number', 50);
            $table->string('invoice_type', 20)->default('goods');
            $table->unsignedBigInteger('supplier_id');
            $table->date('payment_date');
            $table->string('payment_method', 30);
            $table->decimal('amount', 18, 4);
            $table->string('reference_number', 100)->nullable();
            $table->text('notes')->nullable();
            $table->string('status', 20)->default('posted');
            $table->timestamp('voided_at')->nullable();
            $table->unsignedBigInteger('voided_by')->nullable();
            $table->string('void_reason')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
        });

        Schema::create('purchase_payment_allocations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('purchase_payment_id');
            $table->unsignedBigInteger('purchase_invoice_id');
            $table->decimal('amount', 18, 4);
            $table->timestamps();
        });

        Schema::create('purchase_returns', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->string('document_number', 50);
            $table->string('invoice_type', 20)->default('goods');
            $table->unsignedBigInteger('supplier_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->unsignedBigInteger('goods_receipt_id');
            $table->unsignedBigInteger('purchase_invoice_id')->nullable();
            $table->unsignedBigInteger('purchase_payment_id')->nullable();
            $table->date('return_date');
            $table->string('status', 20)->default('draft');
            $table->string('settlement_method', 30)->default('invoice_deduction');
            $table->string('refund_method', 30)->nullable();
            $table->string('refund_account_name', 100)->nullable();
            $table->string('refund_reference_number', 80)->nullable();
            $table->date('refund_received_at')->nullable();
            $table->decimal('refund_amount', 18, 4)->nullable();
            $table->string('reason_code', 30)->default('other');
            $table->decimal('subtotal', 18, 4)->default(0);
            $table->decimal('tax_amount', 18, 4)->default(0);
            $table->decimal('grand_total', 18, 4)->default(0);
            $table->decimal('landed_cost_amount', 18, 4)->default(0);
            $table->string('landed_cost_allocation_method', 20)->default('value');
            $table->string('landed_cost_notes', 255)->nullable();
            $table->text('notes')->nullable();
            $table->timestamp('posted_at')->nullable();
            $table->unsignedBigInteger('posted_by')->nullable();
            $table->timestamp('voided_at')->nullable();
            $table->unsignedBigInteger('voided_by')->nullable();
            $table->string('void_reason')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('purchase_return_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('purchase_return_id');
            $table->unsignedBigInteger('goods_receipt_item_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->unsignedBigInteger('unit_id');
            $table->decimal('unit_quantity', 15, 4);
            $table->decimal('conversion_rate', 15, 4)->default(1);
            $table->decimal('base_quantity', 15, 4);
            $table->decimal('unit_price', 18, 4)->default(0);
            $table->decimal('unit_cost', 18, 4)->default(0);
            $table->decimal('subtotal', 18, 4)->default(0);
            $table->decimal('tax_rate', 5, 2)->default(0);
            $table->decimal('tax_amount', 18, 4)->default(0);
            $table->decimal('line_total', 18, 4)->default(0);
            $table->string('reason')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
        });

        Schema::create('roles', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id')->nullable();
            $table->string('name');
            $table->string('guard_name')->default('merchant');
            $table->timestamps();
        });

        Schema::create('model_has_roles', function (Blueprint $table) {
            $table->unsignedBigInteger('role_id');
            $table->string('model_type');
            $table->unsignedBigInteger('model_id');
            $table->unsignedBigInteger('merchant_id')->nullable();
        });

        Schema::create('purchase_approval_rules', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->string('document_type', 32);
            $table->unsignedSmallInteger('level')->default(1);
            $table->string('name', 100);
            $table->decimal('min_amount', 15, 2)->nullable();
            $table->decimal('max_amount', 15, 2)->nullable();
            $table->unsignedBigInteger('role_id')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('purchase_approval_steps', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('approvable_type', 32);
            $table->unsignedBigInteger('approvable_id');
            $table->unsignedBigInteger('approval_rule_id')->nullable();
            $table->unsignedSmallInteger('cycle')->default(1);
            $table->unsignedSmallInteger('level')->default(1);
            $table->string('label', 100);
            $table->unsignedBigInteger('role_id')->nullable();
            $table->string('role_name', 100)->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('status', 24)->default('waiting');
            $table->unsignedBigInteger('acted_by')->nullable();
            $table->timestamp('acted_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('stock_batches', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->string('batch_number')->nullable();
            $table->date('expiry_date');
            $table->decimal('qty_received', 15, 4)->default(0);
            $table->decimal('qty_remaining', 15, 4)->default(0);
            $table->decimal('unit_cost', 15, 4)->default(0);
            $table->string('source_type')->nullable();
            $table->unsignedBigInteger('source_id')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->string('notes', 255)->nullable();
            $table->timestamps();
            $table->unique(['product_variant_id', 'warehouse_id', 'expiry_date'], 'stock_batches_merge_unique');
        });

        Schema::create('goods_receipt_item_batches', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('goods_receipt_item_id');
            $table->string('batch_number', 80);
            $table->date('expiry_date')->nullable();
            $table->decimal('unit_quantity', 15, 4);
            $table->decimal('base_quantity', 15, 4);
            $table->string('notes', 255)->nullable();
            $table->timestamps();
        });
    }
}
