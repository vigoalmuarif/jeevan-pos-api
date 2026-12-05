<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Modules\Core\Helpers\MerchantContext;
use Modules\Merchant\Models\Merchant;
use Modules\Product\Services\AssortmentService;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class ProductBranchAvailabilityTest extends TestCase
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
            'branch_active_products',
            'branch_product_overrides',
            'branch_assortment_groups',
            'assortment_group_products',
            'assortment_groups',
            'product_variants',
            'products',
            'branches',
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

        Schema::create('branches', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('name');
            $table->string('code')->nullable();
            $table->boolean('is_main')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('name');
            $table->string('type')->default('product');
            $table->boolean('is_active')->default(true);
            $table->boolean('can_be_sold')->default(true);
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

        Schema::create('assortment_groups', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->string('name');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('assortment_group_products', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('assortment_group_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->timestamps();
        });

        Schema::create('branch_assortment_groups', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('assortment_group_id');
            $table->date('effective_from')->nullable();
            $table->date('effective_until')->nullable();
            $table->timestamps();
        });

        Schema::create('branch_product_overrides', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->string('override_type');
            $table->string('reason')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('branch_active_products', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('merchant_id');
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('product_variant_id');
            $table->string('source');
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
        });
    }

    public function test_product_branch_availability_supports_server_side_search_pagination_and_tenant_isolation(): void
    {
        $merchantA = Merchant::query()->create(['name' => 'Merchant A', 'slug' => 'merchant-a', 'status' => 'active']);
        $merchantB = Merchant::query()->create(['name' => 'Merchant B', 'slug' => 'merchant-b', 'status' => 'active']);

        $branchMain = DB::table('branches')->insertGetId([
            'merchant_id' => $merchantA->id,
            'name' => 'Cabang Pusat',
            'code' => 'HQ-01',
            'is_main' => true,
            'is_active' => true,
        ]);
        $branchSouth = DB::table('branches')->insertGetId([
            'merchant_id' => $merchantA->id,
            'name' => 'Cabang Selatan',
            'code' => 'SLT-02',
            'is_main' => false,
            'is_active' => true,
        ]);
        $branchOtherMerchant = DB::table('branches')->insertGetId([
            'merchant_id' => $merchantB->id,
            'name' => 'Cabang Pusat Merchant B',
            'code' => 'MB-01',
            'is_main' => true,
            'is_active' => true,
        ]);

        $productA = DB::table('products')->insertGetId([
            'merchant_id' => $merchantA->id,
            'name' => 'Kopi Susu',
            'type' => 'product',
            'is_active' => true,
            'can_be_sold' => true,
        ]);
        $variantA = DB::table('product_variants')->insertGetId([
            'merchant_id' => $merchantA->id,
            'product_id' => $productA,
            'sku' => 'KOPI-01',
            'is_default' => true,
            'is_active' => true,
        ]);

        $productB = DB::table('products')->insertGetId([
            'merchant_id' => $merchantB->id,
            'name' => 'Teh Tarik',
            'type' => 'product',
            'is_active' => true,
            'can_be_sold' => true,
        ]);

        MerchantContext::set($merchantA);
        $service = app(AssortmentService::class);

        // Apply initial overrides for branchMain (include) and branchSouth (exclude)
        $service->applyProductBranchOverrides([$variantA], [
            ['branch_id' => $branchMain, 'override_type' => 'include'],
            ['branch_id' => $branchSouth, 'override_type' => 'exclude'],
        ]);

        // Fetch paginated list (per_page = 1)
        $page1 = $service->productBranchAvailability($productA, null, 1, 1);
        $this->assertSame(2, $page1['meta']['total']);
        $this->assertSame(2, $page1['meta']['last_page']);
        $this->assertCount(1, $page1['data']);
        $this->assertSame($branchMain, $page1['data'][0]['branch_id']);
        $variantsMap = (array) $page1['data'][0]['variants'];
        $this->assertTrue($variantsMap[(string) $variantA]['is_available']);
        $this->assertSame('include', $variantsMap[(string) $variantA]['override_type']);

        // Search server-side (case-insensitive by name/code)
        $filtered = $service->productBranchAvailability($productA, 'slt', 1, 20);
        $this->assertSame(1, $filtered['meta']['total']);
        $this->assertSame($branchSouth, $filtered['data'][0]['branch_id']);
        $southVariants = (array) $filtered['data'][0]['variants'];
        $this->assertFalse($southVariants[(string) $variantA]['is_available']);
        $this->assertSame('exclude', $southVariants[(string) $variantA]['override_type']);

        // Cross-merchant product must 404
        try {
            $service->productBranchAvailability($productB, null, 1, 20);
            $this->fail('Expected 404 for cross-merchant product.');
        } catch (HttpException $e) {
            $this->assertSame(404, $e->getStatusCode());
        }

        // Cross-merchant branch override must throw ValidationException
        try {
            $service->applyProductBranchOverrides([$variantA], [
                ['branch_id' => $branchOtherMerchant, 'override_type' => 'include'],
            ]);
            $this->fail('Expected ValidationException for cross-merchant branch.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('branch_id', $e->errors());
        }
    }
}
