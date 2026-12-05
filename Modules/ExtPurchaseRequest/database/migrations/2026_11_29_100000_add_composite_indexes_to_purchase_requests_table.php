<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('purchase_requests', function (Blueprint $table) {
            $table->index(['merchant_id', 'warehouse_id', 'status'], 'purchase_requests_merchant_warehouse_status_index');
            $table->index(['merchant_id', 'branch_id'], 'purchase_requests_merchant_branch_index');
        });
    }

    public function down(): void
    {
        Schema::table('purchase_requests', function (Blueprint $table) {
            $table->dropIndex('purchase_requests_merchant_warehouse_status_index');
            $table->dropIndex('purchase_requests_merchant_branch_index');
        });
    }
};
