<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('execution_erp_sync_states', function (Blueprint $table) {
            $table->timestamp('inventory_at')->nullable();
            $table->timestamp('receiving_at')->nullable();
            $table->timestamp('material_dispatch_at')->nullable();
            $table->timestamp('finished_outbound_at')->nullable();
            $table->unsignedBigInteger('last_run_id')->nullable();
            $table->string('last_error', 500)->nullable();
        });

        Schema::create('execution_erp_sync_runs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_key');
            $table->foreignId('tenant_id')->nullable()->constrained('tenants')->nullOnDelete();
            $table->string('trigger', 24);
            $table->string('source_scope', 32);
            $table->string('status', 24);
            $table->foreignId('triggered_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('snapshot_at')->nullable();
            $table->char('sha256', 64)->nullable();
            $table->json('summary')->nullable();
            $table->json('error_samples')->nullable();
            $table->string('error_message', 500)->nullable();
            $table->timestamp('started_at');
            $table->timestamp('finished_at')->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->timestamps();

            $table->index(['tenant_key', 'id']);
            $table->index(['tenant_key', 'status']);
        });

        Schema::create('execution_erp_inbound_links', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_key');
            $table->string('erp_receipt_no', 100);
            $table->foreignId('stock_document_id')->unique()->constrained('stock_documents');
            $table->foreignId('material_id')->constrained('materials');
            $table->foreignId('material_lot_id')->constrained('material_lots');
            $table->foreignId('warehouse_id')->constrained('warehouses');
            $table->decimal('quantity', 15, 4);
            $table->boolean('booked_at_source')->default(false);
            $table->timestamp('received_at')->nullable();
            $table->timestamp('created_at');
            $table->unique(['tenant_key', 'erp_receipt_no'], 'erp_inbound_tenant_receipt_unique');
        });

        Schema::create('execution_erp_outbound_links', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_key');
            $table->string('erp_outbound_no', 120);
            $table->string('target_type', 24);
            $table->unsignedBigInteger('target_id');
            $table->string('sales_order_no', 100)->nullable();
            $table->timestamp('outbound_at')->nullable();
            $table->timestamp('created_at');
            $table->unique(['tenant_key', 'target_type', 'target_id'], 'erp_outbound_tenant_target_unique');
            $table->index(['tenant_key', 'erp_outbound_no'], 'erp_outbound_tenant_ref_idx');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE execution_erp_sync_runs ADD CONSTRAINT chk_erp_sync_runs_trigger CHECK (\"trigger\" IN ('schedule', 'manual', 'cli'))");
            DB::statement("ALTER TABLE execution_erp_sync_runs ADD CONSTRAINT chk_erp_sync_runs_status CHECK (status IN ('running', 'succeeded', 'partial', 'failed'))");
            DB::statement("ALTER TABLE execution_erp_outbound_links ADD CONSTRAINT chk_erp_outbound_links_target CHECK (target_type IN ('shipment', 'stock_document'))");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('execution_erp_outbound_links');
        Schema::dropIfExists('execution_erp_inbound_links');
        Schema::dropIfExists('execution_erp_sync_runs');

        Schema::table('execution_erp_sync_states', function (Blueprint $table) {
            $table->dropColumn(['inventory_at', 'receiving_at', 'material_dispatch_at', 'finished_outbound_at', 'last_run_id', 'last_error']);
        });
    }
};
