<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('execution_erp_voucher_sync_batches', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->nullable()->index();
            $table->unsignedBigInteger('tenant_key')->default(0);
            $table->foreignId('voucher_id')->constrained('execution_material_vouchers');
            $table->foreignId('work_order_id')->constrained('work_orders');
            $table->string('mode', 24);
            $table->string('match_type', 24);
            $table->string('group_key', 160);
            $table->string('erp_voucher_no', 128)->nullable();
            $table->string('erp_job_no', 100)->nullable();
            $table->string('erp_project_no', 100)->nullable();
            $table->string('bound_erp_job_no', 100)->nullable();
            $table->jsonb('previous_voucher_erp_state')->nullable();
            $table->jsonb('external_references');
            $table->jsonb('transfer_ids');
            $table->jsonb('stock_document_ids');
            $table->jsonb('snapshot_rows');
            $table->foreignId('synced_by')->nullable()->constrained('users');
            $table->timestamp('synced_at');
            $table->foreignId('rolled_back_by')->nullable()->constrained('users');
            $table->timestamp('rolled_back_at')->nullable();
            $table->text('rollback_reason')->nullable();
            $table->timestamps();
            $table->index(['tenant_key', 'voucher_id', 'rolled_back_at'], 'exec_erp_voucher_batch_active');
        });
        Schema::create('execution_erp_dispatch_claims', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->nullable();
            $table->unsignedBigInteger('tenant_key')->default(0);
            $table->string('erp_external_key', 120);
            $table->foreignId('work_order_id')->constrained('work_orders');
            $table->foreignId('voucher_id')->nullable()->constrained('execution_material_vouchers');
            $table->unsignedBigInteger('sync_batch_id')->nullable()->index();
            $table->timestamp('created_at')->nullable();
            $table->unique(['tenant_key', 'erp_external_key'], 'exec_erp_dispatch_claims_unique');
        });
        Schema::table('execution_transfers', function (Blueprint $table) {
            $table->unsignedBigInteger('erp_sync_batch_id')->nullable()->index();
        });

        DB::table('execution_transfers as t')->join('work_orders as w', 'w.id', '=', 't.work_order_id')
            ->leftJoin('execution_material_voucher_lines as l', 'l.id', '=', 't.voucher_line_id')
            ->whereNotNull('t.erp_external_key')
            ->select('t.id', 'w.tenant_id', 't.erp_external_key', 't.work_order_id', 'l.voucher_id', 't.created_at')
            ->chunkById(100, function ($rows) {
                DB::table('execution_erp_dispatch_claims')->insertOrIgnore($rows->map(fn ($row) => [
                    'tenant_id' => $row->tenant_id, 'tenant_key' => $row->tenant_id ?? 0,
                    'erp_external_key' => $row->erp_external_key, 'work_order_id' => $row->work_order_id,
                    'voucher_id' => $row->voucher_id, 'created_at' => $row->created_at,
                ])->all());
            }, 't.id', 'id');
    }

    public function down(): void
    {
        Schema::table('execution_transfers', fn (Blueprint $table) => $table->dropIndex(['erp_sync_batch_id']));
        Schema::table('execution_transfers', fn (Blueprint $table) => $table->dropColumn('erp_sync_batch_id'));
        Schema::dropIfExists('execution_erp_dispatch_claims');
        Schema::dropIfExists('execution_erp_voucher_sync_batches');
    }
};
