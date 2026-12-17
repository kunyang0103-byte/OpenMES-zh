<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('serial_unit_components', function (Blueprint $table) {
            $table->string('captured_tracking_type', 10)->nullable()->after('material_id');
        });
        DB::table('serial_unit_components')->whereNull('captured_tracking_type')->update([
            'captured_tracking_type' => DB::raw("CASE WHEN component_serial_unit_id IS NOT NULL THEN 'serial' WHEN material_lot_id IS NOT NULL THEN 'batch' ELSE 'none' END"),
        ]);
    }

    public function down(): void
    {
        Schema::table('serial_unit_components', function (Blueprint $table) {
            $table->dropColumn('captured_tracking_type');
        });
    }
};
