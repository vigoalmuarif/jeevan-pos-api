<?php

declare(strict_types=1);

namespace Tests\Feature\Sales;

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Modules\Core\Helpers\MerchantContext;
use Modules\Merchant\Models\Merchant;
use Modules\Sales\Services\KitchenDisplayService;
use Tests\TestCase;

class KitchenDisplayRecallAndQueueTest extends TestCase
{
    private Merchant $merchantA;
    private Merchant $merchantB;
    private KitchenDisplayService $kdsService;

    protected function setUp(): void
    {
        parent::setUp();
        MerchantContext::clear();
        Cache::flush();

        if (DB::getDriverName() !== 'sqlite' || DB::connection()->getDatabaseName() !== ':memory:') {
            $this->markTestSkipped('These tests require the isolated in-memory SQLite database from phpunit.xml.');
        }

        $this->createSchema();

        DB::table('merchants')->insert([
            [
                'id' => 1,
                'name' => 'Cafe A',
                'industry_code' => 'cafe',
                'metadata' => json_encode([]),
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => 2,
                'name' => 'Cafe B',
                'industry_code' => 'cafe',
                'metadata' => json_encode([]),
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        DB::table('branches')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'Cabang Pusat A', 'is_active' => true],
            ['id' => 2, 'merchant_id' => 2, 'name' => 'Cabang Pusat B', 'is_active' => true],
        ]);

        DB::table('kitchen_stations')->insert([
            ['id' => 1, 'merchant_id' => 1, 'branch_id' => 1, 'code' => 'KITCHEN', 'name' => 'Dapur', 'sort_order' => 0, 'is_default' => true, 'is_active' => true],
            ['id' => 2, 'merchant_id' => 1, 'branch_id' => 1, 'code' => 'BAR', 'name' => 'Bar', 'sort_order' => 1, 'is_default' => false, 'is_active' => true],
        ]);

        $this->merchantA = Merchant::query()->findOrFail(1);
        $this->merchantB = Merchant::query()->findOrFail(2);
        MerchantContext::set($this->merchantA);

        $this->kdsService = app(KitchenDisplayService::class);
    }

    protected function tearDown(): void
    {
        MerchantContext::clear();
        Cache::flush();
        parent::tearDown();
    }

    public function test_history_returns_served_tickets_with_prep_time_metrics_and_optional_voided(): void
    {
        $now = now();

        // Ticket 1: served in 6 minutes (on-time <= 15m)
        DB::table('kitchen_tickets')->insert([
            'id' => 1,
            'merchant_id' => 1,
            'branch_id' => 1,
            'sales_transaction_id' => 101,
            'kitchen_station_id' => 1,
            'ticket_number' => 'KOT-001',
            'order_type' => 'dine_in',
            'queue_number' => 'Q-001',
            'table_code' => 'T-01',
            'status' => 'served',
            'sent_at' => $now->copy()->subMinutes(16),
            'ready_at' => $now->copy()->subMinutes(10),
            'served_at' => $now->copy()->subMinutes(9),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        // Ticket 2: served in 20 minutes (overdue > 15m)
        DB::table('kitchen_tickets')->insert([
            'id' => 2,
            'merchant_id' => 1,
            'branch_id' => 1,
            'sales_transaction_id' => 102,
            'kitchen_station_id' => 2,
            'ticket_number' => 'KOT-002',
            'order_type' => 'takeaway',
            'queue_number' => 'Q-002',
            'status' => 'served',
            'sent_at' => $now->copy()->subMinutes(25),
            'ready_at' => $now->copy()->subMinutes(5),
            'served_at' => $now->copy()->subMinutes(4),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        // Ticket 3: voided
        DB::table('kitchen_tickets')->insert([
            'id' => 3,
            'merchant_id' => 1,
            'branch_id' => 1,
            'sales_transaction_id' => 103,
            'kitchen_station_id' => 1,
            'ticket_number' => 'KOT-003',
            'order_type' => 'dine_in',
            'queue_number' => 'Q-003',
            'status' => 'voided',
            'sent_at' => $now->copy()->subMinutes(12),
            'created_at' => $now,
            'updated_at' => $now->copy()->subMinutes(3),
        ]);

        // Ticket 4: still preparing (must NOT appear in history)
        DB::table('kitchen_tickets')->insert([
            'id' => 4,
            'merchant_id' => 1,
            'branch_id' => 1,
            'sales_transaction_id' => 104,
            'kitchen_station_id' => 1,
            'ticket_number' => 'KOT-004',
            'order_type' => 'takeaway',
            'queue_number' => 'Q-004',
            'status' => 'preparing',
            'sent_at' => $now->copy()->subMinutes(2),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $history = $this->kdsService->listHistory(branchId: 1, windowMinutes: 60, includeVoided: false);

        $this->assertCount(2, $history['tickets']);
        // Ordered newest served_at first: KOT-002 then KOT-001
        $this->assertSame('KOT-002', $history['tickets'][0]['ticket_number']);
        $this->assertSame('KOT-001', $history['tickets'][1]['ticket_number']);

        // Metrics: (6 + 20) / 2 = 13.0 mins, on-time = 1/2 = 50%
        $this->assertSame(2, $history['metrics']['served_today_count']);
        $this->assertSame(13.0, $history['metrics']['avg_prep_minutes']);
        $this->assertSame(50, $history['metrics']['on_time_rate']);

        // Including voided
        $withVoided = $this->kdsService->listHistory(branchId: 1, windowMinutes: 60, includeVoided: true);
        $this->assertCount(3, $withVoided['tickets']);
        $this->assertSame(2, $withVoided['metrics']['served_today_count']);
    }

    public function test_recall_restores_served_ticket_and_enforces_status_and_merchant_isolation(): void
    {
        $now = now();

        DB::table('kitchen_tickets')->insert([
            'id' => 10,
            'merchant_id' => 1,
            'branch_id' => 1,
            'sales_transaction_id' => 201,
            'kitchen_station_id' => 1,
            'ticket_number' => 'KOT-010',
            'order_type' => 'dine_in',
            'queue_number' => 'Q-010',
            'status' => 'served',
            'sent_at' => $now->copy()->subMinutes(10),
            'started_at' => $now->copy()->subMinutes(9),
            'ready_at' => $now->copy()->subMinutes(5),
            'served_at' => $now->copy()->subMinutes(2),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('kitchen_ticket_items')->insert([
            'id' => 100,
            'merchant_id' => 1,
            'kitchen_ticket_id' => 10,
            'sales_transaction_item_id' => 1,
            'product_id' => 1,
            'item_name' => 'Nasi Goreng',
            'quantity' => 1,
            'modifiers_snapshot' => json_encode([]),
            'status' => 'served',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        // Cross-merchant recall MUST fail with 404
        MerchantContext::set($this->merchantB);
        try {
            $this->kdsService->recallTicket(10, 'ready');
            $this->fail('Merchant B should not be able to recall Merchant A ticket.');
        } catch (ModelNotFoundException) {
            $this->addToAssertionCount(1);
        }

        // Switch back to Merchant A: recall to ready
        MerchantContext::set($this->merchantA);
        $recalledReady = $this->kdsService->recallTicket(10, 'ready');
        $this->assertSame('ready', $recalledReady['status']);
        $this->assertNull($recalledReady['served_at']);
        $this->assertNotNull($recalledReady['ready_at']);
        $this->assertSame('ready', $recalledReady['items'][0]['status']);

        // Recalling an already active ticket MUST fail with 422 ValidationException
        try {
            $this->kdsService->recallTicket(10, 'preparing');
            $this->fail('Active ticket should not be recallable.');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }

        // Bump to served again, then recall to preparing
        $this->kdsService->updateTicketStatus(10, 'served');
        $recalledPreparing = $this->kdsService->recallTicket(10, 'preparing');
        $this->assertSame('preparing', $recalledPreparing['status']);
        $this->assertNull($recalledPreparing['served_at']);
        $this->assertNull($recalledPreparing['ready_at']);
        $this->assertSame('preparing', $recalledPreparing['items'][0]['status']);
    }

    public function test_queue_board_aggregates_multi_station_orders_without_duplication(): void
    {
        $now = now();

        // Order Q-001 (tx 301): Kitchen preparing + Bar ready -> must appear ONLY in preparing
        DB::table('kitchen_tickets')->insert([
            [
                'id' => 21,
                'merchant_id' => 1,
                'branch_id' => 1,
                'sales_transaction_id' => 301,
                'kitchen_station_id' => 1,
                'ticket_number' => 'KOT-021',
                'order_type' => 'takeaway',
                'queue_number' => 'Q-001',
                'status' => 'preparing',
                'sent_at' => $now->copy()->subMinutes(8),
                'ready_at' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'id' => 22,
                'merchant_id' => 1,
                'branch_id' => 1,
                'sales_transaction_id' => 301,
                'kitchen_station_id' => 2,
                'ticket_number' => 'KOT-022',
                'order_type' => 'takeaway',
                'queue_number' => 'Q-001',
                'status' => 'ready',
                'sent_at' => $now->copy()->subMinutes(8),
                'ready_at' => $now->copy()->subMinutes(2),
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);

        // Order Q-002 (tx 302): Kitchen ready + Bar ready -> must appear ONCE in ready
        DB::table('kitchen_tickets')->insert([
            [
                'id' => 23,
                'merchant_id' => 1,
                'branch_id' => 1,
                'sales_transaction_id' => 302,
                'kitchen_station_id' => 1,
                'ticket_number' => 'KOT-023',
                'order_type' => 'delivery',
                'queue_number' => 'Q-002',
                'sales_channel' => 'GoFood',
                'channel_order_ref' => 'GF-991',
                'status' => 'ready',
                'sent_at' => $now->copy()->subMinutes(10),
                'ready_at' => $now->copy()->subMinutes(1),
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'id' => 24,
                'merchant_id' => 1,
                'branch_id' => 1,
                'sales_transaction_id' => 302,
                'kitchen_station_id' => 2,
                'ticket_number' => 'KOT-024',
                'order_type' => 'delivery',
                'queue_number' => 'Q-002',
                'sales_channel' => 'GoFood',
                'channel_order_ref' => 'GF-991',
                'status' => 'ready',
                'sent_at' => $now->copy()->subMinutes(10),
                'ready_at' => $now->copy()->subMinutes(3),
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);

        // Order Q-003 (tx 303): served -> excluded
        DB::table('kitchen_tickets')->insert([
            'id' => 25,
            'merchant_id' => 1,
            'branch_id' => 1,
            'sales_transaction_id' => 303,
            'kitchen_station_id' => 1,
            'ticket_number' => 'KOT-025',
            'order_type' => 'takeaway',
            'queue_number' => 'Q-003',
            'status' => 'served',
            'sent_at' => $now->copy()->subMinutes(15),
            'served_at' => $now->copy()->subMinutes(5),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        // Merchant B ticket -> must NOT leak into Merchant A queue board
        DB::table('kitchen_tickets')->insert([
            'id' => 26,
            'merchant_id' => 2,
            'branch_id' => 1,
            'sales_transaction_id' => 999,
            'kitchen_station_id' => null,
            'ticket_number' => 'KOT-999',
            'order_type' => 'takeaway',
            'queue_number' => 'Q-999',
            'status' => 'ready',
            'sent_at' => $now->copy()->subMinutes(2),
            'ready_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $board = $this->kdsService->getQueueBoard(branchId: 1);

        $this->assertSame('Cabang Pusat A', $board['branch_name']);
        $this->assertCount(1, $board['preparing']);
        $this->assertSame('Q-001', $board['preparing'][0]['display_number']);

        $this->assertCount(1, $board['ready']);
        $this->assertSame('Q-002', $board['ready'][0]['display_number']);
        $this->assertSame('GoFood', $board['ready'][0]['sales_channel']);
        $this->assertSame('GF-991', $board['ready'][0]['channel_order_ref']);
    }

    private function createSchema(): void
    {
        Schema::create('merchants', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('industry_code')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('branches', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('name');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('kitchen_stations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id');
            $table->string('code', 30);
            $table->string('name', 100);
            $table->integer('sort_order')->default(0);
            $table->boolean('is_default')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('kitchen_tickets', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('sales_transaction_id')->nullable();
            $table->unsignedBigInteger('kitchen_station_id')->nullable();
            $table->string('ticket_number', 50);
            $table->string('order_type', 20)->default('dine_in');
            $table->unsignedTinyInteger('course_number')->default(1);
            $table->string('sales_channel', 50)->nullable();
            $table->string('channel_order_ref', 80)->nullable();
            $table->string('queue_number', 30)->nullable();
            $table->string('table_code', 30)->nullable();
            $table->string('table_name', 100)->nullable();
            $table->string('customer_name', 120)->nullable();
            $table->string('status', 20)->default('pending');
            $table->text('notes')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('ready_at')->nullable();
            $table->timestamp('served_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('kitchen_ticket_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('kitchen_ticket_id');
            $table->unsignedBigInteger('sales_transaction_item_id')->nullable();
            $table->unsignedBigInteger('product_id');
            $table->string('item_name');
            $table->string('variant_name')->nullable();
            $table->string('unit_name')->nullable();
            $table->decimal('quantity', 15, 4)->default(1);
            $table->json('modifiers_snapshot')->nullable();
            $table->text('notes')->nullable();
            $table->string('status', 20)->default('pending');
            $table->timestamps();
        });
    }
}
