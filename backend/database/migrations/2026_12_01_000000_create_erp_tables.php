<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('naming_series', function (Blueprint $table) {
            $table->string('series', 32)->primary();
            $table->unsignedBigInteger('last_number')->default(0);
        });

        Schema::create('documents', function (Blueprint $table) {
            $table->id();
            $table->string('type', 40);
            $table->string('number', 48)->unique();
            $table->string('title', 160);
            $table->json('custom_data');
            $table->unsignedTinyInteger('docstatus')->default(0);
            $table->foreignId('amends_id')->nullable()->unique()->constrained('documents')->restrictOnDelete();
            $table->timestamps();
            $table->index(['type', 'id']);
        });

        Schema::create('ledger_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('document_id')->constrained()->restrictOnDelete();
            $table->string('account', 80);
            $table->bigInteger('amount_cents');
            $table->foreignId('reverses_id')->nullable()->unique()->constrained('ledger_entries')->restrictOnDelete();
            $table->timestamp('created_at');
            $table->index(['account', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ledger_entries');
        Schema::dropIfExists('documents');
        Schema::dropIfExists('naming_series');
    }
};
