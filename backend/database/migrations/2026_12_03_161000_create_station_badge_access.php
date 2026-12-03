<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('station_badges', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('worker_id')->constrained()->cascadeOnDelete();
            $table->string('fingerprint', 64)->nullable()->unique();
            $table->timestamps();
        });

        Schema::create('station_terminals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('workstation_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('token_hash', 64)->nullable()->unique();
            $table->timestamp('bound_at')->nullable();
            $table->foreignId('active_user_id')->nullable()->unique()->constrained('users')->nullOnDelete();
            $table->uuid('session_id')->nullable();
            $table->unsignedInteger('revision')->default(0);
            $table->unsignedBigInteger('opened_at')->nullable();
            $table->unsignedBigInteger('expires_at')->nullable()->index();
            $table->unsignedBigInteger('last_badge_id')->nullable();
            $table->unsignedBigInteger('last_badge_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('station_terminals');
        Schema::dropIfExists('station_badges');
    }
};
