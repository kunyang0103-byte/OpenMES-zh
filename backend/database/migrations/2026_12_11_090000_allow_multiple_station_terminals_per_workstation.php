<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('station_terminals', function (Blueprint $table) {
            $table->string('label', 80)->nullable();
            $table->dropUnique('station_terminals_workstation_id_unique');
            $table->index('workstation_id', 'station_terminals_workstation_id_idx');
        });
    }

    public function down(): void
    {
        if (DB::table('station_terminals')->select('workstation_id')->groupBy('workstation_id')->havingRaw('COUNT(*) > 1')->exists()) {
            throw new RuntimeException('同一工位存在多条终端记录。请先归档或清理多余记录，再回滚工位终端迁移。');
        }

        Schema::table('station_terminals', function (Blueprint $table) {
            $table->unique('workstation_id');
            $table->dropIndex('station_terminals_workstation_id_idx');
            $table->dropColumn('label');
        });
    }
};
