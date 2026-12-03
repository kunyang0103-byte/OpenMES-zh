<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('station_terminal_step_state', function (Blueprint $table) {
            $table->string('finish_session', 64)->nullable();
            $table->string('presented_session', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('station_terminal_step_state', fn (Blueprint $table) => $table->dropColumn(['finish_session', 'presented_session']));
    }
};
