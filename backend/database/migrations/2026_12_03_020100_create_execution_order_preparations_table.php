<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('execution_order_preparations', function (Blueprint $table) {
            $table->foreignId('release_id')->constrained('execution_releases')->restrictOnDelete();
            $table->string('action_key', 48);
            $table->unsignedInteger('step_no');
            $table->foreignId('workstation_id')->constrained()->restrictOnDelete();
            $table->foreignId('performed_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('performed_at');
            $table->primary(['release_id', 'action_key'], 'execution_order_preparation_once');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('execution_order_preparations');
    }
};
