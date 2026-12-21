<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('execution_ipqc', function (Blueprint $table) {
            $table->index(['card_id', 'step_no', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::table('execution_ipqc', function (Blueprint $table) {
            $table->dropIndex(['card_id', 'step_no', 'created_at']);
        });
    }
};
