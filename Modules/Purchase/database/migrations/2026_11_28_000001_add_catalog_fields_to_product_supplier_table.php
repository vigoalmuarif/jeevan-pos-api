<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('product_supplier', function (Blueprint $table) {
            $table->string('supplier_sku', 100)->nullable()->after('supplier_id');
            $table->decimal('contract_price', 18, 4)->nullable()->after('supplier_sku');
            $table->decimal('last_purchase_price', 18, 4)->nullable()->after('contract_price');
            $table->timestamp('last_purchased_at')->nullable()->after('last_purchase_price');
            $table->decimal('min_order_qty', 15, 4)->nullable()->after('last_purchased_at');
            $table->unsignedSmallInteger('lead_time_days')->nullable()->after('min_order_qty');
            $table->boolean('is_preferred')->default(false)->after('lead_time_days');
        });
    }

    public function down(): void
    {
        Schema::table('product_supplier', function (Blueprint $table) {
            $table->dropColumn([
                'supplier_sku',
                'contract_price',
                'last_purchase_price',
                'last_purchased_at',
                'min_order_qty',
                'lead_time_days',
                'is_preferred',
            ]);
        });
    }
};
