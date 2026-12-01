<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_balances', function (Blueprint $table) {
            $table->string('sku', 64);
            $table->string('warehouse', 64);
            $table->unsignedBigInteger('quantity');
            $table->primary(['sku', 'warehouse']);
        });

        Schema::create('stock_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('document_id')->constrained()->restrictOnDelete();
            $table->foreignId('order_id')->nullable()->constrained('documents')->restrictOnDelete();
            $table->string('sku', 64);
            $table->string('warehouse', 64);
            $table->bigInteger('quantity');
            $table->foreignId('reverses_id')->nullable()->unique()->constrained('stock_movements')->restrictOnDelete();
            $table->timestamp('created_at');
            $table->index(['order_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_movements');
        Schema::dropIfExists('stock_balances');
    }
};
