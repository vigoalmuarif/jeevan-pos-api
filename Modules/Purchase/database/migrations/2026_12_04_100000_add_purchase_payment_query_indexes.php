<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('purchase_payments', function (Blueprint $table) {
            $table->index(['merchant_id', 'payment_date'], 'pp_merchant_payment_date_idx');
            $table->index(['merchant_id', 'status', 'payment_date'], 'pp_merchant_status_date_idx');
            $table->index(['merchant_id', 'payment_method'], 'pp_merchant_payment_method_idx');
        });

        Schema::table('purchase_payment_allocations', function (Blueprint $table) {
            $table->index(['merchant_id', 'purchase_invoice_id'], 'ppa_merchant_invoice_idx');
            $table->index(['merchant_id', 'purchase_payment_id'], 'ppa_merchant_payment_idx');
        });
    }

    public function down(): void
    {
        Schema::table('purchase_payments', function (Blueprint $table) {
            $table->dropIndex('pp_merchant_payment_date_idx');
            $table->dropIndex('pp_merchant_status_date_idx');
            $table->dropIndex('pp_merchant_payment_method_idx');
        });

        Schema::table('purchase_payment_allocations', function (Blueprint $table) {
            $table->dropIndex('ppa_merchant_invoice_idx');
            $table->dropIndex('ppa_merchant_payment_idx');
        });
    }
};
