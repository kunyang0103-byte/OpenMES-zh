<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('execution_time_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pass_id')->constrained('execution_passes')->restrictOnDelete();
            $table->foreignId('workstation_id')->constrained()->restrictOnDelete();
            $table->foreignId('coordinator_id')->constrained('users')->restrictOnDelete();
            $table->string('state', 20);
            $table->unsignedInteger('revision')->default(0);
            $table->text('handoff_note')->nullable();
            $table->timestamp('shift_started_at');
            $table->timestamp('shift_ends_at');
            $table->timestamps();
        });

        Schema::create('execution_time_segments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('run_id')->constrained('execution_time_runs')->restrictOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('shift_id')->nullable()->constrained()->nullOnDelete();
            $table->string('shift_name', 100);
            $table->date('business_date');
            $table->timestamp('shift_started_at');
            $table->timestamp('shift_ends_at');
            $table->timestamp('started_at');
            $table->timestamp('ended_at')->nullable();
            $table->string('source', 20);
            $table->string('end_reason', 20)->nullable();
            $table->timestamp('superseded_at')->nullable();
            $table->index(['run_id', 'ended_at']);
            $table->index(['user_id', 'started_at']);
            $table->index('business_date');
        });

        Schema::create('execution_time_corrections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pass_id')->constrained('execution_passes')->restrictOnDelete();
            $table->foreignId('workstation_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('segment_id')->nullable()->constrained('execution_time_segments')->restrictOnDelete();
            $table->foreignId('result_id')->nullable()->constrained('execution_time_segments')->restrictOnDelete();
            $table->foreignId('requested_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('started_at');
            $table->timestamp('ended_at');
            $table->text('reason');
            $table->text('review_note')->nullable();
            $table->string('state', 12)->default('pending');
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('execution_time_corrections');
        Schema::dropIfExists('execution_time_segments');
        Schema::dropIfExists('execution_time_runs');
    }
};
