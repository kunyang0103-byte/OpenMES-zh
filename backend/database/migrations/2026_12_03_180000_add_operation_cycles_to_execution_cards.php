<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('execution_cards', function (Blueprint $table) {
            $table->json('operation_cycles')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('execution_cards', function (Blueprint $table) {
            $table->dropColumn('operation_cycles');
        });
    }
};
