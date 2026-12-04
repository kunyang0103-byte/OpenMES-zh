<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workstation_types', function (Blueprint $table) {
            // Existing shared definitions are null. Zero is the standalone organization.
            $table->unsignedBigInteger('tenant_key')->nullable()->index();
        });

        DB::statement('CREATE UNIQUE INDEX workstation_types_scope_code_unique ON workstation_types (COALESCE(tenant_key, -1), code) WHERE deleted_at IS NULL');
        DB::statement('DROP INDEX workstation_types_code_unique');
    }

    public function down(): void
    {
        DB::statement('CREATE UNIQUE INDEX workstation_types_code_unique ON workstation_types (code) WHERE deleted_at IS NULL');
        DB::statement('DROP INDEX workstation_types_scope_code_unique');
        Schema::table('workstation_types', function (Blueprint $table) {
            $table->dropIndex(['tenant_key']);
            $table->dropColumn('tenant_key');
        });
    }
};
