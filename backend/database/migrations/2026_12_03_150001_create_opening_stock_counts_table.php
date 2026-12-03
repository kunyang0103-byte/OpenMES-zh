<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('opening_stock_counts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->nullable()->constrained()->cascadeOnDelete();
            // Standalone installations share the zero key; NULL is not unique in SQL.
            $table->unsignedBigInteger('tenant_key');
            $table->string('source_reference', 100);
            $table->string('source_row', 80);
            $table->string('quality_state', 20);
            $table->json('initial_count');
            $table->json('review_count')->nullable();
            $table->string('initial_unit', 20)->nullable();
            $table->string('review_unit', 20)->nullable();
            $table->foreignId('recorded_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reviewed_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('lot_number', 100)->nullable();
            $table->foreignId('material_lot_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('stock_document_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->timestamps();

            $table->unique(['tenant_key', 'source_reference', 'source_row'], 'opening_stock_counts_source_unique');
            $table->unique(['tenant_key', 'lot_number'], 'opening_stock_counts_lot_unique');
            $table->index(['tenant_key', 'quality_state', 'id'], 'opening_stock_counts_state_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('opening_stock_counts');
    }
};
