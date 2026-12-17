<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('material_tracking_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('material_id')->constrained('materials')->restrictOnDelete();
            $table->string('from_type', 10);
            $table->string('to_type', 10);
            $table->string('reason', 500);
            $table->string('source', 20);
            $table->json('impact');
            $table->foreignId('performed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('performed_at', 6);
            $table->timestamps(6);

            $table->index('tenant_id');
            $table->index(['tenant_id', 'material_id', 'performed_at'], 'material_tracking_history_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('material_tracking_changes');
    }
};
