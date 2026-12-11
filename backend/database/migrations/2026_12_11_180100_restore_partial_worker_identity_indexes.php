<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // PostgreSQL preserves the partial indexes from 2026_06_15_000002.
        // SQLite table rebuilds can turn either half of a worker identity into a plain unique index.
        if (DB::getDriverName() !== 'sqlite') {
            return;
        }

        DB::transaction(function () {
            foreach (['workers' => 'code', 'users' => 'username'] as $table => $column) {
                $name = "{$table}_{$column}_unique";
                $index = collect(DB::select("PRAGMA index_list({$table})"))->firstWhere('name', $name);
                if ($index && $index->partial) {
                    continue;
                }
                DB::statement("DROP INDEX IF EXISTS {$name}");
                DB::statement("CREATE UNIQUE INDEX {$name} ON {$table} ({$column}) WHERE deleted_at IS NULL");
            }
        });
    }

    public function down(): void
    {
        // The earlier soft-delete migration already requires both partial indexes.
    }
};
