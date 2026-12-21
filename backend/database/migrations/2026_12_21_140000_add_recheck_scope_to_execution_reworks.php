<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('execution_reworks', function (Blueprint $table) {
            $table->string('recheck_scope', 24)->nullable()->after('test_step');
            $table->json('recheck_steps')->nullable()->after('recheck_scope');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE execution_reworks ADD CONSTRAINT execution_reworks_recheck_scope_check CHECK (recheck_scope IS NULL OR recheck_scope IN ('full_downstream', 'targeted'))");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE execution_reworks DROP CONSTRAINT IF EXISTS execution_reworks_recheck_scope_check');
        }

        Schema::table('execution_reworks', function (Blueprint $table) {
            $table->dropColumn(['recheck_steps', 'recheck_scope']);
        });
    }
};
