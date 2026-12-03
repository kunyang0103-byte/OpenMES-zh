<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('execution_transfers', function (Blueprint $table) {
            $table->decimal('received_qty', 15, 3)->nullable();
            $table->decimal('supplemented_qty', 15, 3)->default(0);
            $table->decimal('written_off_qty', 15, 3)->default(0);
        });

        Schema::create('execution_transfer_adjustments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('transfer_id')->constrained('execution_transfers');
            $table->string('kind', 16);
            $table->decimal('quantity', 15, 3);
            $table->string('reference', 100);
            $table->text('reason');
            $table->foreignId('recorded_by')->constrained('users');
            $table->timestamp('created_at');
            $table->unique(['transfer_id', 'reference'], 'execution_transfer_adjustment_reference_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('execution_transfer_adjustments');
        Schema::table('execution_transfers', function (Blueprint $table) {
            $table->dropColumn(['received_qty', 'supplemented_qty', 'written_off_qty']);
        });
    }
};
