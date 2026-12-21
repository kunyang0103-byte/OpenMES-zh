<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('product_types', function (Blueprint $table) {
            $table->string('product_kind', 32)->default('finished');
        });

        Schema::create('execution_semi_finished_receipts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_key')->default(0)->index();
            $table->unsignedBigInteger('card_id')->unique();
            $table->unsignedBigInteger('serial_unit_id')->unique();
            $table->unsignedBigInteger('work_order_id')->index();
            $table->unsignedBigInteger('material_id')->index();
            $table->unsignedBigInteger('material_lot_id')->index();
            $table->unsignedBigInteger('stock_document_id')->index();
            $table->unsignedBigInteger('location_id')->index();
            $table->unsignedBigInteger('received_by');
            $table->timestamp('received_at');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('execution_semi_finished_receipts');
        Schema::table('product_types', function (Blueprint $table) {
            $table->dropColumn('product_kind');
        });
    }
};
