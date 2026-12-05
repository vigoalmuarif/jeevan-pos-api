<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('kitchen_tickets') && ! Schema::hasColumn('kitchen_tickets', 'batch_number')) {
            Schema::table('kitchen_tickets', function (Blueprint $table) {
                $table->unsignedSmallInteger('batch_number')->default(1)->after('course_number');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('kitchen_tickets') && Schema::hasColumn('kitchen_tickets', 'batch_number')) {
            Schema::table('kitchen_tickets', function (Blueprint $table) {
                $table->dropColumn('batch_number');
            });
        }
    }
};
