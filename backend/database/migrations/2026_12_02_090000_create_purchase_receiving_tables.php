<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('purchase_order_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('organization_code', 40);
            $table->string('order_no', 80);
            $table->string('line_no', 40);
            $table->foreignId('material_id')->constrained()->restrictOnDelete();
            $table->string('supplier_code', 80);
            $table->string('project_no', 80)->nullable();
            $table->string('revision', 80)->nullable();
            $table->decimal('ordered_qty', 15, 3);
            $table->decimal('baseline_received_qty', 15, 3)->default(0);
            $table->boolean('erp_receivable')->default(true);
            $table->timestamp('snapshot_at');
            $table->timestamp('closed_at')->nullable();
            $table->foreignId('closed_by_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('close_reason', 500)->nullable();
            $table->index(['order_no', 'material_id']);
            $table->timestamps();
        });

        Schema::create('receiving_locations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('warehouse_id')->constrained()->restrictOnDelete();
            $table->string('code', 100);
            $table->string('name', 160);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('purchase_receipts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('purchase_order_line_id')->constrained()->restrictOnDelete();
            $table->foreignId('inspection_id')->unique()->constrained()->restrictOnDelete();
            $table->string('supplier_code', 80);
            $table->string('delivery_no', 80);
            $table->string('delivery_line_no', 40);
            $table->date('delivery_date')->nullable();
            $table->string('material_revision', 80)->nullable();
            $table->decimal('received_qty', 15, 3);
            $table->foreignId('received_by_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('receiving_location_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('stock_document_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->foreignId('put_away_by_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('put_away_at')->nullable();
            $table->timestamps();
        });

        foreach ([
            ['purchase_order_lines', 'purchase_line_source', 'organization_code, order_no, line_no'],
            ['receiving_locations', 'receiving_location_code', 'code'],
            ['purchase_receipts', 'purchase_receipt_delivery_row', 'supplier_code, delivery_no, delivery_line_no'],
        ] as [$table, $index, $columns]) {
            DB::statement("CREATE UNIQUE INDEX {$index}_tenant ON {$table} (tenant_id, {$columns}) WHERE tenant_id IS NOT NULL");
            DB::statement("CREATE UNIQUE INDEX {$index}_standalone ON {$table} ({$columns}) WHERE tenant_id IS NULL");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('purchase_receipts');
        Schema::dropIfExists('receiving_locations');
        Schema::dropIfExists('purchase_order_lines');
    }
};
