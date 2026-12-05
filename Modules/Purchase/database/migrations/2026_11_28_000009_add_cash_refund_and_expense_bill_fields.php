<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('purchase_returns')) {
            Schema::table('purchase_returns', function (Blueprint $table) {
                if (! Schema::hasColumn('purchase_returns', 'refund_method')) {
                    $table->string('refund_method', 30)->nullable()->after('settlement_method');
                }
                if (! Schema::hasColumn('purchase_returns', 'refund_account_name')) {
                    $table->string('refund_account_name', 100)->nullable()->after('refund_method');
                }
                if (! Schema::hasColumn('purchase_returns', 'refund_reference_number')) {
                    $table->string('refund_reference_number', 80)->nullable()->after('refund_account_name');
                }
                if (! Schema::hasColumn('purchase_returns', 'refund_received_at')) {
                    $table->date('refund_received_at')->nullable()->after('refund_reference_number');
                }
                if (! Schema::hasColumn('purchase_returns', 'refund_amount')) {
                    $table->decimal('refund_amount', 18, 4)->nullable()->after('refund_received_at');
                }
            });
        }

        if (Schema::hasTable('purchase_invoices')) {
            Schema::table('purchase_invoices', function (Blueprint $table) {
                if (! Schema::hasColumn('purchase_invoices', 'invoice_type')) {
                    $table->string('invoice_type', 20)->default('goods')->after('document_number');
                }
            });
        }

        if (Schema::hasTable('purchase_invoice_items')) {
            Schema::table('purchase_invoice_items', function (Blueprint $table) {
                if (! Schema::hasColumn('purchase_invoice_items', 'description')) {
                    $table->string('description', 255)->nullable()->after('unit_id');
                }
                if (! Schema::hasColumn('purchase_invoice_items', 'expense_category')) {
                    $table->string('expense_category', 80)->nullable()->after('description');
                }
            });

            if (DB::getDriverName() === 'pgsql') {
                DB::statement('ALTER TABLE purchase_invoice_items ALTER COLUMN goods_receipt_id DROP NOT NULL');
                DB::statement('ALTER TABLE purchase_invoice_items ALTER COLUMN goods_receipt_item_id DROP NOT NULL');
                DB::statement('ALTER TABLE purchase_invoice_items ALTER COLUMN product_variant_id DROP NOT NULL');
                DB::statement('ALTER TABLE purchase_invoice_items ALTER COLUMN unit_id DROP NOT NULL');
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('purchase_invoice_items')) {
            Schema::table('purchase_invoice_items', function (Blueprint $table) {
                foreach (['expense_category', 'description'] as $col) {
                    if (Schema::hasColumn('purchase_invoice_items', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }

        if (Schema::hasTable('purchase_invoices') && Schema::hasColumn('purchase_invoices', 'invoice_type')) {
            Schema::table('purchase_invoices', function (Blueprint $table) {
                $table->dropColumn('invoice_type');
            });
        }

        if (Schema::hasTable('purchase_returns')) {
            Schema::table('purchase_returns', function (Blueprint $table) {
                foreach (['refund_amount', 'refund_received_at', 'refund_reference_number', 'refund_account_name', 'refund_method'] as $col) {
                    if (Schema::hasColumn('purchase_returns', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }
    }
};
