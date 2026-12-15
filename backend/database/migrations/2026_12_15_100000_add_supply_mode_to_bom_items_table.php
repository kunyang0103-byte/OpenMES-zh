<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bom_items', function (Blueprint $table) {
            $table->string('supply_mode', 24)->nullable()->after('consumed_at');
        });
    }

    public function down(): void
    {
        Schema::table('bom_items', fn (Blueprint $table) => $table->dropColumn('supply_mode'));
    }
};
