<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('execution_reworks', function (Blueprint $table) {
            $table->string('disposition_mode', 24)->nullable();
            $table->foreignId('failed_report_id')->nullable()->unique()->constrained('execution_test_reports')->restrictOnDelete();
            $table->foreignUlid('signature_id')->nullable()->constrained('execution_signatures')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('execution_reworks', function (Blueprint $table) {
            $table->dropForeign(['failed_report_id']);
            $table->dropForeign(['signature_id']);
            $table->dropUnique(['failed_report_id']);
            $table->dropColumn(['disposition_mode', 'failed_report_id', 'signature_id']);
        });
    }
};
