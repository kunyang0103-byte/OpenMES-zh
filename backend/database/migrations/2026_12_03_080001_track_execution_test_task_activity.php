<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('execution_test_tasks', function (Blueprint $table) {
            $table->dropUnique(['card_id', 'step_no', 'cycle']);
            $table->unsignedTinyInteger('active_slot')->nullable()->default(1);
            $table->timestamp('started_at', 6)->nullable();
            $table->foreignId('started_by')->nullable()->constrained('users');
            $table->timestamp('voided_at', 6)->nullable();
            $table->foreignId('voided_by')->nullable()->constrained('users');
            $table->text('void_reason')->nullable();
            $table->foreignId('void_evidence_id')->nullable()->constrained('execution_test_reports');
            $table->unique(['card_id', 'step_no', 'cycle', 'active_slot'], 'execution_active_test_task');
        });
        DB::table('execution_test_tasks')->whereExists(fn ($reports) => $reports->from('execution_test_reports')
            ->whereColumn('execution_test_reports.task_id', 'execution_test_tasks.id'))
            ->update(['started_at' => DB::raw('opened_at'), 'started_by' => DB::raw('tester_id')]);
    }

    public function down(): void
    {
        if (DB::table('execution_test_tasks')->whereNull('active_slot')->exists()) {
            throw new RuntimeException('The previous task schema cannot retain the audited task interruptions and returns.');
        }
        Schema::table('execution_test_tasks', function (Blueprint $table) {
            $table->dropUnique('execution_active_test_task');
            $table->dropConstrainedForeignId('started_by');
            $table->dropConstrainedForeignId('voided_by');
            $table->dropConstrainedForeignId('void_evidence_id');
            $table->dropColumn(['active_slot', 'started_at', 'voided_at', 'void_reason']);
            $table->unique(['card_id', 'step_no', 'cycle']);
        });
    }
};
