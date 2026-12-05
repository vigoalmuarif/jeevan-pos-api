<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('purchase_invoices', function (Blueprint $table) {
            $table->index(['merchant_id', 'invoice_date'], 'pi_merchant_invoice_date_idx');
            $table->index(['merchant_id', 'invoice_type'], 'pi_merchant_invoice_type_idx');
        });
    }

    public function down(): void
    {
        Schema::table('purchase_invoices', function (Blueprint $table) {
            $table->dropIndex('pi_merchant_invoice_date_idx');
            $table->dropIndex('pi_merchant_invoice_type_idx');
        });
    }
};
