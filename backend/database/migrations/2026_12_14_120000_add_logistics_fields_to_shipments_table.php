<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shipments', function (Blueprint $table) {
            $table->string('transport_mode', 32)->nullable()->after('erp_reference');
            $table->string('erp_outbound_no', 128)->nullable()->after('erp_reference');
            $table->string('driver_name', 100)->nullable()->after('vehicle_no');
            $table->string('driver_phone', 64)->nullable()->after('driver_name');

            $table->index(['erp_outbound_no'], 'shipments_erp_outbound_no_idx');
            $table->index(['vehicle_no'], 'shipments_vehicle_no_idx');
        });
    }

    public function down(): void
    {
        Schema::table('shipments', function (Blueprint $table) {
            $table->dropIndex('shipments_erp_outbound_no_idx');
            $table->dropIndex('shipments_vehicle_no_idx');
            $table->dropColumn(['transport_mode', 'erp_outbound_no', 'driver_name', 'driver_phone']);
        });
    }
};
