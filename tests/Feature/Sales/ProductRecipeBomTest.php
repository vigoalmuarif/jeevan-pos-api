<?php

declare(strict_types=1);

namespace Tests\Feature\Sales;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Core\Helpers\MerchantContext;
use Modules\Inventory\Enums\MutationType;
use Modules\Inventory\Services\StockService;
use Modules\Merchant\Models\Merchant;
use Modules\Product\Services\ProductRecipeService;
use Modules\Sales\Services\SalesTransactionService;
use Modules\User\Models\User;
use Tests\TestCase;

class ProductRecipeBomTest extends TestCase
{
    private Merchant $merchantA;
    private Merchant $merchantB;
    private ProductRecipeService $recipeService;
    private SalesTransactionService $salesService;
    private StockService $stockService;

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
                'name' => 'Kopi Nusantara',
                'industry_code' => 'cafe',
                'metadata' => json_encode(['inventory' => ['allow_negative_stock' => false]]),
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'id' => 2,
                'name' => 'Cafe Kompetitor',
                'industry_code' => 'cafe',
                'metadata' => json_encode(['inventory' => ['allow_negative_stock' => false]]),
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        $this->merchantA = Merchant::query()->findOrFail(1);
        $this->merchantB = Merchant::query()->findOrFail(2);
        MerchantContext::set($this->merchantA);

        DB::table('users')->insert([
            'id' => 1,
            'merchant_id' => 1,
            'name' => 'Owner Cafe',
            'email' => 'owner@kopi.id',
            'password' => 'secret',
        ]);
        $this->actingAs(User::query()->findOrFail(1), 'merchant');

        DB::table('warehouses')->insert([
            'id' => 1,
            'merchant_id' => 1,
            'name' => 'Gudang Bar',
            'is_active' => true,
        ]);
        DB::table('branches')->insert([
            'id' => 1,
            'merchant_id' => 1,
            'name' => 'Cabang Utama',
            'primary_warehouse_id' => 1,
            'is_main' => true,
            'is_active' => true,
        ]);
        DB::table('cashier_shifts')->insert([
            'id' => 1,
            'merchant_id' => 1,
            'branch_id' => 1,
            'user_id' => 1,
            'shift_number' => 'SHF-001',
            'status' => 'open',
            'opening_cash' => 200000,
            'opened_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('units')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'Cup', 'code' => 'CUP', 'is_active' => true],
            ['id' => 2, 'merchant_id' => 1, 'name' => 'Gram', 'code' => 'GR', 'is_active' => true],
            ['id' => 3, 'merchant_id' => 1, 'name' => 'ml', 'code' => 'ML', 'is_active' => true],
        ]);

        // Produk Jadi: Es Kopi Susu (id=1, variant=10, unit=100)
        // Bahan Baku 1: Biji Kopi (id=2, variant=20, unit=200, cost=200/gr)
        // Bahan Baku 2: Susu UHT (id=3, variant=30, unit=300, cost=20/ml)
        DB::table('products')->insert([
            ['id' => 1, 'merchant_id' => 1, 'name' => 'Es Kopi Susu', 'type' => 'product', 'track_stock' => false, 'can_be_sold' => true, 'is_taxable' => false, 'tax_rate' => 0, 'is_active' => true],
            ['id' => 2, 'merchant_id' => 1, 'name' => 'Biji Kopi Arabika', 'type' => 'raw_material', 'track_stock' => true, 'can_be_sold' => false, 'is_taxable' => false, 'tax_rate' => 0, 'is_active' => true],
            ['id' => 3, 'merchant_id' => 1, 'name' => 'Susu UHT Full Cream', 'type' => 'raw_material', 'track_stock' => true, 'can_be_sold' => false, 'is_taxable' => false, 'tax_rate' => 0, 'is_active' => true],
        ]);
        DB::table('product_variants')->insert([
            ['id' => 10, 'merchant_id' => 1, 'product_id' => 1, 'name' => 'Regular', 'sku' => 'EKS-REG', 'is_active' => true],
            ['id' => 20, 'merchant_id' => 1, 'product_id' => 2, 'name' => null, 'sku' => 'RM-KOPI', 'is_active' => true],
            ['id' => 30, 'merchant_id' => 1, 'product_id' => 3, 'name' => null, 'sku' => 'RM-SUSU', 'is_active' => true],
        ]);
        DB::table('product_variant_units')->insert([
            ['id' => 100, 'merchant_id' => 1, 'product_variant_id' => 10, 'unit_id' => 1, 'conversion_value' => 1, 'is_base' => true, 'cost' => 0, 'default_price' => 25000, 'is_active' => true],
            ['id' => 200, 'merchant_id' => 1, 'product_variant_id' => 20, 'unit_id' => 2, 'conversion_value' => 1, 'is_base' => true, 'cost' => 200, 'default_price' => 0, 'is_active' => true],
            ['id' => 300, 'merchant_id' => 1, 'product_variant_id' => 30, 'unit_id' => 3, 'conversion_value' => 1, 'is_base' => true, 'cost' => 20, 'default_price' => 0, 'is_active' => true],
        ]);
        DB::table('branch_active_products')->insert([
            ['merchant_id' => 1, 'branch_id' => 1, 'product_variant_id' => 10, 'source' => 'assortment', 'resolved_at' => now(), 'created_at' => now(), 'updated_at' => now()],
        ]);

        // Modifier: Extra Shot Espresso (option_id=50)
        DB::table('modifier_groups')->insert([
            'id' => 5,
            'merchant_id' => 1,
            'name' => 'Espresso Add-on',
            'selection_type' => 'multiple',
            'is_required' => false,
            'min_select' => 0,
            'max_select' => 2,
            'is_active' => true,
        ]);
        DB::table('modifier_options')->insert([
            'id' => 50,
            'merchant_id' => 1,
            'modifier_group_id' => 5,
            'name' => 'Extra Shot',
            'price_adjustment' => 5000,
            'is_active' => true,
        ]);
        DB::table('product_modifier_groups')->insert([
            'merchant_id' => 1,
            'product_id' => 1,
            'modifier_group_id' => 5,
            'sort_order' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->recipeService = app(ProductRecipeService::class);
        $this->salesService = app(SalesTransactionService::class);
        $this->stockService = app(StockService::class);
    }

    protected function tearDown(): void
    {
        MerchantContext::clear();
        Cache::flush();
        parent::tearDown();
    }

    public function test_bom_recipe_calculates_food_cost_auto_deducts_on_sale_and_reverses_on_void(): void
    {
        // 1. Stok awal bahan baku di Gudang Bar: 100g Biji Kopi (@Rp 200/g) & 1000ml Susu (@Rp 20/ml)
        DB::transaction(function () {
            $this->stockService->recordMutation(1, 20, 100, MutationType::PurchaseReceipt->value, 200, 'gr', 1, 'GR-001');
            $this->stockService->recordMutation(1, 30, 1000, MutationType::PurchaseReceipt->value, 20, 'gr', 1, 'GR-001');
        });

        // 2. Buat resep Es Kopi Susu Regular: 18g Biji Kopi + 150ml Susu UHT
        //    Food Cost = (18 * 200) + (150 * 20) = 3.600 + 3.000 = Rp 6.600
        $recipe = $this->recipeService->upsertForVariant(10, [
            'yield_qty' => 1,
            'notes' => 'Double ristretto + cold milk',
            'items' => [
                ['ingredient_variant_unit_id' => 200, 'quantity' => 18, 'waste_percent' => 0],
                ['ingredient_variant_unit_id' => 300, 'quantity' => 150, 'waste_percent' => 0],
            ],
        ]);

        $this->assertTrue($recipe['has_recipe']);
        $this->assertSame(6600.0, (float) $recipe['estimated_food_cost']);
        $this->assertSame(18400.0, (float) $recipe['estimated_margin']);

        // 3. Tautkan Modifier Extra Shot -> +18g Biji Kopi
        $this->recipeService->syncModifierOptionRecipes(50, [
            ['ingredient_variant_unit_id' => 200, 'quantity' => 18],
        ]);

        // 4. Checkout POS: 2 Cup Es Kopi Susu + 1x Extra Shot per cup
        //    Total Biji Kopi terpakai: (2 * 18) + (2 * 18) = 72g (sisa 28g)
        //    Total Susu terpakai: 2 * 150 = 300ml (sisa 700ml)
        //    Total COGS: (72 * 200) + (300 * 20) = 14.400 + 6.000 = Rp 20.400
        $tx = $this->salesService->create([
            'branch_id' => 1,
            'cashier_shift_id' => 1,
            'status' => 'completed',
            'order_type' => 'takeaway',
            'items' => [
                [
                    'product_variant_unit_id' => 100,
                    'quantity' => 2,
                    'modifiers' => [
                        ['modifier_option_id' => 50, 'quantity' => 1],
                    ],
                ],
            ],
            'payments' => [
                ['payment_method' => 'cash', 'amount' => 60000],
            ],
        ]);

        $this->assertSame(20400.0, (float) $tx->total_cogs);

        $kopiStock = DB::table('warehouse_stocks')->where('product_variant_id', 20)->value('quantity');
        $susuStock = DB::table('warehouse_stocks')->where('product_variant_id', 30)->value('quantity');
        $this->assertSame(28.0, (float) $kopiStock);
        $this->assertSame(700.0, (float) $susuStock);

        // 5. Void transaksi -> stok bahan baku kembali 100% ke posisi awal (100g & 1000ml)
        $this->salesService->void($tx->id, 'Salah input pesanan');

        $kopiStockAfterVoid = DB::table('warehouse_stocks')->where('product_variant_id', 20)->value('quantity');
        $susuStockAfterVoid = DB::table('warehouse_stocks')->where('product_variant_id', 30)->value('quantity');
        $this->assertSame(100.0, (float) $kopiStockAfterVoid);
        $this->assertSame(1000.0, (float) $susuStockAfterVoid);
    }

    public function test_recipe_deduction_allows_temporary_negative_ingredient_stock_with_fallback_cost(): void
    {
        // Stok awal bahan 0 (belum input pembelian), merchant allow_negative_stock = false
        $this->recipeService->upsertForVariant(10, [
            'yield_qty' => 1,
            'items' => [
                ['ingredient_variant_unit_id' => 200, 'quantity' => 18],
            ],
        ]);

        $tx = $this->salesService->create([
            'branch_id' => 1,
            'cashier_shift_id' => 1,
            'status' => 'completed',
            'order_type' => 'takeaway',
            'items' => [
                ['product_variant_unit_id' => 100, 'quantity' => 1],
            ],
            'payments' => [
                ['payment_method' => 'cash', 'amount' => 25000],
            ],
        ]);

        // Fallback cost dari master product_variant_units.cost (Rp 200/gr * 18gr = Rp 3.600)
        $this->assertSame(3600.0, (float) $tx->total_cogs);
        $kopiStock = DB::table('warehouse_stocks')->where('product_variant_id', 20)->value('quantity');
        $this->assertSame(-18.0, (float) $kopiStock);
    }

    public function test_cross_merchant_isolation_for_recipes(): void
    {
        $this->recipeService->upsertForVariant(10, [
            'yield_qty' => 1,
            'items' => [
                ['ingredient_variant_unit_id' => 200, 'quantity' => 18],
            ],
        ]);

        MerchantContext::set($this->merchantB);
        $listB = $this->recipeService->listVariantsWithRecipeSummary();
        $this->assertCount(0, $listB['data']);

        $this->expectException(\Illuminate\Database\Eloquent\ModelNotFoundException::class);
        $this->recipeService->showForVariant(10);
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
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id')->nullable();
            $table->string('name');
            $table->string('email');
            $table->string('password');
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('warehouses', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('name');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('branches', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('name');
            $table->unsignedBigInteger('primary_warehouse_id')->nullable();
            $table->boolean('is_main')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('cashier_shifts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('user_id');
            $table->string('shift_number', 50);
            $table->string('status', 20)->default('open');
            $table->decimal('opening_cash', 15, 2)->default(0);
            $table->timestamp('opened_at')->nullable();
            $table->timestamps();
        });
        Schema::create('units', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('name');
            $table->string('code')->nullable();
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
            $table->boolean('can_be_sold')->default(true);
            $table->boolean('is_taxable')->default(false);
            $table->decimal('tax_rate', 5, 2)->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('product_variants', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('product_id');
            $table->string('name')->nullable();
            $table->string('sku')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('product_variant_units', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->unsignedBigInteger('unit_id');
            $table->decimal('conversion_value', 15, 4)->default(1);
            $table->boolean('is_base')->default(true);
            $table->string('barcode')->nullable();
            $table->decimal('cost', 15, 2)->default(0);
            $table->decimal('default_price', 15, 2)->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('product_prices', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('product_variant_unit_id');
            $table->unsignedBigInteger('price_list_id')->nullable();
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->decimal('min_qty', 15, 4)->default(1);
            $table->decimal('max_qty', 15, 4)->nullable();
            $table->string('pricing_mode')->default('fixed');
            $table->decimal('price', 15, 2)->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('branch_active_products', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->string('source')->default('assortment');
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
        });
        Schema::create('modifier_groups', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('name');
            $table->string('selection_type', 20)->default('single');
            $table->boolean('is_required')->default(false);
            $table->unsignedSmallInteger('min_select')->default(0);
            $table->unsignedSmallInteger('max_select')->default(1);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('modifier_options', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('modifier_group_id');
            $table->string('name');
            $table->decimal('price_adjustment', 15, 2)->default(0);
            $table->boolean('is_default')->default(false);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('product_modifier_groups', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('modifier_group_id');
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();
        });
        Schema::create('product_recipes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->decimal('yield_qty', 15, 4)->default(1);
            $table->text('notes')->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('product_recipe_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('product_recipe_id');
            $table->unsignedBigInteger('ingredient_variant_unit_id');
            $table->decimal('quantity', 15, 4);
            $table->decimal('waste_percent', 5, 2)->default(0);
            $table->string('notes', 255)->nullable();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();
        });
        Schema::create('modifier_option_recipes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('modifier_option_id');
            $table->unsignedBigInteger('ingredient_variant_unit_id');
            $table->decimal('quantity', 15, 4);
            $table->timestamps();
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
            $table->string('mutation_type', 40);
            $table->decimal('quantity', 15, 4);
            $table->decimal('quantity_before', 15, 4);
            $table->decimal('quantity_after', 15, 4);
            $table->decimal('unit_cost', 15, 4)->default(0);
            $table->decimal('total_cost', 15, 4)->default(0);
            $table->decimal('avg_cost_after', 15, 4)->default(0);
            $table->string('reference_type', 60)->nullable();
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->string('reference_number', 60)->nullable();
            $table->text('notes')->nullable();
            $table->timestamp('mutated_at')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamp('created_at')->nullable();
        });
        Schema::create('sales_document_sequences', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('doc_type', 20);
            $table->string('period', 16);
            $table->unsignedBigInteger('last_number')->default(0);
            $table->timestamps();
            $table->unique(['merchant_id', 'doc_type', 'period']);
        });
        Schema::create('sales_transactions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->unsignedBigInteger('cashier_shift_id')->nullable();
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->string('transaction_number', 50);
            $table->string('idempotency_key', 100)->nullable();
            $table->string('status', 20)->default('completed');
            $table->string('order_type', 20)->default('retail');
            $table->string('queue_number', 20)->nullable();
            $table->decimal('subtotal', 15, 2)->default(0);
            $table->string('discount_type', 20)->default('none');
            $table->decimal('discount_value', 15, 2)->default(0);
            $table->decimal('discount_amount', 15, 2)->default(0);
            $table->decimal('service_charge_rate', 5, 2)->default(0);
            $table->decimal('service_charge_amount', 15, 2)->default(0);
            $table->decimal('tax_amount', 15, 2)->default(0);
            $table->decimal('grand_total', 15, 2)->default(0);
            $table->decimal('paid_amount', 15, 2)->default(0);
            $table->decimal('change_amount', 15, 2)->default(0);
            $table->decimal('total_cogs', 15, 2)->default(0);
            $table->string('hold_label', 100)->nullable();
            $table->text('notes')->nullable();
            $table->timestamp('sold_at')->nullable();
            $table->timestamp('voided_at')->nullable();
            $table->unsignedBigInteger('voided_by')->nullable();
            $table->string('void_reason', 255)->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('sales_transaction_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('sales_transaction_id');
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->unsignedBigInteger('product_variant_unit_id');
            $table->string('product_name', 255);
            $table->string('variant_name', 255)->nullable();
            $table->string('sku', 100)->nullable();
            $table->string('unit_name', 100);
            $table->string('unit_code', 50)->nullable();
            $table->decimal('conversion_value', 15, 4)->default(1);
            $table->decimal('quantity', 15, 4);
            $table->decimal('base_quantity', 15, 4);
            $table->decimal('unit_price', 15, 2);
            $table->decimal('modifiers_total', 15, 2)->default(0);
            $table->decimal('unit_cost', 15, 4)->default(0);
            $table->decimal('total_cogs', 15, 2)->default(0);
            $table->string('discount_type', 20)->default('none');
            $table->decimal('discount_value', 15, 2)->default(0);
            $table->decimal('discount_amount', 15, 2)->default(0);
            $table->decimal('tax_rate', 5, 2)->default(0);
            $table->decimal('tax_amount', 15, 2)->default(0);
            $table->decimal('subtotal', 15, 2)->default(0);
            $table->decimal('total', 15, 2)->default(0);
            $table->text('notes')->nullable();
            $table->timestamps();
        });
        Schema::create('sales_transaction_item_modifiers', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('sales_transaction_item_id');
            $table->unsignedBigInteger('modifier_group_id')->nullable();
            $table->unsignedBigInteger('modifier_option_id')->nullable();
            $table->string('modifier_group_name', 120);
            $table->string('modifier_option_name', 120);
            $table->decimal('price_adjustment', 15, 2)->default(0);
            $table->unsignedSmallInteger('quantity')->default(1);
            $table->decimal('subtotal', 15, 2)->default(0);
            $table->timestamps();
        });
        Schema::create('sales_payments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('sales_transaction_id');
            $table->string('payment_method', 30);
            $table->decimal('amount', 15, 2);
            $table->string('reference_number', 100)->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();
        });
    }
}
