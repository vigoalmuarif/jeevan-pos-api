<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Core\Helpers\MerchantContext;
use Modules\Merchant\Models\Merchant;
use Modules\Partner\Models\Supplier;
use Modules\Partner\Services\SupplierService;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class SupplierProductsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        MerchantContext::clear();

        if (DB::getDriverName() !== 'sqlite' || DB::connection()->getDatabaseName() !== ':memory:') {
            $this->markTestSkipped('Requires isolated in-memory SQLite database.');
        }

        $this->createSchema();
    }

    protected function tearDown(): void
    {
        MerchantContext::clear();
        parent::tearDown();
    }

    private function createSchema(): void
    {
        foreach ([
            'product_categories',
            'product_supplier',
            'product_variant_units',
            'product_variants',
            'products',
            'categories',
            'brands',
            'units',
            'suppliers',
            'merchants',
        ] as $table) {
            Schema::dropIfExists($table);
        }

        Schema::create('merchants', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug')->nullable();
            $table->string('status')->default('active');
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('suppliers', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('code')->nullable();
            $table->string('name');
            $table->string('contact_person')->nullable();
            $table->string('phone')->nullable();
            $table->string('email')->nullable();
            $table->integer('payment_term_days')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('brands', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id')->nullable();
            $table->string('name');
            $table->timestamps();
        });

        Schema::create('categories', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id')->nullable();
            $table->string('name');
            $table->timestamps();
        });

        Schema::create('units', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id')->nullable();
            $table->string('name');
            $table->string('code')->nullable();
            $table->timestamps();
        });

        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('brand_id')->nullable();
            $table->string('name');
            $table->string('type')->default('product');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('product_variants', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('product_id');
            $table->string('sku');
            $table->string('name')->nullable();
            $table->boolean('is_default')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('product_variant_units', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->unsignedBigInteger('unit_id');
            $table->boolean('is_base')->default(true);
            $table->decimal('cost', 15, 2)->default(0);
            $table->decimal('default_price', 15, 2)->default(0);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('product_supplier', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('supplier_id');
            $table->timestamps();
        });

        Schema::create('product_categories', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('category_id');
            $table->boolean('is_primary')->default(false);
            $table->timestamps();
        });
    }

    public function test_supplier_list_counts_products_and_detail_paginates_and_isolates_tenant(): void
    {
        $merchantA = Merchant::query()->create(['name' => 'Merchant A', 'slug' => 'merchant-a', 'status' => 'active']);
        $merchantB = Merchant::query()->create(['name' => 'Merchant B', 'slug' => 'merchant-b', 'status' => 'active']);

        $unitId = DB::table('units')->insertGetId(['merchant_id' => $merchantA->id, 'name' => 'Pcs', 'code' => 'PCS']);
        $brandId = DB::table('brands')->insertGetId(['merchant_id' => $merchantA->id, 'name' => 'Gayo']);
        $catId = DB::table('categories')->insertGetId(['merchant_id' => $merchantA->id, 'name' => 'Minuman']);

        $supplierA = Supplier::withoutGlobalScopes()->create([
            'merchant_id' => $merchantA->id,
            'code' => 'SUP-01',
            'name' => 'PT Sumber Kopi',
            'is_active' => true,
        ]);
        $supplierB = Supplier::withoutGlobalScopes()->create([
            'merchant_id' => $merchantB->id,
            'code' => 'SUP-B1',
            'name' => 'PT Lain',
            'is_active' => true,
        ]);

        $p1 = DB::table('products')->insertGetId(['merchant_id' => $merchantA->id, 'brand_id' => $brandId, 'name' => 'Arabika Gayo', 'type' => 'product', 'is_active' => true]);
        $p2 = DB::table('products')->insertGetId(['merchant_id' => $merchantA->id, 'brand_id' => null, 'name' => 'Robusta Lampung', 'type' => 'product', 'is_active' => true]);

        $v1 = DB::table('product_variants')->insertGetId(['merchant_id' => $merchantA->id, 'product_id' => $p1, 'sku' => 'ARB-01', 'is_default' => true, 'is_active' => true]);
        $v2 = DB::table('product_variants')->insertGetId(['merchant_id' => $merchantA->id, 'product_id' => $p2, 'sku' => 'ROB-02', 'is_default' => true, 'is_active' => true]);

        DB::table('product_variant_units')->insert([
            ['merchant_id' => $merchantA->id, 'product_variant_id' => $v1, 'unit_id' => $unitId, 'is_base' => true, 'cost' => 12000, 'default_price' => 25000],
            ['merchant_id' => $merchantA->id, 'product_variant_id' => $v2, 'unit_id' => $unitId, 'is_base' => true, 'cost' => 10000, 'default_price' => 20000],
        ]);
        DB::table('product_categories')->insert(['product_id' => $p1, 'category_id' => $catId]);
        DB::table('product_supplier')->insert([
            ['merchant_id' => $merchantA->id, 'product_id' => $p1, 'supplier_id' => $supplierA->id],
            ['merchant_id' => $merchantA->id, 'product_id' => $p2, 'supplier_id' => $supplierA->id],
        ]);

        MerchantContext::set($merchantA);
        $service = app(SupplierService::class);

        // 1. Paginated list includes products_count = 2
        $list = $service->getPaginated(Request::create('/api/partner/suppliers', 'GET'));
        $this->assertCount(1, $list->items());
        $this->assertSame(2, (int) $list->items()[0]->products_count);

        // 2. Server-side pagination on supplier products
        $page1 = $service->getSupplierProducts($supplierA, Request::create('/api/partner/suppliers/1/products', 'GET', ['per_page' => 1, 'page' => 1]));
        $this->assertSame(2, $page1['meta']['total']);
        $this->assertSame(2, $page1['meta']['last_page']);
        $this->assertCount(1, $page1['data']);
        $this->assertSame('Arabika Gayo', $page1['data'][0]['name']);
        $this->assertSame('ARB-01', $page1['data'][0]['default_sku']);
        $this->assertSame('Gayo', $page1['data'][0]['brand_name']);
        $this->assertSame(['Minuman'], $page1['data'][0]['categories']);

        // 3. Server-side search by SKU
        $filtered = $service->getSupplierProducts($supplierA, Request::create('/api/partner/suppliers/1/products', 'GET', ['search' => 'rob-02']));
        $this->assertSame(1, $filtered['meta']['total']);
        $this->assertSame('Robusta Lampung', $filtered['data'][0]['name']);

        // 4. Cross-merchant supplier must 404
        try {
            $service->getSupplierProducts($supplierB, Request::create('/api/partner/suppliers/2/products', 'GET'));
            $this->fail('Expected 404 for cross-merchant supplier.');
        } catch (HttpException $e) {
            $this->assertSame(404, $e->getStatusCode());
        }
    }
}
