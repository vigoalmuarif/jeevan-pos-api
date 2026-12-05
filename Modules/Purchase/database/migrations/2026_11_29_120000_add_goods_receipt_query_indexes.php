<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('goods_receipts', function (Blueprint $table) {
            $table->index(['merchant_id', 'receipt_date'], 'gr_merchant_receipt_date_idx');
            $table->index(['merchant_id', 'warehouse_id'], 'gr_merchant_warehouse_idx');
        });
    }

    public function down(): void
    {
        Schema::table('goods_receipts', function (Blueprint $table) {
            $table->dropIndex('gr_merchant_receipt_date_idx');
            $table->dropIndex('gr_merchant_warehouse_idx');
        });
    }
};
