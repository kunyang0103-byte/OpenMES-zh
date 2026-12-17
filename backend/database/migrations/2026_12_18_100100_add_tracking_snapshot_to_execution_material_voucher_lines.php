<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('execution_material_voucher_lines', function (Blueprint $table) {
            $table->string('tracking_type', 10)->nullable()->after('supply_mode');
            $table->string('capture_mode', 10)->nullable()->after('tracking_type');
        });
    }

    public function down(): void
    {
        Schema::table('execution_material_voucher_lines', function (Blueprint $table) {
            $table->dropColumn(['tracking_type', 'capture_mode']);
        });
    }
};
