<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('unit_aliases')) {
            \App\Support\Units\DefaultUnitAliases::seed();
        }

        if (! Schema::hasTable('downtime_reasons')) {
            return;
        }

        $driver = DB::getDriverName();

        if ($driver === 'pgsql') {
            $indexes = DB::select(<<<'SQL'
                SELECT i.indexname, (c.conname IS NOT NULL) AS is_constraint
                FROM pg_indexes i
                LEFT JOIN pg_constraint c ON c.conname = i.indexname AND c.contype = 'u'
                WHERE i.schemaname = current_schema()
                  AND i.tablename = 'downtime_reasons'
                  AND i.indexdef LIKE 'CREATE UNIQUE INDEX%'
                  AND i.indexname NOT LIKE '%_pkey'
                  AND (i.indexname = 'downtime_reasons_code_unique' OR i.indexdef LIKE '%(code)%')
                SQL);

            foreach ($indexes as $index) {
                DB::statement($index->is_constraint
                    ? sprintf('ALTER TABLE downtime_reasons DROP CONSTRAINT IF EXISTS %s', $index->indexname)
                    : sprintf('DROP INDEX IF EXISTS %s', $index->indexname));
            }

            DB::statement('DROP INDEX IF EXISTS downtime_reasons_code_unique');
            DB::statement(
                'CREATE UNIQUE INDEX IF NOT EXISTS downtime_reasons_tenant_code_unique '
                .'ON downtime_reasons (COALESCE(tenant_id, 0), code) '
                .'WHERE deleted_at IS NULL'
            );

            return;
        }

        if ($driver === 'sqlite') {
            $indexes = DB::select(
                "SELECT name FROM sqlite_master WHERE type = 'index' AND tbl_name = 'downtime_reasons' AND sql LIKE 'CREATE UNIQUE INDEX%' AND (name = 'downtime_reasons_code_unique' OR sql LIKE '%(code)%' OR sql LIKE '%(\"code\")%')",
            );

            foreach ($indexes as $index) {
                DB::statement(sprintf('DROP INDEX IF EXISTS "%s"', $index->name));
            }

            DB::statement('DROP INDEX IF EXISTS downtime_reasons_code_unique');
            DB::statement(
                'CREATE UNIQUE INDEX IF NOT EXISTS downtime_reasons_tenant_code_unique '
                .'ON downtime_reasons (COALESCE(tenant_id, 0), code) '
                .'WHERE deleted_at IS NULL'
            );
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('downtime_reasons')) {
            return;
        }

        DB::statement('DROP INDEX IF EXISTS downtime_reasons_tenant_code_unique');

        if (in_array(DB::getDriverName(), ['pgsql', 'sqlite'], true)) {
            DB::statement(
                'CREATE UNIQUE INDEX IF NOT EXISTS downtime_reasons_code_unique '
                .'ON downtime_reasons (code) '
                .'WHERE deleted_at IS NULL'
            );
        }
    }
};
