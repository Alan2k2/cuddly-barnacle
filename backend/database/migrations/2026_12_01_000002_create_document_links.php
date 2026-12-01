<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('document_links', function (Blueprint $table) {
            $table->foreignId('source_id')->constrained('documents')->restrictOnDelete();
            $table->foreignId('target_id')->constrained('documents')->restrictOnDelete();
            $table->string('field', 64);
            $table->date('starts_on')->nullable();
            $table->date('ends_on')->nullable();
            $table->primary(['source_id', 'field']);
            $table->index(['target_id', 'field', 'starts_on', 'ends_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('document_links');
    }
};
