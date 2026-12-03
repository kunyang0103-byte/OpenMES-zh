<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('station_terminal_step_state', function (Blueprint $table) {
            $table->foreignId('workstation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('card_id')->constrained('execution_cards')->cascadeOnDelete();
            $table->unsignedInteger('step_no');
            $table->unsignedInteger('cycle');
            $table->timestamp('scanned_at', 6);
            $table->foreignId('finish_requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('presented_by')->nullable()->constrained('users')->nullOnDelete();
            $table->json('inputs')->nullable();
            $table->primary(['workstation_id', 'card_id', 'step_no', 'cycle'], 'station_terminal_step_pk');
        });

        Schema::create('station_terminal_work_receipts', function (Blueprint $table) {
            $table->string('worker_session', 64);
            $table->uuid('operation_id');
            $table->string('digest', 64);
            $table->json('result');
            $table->timestamp('created_at')->index();
            $table->primary(['worker_session', 'operation_id'], 'station_terminal_receipt_pk');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('station_terminal_work_receipts');
        Schema::dropIfExists('station_terminal_step_state');
    }
};
