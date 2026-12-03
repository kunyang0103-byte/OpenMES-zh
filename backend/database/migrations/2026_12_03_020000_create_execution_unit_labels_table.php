<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('execution_unit_labels', function (Blueprint $table) {
            $table->foreignId('card_id')->primary()->constrained('execution_cards')->restrictOnDelete();
            $table->foreignId('work_order_id')->constrained()->restrictOnDelete();
            $table->uuid('request_key');
            $table->string('serial_no', 100);
            $table->foreignId('workstation_id')->constrained()->restrictOnDelete();
            $table->foreignId('prepared_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('prepared_at');
            $table->foreignId('confirmed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('confirmed_at')->nullable();
            $table->unique(['work_order_id', 'request_key'], 'execution_label_request');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('execution_unit_labels');
    }
};
