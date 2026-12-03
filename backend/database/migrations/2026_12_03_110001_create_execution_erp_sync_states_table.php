<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('execution_erp_sync_states', function (Blueprint $table) {
            $table->unsignedBigInteger('tenant_key')->primary();
            $table->timestamp('failed_at')->nullable();
            $table->timestamp('last_success_at')->nullable();
            $table->char('sha256', 64)->nullable();
            $table->timestamp('purchase_at')->nullable();
            $table->timestamp('bom_at')->nullable();
            $table->timestamp('sales_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('execution_erp_sync_states');
    }
};
