<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (! in_array(DB::getDriverName(), ['pgsql', 'sqlite'], true)) {
            return;
        }

        // Picking one of two live counters could reissue numbers already in use.
        $scope = 'deleted_at IS NULL AND product_type_id IS NULL AND material_id IS NULL';
        if (DB::table('lot_sequences')->select('purpose')->whereRaw($scope)
            ->groupByRaw('COALESCE(tenant_id, 0), purpose')->havingRaw('COUNT(*) > 1')->exists()) {
            throw new RuntimeException('同一租户和用途存在多条有效的全局发号规则，请核对已发号码并合并规则后重新迁移。');
        }

        DB::statement("CREATE UNIQUE INDEX IF NOT EXISTS lot_sequences_global_purpose_unique
            ON lot_sequences (COALESCE(tenant_id, 0), purpose) WHERE {$scope}");
    }

    public function down(): void
    {
        if (in_array(DB::getDriverName(), ['pgsql', 'sqlite'], true)) {
            DB::statement('DROP INDEX IF EXISTS lot_sequences_global_purpose_unique');
        }
    }
};
