<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('execution_passes', fn (Blueprint $table) => $table->json('completion_shift')->nullable());
    }

    public function down(): void
    {
        Schema::table('execution_passes', fn (Blueprint $table) => $table->dropColumn('completion_shift'));
    }
};
