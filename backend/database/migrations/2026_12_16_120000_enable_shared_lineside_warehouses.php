<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public $withinTransaction = false;

    private const TABLES = [
        'lineside_warehouses',
        'lineside_balances',
        'lineside_movements',
        'lineside_stocktakes',
    ];

    public function up(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::transaction(function (): void {
                Schema::table('lineside_warehouses', function (Blueprint $table) {
                    $table->string('scope', 24)->default('lines')->after('line_id');
                });
                DB::statement("ALTER TABLE lineside_warehouses ADD CONSTRAINT lineside_warehouses_scope_check CHECK (scope IN ('lines', 'workshop'))");
                DB::statement('DROP INDEX IF EXISTS lineside_active_line');
                $this->alterPostgresLineId(true);
                $this->createSharedTablesAndIndexes();
            });

            return;
        }

        $this->withSqliteForeignKeysDisabled(function (): void {
            DB::statement('DROP INDEX IF EXISTS lineside_active_line');
            $this->rebuildSqliteLineId(true);
            Schema::table('lineside_warehouses', function (Blueprint $table) {
                $table->enum('scope', ['lines', 'workshop'])->default('lines')->after('line_id');
            });
            $this->createSharedTablesAndIndexes();
        });
    }

    public function down(): void
    {
        $this->assertSafeRollback();

        if (DB::getDriverName() === 'pgsql') {
            DB::transaction(function (): void {
                Schema::dropIfExists('lineside_warehouse_lines');
                DB::statement('DROP INDEX IF EXISTS lineside_active_workshop');
                DB::statement('ALTER TABLE lineside_warehouses DROP CONSTRAINT IF EXISTS lineside_warehouses_scope_check');
                Schema::table('lineside_warehouses', function (Blueprint $table) {
                    $table->dropColumn('scope');
                });
                $this->alterPostgresLineId(false);
                DB::statement('CREATE UNIQUE INDEX lineside_active_line ON lineside_warehouses (tenant_key, line_id) WHERE deleted_at IS NULL');
            });

            return;
        }

        $this->withSqliteForeignKeysDisabled(function (): void {
            Schema::dropIfExists('lineside_warehouse_lines');
            DB::statement('DROP INDEX IF EXISTS lineside_active_workshop');
            Schema::table('lineside_warehouses', function (Blueprint $table) {
                $table->dropColumn('scope');
            });
            $this->rebuildSqliteLineId(false);
            DB::statement('CREATE UNIQUE INDEX lineside_active_line ON lineside_warehouses (tenant_key, line_id) WHERE deleted_at IS NULL');
        });
    }

    private function createSharedTablesAndIndexes(): void
    {
        DB::statement("CREATE UNIQUE INDEX lineside_active_workshop ON lineside_warehouses (tenant_key) WHERE deleted_at IS NULL AND scope = 'workshop'");

        Schema::create('lineside_warehouse_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->nullable()->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('tenant_key')->default(0);
            $table->foreignId('lineside_warehouse_id')->constrained()->cascadeOnDelete();
            $table->foreignId('line_id')->constrained()->restrictOnDelete();
            $table->timestamps();
            $table->unique(['tenant_key', 'line_id'], 'lineside_warehouse_line_unique');
            $table->index(['lineside_warehouse_id', 'line_id'], 'lineside_warehouse_lines_lookup');
        });

        $now = now();
        DB::table('lineside_warehouses')
            ->whereNull('deleted_at')
            ->whereNotNull('line_id')
            ->orderBy('id')
            ->select(['id', 'tenant_id', 'tenant_key', 'line_id'])
            ->chunkById(100, function ($rows) use ($now): void {
                $records = $rows->map(fn ($row) => [
                    'tenant_id' => $row->tenant_id,
                    'tenant_key' => $row->tenant_key ?? ($row->tenant_id ?? 0),
                    'lineside_warehouse_id' => $row->id,
                    'line_id' => $row->line_id,
                    'created_at' => $now,
                    'updated_at' => $now,
                ])->all();
                if ($records !== []) {
                    DB::table('lineside_warehouse_lines')->insertOrIgnore($records);
                }
            });
    }

    private function assertSafeRollback(): void
    {
        if (DB::table('lineside_warehouses')->where('scope', 'workshop')->exists()) {
            throw new RuntimeException('请先将全车间共用线边仓改回单线模式并关联产线，再回滚共享线边仓迁移。');
        }
        if (Schema::hasTable('lineside_warehouse_lines')
            && DB::table('lineside_warehouse_lines')
                ->select('lineside_warehouse_id')
                ->groupBy('lineside_warehouse_id')
                ->havingRaw('COUNT(*) > 1')
                ->exists()) {
            throw new RuntimeException('请先拆分多产线共用的线边仓绑定关系，再回滚共享线边仓迁移。');
        }
        foreach (self::TABLES as $tableName) {
            if (DB::table($tableName)->whereNull('line_id')->exists()) {
                throw new RuntimeException("请先清理或绑定 {$tableName} 中未关联产线的线边仓记录，再回滚共享线边仓迁移。");
            }
        }
        if (DB::table('lineside_warehouses')
            ->whereNull('deleted_at')
            ->select('tenant_key', 'line_id')
            ->groupBy('tenant_key', 'line_id')
            ->havingRaw('COUNT(*) > 1')
            ->exists()) {
            throw new RuntimeException('存在同产线重复启用的线边仓记录，请先清理后再回滚共享线边仓迁移。');
        }
    }

    private function alterPostgresLineId(bool $nullable): void
    {
        $action = $nullable ? 'DROP NOT NULL' : 'SET NOT NULL';
        foreach (self::TABLES as $tableName) {
            DB::statement("ALTER TABLE {$tableName} ALTER COLUMN line_id {$action}");
        }
    }

    private function withSqliteForeignKeysDisabled(callable $callback): void
    {
        $toggled = DB::transactionLevel() === 0;
        if ($toggled) {
            DB::statement('PRAGMA foreign_keys = OFF');
        }
        try {
            DB::transaction($callback);
        } finally {
            if ($toggled) {
                DB::statement('PRAGMA foreign_keys = ON');
            }
        }
        $violations = DB::select('PRAGMA foreign_key_check');
        if ($violations !== []) {
            throw new RuntimeException('SQLite 共享线边仓迁移后检测到外键完整性异常。');
        }
    }

    private function rebuildSqliteLineId(bool $nullable): void
    {
        foreach (self::TABLES as $tableName) {
            $tableSql = DB::scalar(
                "SELECT sql FROM sqlite_master WHERE type = 'table' AND name = ?",
                [$tableName],
            );
            if (! is_string($tableSql)) {
                throw new RuntimeException("未能读取 {$tableName} 的 SQLite 表结构定义。");
            }

            $indexes = collect(DB::select(
                "SELECT sql FROM sqlite_master WHERE type = 'index' AND tbl_name = ? AND sql IS NOT NULL",
                [$tableName],
            ))->pluck('sql')->all();

            $tmpTable = '__rebuild_'.$tableName;
            DB::statement("DROP TABLE IF EXISTS \"{$tmpTable}\"");

            $replaced = 0;
            $newSql = preg_replace(
                '/^CREATE TABLE\s+(?:"'.preg_quote($tableName, '/').'"|'.preg_quote($tableName, '/').'\b)/i',
                'CREATE TABLE "'.$tmpTable.'"',
                $tableSql,
                1,
                $replaced,
            );
            if (! is_string($newSql) || $replaced !== 1) {
                throw new RuntimeException("未能改写 {$tableName} 的重建 DDL。");
            }

            $colCount = 0;
            if ($nullable) {
                $newSql = preg_replace('/("line_id"|\bline_id\b)\s+integer\s+not\s+null\b/i', '$1 integer', $newSql, 1, $colCount);
            } else {
                $newSql = preg_replace('/("line_id"|\bline_id\b)\s+integer(?!\s+not\s+null\b)/i', '$1 integer not null', $newSql, 1, $colCount);
            }
            if (! is_string($newSql) || $colCount !== 1) {
                throw new RuntimeException("未能改写 {$tableName}.line_id 的可空性定义。");
            }

            DB::statement($newSql);
            DB::statement("INSERT INTO \"{$tmpTable}\" SELECT * FROM \"{$tableName}\"");
            DB::statement("DROP TABLE \"{$tableName}\"");
            DB::statement("ALTER TABLE \"{$tmpTable}\" RENAME TO \"{$tableName}\"");
            foreach ($indexes as $indexSql) {
                DB::statement($indexSql);
            }
        }
    }
};
