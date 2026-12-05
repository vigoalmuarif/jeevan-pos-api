<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('products') && ! Schema::hasColumn('products', 'track_expiry')) {
            Schema::table('products', function (Blueprint $table) {
                $table->boolean('track_expiry')->default(false)->after('track_stock');
            });
        }

        if (Schema::hasTable('stock_batches')) {
            Schema::table('stock_batches', function (Blueprint $table) {
                if (! Schema::hasColumn('stock_batches', 'unit_cost')) {
                    $table->decimal('unit_cost', 15, 4)->default(0)->after('qty_remaining');
                }
                if (! Schema::hasColumn('stock_batches', 'notes')) {
                    $table->string('notes', 255)->nullable()->after('created_by');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('stock_batches')) {
            Schema::table('stock_batches', function (Blueprint $table) {
                if (Schema::hasColumn('stock_batches', 'notes')) {
                    $table->dropColumn('notes');
                }
                if (Schema::hasColumn('stock_batches', 'unit_cost')) {
                    $table->dropColumn('unit_cost');
                }
            });
        }

        if (Schema::hasTable('products') && Schema::hasColumn('products', 'track_expiry')) {
            Schema::table('products', function (Blueprint $table) {
                $table->dropColumn('track_expiry');
            });
        }
    }
};
