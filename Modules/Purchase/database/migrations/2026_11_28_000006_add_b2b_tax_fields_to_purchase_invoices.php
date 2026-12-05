<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('purchase_invoices', function (Blueprint $table) {
            $table->string('tax_invoice_number', 50)->nullable()->after('supplier_invoice_number');
            $table->date('tax_invoice_date')->nullable()->after('tax_invoice_number');
            $table->string('withholding_tax_type', 20)->nullable()->after('tax_amount');
            $table->decimal('withholding_tax_rate', 5, 2)->default(0)->after('withholding_tax_type');
            $table->decimal('withholding_tax_amount', 18, 4)->default(0)->after('withholding_tax_rate');
        });
    }

    public function down(): void
    {
        Schema::table('purchase_invoices', function (Blueprint $table) {
            $table->dropColumn([
                'tax_invoice_number',
                'tax_invoice_date',
                'withholding_tax_type',
                'withholding_tax_rate',
                'withholding_tax_amount',
            ]);
        });
    }
};
