<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('DROP INDEX execution_shift_staffing_active_unique');

        Schema::table('execution_shift_staffing', function (Blueprint $table) {
            $table->foreignId('tenant_id')->nullable()->change();
        });

        DB::statement('CREATE UNIQUE INDEX execution_shift_staffing_active_unique
            ON execution_shift_staffing (tenant_id, business_date, line_id, shift_name)
            WHERE tenant_id IS NOT NULL AND deleted_at IS NULL');
        DB::statement('CREATE UNIQUE INDEX execution_shift_staffing_standalone_active_unique
            ON execution_shift_staffing (business_date, line_id, shift_name)
            WHERE tenant_id IS NULL AND deleted_at IS NULL');
    }

    public function down(): void
    {
        if (DB::table('execution_shift_staffing')->whereNull('tenant_id')->exists()) {
            throw new RuntimeException('Cannot make staffing tenant IDs mandatory while standalone entries exist.');
        }

        DB::statement('DROP INDEX execution_shift_staffing_standalone_active_unique');
        DB::statement('DROP INDEX execution_shift_staffing_active_unique');

        Schema::table('execution_shift_staffing', function (Blueprint $table) {
            $table->foreignId('tenant_id')->change();
        });

        DB::statement('CREATE UNIQUE INDEX execution_shift_staffing_active_unique
            ON execution_shift_staffing (tenant_id, business_date, line_id, shift_name) WHERE deleted_at IS NULL');
    }
};
