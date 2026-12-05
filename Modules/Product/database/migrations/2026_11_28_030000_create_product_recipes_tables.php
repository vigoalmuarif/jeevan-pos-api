<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Perluas nilai kolom products.type agar mendukung 'raw_material' & 'semi_finished' (PostgreSQL-safe).
        if (Schema::hasTable('products') && Schema::hasColumn('products', 'type')) {
            $driver = DB::getDriverName();
            if ($driver === 'pgsql') {
                DB::statement('ALTER TABLE products DROP CONSTRAINT IF EXISTS products_type_check');
                DB::statement("ALTER TABLE products ADD CONSTRAINT products_type_check CHECK (type::text = ANY (ARRAY['product'::text, 'raw_material'::text, 'semi_finished'::text, 'service'::text]))");
            } elseif ($driver === 'mysql' || $driver === 'mariadb') {
                DB::statement("ALTER TABLE products MODIFY COLUMN type VARCHAR(30) NOT NULL DEFAULT 'product'");
            }
        }

        if (! Schema::hasTable('product_recipes')) {
            Schema::create('product_recipes', function (Blueprint $table) {
                $table->id();
                $table->foreignId('merchant_id')->constrained('merchants')->cascadeOnDelete();
                $table->foreignId('product_variant_id')->constrained('product_variants')->cascadeOnDelete();
                $table->decimal('yield_qty', 15, 4)->default(1);
                $table->text('notes')->nullable();
                $table->boolean('is_active')->default(true);
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
                $table->softDeletes();

                $table->unique(['merchant_id', 'product_variant_id'], 'product_recipes_merchant_variant_unique');
                $table->index(['merchant_id', 'is_active']);
            });
        }

        if (! Schema::hasTable('product_recipe_items')) {
            Schema::create('product_recipe_items', function (Blueprint $table) {
                $table->id();
                $table->foreignId('merchant_id')->constrained('merchants')->cascadeOnDelete();
                $table->foreignId('product_recipe_id')->constrained('product_recipes')->cascadeOnDelete();
                $table->foreignId('ingredient_variant_unit_id')->constrained('product_variant_units')->restrictOnDelete();
                $table->decimal('quantity', 15, 4);
                $table->decimal('waste_percent', 5, 2)->default(0);
                $table->string('notes', 255)->nullable();
                $table->unsignedSmallInteger('sort_order')->default(0);
                $table->timestamps();

                $table->index(['merchant_id', 'product_recipe_id'], 'recipe_items_merchant_recipe_idx');
                $table->index(['merchant_id', 'ingredient_variant_unit_id'], 'recipe_items_merchant_ing_unit_idx');
            });
        }

        if (! Schema::hasTable('modifier_option_recipes')) {
            Schema::create('modifier_option_recipes', function (Blueprint $table) {
                $table->id();
                $table->foreignId('merchant_id')->constrained('merchants')->cascadeOnDelete();
                $table->foreignId('modifier_option_id')->constrained('modifier_options')->cascadeOnDelete();
                $table->foreignId('ingredient_variant_unit_id')->constrained('product_variant_units')->restrictOnDelete();
                $table->decimal('quantity', 15, 4);
                $table->timestamps();

                $table->index(['merchant_id', 'modifier_option_id'], 'mod_recipes_merchant_option_idx');
                $table->index(['merchant_id', 'ingredient_variant_unit_id'], 'mod_recipes_merchant_ing_unit_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('modifier_option_recipes');
        Schema::dropIfExists('product_recipe_items');
        Schema::dropIfExists('product_recipes');
    }
};
