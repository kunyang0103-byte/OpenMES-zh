<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // SQLite table rebuilds can lose the soft-delete predicate.
        if (DB::getDriverName() !== 'sqlite') {
            return;
        }

        DB::transaction(function () {
            $index = collect(DB::select('PRAGMA index_list(materials)'))->firstWhere('name', 'materials_code_tenant_id_unique');
            if ($index?->partial) {
                return;
            }

            DB::statement('DROP INDEX IF EXISTS materials_code_tenant_id_unique');
            DB::statement('CREATE UNIQUE INDEX materials_code_tenant_id_unique ON materials (code, tenant_id) WHERE deleted_at IS NULL');
        });
    }

    public function down(): void
    {
        // The earlier soft-delete migration already requires this partial index.
    }
};
