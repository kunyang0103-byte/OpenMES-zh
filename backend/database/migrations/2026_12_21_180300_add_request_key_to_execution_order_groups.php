<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('execution_order_groups', function (Blueprint $table) {
            $table->string('request_key', 80)->nullable();
        });
        DB::statement('CREATE UNIQUE INDEX execution_order_groups_request_unique ON execution_order_groups (tenant_key, request_key) WHERE request_key IS NOT NULL');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS execution_order_groups_request_unique');
        Schema::table('execution_order_groups', function (Blueprint $table) {
            $table->dropColumn('request_key');
        });
    }
};
