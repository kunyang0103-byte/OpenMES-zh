<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('purchase_delivery_lines', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_key');
            $table->string('supplier_code', 80);
            $table->string('delivery_no', 80);
            $table->string('delivery_line_no', 40);
            $table->json('source_line');
            $table->timestamp('snapshot_at');
            $table->unique(['tenant_key', 'supplier_code', 'delivery_no', 'delivery_line_no'], 'purchase_delivery_source_key');
        });

        Schema::create('purchase_intake_standards', function (Blueprint $table) {
            $table->id();
            $table->foreignId('material_id')->constrained()->restrictOnDelete();
            $table->string('revision', 80);
            $table->string('mode', 20);
            $table->string('certificate_name', 120)->nullable();
            $table->foreignId('published_by_id')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at');
            $table->index(['material_id', 'revision']);
        });

        Schema::table('purchase_receipts', function (Blueprint $table) {
            $table->unsignedBigInteger('purchase_order_line_id')->nullable()->change();
            $table->unsignedBigInteger('inspection_id')->nullable()->change();
            $table->string('intake_code', 30)->nullable()->unique();
            $table->json('source_line')->nullable();
            $table->json('supplier_lots')->nullable();
            $table->decimal('expected_qty', 15, 3)->nullable();
            $table->string('intake_hold', 40)->nullable();
            $table->foreignId('intake_standard_id')->nullable()->constrained('purchase_intake_standards')->restrictOnDelete();
            $table->foreignId('purchase_reviewed_by_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('purchase_reviewed_at')->nullable();
            $table->string('purchase_review_note', 500)->nullable();
            $table->string('certificate_ref', 150)->nullable();
            $table->foreignId('certificate_recorded_by_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('certificate_recorded_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('purchase_receipts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('intake_standard_id');
            $table->dropConstrainedForeignId('purchase_reviewed_by_id');
            $table->dropConstrainedForeignId('certificate_recorded_by_id');
            $table->dropUnique(['intake_code']);
            $table->dropColumn(['intake_code', 'source_line', 'supplier_lots', 'expected_qty', 'intake_hold',
                'purchase_reviewed_at', 'purchase_review_note', 'certificate_ref', 'certificate_recorded_at']);
            $table->unsignedBigInteger('purchase_order_line_id')->nullable(false)->change();
            $table->unsignedBigInteger('inspection_id')->nullable(false)->change();
        });
        Schema::dropIfExists('purchase_intake_standards');
        Schema::dropIfExists('purchase_delivery_lines');
    }
};
