<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('receiving_resolutions', function (Blueprint $table) {
            $table->json('batch_allocations')->nullable();
        });
        Schema::table('receiving_supplier_returns', function (Blueprint $table) {
            $table->string('supplier_batch', 100)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('receiving_supplier_returns', fn (Blueprint $table) => $table->dropColumn('supplier_batch'));
        Schema::table('receiving_resolutions', fn (Blueprint $table) => $table->dropColumn('batch_allocations'));
    }
};
