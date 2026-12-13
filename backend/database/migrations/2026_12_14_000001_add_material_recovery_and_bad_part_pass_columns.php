<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('serial_unit_components', function (Blueprint $table) {
            $table->boolean('restores_lot_quota')->default(false)->after('unbind_reason');
        });
        Schema::table('execution_bad_part_cases', function (Blueprint $table) {
            $table->unsignedBigInteger('verified_pass_id')->nullable()->after('structured_reinspection_hold_id')->index();
        });
    }

    public function down(): void
    {
        Schema::table('execution_bad_part_cases', function (Blueprint $table) {
            $table->dropIndex(['verified_pass_id']);
            $table->dropColumn('verified_pass_id');
        });
        Schema::table('serial_unit_components', function (Blueprint $table) {
            $table->dropColumn('restores_lot_quota');
        });
    }
};
