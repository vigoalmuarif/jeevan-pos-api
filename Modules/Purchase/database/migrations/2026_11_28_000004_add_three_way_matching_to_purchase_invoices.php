<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('purchase_invoices', function (Blueprint $table) {
            $table->decimal('price_variance_total', 18, 4)->default(0)->after('rounding_amount');
            $table->string('matching_status', 30)->default('matched')->after('price_variance_total');
        });

        Schema::table('purchase_invoice_items', function (Blueprint $table) {
            $table->decimal('receipt_unit_price', 18, 4)->nullable()->after('unit_price');
            $table->decimal('price_variance_amount', 18, 4)->default(0)->after('receipt_unit_price');
        });
    }

    public function down(): void
    {
        Schema::table('purchase_invoice_items', function (Blueprint $table) {
            $table->dropColumn(['receipt_unit_price', 'price_variance_amount']);
        });

        Schema::table('purchase_invoices', function (Blueprint $table) {
            $table->dropColumn(['price_variance_total', 'matching_status']);
        });
    }
};
