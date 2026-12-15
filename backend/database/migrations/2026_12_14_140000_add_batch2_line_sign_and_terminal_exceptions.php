<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('execution_material_voucher_lines', function (Blueprint $table) {
            $table->boolean('requires_line_sign')->default(true);
        });
        Schema::table('execution_transfers', function (Blueprint $table) {
            $table->boolean('auto_signed')->default(false);
        });
        Schema::create('execution_station_exceptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('line_id')->constrained()->restrictOnDelete();
            $table->foreignId('workstation_id')->constrained()->restrictOnDelete();
            $table->foreignId('work_order_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('serial_unit_id')->nullable()->constrained()->restrictOnDelete();
            $table->unsignedInteger('step_no')->nullable();
            $table->unsignedInteger('cycle')->nullable();
            $table->foreignId('time_run_id')->nullable()->constrained('execution_time_runs')->nullOnDelete();
            $table->string('category', 32);
            $table->string('status', 16)->default('open');
            $table->boolean('paused_clock')->default(false);
            $table->string('unit_code_input', 128)->nullable();
            $table->text('description');
            $table->foreignId('reported_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('started_at');
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->text('resolution_note')->nullable();
            $table->unsignedInteger('duration_seconds')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'workstation_id', 'status'], 'exec_station_exc_ws_status_idx');
            $table->index(['tenant_id', 'serial_unit_id', 'status'], 'exec_station_exc_unit_status_idx');
            $table->index(['tenant_id', 'line_id', 'started_at'], 'exec_station_exc_line_started_idx');
        });
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE execution_station_exceptions ADD CONSTRAINT chk_exec_station_exc_category
                CHECK (category IN ('barcode_unreadable', 'material_shortage', 'equipment_fault', 'process_quality', 'other_stop'))");
            DB::statement("ALTER TABLE execution_station_exceptions ADD CONSTRAINT chk_exec_station_exc_status
                CHECK (status IN ('open', 'resolved'))");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE IF EXISTS execution_station_exceptions DROP CONSTRAINT IF EXISTS chk_exec_station_exc_category');
            DB::statement('ALTER TABLE IF EXISTS execution_station_exceptions DROP CONSTRAINT IF EXISTS chk_exec_station_exc_status');
        }
        Schema::dropIfExists('execution_station_exceptions');
        Schema::table('execution_transfers', fn (Blueprint $table) => $table->dropColumn('auto_signed'));
        Schema::table('execution_material_voucher_lines', fn (Blueprint $table) => $table->dropColumn('requires_line_sign'));
    }
};
