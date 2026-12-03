<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('execution_lot_stops', function (Blueprint $table) {
            $table->id();
            $table->foreignId('material_lot_id')->constrained()->restrictOnDelete();
            $table->string('previous_status');
            $table->text('reason');
            $table->foreignId('stopped_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('stopped_at');
            $table->foreignId('released_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('released_at')->nullable();
            $table->text('release_reason')->nullable();
            $table->index(['material_lot_id', 'released_at']);
        });
        Schema::create('execution_lot_stop_lots', function (Blueprint $table) {
            $table->foreignId('stop_id')->constrained('execution_lot_stops')->restrictOnDelete();
            $table->foreignId('material_lot_id')->constrained()->restrictOnDelete();
            $table->primary(['stop_id', 'material_lot_id']);
            $table->index('material_lot_id');
        });
        Schema::create('execution_lot_stop_units', function (Blueprint $table) {
            $table->foreignId('stop_id')->constrained('execution_lot_stops')->restrictOnDelete();
            $table->foreignId('serial_unit_id')->constrained()->restrictOnDelete();
            $table->string('status_at_stop');
            $table->boolean('held');
            $table->primary(['stop_id', 'serial_unit_id']);
            $table->index(['serial_unit_id', 'held']);
        });
        Schema::create('execution_component_recoveries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('binding_id')->nullable()->unique()->constrained('serial_unit_components')->restrictOnDelete();
            $table->unsignedBigInteger('preassembly_binding_id')->nullable()->unique();
            $table->foreignId('approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('approval_reason')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('removed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('removed_at')->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->string('decision')->nullable();
            $table->text('decision_reason')->nullable();
            $table->foreignId('location_id')->nullable()->constrained('receiving_locations')->restrictOnDelete();
            $table->foreignId('recovered_lot_id')->nullable()->constrained('material_lots')->restrictOnDelete();
            $table->foreignId('stock_document_id')->nullable()->constrained('stock_documents')->restrictOnDelete();
        });
        Schema::create('execution_record_corrections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pass_id')->constrained('execution_passes')->restrictOnDelete();
            $table->string('field_key');
            $table->text('original_value');
            $table->text('corrected_value');
            $table->text('reason');
            $table->foreignId('corrected_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('corrected_at');
            $table->index(['pass_id', 'field_key', 'id']);
        });
        $permission = \Spatie\Permission\Models\Permission::findOrCreate(\App\Services\Traceability\ShippedUnitTrace::PERMISSION, 'web');
        \Spatie\Permission\Models\Role::findOrCreate(\App\Services\Traceability\ShippedUnitTrace::ROLE, 'web')->givePermissionTo($permission);
        Schema::create('execution_issue_routing', function (Blueprint $table) {
            $table->foreignId('issue_id')->primary()->constrained()->restrictOnDelete();
            $table->foreignId('serial_unit_id')->constrained()->restrictOnDelete();
            $table->string('owner_area');
            $table->string('impact');
            $table->foreignId('origin_shift_id')->nullable()->constrained('shifts')->nullOnDelete();
            $table->timestamp('created_at');
            $table->index(['serial_unit_id', 'owner_area']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('execution_issue_routing');
        Schema::dropIfExists('execution_record_corrections');
        Schema::dropIfExists('execution_component_recoveries');
        Schema::dropIfExists('execution_lot_stop_units');
        Schema::dropIfExists('execution_lot_stop_lots');
        Schema::dropIfExists('execution_lot_stops');
    }
};
