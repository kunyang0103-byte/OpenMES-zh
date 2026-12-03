<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('execution_test_reports', function (Blueprint $table) {
            $table->foreignId('failure_hold_id')->nullable()->constrained('execution_holds')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('execution_test_reports', function (Blueprint $table) {
            $table->dropConstrainedForeignId('failure_hold_id');
        });
    }
};
