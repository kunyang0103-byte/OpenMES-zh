<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('execution_material_voucher_lines', function (Blueprint $table) {
            $table->unsignedInteger('issue_step_no')->nullable()->after('step_no');
        });
    }

    public function down(): void
    {
        Schema::table('execution_material_voucher_lines', function (Blueprint $table) {
            $table->dropColumn('issue_step_no');
        });
    }
};
