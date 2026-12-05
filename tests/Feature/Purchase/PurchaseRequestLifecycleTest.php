<?php

declare(strict_types=1);

namespace Tests\Feature\Purchase;

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Modules\Core\Helpers\MerchantContext;
use Modules\ExtPurchaseRequest\Enums\PurchaseRequestSource;
use Modules\ExtPurchaseRequest\Enums\PurchaseRequestStatus;
use Modules\ExtPurchaseRequest\Models\PurchaseRequest;
use Modules\ExtPurchaseRequest\Services\PurchaseRequestService;
use Modules\Merchant\Models\Merchant;
use Modules\Purchase\Exceptions\PurchaseRuleException;
use Modules\Purchase\Models\PurchaseApprovalRule;
use Modules\Purchase\Models\PurchaseApprovalStep;
use Modules\Purchase\Services\PurchaseApprovalService;
use Modules\Purchase\Services\PurchaseOrderService;
use Modules\Purchase\Transformers\PurchaseOrderResource;
use Modules\User\Models\User;
use Tests\TestCase;

class PurchaseRequestLifecycleTest extends TestCase
{
    private Merchant $merchantA;
    private Merchant $merchantB;
    private User $userA1;
    private User $userA2;
    private User $userB1;
    private PurchaseRequestService $prService;
    private PurchaseOrderService $poService;
    private PurchaseApprovalService $approvals;

    protected function setUp(): void
    {
        parent::setUp();
        MerchantContext::clear();

        if (DB::getDriverName() !== 'sqlite' || DB::connection()->getDatabaseName() !== ':memory:') {
            $this->markTestSkipped('These tests require the isolated in-memory SQLite database from phpunit.xml.');
        }

        $this->createSchema();
        $this->seedBaseData();

        $this->prService = app(PurchaseRequestService::class);
        $this->poService = app(PurchaseOrderService::class);
        $this->approvals = app(PurchaseApprovalService::class);
    }

    public function test_request_disabled_blocks_create_and_convert(): void
    {
        $this->setMerchantAPurchaseMeta(['request_enabled' => false]);
        $this->actingAs($this->userA1, 'merchant');

        $this->expectException(PurchaseRuleException::class);
        $this->expectExceptionMessage('belum diaktifkan');

        $this->prService->create(
            ['warehouse_id' => 1, 'request_date' => '2026-11-28'],
            [['product_variant_id' => 1, 'unit_id' => 1, 'unit_quantity' => '5']]
        );
    }

    public function test_full_lifecycle_and_server_side_stock_snapshot_and_available_units(): void
    {
        $this->actingAs($this->userA1, 'merchant');

        // Omit on_hand_base_quantity -> server MUST snapshot 12.5000 from warehouse_stocks (never null)
        $pr = $this->prService->create(
            [
                'warehouse_id' => 1,
                'branch_id' => 1,
                'request_date' => '2026-11-28',
                'required_date' => '2026-12-05',
                'source' => 'low_stock',
                'notes' => 'Restock mingguan',
            ],
            [
                [
                    'product_variant_id' => 1,
                    'unit_id' => 1,
                    'unit_quantity' => '10',
                    'suggested_supplier_id' => 1,
                    'estimated_unit_price' => '5000',
                ],
            ]
        );

        $this->assertSame(PurchaseRequestStatus::Draft, $pr->status);
        $this->assertSame(PurchaseRequestSource::LowStock, $pr->source);
        $this->assertSame('12.5000', (string) $pr->items->first()->on_hand_base_quantity);

        // find() must attach available_units (both PCS and BOX) and can_be_sold
        $loaded = $this->prService->find($pr->id);
        $loadedItem = $loaded->items->first();
        $this->assertCount(2, $loadedItem->getAttribute('available_units'));
        $this->assertTrue((bool) $loadedItem->productVariant->product->can_be_sold);

        // Submit -> Request Revision -> Update -> Resubmit -> Approve
        $pr = $this->prService->submit($pr);
        $this->assertSame(PurchaseRequestStatus::Submitted, $pr->status);

        $this->actingAs($this->userA2, 'merchant');
        $pr = $this->prService->requestRevision($pr, 'Ubah satuan ke BOX');
        $this->assertSame(PurchaseRequestStatus::RevisionRequested, $pr->status);
        $this->assertSame('Ubah satuan ke BOX', $pr->revision_notes);

        $this->actingAs($this->userA1, 'merchant');
        $pr = $this->prService->update(
            $pr,
            ['warehouse_id' => 1, 'branch_id' => 1, 'request_date' => '2026-11-28', 'notes' => 'Sudah pakai BOX'],
            [['product_variant_id' => 1, 'unit_id' => 2, 'unit_quantity' => '2', 'estimated_unit_price' => '55000']]
        );
        $this->assertSame('24.0000', (string) $pr->items->first()->base_quantity);

        $pr = $this->prService->submit($pr);
        $this->assertSame(PurchaseRequestStatus::Submitted, $pr->status);
        $this->assertNull($pr->revision_notes);

        $this->actingAs($this->userA2, 'merchant');
        $pr = $this->prService->approve($pr);
        $this->assertSame(PurchaseRequestStatus::Approved, $pr->status);
    }

    public function test_delete_only_allowed_for_draft_and_rejected_for_revision_requested(): void
    {
        $this->actingAs($this->userA1, 'merchant');

        $draftPr = $this->prService->create(
            ['warehouse_id' => 1, 'request_date' => '2026-11-28'],
            [['product_variant_id' => 1, 'unit_id' => 1, 'unit_quantity' => '3']]
        );
        $this->prService->delete($draftPr);
        $this->assertSoftDeleted('purchase_requests', ['id' => $draftPr->id]);

        $revPr = $this->prService->create(
            ['warehouse_id' => 1, 'request_date' => '2026-11-28'],
            [['product_variant_id' => 1, 'unit_id' => 1, 'unit_quantity' => '4']]
        );
        $this->prService->submit($revPr);
        $this->actingAs($this->userA2, 'merchant');
        $this->prService->requestRevision($revPr, 'Cek ulang qty');

        $this->actingAs($this->userA1, 'merchant');
        $this->expectException(PurchaseRuleException::class);
        $this->prService->delete($revPr);
    }

    public function test_cancel_submitted_pr_supersedes_pending_approval_steps(): void
    {
        $this->actingAs($this->userA1, 'merchant');

        $this->approvals->createRule([
            'document_type' => PurchaseApprovalRule::DOC_PURCHASE_REQUEST,
            'level' => 1,
            'name' => 'Approval Supervisor',
            'user_id' => $this->userA2->id,
            'is_active' => true,
        ]);

        $pr = $this->prService->create(
            ['warehouse_id' => 1, 'request_date' => '2026-11-28'],
            [['product_variant_id' => 1, 'unit_id' => 1, 'unit_quantity' => '5', 'estimated_unit_price' => '10000']]
        );
        $this->prService->submit($pr);

        $this->assertTrue($this->approvals->hasActivePendingStep(PurchaseApprovalRule::DOC_PURCHASE_REQUEST, $pr->id));

        $cancelled = $this->prService->cancel($pr, 'Kebutuhan dibatalkan');
        $this->assertSame(PurchaseRequestStatus::Cancelled, $cancelled->status);
        $this->assertFalse($this->approvals->hasActivePendingStep(PurchaseApprovalRule::DOC_PURCHASE_REQUEST, $pr->id));

        $stepStatus = PurchaseApprovalStep::query()
            ->where('approvable_type', PurchaseApprovalRule::DOC_PURCHASE_REQUEST)
            ->where('approvable_id', $pr->id)
            ->value('status');
        $this->assertSame(PurchaseApprovalStep::STATUS_SUPERSEDED, $stepStatus);
    }

    public function test_maker_checker_blocks_creator_from_approving_own_pr(): void
    {
        $this->setMerchantAPurchaseMeta(['request_enabled' => true, 'separate_approver' => true]);
        $this->actingAs($this->userA1, 'merchant');

        $pr = $this->prService->create(
            ['warehouse_id' => 1, 'request_date' => '2026-11-28'],
            [['product_variant_id' => 1, 'unit_id' => 1, 'unit_quantity' => '5']]
        );
        $this->prService->submit($pr);

        try {
            $this->prService->approve($pr);
            $this->fail('Creator must not be allowed to approve own PR when separate_approver is enabled.');
        } catch (PurchaseRuleException $e) {
            $this->assertStringContainsString('pembuat', mb_strtolower($e->getMessage()));
        }

        // Different user can approve
        $this->actingAs($this->userA2, 'merchant');
        $approved = $this->prService->approve($pr);
        $this->assertSame(PurchaseRequestStatus::Approved, $approved->status);
    }

    public function test_low_stock_suggestions_subtract_open_pr_demand(): void
    {
        $this->actingAs($this->userA1, 'merchant');

        // Variant 1: current stock = 12.5, min = 30, max = 50 -> deficit to max = 37.5
        DB::table('warehouse_stock_thresholds')->insert([
            'merchant_id' => 1,
            'warehouse_id' => 1,
            'product_variant_id' => 1,
            'min_quantity' => 30,
            'max_quantity' => 50,
            'is_active' => true,
        ]);

        // Before any PR: should suggest 37.5
        $before = $this->prService->getLowStockSuggestions(1);
        $this->assertCount(1, $before);
        $this->assertEquals(37.5, $before[0]['suggested_quantity']);
        $this->assertEquals(0.0, $before[0]['open_pr_stock']);

        // Create & submit PR for 10 pcs -> effective stock = 12.5 + 10 = 22.5 (< 30) -> suggested = 50 - 22.5 = 27.5
        $pr1 = $this->prService->create(
            ['warehouse_id' => 1, 'request_date' => '2026-11-28'],
            [['product_variant_id' => 1, 'unit_id' => 1, 'unit_quantity' => '10']]
        );
        $this->prService->submit($pr1);

        $afterPr1 = $this->prService->getLowStockSuggestions(1);
        $this->assertCount(1, $afterPr1);
        $this->assertEquals(10.0, $afterPr1[0]['open_pr_stock']);
        $this->assertEquals(27.5, $afterPr1[0]['suggested_quantity']);

        // Create & submit PR2 for 10 pcs -> effective stock = 12.5 + 20 = 32.5 (>= 30) -> no longer suggested!
        $pr2 = $this->prService->create(
            ['warehouse_id' => 1, 'request_date' => '2026-11-28'],
            [['product_variant_id' => 1, 'unit_id' => 1, 'unit_quantity' => '10']]
        );
        $this->prService->submit($pr2);

        $afterPr2 = $this->prService->getLowStockSuggestions(1);
        $this->assertEmpty($afterPr2);
    }

    public function test_convert_pr_to_po_partial_full_over_order_and_release_on_po_delete(): void
    {
        $this->actingAs($this->userA1, 'merchant');

        $pr = $this->prService->create(
            ['warehouse_id' => 1, 'branch_id' => 1, 'request_date' => '2026-11-28'],
            [['product_variant_id' => 1, 'unit_id' => 1, 'unit_quantity' => '10', 'estimated_unit_price' => '5000']]
        );
        $this->prService->submit($pr);
        $this->actingAs($this->userA2, 'merchant');
        $this->prService->approve($pr);

        $prItemId = $pr->items->first()->id;

        // Over-order must fail
        try {
            $this->prService->convertToOrders([[
                'supplier_id' => 1,
                'warehouse_id' => 1,
                'branch_id' => 1,
                'order_date' => '2026-11-28',
                'items' => [[
                    'purchase_request_item_id' => $prItemId,
                    'unit_id' => 1,
                    'unit_quantity' => '11',
                    'unit_price' => '5000',
                ]],
            ]]);
            $this->fail('Over-order must be rejected.');
        } catch (PurchaseRuleException $e) {
            $this->assertStringContainsString('melebihi sisa', $e->getMessage());
        }

        // Partial conversion (4 of 10) -> PR becomes partially_ordered
        $orders1 = $this->prService->convertToOrders([[
            'supplier_id' => 1,
            'warehouse_id' => 1,
            'branch_id' => 1,
            'order_date' => '2026-11-28',
            'items' => [[
                'purchase_request_item_id' => $prItemId,
                'unit_id' => 1,
                'unit_quantity' => '4',
                'unit_price' => '5000',
            ]],
        ]]);
        $this->assertCount(1, $orders1);
        $po1 = $orders1->first();

        $pr->refresh();
        $this->assertSame(PurchaseRequestStatus::PartiallyOrdered, $pr->status);

        // Cancel must be rejected when partially ordered
        try {
            $this->prService->cancel($pr, 'Coba batal');
            $this->fail('Cancel must fail when PR is partially ordered.');
        } catch (PurchaseRuleException $e) {
            $this->assertStringContainsString('tidak dapat dibatalkan', $e->getMessage());
        }

        // Verify PurchaseOrderResource loads linked PRs cleanly (verifies Komponen 1 fix!)
        $loadedPo = $this->poService->find($po1->id);
        $resourceArray = (new PurchaseOrderResource($loadedPo))->toArray(Request::create('/'));
        $this->assertCount(1, $resourceArray['purchase_requests']);
        $this->assertSame($pr->document_number, $resourceArray['purchase_requests'][0]['document_number']);

        // Convert remaining 6 -> PR becomes ordered
        $orders2 = $this->prService->convertToOrders([[
            'supplier_id' => 1,
            'warehouse_id' => 1,
            'branch_id' => 1,
            'order_date' => '2026-11-28',
            'items' => [[
                'purchase_request_item_id' => $prItemId,
                'unit_id' => 1,
                'unit_quantity' => '6',
                'unit_price' => '5000',
            ]],
        ]]);
        $po2 = $orders2->first();

        $pr->refresh();
        $this->assertSame(PurchaseRequestStatus::Ordered, $pr->status);

        // Delete draft PO2 -> PR reverts to partially_ordered
        $this->poService->delete($po2);
        $pr->refresh();
        $this->assertSame(PurchaseRequestStatus::PartiallyOrdered, $pr->status);
        $this->assertSame('4.0000', (string) $pr->items->first()->ordered_base_quantity);

        // Delete draft PO1 -> PR reverts to approved
        $this->poService->delete($po1);
        $pr->refresh();
        $this->assertSame(PurchaseRequestStatus::Approved, $pr->status);
        $this->assertSame('0.0000', (string) $pr->items->first()->ordered_base_quantity);
    }

    public function test_inactive_supplier_is_rejected_on_create(): void
    {
        $this->actingAs($this->userA1, 'merchant');

        $this->expectException(ValidationException::class);
        $this->prService->create(
            ['warehouse_id' => 1, 'request_date' => '2026-11-28'],
            [[
                'product_variant_id' => 1,
                'unit_id' => 1,
                'unit_quantity' => '5',
                'suggested_supplier_id' => 2, // inactive supplier
            ]]
        );
    }

    public function test_cross_merchant_isolation_blocks_access_to_other_merchant_pr(): void
    {
        $this->actingAs($this->userA1, 'merchant');
        $prA = $this->prService->create(
            ['warehouse_id' => 1, 'request_date' => '2026-11-28'],
            [['product_variant_id' => 1, 'unit_id' => 1, 'unit_quantity' => '5']]
        );
        $this->prService->submit($prA);
        $this->actingAs($this->userA2, 'merchant');
        $this->prService->approve($prA);

        // Switch context to Merchant B
        MerchantContext::set($this->merchantB);
        $this->actingAs($this->userB1, 'merchant');

        // Merchant B cannot find Merchant A's PR
        try {
            $this->prService->find($prA->id);
            $this->fail('Merchant B must not be able to read Merchant A PR.');
        } catch (ModelNotFoundException) {
            $this->assertTrue(true);
        }

        // Merchant B cannot convert Merchant A's PR item
        try {
            $this->prService->convertToOrders([[
                'supplier_id' => 10,
                'warehouse_id' => 10,
                'order_date' => '2026-11-28',
                'items' => [[
                    'purchase_request_item_id' => $prA->items->first()->id,
                    'unit_id' => 1,
                    'unit_quantity' => '2',
                    'unit_price' => '5000',
                ]],
            ]]);
            $this->fail('Merchant B must not be able to convert Merchant A PR item.');
        } catch (PurchaseRuleException $e) {
            $this->assertStringContainsString('tidak ditemukan', $e->getMessage());
        }
    }

    public function test_approved_items_include_supplier_catalog_and_preferred_supplier(): void
    {
        $this->actingAs($this->userA1, 'merchant');

        DB::table('product_supplier')->insert([
            'merchant_id' => 1,
            'product_id' => 1,
            'supplier_id' => 1,
            'contract_price' => '4500.0000',
            'last_purchase_price' => '4700.0000',
            'min_order_qty' => '5.0000',
            'lead_time_days' => 3,
            'is_preferred' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $pr = $this->prService->create(
            ['warehouse_id' => 1, 'branch_id' => 1, 'request_date' => '2026-11-28'],
            [['product_variant_id' => 1, 'unit_id' => 1, 'unit_quantity' => '10', 'estimated_unit_price' => '5000']]
        );
        $this->prService->submit($pr);
        $this->actingAs($this->userA2, 'merchant');
        $this->prService->approve($pr);

        $approved = $this->prService->getApprovedItems(['purchase_request_id' => $pr->id]);
        $this->assertCount(1, $approved);
        $item = $approved->first();
        $this->assertSame(1, $item->getAttribute('preferred_supplier_id'));
        $catalogs = $item->getAttribute('supplier_catalogs');
        $this->assertCount(1, $catalogs);
        $this->assertSame(4500.0, $catalogs[0]['contract_price']);
        $this->assertSame(5.0, $catalogs[0]['min_order_qty']);
    }

    public function test_convert_rejects_mismatched_warehouse_against_pr(): void
    {
        $this->actingAs($this->userA1, 'merchant');

        DB::table('warehouses')->insert([
            'id' => 3,
            'merchant_id' => 1,
            'code' => 'WH-ALT',
            'name' => 'Gudang Alternatif',
            'type' => 'storage',
            'is_active' => true,
        ]);

        $pr = $this->prService->create(
            ['warehouse_id' => 1, 'branch_id' => 1, 'request_date' => '2026-11-28'],
            [['product_variant_id' => 1, 'unit_id' => 1, 'unit_quantity' => '10', 'estimated_unit_price' => '5000']]
        );
        $this->prService->submit($pr);
        $this->actingAs($this->userA2, 'merchant');
        $this->prService->approve($pr);

        $this->expectException(ValidationException::class);
        $this->prService->convertToOrders([[
            'supplier_id' => 1,
            'warehouse_id' => 3, // berbeda dari warehouse PR (1)
            'branch_id' => null,
            'order_date' => '2026-11-28',
            'items' => [[
                'purchase_request_item_id' => $pr->items->first()->id,
                'unit_id' => 1,
                'unit_quantity' => '5',
                'unit_price' => '5000',
            ]],
        ]]);
    }

    public function test_pr_linked_draft_po_allows_supplier_and_commercial_edit_but_locks_structure(): void
    {
        $this->actingAs($this->userA1, 'merchant');

        // Tambah supplier aktif kedua untuk uji ganti supplier pada Draft PO hasil konversi PR
        DB::table('suppliers')->insert([
            'id' => 3,
            'merchant_id' => 1,
            'code' => 'SUP-A3',
            'name' => 'Supplier A3',
            'is_active' => true,
        ]);

        $pr = $this->prService->create(
            ['warehouse_id' => 1, 'branch_id' => 1, 'request_date' => '2026-11-28'],
            [['product_variant_id' => 1, 'unit_id' => 1, 'unit_quantity' => '10', 'estimated_unit_price' => '5000']]
        );
        $this->prService->submit($pr);
        $this->actingAs($this->userA2, 'merchant');
        $this->prService->approve($pr);

        $po = $this->prService->convertToOrders([[
            'supplier_id' => 1,
            'warehouse_id' => 1,
            'branch_id' => 1,
            'order_date' => '2026-11-28',
            'items' => [[
                'purchase_request_item_id' => $pr->items->first()->id,
                'unit_id' => 1,
                'unit_quantity' => '6',
                'unit_price' => '5000',
            ]],
        ]])->first();

        $poItem = $po->items->first();

        // Update supplier + harga + diskon + pajak secara in-place -> WAJIB SUKSES & link PR tetap utuh
        $updated = $this->poService->update(
            $po,
            [
                'supplier_id' => 3,
                'warehouse_id' => 1,
                'branch_id' => 1,
                'order_date' => '2026-11-29',
                'expected_date' => '2026-12-02',
                'is_tax_inclusive' => false,
                'discount_type' => 'amount',
                'discount_value' => '1000',
                'notes' => 'Ganti supplier karena stok Supplier 1 kosong',
            ],
            [[
                'id' => $poItem->id,
                'product_variant_id' => 1,
                'unit_id' => 1,
                'unit_quantity' => '6',
                'unit_price' => '4500',
                'discount_type' => 'percent',
                'discount_value' => '10',
                'tax_rate' => '11',
            ]],
        );

        $this->assertSame(3, (int) $updated->supplier_id);
        $updatedItem = $updated->items->first();
        $this->assertSame($poItem->id, $updatedItem->id);
        $this->assertSame('4500.0000', (string) $updatedItem->unit_price);
        $this->assertSame('1000.0000', (string) $updatedItem->allocated_discount_amount);
        // Gross = 6 * 4500 = 27000; item disc 10% = 2700 -> 24300; header disc = 1000 -> subtotal = 23300
        $this->assertSame('23300.0000', (string) $updatedItem->subtotal);
        $this->assertSame('0', bccomp(bcadd((string) $updatedItem->subtotal, (string) $updatedItem->tax_amount, 4), (string) $updatedItem->line_total, 4) === 0 ? '0' : '1');
        $this->assertSame('6.0000', (string) $pr->items()->first()->ordered_base_quantity);

        // Ubah qty pada PO hasil konversi PR -> WAJIB DITOLAK
        try {
            $this->poService->update(
                $updated,
                [
                    'supplier_id' => 3,
                    'warehouse_id' => 1,
                    'branch_id' => 1,
                    'order_date' => '2026-11-29',
                ],
                [[
                    'id' => $poItem->id,
                    'product_variant_id' => 1,
                    'unit_id' => 1,
                    'unit_quantity' => '8',
                    'unit_price' => '4500',
                ]],
            );
            $this->fail('Quantity change on PR-linked PO must be rejected.');
        } catch (PurchaseRuleException $e) {
            $this->assertStringContainsString('Produk, satuan, dan jumlah item', $e->getMessage());
        }
    }

    public function test_po_submit_queues_pending_approval_when_separate_approver_active_without_matrix(): void
    {
        $this->setMerchantAPurchaseMeta([
            'request_enabled' => true,
            'separate_approver' => true,
        ]);

        $this->actingAs($this->userA1, 'merchant');
        $po = $this->poService->create(
            [
                'supplier_id' => 1,
                'warehouse_id' => 1,
                'branch_id' => 1,
                'order_date' => '2026-11-29',
            ],
            [[
                'product_variant_id' => 1,
                'unit_id' => 1,
                'unit_quantity' => '2',
                'unit_price' => '5000',
            ]]
        );

        // Maker submits own PO -> must transition to PendingApproval (not throw 422 SoD error)
        $submitted = $this->poService->submit($po);
        $this->assertSame(\Modules\Purchase\Enums\PurchaseOrderStatus::PendingApproval, $submitted->status);
        $this->assertSame($this->userA1->id, (int) $submitted->submitted_by);

        // Another approver approves -> Approved
        $this->actingAs($this->userA2, 'merchant');
        $approved = $this->poService->approve($submitted);
        $this->assertSame(\Modules\Purchase\Enums\PurchaseOrderStatus::Approved, $approved->status);
        $this->assertSame($this->userA2->id, (int) $approved->approved_by);
    }

    private function setMerchantAPurchaseMeta(array $purchaseMeta): void
    {
        $this->merchantA->update([
            'metadata' => [
                'inventory' => ['allow_negative_stock' => false],
                'purchase' => $purchaseMeta,
            ],
        ]);
        MerchantContext::set($this->merchantA->fresh());
    }

    private function seedBaseData(): void
    {
        DB::table('merchants')->insert([
            [
                'id' => 1,
                'name' => 'Merchant A',
                'metadata' => json_encode([
                    'inventory' => ['allow_negative_stock' => false],
                    'purchase' => ['request_enabled' => true, 'separate_approver' => false],
                ]),
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => 2,
                'name' => 'Merchant B',
                'metadata' => json_encode([
                    'inventory' => ['allow_negative_stock' => false],
                    'purchase' => ['request_enabled' => true, 'separate_approver' => false],
                ]),
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        $this->merchantA = Merchant::query()->findOrFail(1);
        $this->merchantB = Merchant::query()->findOrFail(2);
        MerchantContext::set($this->merchantA);

        DB::table('users')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'Staff A1', 'email' => 'a1@test.local', 'password' => bcrypt('secret'), 'created_at' => now(), 'updated_at' => now()],
            ['id' => 2, 'merchant_id' => 1, 'name' => 'Manager A2', 'email' => 'a2@test.local', 'password' => bcrypt('secret'), 'created_at' => now(), 'updated_at' => now()],
            ['id' => 3, 'merchant_id' => 2, 'name' => 'Staff B1', 'email' => 'b1@test.local', 'password' => bcrypt('secret'), 'created_at' => now(), 'updated_at' => now()],
        ]);
        $this->userA1 = User::withoutGlobalScopes()->findOrFail(1);
        $this->userA2 = User::withoutGlobalScopes()->findOrFail(2);
        $this->userB1 = User::withoutGlobalScopes()->findOrFail(3);

        DB::table('branches')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'Cabang Utama A', 'code' => 'CB-A1', 'is_active' => true],
            ['id' => 10, 'merchant_id' => 2, 'name' => 'Cabang Utama B', 'code' => 'CB-B1', 'is_active' => true],
        ]);
        DB::table('warehouses')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'Gudang A', 'code' => 'GD-A1', 'is_active' => true],
            ['id' => 10, 'merchant_id' => 2, 'name' => 'Gudang B', 'code' => 'GD-B1', 'is_active' => true],
        ]);
        DB::table('branch_warehouses')->insert([
            ['merchant_id' => 1, 'branch_id' => 1, 'warehouse_id' => 1, 'is_active' => true, 'is_primary' => true],
            ['merchant_id' => 2, 'branch_id' => 10, 'warehouse_id' => 10, 'is_active' => true, 'is_primary' => true],
        ]);
        DB::table('suppliers')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'Supplier Aktif A', 'code' => 'SUP-A1', 'is_active' => true],
            ['id' => 2, 'merchant_id' => 1, 'name' => 'Supplier Nonaktif A', 'code' => 'SUP-A2', 'is_active' => false],
            ['id' => 10, 'merchant_id' => 2, 'name' => 'Supplier Aktif B', 'code' => 'SUP-B1', 'is_active' => true],
        ]);
        DB::table('units')->insert([
            ['id' => 1, 'merchant_id' => null, 'name' => 'Pcs', 'code' => 'PCS', 'is_active' => true],
            ['id' => 2, 'merchant_id' => null, 'name' => 'Box', 'code' => 'BOX', 'is_active' => true],
        ]);
        DB::table('products')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'Produk A', 'type' => 'product', 'track_stock' => true, 'can_be_sold' => true, 'is_active' => true],
        ]);
        DB::table('product_variants')->insert([
            ['id' => 1, 'merchant_id' => 1, 'product_id' => 1, 'name' => 'Regular', 'sku' => 'SKU-A1', 'is_active' => true],
        ]);
        DB::table('product_variant_units')->insert([
            ['merchant_id' => 1, 'product_variant_id' => 1, 'unit_id' => 1, 'cost' => 5000, 'is_active' => true],
            ['merchant_id' => 1, 'product_variant_id' => 1, 'unit_id' => 2, 'cost' => 55000, 'is_active' => true],
        ]);
        DB::table('product_unit_conversions')->insert([
            ['merchant_id' => 1, 'product_id' => 1, 'unit_id' => 1, 'conversion_value' => 1, 'is_base' => true],
            ['merchant_id' => 1, 'product_id' => 1, 'unit_id' => 2, 'conversion_value' => 12, 'is_base' => false],
        ]);
        DB::table('warehouse_stocks')->insert([
            ['merchant_id' => 1, 'warehouse_id' => 1, 'product_variant_id' => 1, 'quantity' => 12.5000, 'avg_cost' => 5000],
        ]);
    }

    private function createSchema(): void
    {
        foreach ([
            'purchase_return_items', 'purchase_returns', 'goods_receipt_items', 'goods_receipts',
            'purchase_approval_steps', 'purchase_approval_rules', 'model_has_roles', 'roles',
            'purchase_request_order_links', 'purchase_order_items', 'purchase_orders',
            'purchase_request_items', 'purchase_requests', 'warehouse_stock_thresholds',
            'warehouse_stocks', 'product_supplier', 'product_unit_conversions',
            'product_variant_units', 'product_variants', 'products', 'units', 'suppliers',
            'branch_warehouses', 'warehouses', 'branches', 'users', 'merchants',
        ] as $table) {
            Schema::dropIfExists($table);
        }

        Schema::create('merchants', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->json('metadata')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id')->nullable();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('branches', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('name');
            $table->string('code')->nullable();
            $table->boolean('is_active')->default(true);
            $table->softDeletes();
        });
        Schema::create('warehouses', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('name');
            $table->string('code')->nullable();
            $table->string('type')->default('storage');
            $table->boolean('is_active')->default(true);
            $table->softDeletes();
        });
        Schema::create('branch_warehouses', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->boolean('is_active')->default(true);
            $table->boolean('is_primary')->default(false);
        });
        Schema::create('suppliers', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('name');
            $table->string('code')->nullable();
            $table->unsignedInteger('payment_term_days')->default(0);
            $table->boolean('is_active')->default(true);
            $table->softDeletes();
        });
        Schema::create('units', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id')->nullable();
            $table->string('name');
            $table->string('code');
            $table->boolean('is_active')->default(true);
            $table->softDeletes();
        });
        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('name');
            $table->string('type')->default('product');
            $table->boolean('track_stock')->default(true);
            $table->boolean('can_be_sold')->default(true);
            $table->boolean('can_be_purchased')->default(true);
            $table->boolean('is_active')->default(true);
            $table->softDeletes();
        });
        Schema::create('product_variants', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('product_id');
            $table->string('name')->nullable();
            $table->string('sku');
            $table->boolean('is_active')->default(true);
            $table->softDeletes();
        });
        Schema::create('product_variant_units', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->unsignedBigInteger('unit_id');
            $table->decimal('cost', 18, 4)->nullable();
            $table->boolean('is_active')->default(true);
            $table->softDeletes();
        });
        Schema::create('product_unit_conversions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('unit_id');
            $table->decimal('conversion_value', 18, 6)->default(1);
            $table->boolean('is_base')->default(false);
        });
        Schema::create('product_supplier', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('supplier_id');
            $table->boolean('is_preferred')->default(false);
            $table->decimal('min_order_qty', 15, 4)->nullable();
            $table->unsignedInteger('lead_time_days')->nullable();
            $table->decimal('contract_price', 18, 4)->nullable();
            $table->decimal('last_purchase_price', 18, 4)->nullable();
            $table->timestamps();
        });
        Schema::create('warehouse_stocks', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->decimal('quantity', 18, 4)->default(0);
            $table->decimal('avg_cost', 18, 4)->default(0);
            $table->timestamps();
        });
        Schema::create('warehouse_stock_thresholds', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->decimal('min_quantity', 18, 4)->default(0);
            $table->decimal('max_quantity', 18, 4)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
        Schema::create('purchase_requests', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedBigInteger('warehouse_id');
            $table->string('document_number', 50);
            $table->date('request_date');
            $table->date('required_date')->nullable();
            $table->string('source', 20)->default('manual');
            $table->string('status', 30)->default('draft');
            $table->text('notes')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->unsignedBigInteger('submitted_by')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->unsignedBigInteger('approved_by')->nullable();
            $table->timestamp('rejected_at')->nullable();
            $table->unsignedBigInteger('rejected_by')->nullable();
            $table->string('reject_reason', 255)->nullable();
            $table->text('revision_notes')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->unsignedBigInteger('cancelled_by')->nullable();
            $table->string('cancel_reason', 255)->nullable();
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
            $table->decimal('unit_quantity', 18, 4);
            $table->decimal('conversion_rate', 18, 6)->default(1);
            $table->decimal('base_quantity', 18, 4);
            $table->decimal('ordered_base_quantity', 18, 4)->default(0);
            $table->decimal('on_hand_base_quantity', 18, 4)->default(0);
            $table->unsignedBigInteger('suggested_supplier_id')->nullable();
            $table->decimal('estimated_unit_price', 18, 4)->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
        });
        Schema::create('purchase_orders', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedBigInteger('supplier_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->string('document_number', 50);
            $table->date('order_date');
            $table->date('expected_date')->nullable();
            $table->string('status', 30)->default('draft');
            $table->boolean('is_tax_inclusive')->default(false);
            $table->decimal('items_subtotal', 18, 4)->default(0);
            $table->string('discount_type', 20)->nullable();
            $table->decimal('discount_value', 18, 4)->default(0);
            $table->decimal('discount_amount', 18, 4)->default(0);
            $table->decimal('tax_amount', 18, 4)->default(0);
            $table->decimal('grand_total', 18, 4)->default(0);
            $table->text('notes')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->unsignedBigInteger('submitted_by')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->unsignedBigInteger('approved_by')->nullable();
            $table->timestamp('rejected_at')->nullable();
            $table->unsignedBigInteger('rejected_by')->nullable();
            $table->string('reject_reason', 255)->nullable();
            $table->text('revision_notes')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->unsignedBigInteger('cancelled_by')->nullable();
            $table->string('cancel_reason', 255)->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->unsignedBigInteger('closed_by')->nullable();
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
            $table->decimal('unit_quantity', 18, 4);
            $table->decimal('conversion_rate', 18, 6)->default(1);
            $table->decimal('base_quantity', 18, 4);
            $table->decimal('received_base_quantity', 18, 4)->default(0);
            $table->decimal('unit_price', 18, 4)->default(0);
            $table->string('discount_type', 20)->nullable();
            $table->decimal('discount_value', 18, 4)->default(0);
            $table->decimal('discount_amount', 18, 4)->default(0);
            $table->decimal('allocated_discount_amount', 18, 4)->default(0);
            $table->decimal('tax_rate', 5, 2)->default(0);
            $table->decimal('tax_amount', 18, 4)->default(0);
            $table->decimal('subtotal', 18, 4)->default(0);
            $table->decimal('line_total', 18, 4)->default(0);
            $table->text('notes')->nullable();
            $table->timestamps();
        });
        Schema::create('purchase_request_order_links', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('purchase_request_item_id');
            $table->unsignedBigInteger('purchase_order_item_id');
            $table->decimal('base_quantity', 18, 4);
            $table->timestamps();
        });
        Schema::create('goods_receipts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('purchase_order_id')->nullable();
            $table->string('document_number', 50);
            $table->string('status', 20)->default('draft');
            $table->date('receipt_date');
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('goods_receipt_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('goods_receipt_id');
            $table->unsignedBigInteger('purchase_order_item_id')->nullable();
            $table->timestamps();
        });
        Schema::create('purchase_returns', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('goods_receipt_id');
            $table->string('status', 20)->default('draft');
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('purchase_return_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('purchase_return_id');
            $table->unsignedBigInteger('goods_receipt_item_id');
            $table->decimal('unit_quantity', 15, 4)->default(0);
            $table->decimal('base_quantity', 15, 4)->default(0);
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
    }
}
