<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('receiving_supplier_returns', function (Blueprint $t) {
            $t->id();
            $t->foreignId('purchase_receipt_id')->constrained();
            $t->string('reference', 100);
            $t->decimal('quantity', 15, 3);
            $t->text('reason');
            $t->foreignId('returned_by')->constrained('users');
            $t->timestamp('created_at');
            $t->unique(['purchase_receipt_id', 'reference']);
        });
        Schema::create('execution_erp_receipt_links', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('tenant_key');
            $t->string('source_ref', 100);
            $t->foreignId('stock_document_id')->unique()->constrained();
            $t->unique(['tenant_key', 'source_ref']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('execution_erp_receipt_links');
        Schema::dropIfExists('receiving_supplier_returns');
    }
};
