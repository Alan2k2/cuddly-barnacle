<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('purchase_awards', function (Blueprint $table) {
            $table->foreignId('requisition_id')->constrained('documents')->restrictOnDelete();
            $table->primary('requisition_id');
            $table->foreignId('purchase_order_id')->unique()->constrained('documents')->restrictOnDelete();
        });

        Schema::create('inventory_reorder_rules', function (Blueprint $table) {
            $table->foreignId('document_id')->primary()->constrained('documents')->restrictOnDelete();
            $table->string('sku', 64);
            $table->string('warehouse', 64);
            $table->unsignedBigInteger('minimum');
            $table->unsignedBigInteger('target');
            $table->unique(['sku', 'warehouse']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inventory_reorder_rules');
        Schema::dropIfExists('purchase_awards');
    }
};
