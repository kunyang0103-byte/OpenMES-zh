<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('execution_test_tasks', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('card_id')->constrained('execution_cards');
            $table->unsignedInteger('step_no');
            $table->unsignedInteger('cycle');
            $table->foreignId('workstation_id')->constrained();
            $table->foreignId('tester_id')->constrained('users');
            $table->timestamp('opened_at', 6);
            $table->unique(['card_id', 'step_no', 'cycle']);
        });

        Schema::create('execution_test_reports', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_key');
            $table->foreignId('workstation_id')->constrained();
            $table->string('run_key', 120)->nullable();
            $table->uuid('task_hint')->nullable();
            $table->string('source', 20);
            $table->string('intake', 20);
            $table->string('filename');
            $table->string('sha256', 64);
            $table->longText('original_base64');
            $table->text('manual_record')->nullable();
            $table->string('status', 20);
            $table->text('reason')->nullable();
            $table->text('comparison')->nullable();
            $table->foreignId('received_by')->constrained('users');
            $table->timestamp('received_at', 6);
            $table->foreignUuid('task_id')->nullable()->constrained('execution_test_tasks');
            $table->foreignId('attached_by')->nullable()->constrained('users');
            $table->timestamp('attached_at', 6)->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users');
            $table->timestamp('reviewed_at', 6)->nullable();
            $table->text('review_note')->nullable();
            $table->foreignId('history_id')->nullable()->unique()->constrained('unit_step_history');
            $table->unique(['tenant_key', 'sha256']);
            $table->unique(['tenant_key', 'workstation_id', 'run_key'], 'execution_reports_unique_run');
            $table->index(['tenant_key', 'workstation_id', 'status']);
            $table->index(['task_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('execution_test_reports');
        Schema::dropIfExists('execution_test_tasks');
    }
};
