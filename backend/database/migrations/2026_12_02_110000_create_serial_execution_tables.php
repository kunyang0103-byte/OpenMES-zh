<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('execution_boms', function (Blueprint $t) {
            $t->id();
            $t->foreignId('product_revision_id')->unique()->constrained()->restrictOnDelete();
            $t->string('source_ref', 120);
            $t->timestamp('snapshot_at');
            $t->json('materials');
        });
        Schema::create('execution_recipes', function (Blueprint $t) {
            $t->id();
            $t->foreignId('product_revision_id')->unique()->constrained()->restrictOnDelete();
            $t->json('rules');
            $t->json('fqc_checks');
            $t->foreignId('configured_by')->constrained('users');
            $t->foreignId('quality_by')->nullable()->constrained('users');
            $t->timestamps();
        });
        Schema::create('execution_releases', function (Blueprint $t) {
            $t->id();
            $t->foreignId('work_order_id')->constrained()->restrictOnDelete();
            $t->foreignId('product_revision_id')->constrained()->restrictOnDelete();
            $t->unsignedInteger('version');
            $t->json('plan');
            $t->foreignId('released_by')->nullable()->constrained('users');
            $t->text('reason')->nullable();
            $t->timestamp('created_at');
            $t->unique(['work_order_id', 'version']);
        });
        Schema::table('work_orders', function (Blueprint $t) {
            $t->foreignId('execution_release_id')->nullable()->constrained('execution_releases')->restrictOnDelete();
        });
        Schema::create('execution_qualifications', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained();
            $t->foreignId('workstation_id')->constrained();
            $t->foreignId('assigned_by')->constrained('users');
            $t->foreignId('approved_by')->nullable()->constrained('users');
            $t->date('valid_until');
            $t->timestamps();
            $t->unique(['user_id', 'workstation_id']);
        });
        Schema::create('execution_extra_requests', function (Blueprint $t) {
            $t->id();
            $t->foreignId('work_order_id')->constrained();
            $t->foreignId('material_id')->constrained();
            $t->decimal('quantity', 15, 3);
            $t->text('reason');
            $t->foreignId('requested_by')->constrained('users');
            $t->foreignId('engineering_by')->nullable()->constrained('users');
            $t->foreignId('quality_by')->nullable()->constrained('users');
            $t->timestamps();
        });
        Schema::create('execution_transfers', function (Blueprint $t) {
            $t->id();
            $t->foreignId('work_order_id')->constrained();
            $t->foreignId('release_id')->constrained('execution_releases');
            $t->foreignId('material_lot_id')->constrained();
            $t->foreignId('stock_document_id')->unique()->constrained();
            $t->decimal('quantity', 15, 3);
            $t->decimal('returned_qty', 15, 3)->default(0);
            $t->string('reference', 100);
            $t->foreignId('issued_by')->constrained('users');
            $t->foreignId('signed_by')->nullable()->constrained('users');
            $t->timestamp('signed_at')->nullable();
            $t->timestamp('created_at');
            $t->unique(['work_order_id', 'reference']);
        });
        Schema::create('execution_returns', function (Blueprint $t) {
            $t->id();
            $t->foreignId('transfer_id')->constrained('execution_transfers');
            $t->foreignId('stock_document_id')->unique()->constrained();
            $t->decimal('quantity', 15, 3);
            $t->string('reference', 100);
            $t->text('reason');
            $t->foreignId('returned_by')->constrained('users');
            $t->timestamp('created_at');
            $t->unique(['transfer_id', 'reference']);
        });
        Schema::create('execution_cards', function (Blueprint $t) {
            $t->id();
            $t->foreignId('work_order_id')->constrained();
            $t->foreignId('release_id')->constrained('execution_releases');
            $t->foreignId('serial_unit_id')->unique()->constrained();
            $t->foreignId('batch_id')->constrained();
            $t->unsignedInteger('ordinal');
            $t->unsignedInteger('cycle')->default(1);
            $t->timestamp('completed_at')->nullable();
            $t->timestamp('fqc_at')->nullable();
            $t->foreignId('fqc_by')->nullable()->constrained('users');
            $t->json('fqc_results')->nullable();
            $t->timestamps();
            $t->unique(['work_order_id', 'ordinal']);
        });
        Schema::create('execution_passes', function (Blueprint $t) {
            $t->id();
            $t->foreignId('card_id')->constrained('execution_cards');
            $t->unsignedInteger('step_no');
            $t->unsignedInteger('cycle');
            $t->foreignId('started_by')->nullable()->constrained('users');
            $t->timestamp('started_at')->nullable();
            $t->foreignId('finished_by')->nullable()->constrained('users');
            $t->timestamp('finished_at')->nullable();
            $t->json('checks')->nullable();
            $t->timestamp('invalidated_at')->nullable();
            $t->unique(['card_id', 'step_no', 'cycle']);
        });
        Schema::create('execution_holds', function (Blueprint $t) {
            $t->id();
            $t->foreignId('batch_id')->constrained();
            $t->foreignId('card_id')->nullable()->constrained('execution_cards');
            $t->string('kind', 24);
            $t->unsignedInteger('step_no');
            $t->text('reason');
            $t->foreignId('raised_by')->constrained('users');
            $t->foreignId('cleared_by')->nullable()->constrained('users');
            $t->text('clear_reason')->nullable();
            $t->timestamp('cleared_at')->nullable();
            $t->timestamp('created_at');
            $t->index(['batch_id', 'card_id', 'cleared_at']);
        });
        Schema::create('execution_ipqc', function (Blueprint $t) {
            $t->id();
            $t->foreignId('card_id')->constrained('execution_cards');
            $t->unsignedInteger('step_no');
            $t->unsignedInteger('cycle');
            $t->boolean('passed');
            $t->text('observations');
            $t->foreignId('inspector_id')->constrained('users');
            $t->timestamp('created_at');
        });
        Schema::create('execution_reworks', function (Blueprint $t) {
            $t->id();
            $t->foreignId('card_id')->constrained('execution_cards');
            $t->unsignedInteger('target_step');
            $t->unsignedInteger('test_step');
            $t->text('reason');
            $t->string('status', 24);
            $t->foreignId('opened_by')->constrained('users');
            $t->foreignId('claimed_by')->nullable()->constrained('users');
            $t->timestamp('claimed_at')->nullable();
            $t->text('repair_notes')->nullable();
            $t->timestamp('repaired_at')->nullable();
            $t->timestamp('closed_at')->nullable();
            $t->timestamps();
        });
        Schema::create('execution_tests', function (Blueprint $t) {
            $t->id();
            $t->foreignId('card_id')->constrained('execution_cards');
            $t->foreignId('history_id')->unique()->constrained('unit_step_history');
            $t->unsignedInteger('step_no');
            $t->unsignedInteger('cycle');
            $t->string('run_key', 120);
            $t->string('verdict', 20);
            $t->timestamp('tested_at', 6);
            $t->string('source', 20);
            $t->string('evidence_path')->nullable();
            $t->string('evidence_sha256', 64)->nullable();
            $t->text('reason')->nullable();
            $t->unique(['card_id', 'run_key']);
        });
        Schema::create('execution_stock_units', function (Blueprint $t) {
            $t->id();
            $t->foreignId('card_id')->unique()->constrained('execution_cards');
            $t->foreignId('stock_document_id')->constrained();
            $t->foreignId('location_id')->constrained('receiving_locations');
        });
        Schema::create('execution_sales_lines', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('tenant_key')->default(0);
            $t->string('order_no', 80);
            $t->string('line_no', 40);
            $t->string('customer_code', 80);
            $t->foreignId('product_type_id')->constrained();
            $t->string('revision', 80);
            $t->unsignedInteger('quantity');
            $t->boolean('active');
            $t->timestamp('snapshot_at');
            $t->unique(['tenant_key', 'order_no', 'line_no']);
        });
        Schema::create('execution_dispatch_units', function (Blueprint $t) {
            $t->id();
            $t->foreignId('shipment_id')->constrained();
            $t->foreignId('sales_line_id')->constrained('execution_sales_lines');
            $t->foreignId('card_id')->unique()->constrained('execution_cards');
            $t->foreignId('issue_document_id')->nullable()->constrained('stock_documents');
        });
        Schema::create('receiving_resolutions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('purchase_receipt_id')->unique()->constrained();
            $t->decimal('accepted_qty', 15, 3);
            $t->decimal('held_qty', 15, 3);
            $t->boolean('deviation');
            $t->text('reason');
            $t->foreignId('quality_by')->constrained('users');
            $t->foreignId('engineering_by')->nullable()->constrained('users');
            $t->foreignId('purchasing_by')->nullable()->constrained('users');
            $t->foreignId('held_lot_id')->nullable()->constrained('material_lots');
            $t->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['receiving_resolutions', 'execution_dispatch_units', 'execution_sales_lines', 'execution_stock_units',
            'execution_tests', 'execution_reworks', 'execution_ipqc', 'execution_holds', 'execution_passes', 'execution_cards',
            'execution_returns', 'execution_transfers', 'execution_extra_requests', 'execution_qualifications'] as $name) {
            Schema::dropIfExists($name);
        }
        Schema::table('work_orders', fn (Blueprint $t) => $t->dropConstrainedForeignId('execution_release_id'));
        foreach (['execution_releases', 'execution_recipes', 'execution_boms'] as $name) {
            Schema::dropIfExists($name);
        }
    }
};
