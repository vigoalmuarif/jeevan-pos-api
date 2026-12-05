<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('purchase_approval_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained('merchants')->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->string('document_type', 32); // purchase_order | purchase_request
            $table->unsignedSmallInteger('level')->default(1);
            $table->string('name', 100);
            $table->decimal('min_amount', 15, 2)->nullable();
            $table->decimal('max_amount', 15, 2)->nullable();
            $table->unsignedBigInteger('role_id')->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['merchant_id', 'document_type', 'is_active', 'level'], 'purchase_approval_rules_lookup_idx');
            $table->index(['merchant_id', 'role_id'], 'purchase_approval_rules_role_idx');
        });

        Schema::create('purchase_approval_steps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained('merchants')->cascadeOnDelete();
            $table->string('approvable_type', 32); // purchase_order | purchase_request
            $table->unsignedBigInteger('approvable_id');
            $table->foreignId('approval_rule_id')->nullable()->constrained('purchase_approval_rules')->nullOnDelete();
            $table->unsignedSmallInteger('cycle')->default(1);
            $table->unsignedSmallInteger('level')->default(1);
            $table->string('label', 100);
            $table->unsignedBigInteger('role_id')->nullable();
            $table->string('role_name', 100)->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 24)->default('waiting'); // waiting | pending | approved | rejected | revision_requested | superseded
            $table->foreignId('acted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('acted_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['merchant_id', 'approvable_type', 'approvable_id', 'cycle', 'level'], 'purchase_approval_steps_doc_idx');
            $table->index(['merchant_id', 'approvable_type', 'approvable_id', 'status'], 'purchase_approval_steps_status_idx');
        });

        if (Schema::hasTable('purchase_orders')) {
            Schema::table('purchase_orders', function (Blueprint $table) {
                if (! Schema::hasColumn('purchase_orders', 'submitted_at')) {
                    $table->timestamp('submitted_at')->nullable()->after('notes');
                }
                if (! Schema::hasColumn('purchase_orders', 'submitted_by')) {
                    $table->foreignId('submitted_by')->nullable()->after('submitted_at')->constrained('users')->nullOnDelete();
                }
                if (! Schema::hasColumn('purchase_orders', 'rejected_at')) {
                    $table->timestamp('rejected_at')->nullable()->after('approved_by');
                }
                if (! Schema::hasColumn('purchase_orders', 'rejected_by')) {
                    $table->foreignId('rejected_by')->nullable()->after('rejected_at')->constrained('users')->nullOnDelete();
                }
                if (! Schema::hasColumn('purchase_orders', 'reject_reason')) {
                    $table->string('reject_reason', 255)->nullable()->after('rejected_by');
                }
                if (! Schema::hasColumn('purchase_orders', 'revision_notes')) {
                    $table->text('revision_notes')->nullable()->after('reject_reason');
                }
            });

            if (DB::getDriverName() === 'pgsql') {
                DB::statement('ALTER TABLE purchase_orders ALTER COLUMN status TYPE VARCHAR(30)');
                DB::statement('ALTER TABLE purchase_orders DROP CONSTRAINT IF EXISTS purchase_orders_status_check');
                DB::statement("ALTER TABLE purchase_orders ADD CONSTRAINT purchase_orders_status_check CHECK (status IN ('draft','pending_approval','revision_requested','approved','rejected','partially_received','received','closed','cancelled'))");
            }
        }

        if (Schema::hasTable('purchase_requests')) {
            Schema::table('purchase_requests', function (Blueprint $table) {
                if (! Schema::hasColumn('purchase_requests', 'revision_notes')) {
                    $table->text('revision_notes')->nullable()->after('reject_reason');
                }
            });

            if (DB::getDriverName() === 'pgsql') {
                DB::statement('ALTER TABLE purchase_requests ALTER COLUMN status TYPE VARCHAR(30)');
                DB::statement('ALTER TABLE purchase_requests DROP CONSTRAINT IF EXISTS purchase_requests_status_check');
                DB::statement("ALTER TABLE purchase_requests ADD CONSTRAINT purchase_requests_status_check CHECK (status IN ('draft','submitted','revision_requested','approved','rejected','partially_ordered','ordered','closed','cancelled'))");
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('purchase_requests')) {
            if (DB::getDriverName() === 'pgsql') {
                DB::statement('ALTER TABLE purchase_requests DROP CONSTRAINT IF EXISTS purchase_requests_status_check');
                DB::statement("ALTER TABLE purchase_requests ADD CONSTRAINT purchase_requests_status_check CHECK (status IN ('draft','submitted','approved','rejected','partially_ordered','ordered','closed','cancelled'))");
            }
            Schema::table('purchase_requests', function (Blueprint $table) {
                if (Schema::hasColumn('purchase_requests', 'revision_notes')) {
                    $table->dropColumn('revision_notes');
                }
            });
        }

        if (Schema::hasTable('purchase_orders')) {
            if (DB::getDriverName() === 'pgsql') {
                DB::statement('ALTER TABLE purchase_orders DROP CONSTRAINT IF EXISTS purchase_orders_status_check');
                DB::statement("ALTER TABLE purchase_orders ADD CONSTRAINT purchase_orders_status_check CHECK (status IN ('draft','approved','partially_received','received','closed','cancelled'))");
            }
            Schema::table('purchase_orders', function (Blueprint $table) {
                foreach (['submitted_by', 'rejected_by'] as $fkCol) {
                    if (Schema::hasColumn('purchase_orders', $fkCol)) {
                        $table->dropConstrainedForeignId($fkCol);
                    }
                }
                foreach (['submitted_at', 'rejected_at', 'reject_reason', 'revision_notes'] as $col) {
                    if (Schema::hasColumn('purchase_orders', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }

        Schema::dropIfExists('purchase_approval_steps');
        Schema::dropIfExists('purchase_approval_rules');
    }
};
