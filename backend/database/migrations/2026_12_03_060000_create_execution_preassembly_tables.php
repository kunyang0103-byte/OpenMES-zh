<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('execution_preassembly_batches', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_key');
            $table->uuid('request_id');
            $table->string('request_hash', 64);
            $table->string('code', 40)->unique();
            $table->foreignId('work_order_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignId('release_id')->constrained('execution_releases')->restrictOnDelete();
            $table->foreignId('product_revision_id')->constrained()->restrictOnDelete();
            $table->foreignId('workstation_id')->constrained()->restrictOnDelete();
            $table->foreignId('location_id')->constrained('receiving_locations')->restrictOnDelete();
            $table->foreignId('requested_release_id')->nullable()->constrained('execution_releases')->restrictOnDelete();
            $table->unsignedInteger('requested_step')->nullable();
            $table->string('requested_feeder', 48)->nullable();
            $table->unsignedInteger('planned_qty');
            $table->boolean('requires_quality');
            $table->string('status', 16)->default('open');
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('inspected_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('inspection_note')->nullable();
            $table->timestamp('inspected_at')->nullable();
            $table->timestamps();
            $table->unique(['tenant_key', 'request_id'], 'pa_batch_request');
            $table->index(['tenant_key', 'product_revision_id', 'workstation_id'], 'pa_batch_catalog');
        });

        Schema::create('execution_preassembly_parts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('preassembly_batch_id')->constrained('execution_preassembly_batches')->restrictOnDelete();
            $table->foreignId('source_card_id')->unique()->constrained('execution_cards')->restrictOnDelete();
            $table->string('code', 32)->unique();
            $table->foreignId('recorded_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('recorded_at');
        });

        Schema::create('execution_preassembly_reservations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('preassembly_batch_id')->constrained('execution_preassembly_batches')->restrictOnDelete();
            $table->foreignId('release_id')->constrained('execution_releases')->restrictOnDelete();
            $table->unsignedInteger('step_no');
            $table->string('feeder_key', 48);
            $table->unsignedInteger('remaining_qty');
            $table->timestamps();
            $table->unique(['preassembly_batch_id', 'release_id', 'step_no', 'feeder_key'], 'pa_reservation_slot');
            $table->index(['release_id', 'step_no', 'feeder_key'], 'pa_reservation_demand');
        });

        Schema::create('execution_preassembly_bindings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('preassembly_part_id')->unique()->constrained('execution_preassembly_parts')->restrictOnDelete();
            $table->foreignId('reservation_id')->constrained('execution_preassembly_reservations')->restrictOnDelete();
            $table->foreignId('card_id')->constrained('execution_cards')->restrictOnDelete();
            $table->unsignedInteger('step_no');
            $table->string('feeder_key', 48);
            $table->foreignId('bound_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('workstation_id')->constrained()->restrictOnDelete();
            $table->timestamp('bound_at');
            $table->index(['card_id', 'step_no', 'feeder_key'], 'pa_binding_target');
        });

        Schema::create('execution_preassembly_allocation_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('preassembly_batch_id')->constrained('execution_preassembly_batches')->restrictOnDelete();
            $table->uuid('request_id');
            $table->foreignId('from_reservation_id')->nullable()->constrained('execution_preassembly_reservations')->restrictOnDelete();
            $table->foreignId('to_reservation_id')->nullable()->constrained('execution_preassembly_reservations')->restrictOnDelete();
            $table->unsignedInteger('quantity');
            $table->text('reason');
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at');
            $table->unique(['preassembly_batch_id', 'request_id'], 'pa_allocation_request');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('execution_preassembly_allocation_events');
        Schema::dropIfExists('execution_preassembly_bindings');
        Schema::dropIfExists('execution_preassembly_reservations');
        Schema::dropIfExists('execution_preassembly_parts');
        Schema::dropIfExists('execution_preassembly_batches');
    }
};
