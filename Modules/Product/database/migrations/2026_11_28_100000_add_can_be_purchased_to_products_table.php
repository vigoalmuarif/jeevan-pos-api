<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            if (! Schema::hasColumn('products', 'can_be_purchased')) {
                $table->boolean('can_be_purchased')->default(true)->after('can_be_sold');
                $table->index(['merchant_id', 'can_be_purchased'], 'products_merchant_can_be_purchased_index');
            }
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            if (Schema::hasColumn('products', 'can_be_purchased')) {
                $table->dropIndex('products_merchant_can_be_purchased_index');
                $table->dropColumn('can_be_purchased');
            }
        });
    }
};
