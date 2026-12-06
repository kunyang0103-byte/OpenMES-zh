<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('receiving_locations', function (Blueprint $table) {
            $table->boolean('is_quarantine')->default(false);
        });
        Schema::table('stock_documents', function (Blueprint $table) {
            $table->jsonb('voucher_erp_stamp')->nullable();
        });
        $this->setReferenceLengths(128);

        Schema::create('execution_bad_part_cases', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('case_no', 64);
            $table->foreignId('work_order_id')->constrained()->restrictOnDelete();
            $table->foreignId('card_id')->nullable()->constrained('execution_cards')->restrictOnDelete();
            $table->foreignId('serial_unit_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('step_no')->nullable();
            $table->unsignedInteger('cycle')->nullable();
            $table->foreignId('removed_component_id')->nullable()->constrained('serial_unit_components')->restrictOnDelete();
            $table->foreignId('material_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('material_code')->nullable();
            $table->string('material_revision')->nullable();
            $table->string('defective_identifier', 128)->nullable();
            $table->decimal('quantity', 18, 4)->default(1);
            $table->string('defect_category', 64)->nullable();
            $table->text('defect_reason');
            $table->enum('status', ['registered', 'quarantined', 'reissue_requested', 'reissued', 'reinstalled', 'retested', 'closed', 'cancelled'])->default('registered');
            $table->foreignId('quarantine_location_id')->nullable()->constrained('receiving_locations')->restrictOnDelete();
            $table->string('quarantine_bin_code', 128)->nullable();
            $table->foreignId('quarantine_scanned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('quarantine_scanned_at')->nullable();
            $table->string('replacement_identifier', 128)->nullable();
            $table->foreignId('replacement_binding_id')->nullable()->constrained('serial_unit_components')->restrictOnDelete();
            $table->jsonb('replacement_binding_ids')->nullable();
            $table->unsignedBigInteger('replacement_binding_after_id')->default(0);
            $table->foreignId('rework_id')->nullable()->constrained('execution_reworks')->restrictOnDelete();
            $table->timestamp('reinstalled_at')->nullable();
            $table->unsignedBigInteger('retest_after_id')->default(0);
            $table->unsignedBigInteger('reinspection_after_id')->default(0);
            $table->foreignId('retest_id')->nullable()->constrained('execution_tests')->restrictOnDelete();
            $table->foreignId('reinspection_id')->nullable()->constrained('execution_ipqc')->restrictOnDelete();
            $table->foreignId('structured_reinspection_hold_id')->nullable()
                ->constrained('execution_holds', indexName: 'bad_part_structured_reinspection_fk')->restrictOnDelete();
            $table->foreignId('reported_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('reported_at');
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('closed_at')->nullable();
            $table->softDeletes();
            $table->foreignId('deleted_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['tenant_id', 'serial_unit_id', 'status'], 'bad_part_unit_status_idx');
            $table->index('removed_component_id');
        });

        Schema::create('execution_material_vouchers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('voucher_no', 64);
            $table->enum('voucher_type', ['auto_on_release', 'production_request', 'emergency_reissue']);
            $table->string('source_key', 128)->nullable();
            $table->foreignId('work_order_id')->constrained()->restrictOnDelete();
            $table->foreignId('execution_release_id')->nullable()->constrained('execution_releases')->restrictOnDelete();
            $table->foreignId('serial_unit_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('line_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('warehouse_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('bad_part_case_id')->nullable()->constrained('execution_bad_part_cases')->restrictOnDelete();
            $table->enum('status', ['requested', 'picking', 'issued', 'partial_received', 'received', 'discrepancy', 'closed', 'cancelled'])->default('requested');
            $table->enum('priority', ['normal', 'urgent'])->default('normal');
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('requested_at');
            $table->foreignId('issued_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('issued_at')->nullable();
            $table->foreignId('received_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('received_at')->nullable();
            $table->string('erp_voucher_no', 128)->nullable();
            $table->enum('erp_sync_status', ['pending', 'posted', 'discrepancy', 'not_required'])->default('pending');
            $table->timestamp('erp_synced_at')->nullable();
            $table->text('erp_notes')->nullable();
            $table->text('notes')->nullable();
            $table->text('cancelled_reason')->nullable();
            $table->text('exception_reason')->nullable();
            $table->softDeletes();
            $table->foreignId('deleted_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['tenant_id', 'status', 'priority'], 'material_voucher_queue_idx');
            $table->index(['work_order_id', 'execution_release_id'], 'material_voucher_release_idx');
        });

        Schema::table('execution_bad_part_cases', function (Blueprint $table) {
            $table->foreignId('emergency_voucher_id')->nullable()->constrained('execution_material_vouchers')->nullOnDelete();
        });

        Schema::create('execution_material_voucher_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('voucher_id')->constrained('execution_material_vouchers')->cascadeOnDelete();
            $table->unsignedInteger('line_no');
            $table->foreignId('material_id')->constrained()->restrictOnDelete();
            $table->string('material_code');
            $table->string('material_name');
            $table->string('material_revision')->nullable();
            $table->unsignedInteger('step_no')->nullable();
            $table->string('uom', 32)->nullable();
            $table->decimal('qty_requested', 18, 4);
            $table->decimal('qty_issued', 18, 4)->default(0);
            $table->decimal('qty_received', 18, 4)->default(0);
            $table->decimal('qty_returned', 18, 4)->default(0);
            $table->decimal('qty_discrepancy', 18, 4)->default(0);
            $table->text('discrepancy_reason')->nullable();
            $table->jsonb('linked_transfer_ids')->nullable();
            $table->jsonb('linked_stock_document_ids')->nullable();
            $table->foreignId('replacement_binding_id')->nullable()->constrained('serial_unit_components')->restrictOnDelete();
            $table->text('notes')->nullable();
            $table->softDeletes();
            $table->foreignId('deleted_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::table('execution_transfers', function (Blueprint $table) {
            $table->foreignId('voucher_line_id')->nullable()->constrained('execution_material_voucher_lines')->nullOnDelete();
            $table->foreignId('replacement_case_id')->nullable()->constrained('execution_bad_part_cases')->restrictOnDelete();
            $table->index('replacement_case_id');
            $table->index('voucher_line_id');
        });

        DB::statement('CREATE UNIQUE INDEX material_voucher_number_live_unique ON execution_material_vouchers (tenant_id, voucher_no) WHERE deleted_at IS NULL');
        DB::statement('CREATE UNIQUE INDEX material_voucher_source_live_unique ON execution_material_vouchers (tenant_id, source_key) WHERE deleted_at IS NULL AND source_key IS NOT NULL');
        DB::statement('CREATE UNIQUE INDEX material_voucher_line_live_unique ON execution_material_voucher_lines (voucher_id, line_no) WHERE deleted_at IS NULL');
        DB::statement('CREATE UNIQUE INDEX bad_part_number_live_unique ON execution_bad_part_cases (tenant_id, case_no) WHERE deleted_at IS NULL');
        DB::statement('CREATE UNIQUE INDEX material_voucher_number_standalone_live_unique ON execution_material_vouchers (voucher_no) WHERE deleted_at IS NULL AND tenant_id IS NULL');
        DB::statement('CREATE UNIQUE INDEX material_voucher_source_standalone_live_unique ON execution_material_vouchers (source_key) WHERE deleted_at IS NULL AND tenant_id IS NULL AND source_key IS NOT NULL');
        DB::statement('CREATE UNIQUE INDEX bad_part_number_standalone_live_unique ON execution_bad_part_cases (case_no) WHERE deleted_at IS NULL AND tenant_id IS NULL');
    }

    public function down(): void
    {
        Schema::table('execution_transfers', function (Blueprint $table) {
            $table->dropIndex(['replacement_case_id']);
            $table->dropIndex(['voucher_line_id']);
            $table->dropConstrainedForeignId('replacement_case_id');
            $table->dropConstrainedForeignId('voucher_line_id');
        });
        Schema::dropIfExists('execution_material_voucher_lines');
        Schema::table('execution_bad_part_cases', function (Blueprint $table) {
            $table->dropConstrainedForeignId('emergency_voucher_id');
        });
        Schema::dropIfExists('execution_material_vouchers');
        Schema::dropIfExists('execution_bad_part_cases');
        Schema::table('receiving_locations', function (Blueprint $table) {
            $table->dropColumn('is_quarantine');
        });
        Schema::table('stock_documents', function (Blueprint $table) {
            $table->dropColumn('voucher_erp_stamp');
        });
        $this->setReferenceLengths(100);
    }

    private function setReferenceLengths(int $length): void
    {
        // SQLite ignores varchar lengths and its table rebuild drops predicates from partial indexes.
        if (DB::getDriverName() !== 'sqlite') {
            Schema::table('receiving_locations', fn (Blueprint $table) => $table->string('code', $length)->change());
            Schema::table('stock_documents', fn (Blueprint $table) => $table->string('erp_reference', $length)->nullable()->change());
        }
    }
};
