<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('station_operations', function (Blueprint $table) {
            $table->unsignedBigInteger('tenant_key');
            $table->foreignId('actor_id')->constrained('users')->cascadeOnDelete();
            $table->uuid('operation_id');
            $table->char('fingerprint', 64);
            $table->text('destination')->nullable();
            $table->timestamp('recorded_at')->nullable();
            $table->primary(['tenant_key', 'actor_id', 'operation_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('station_operations');
    }
};
