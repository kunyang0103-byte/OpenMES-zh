<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('execution_bad_part_cases', function (Blueprint $table) {
            $table->string('capture_mode', 10)->nullable();
        });
        Schema::table('execution_transfers', function (Blueprint $table) {
            $table->boolean('requires_serial')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('execution_transfers', function (Blueprint $table) {
            $table->dropColumn('requires_serial');
        });
        Schema::table('execution_bad_part_cases', function (Blueprint $table) {
            $table->dropColumn('capture_mode');
        });
    }
};
