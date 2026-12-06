<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('execution_inspection_results', function (Blueprint $table) {
            $table->bigInteger('numeric_value_scaled')->nullable();
        });
        Schema::table('execution_reworks', function (Blueprint $table) {
            $table->json('inspection_release')->nullable();
        });
        Schema::table('execution_identifiers', function (Blueprint $table) {
            $table->unsignedInteger('reserved_step_no')->nullable();
            $table->index(['serial_unit_id', 'reserved_step_no']);
        });
    }

    public function down(): void
    {
        Schema::table('execution_identifiers', fn (Blueprint $table) => $table->dropIndex(['serial_unit_id', 'reserved_step_no']));
        Schema::table('execution_identifiers', fn (Blueprint $table) => $table->dropColumn('reserved_step_no'));
        Schema::table('execution_reworks', fn (Blueprint $table) => $table->dropColumn('inspection_release'));
        Schema::table('execution_inspection_results', fn (Blueprint $table) => $table->dropColumn('numeric_value_scaled'));
    }
};
