<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('goods_receipts', function (Blueprint $table) {
            $table->decimal('landed_cost_amount', 18, 4)->default(0)->after('grand_total');
            $table->string('landed_cost_allocation_method', 20)->default('value')->after('landed_cost_amount');
            $table->string('landed_cost_notes', 255)->nullable()->after('landed_cost_allocation_method');
        });

        Schema::table('goods_receipt_items', function (Blueprint $table) {
            $table->decimal('allocated_landed_cost', 18, 4)->default(0)->after('line_total');
        });
    }

    public function down(): void
    {
        Schema::table('goods_receipt_items', function (Blueprint $table) {
            $table->dropColumn('allocated_landed_cost');
        });

        Schema::table('goods_receipts', function (Blueprint $table) {
            $table->dropColumn([
                'landed_cost_amount',
                'landed_cost_allocation_method',
                'landed_cost_notes',
            ]);
        });
    }
};
