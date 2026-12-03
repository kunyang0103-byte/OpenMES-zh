<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('execution_engineering_changes', function (Blueprint $table) {
            $table->foreignId('change_request_id')->primary()->constrained('work_order_change_requests')->restrictOnDelete();
            $table->foreignId('previous_release_id')->constrained('execution_releases')->restrictOnDelete();
            $table->foreignId('target_release_id')->constrained('execution_releases')->restrictOnDelete();
            $table->json('target_snapshot');
            $table->string('prior_order_status', 30);
            $table->boolean('quality_required');
            $table->foreignId('quality_signed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('quality_signed_at')->nullable();
            $table->json('impact');
        });

        Schema::create('execution_engineering_unit_dispositions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('change_request_id')->constrained('work_order_change_requests')->restrictOnDelete();
            $table->foreignId('card_id')->constrained('execution_cards')->restrictOnDelete();
            $table->foreignId('prior_release_id')->constrained('execution_releases')->restrictOnDelete();
            $table->foreignId('prior_batch_id')->constrained('batches')->restrictOnDelete();
            $table->foreignId('hold_id')->nullable()->constrained('execution_holds')->restrictOnDelete();
            $table->string('disposition', 24);
            $table->string('resolution', 24)->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->unique(['change_request_id', 'card_id'], 'execution_engineering_unit_once');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('execution_engineering_unit_dispositions');
        Schema::dropIfExists('execution_engineering_changes');
    }
};
