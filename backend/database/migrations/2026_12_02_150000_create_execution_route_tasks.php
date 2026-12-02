<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('execution_route_tasks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('card_id')->constrained('execution_cards')->restrictOnDelete();
            $table->unsignedInteger('cycle');
            $table->unsignedInteger('step_no');
            $table->string('kind', 16);
            $table->string('task_key', 48);
            $table->unsignedBigInteger('tenant_key');
            $table->string('reference', 100)->nullable();
            $table->foreignId('workstation_id')->constrained()->restrictOnDelete();
            $table->foreignId('performed_by')->constrained('users')->restrictOnDelete();
            $table->string('notes', 500)->nullable();
            $table->timestamp('performed_at');
            $table->unique(['card_id', 'cycle', 'step_no', 'kind', 'task_key'], 'execution_task_once');
            $table->unique(['tenant_key', 'reference'], 'execution_preassembly_tag');
        });
        Schema::table('execution_passes', fn (Blueprint $table) => $table->json('production_record')->nullable());
    }

    public function down(): void
    {
        Schema::table('execution_passes', fn (Blueprint $table) => $table->dropColumn('production_record'));
        Schema::dropIfExists('execution_route_tasks');
    }
};
