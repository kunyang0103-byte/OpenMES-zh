<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workstations', function (Blueprint $table) {
            $table->unsignedInteger('execution_capacity')->default(1);
        });
        Schema::create('execution_workstation_capabilities', function (Blueprint $table) {
            $table->foreignId('workstation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('workstation_type_id')->constrained()->cascadeOnDelete();
            $table->primary(['workstation_id', 'workstation_type_id'], 'execution_ws_capabilities_pk');
        });
        Schema::create('execution_station_claims', function (Blueprint $table) {
            $table->id();
            $table->foreignId('card_id')->constrained('execution_cards');
            $table->unsignedInteger('step_no');
            $table->unsignedInteger('cycle');
            $table->foreignId('workstation_id')->constrained();
            $table->foreignId('claimed_by')->constrained('users');
            $table->timestamp('claimed_at', 6);
            $table->timestamp('released_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->unique(['card_id', 'step_no', 'cycle']);
            $table->index(['workstation_id', 'released_at'], 'execution_station_occupancy_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('execution_station_claims');
        Schema::dropIfExists('execution_workstation_capabilities');
        Schema::table('workstations', fn (Blueprint $table) => $table->dropColumn('execution_capacity'));
    }
};
