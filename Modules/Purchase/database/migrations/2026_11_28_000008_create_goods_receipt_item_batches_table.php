<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('goods_receipt_item_batches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained('merchants')->cascadeOnDelete();
            $table->foreignId('goods_receipt_item_id')->constrained('goods_receipt_items')->cascadeOnDelete();
            $table->string('batch_number', 80);
            $table->date('expiry_date')->nullable();
            $table->decimal('unit_quantity', 15, 4);
            $table->decimal('base_quantity', 15, 4);
            $table->string('notes', 255)->nullable();
            $table->timestamps();

            $table->index(['merchant_id', 'goods_receipt_item_id'], 'gr_item_batches_item_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('goods_receipt_item_batches');
    }
};
