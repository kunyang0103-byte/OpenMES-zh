<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    // Keep the existing tenant indexes. An unassigned serial or product has no key to reserve.
    private const INDEXES = [
        'materials_standalone_code_unique' => ['materials', ['code'], 'deleted_at IS NULL'],
        'material_types_standalone_code_unique' => ['material_types', ['code'], null],
        'material_lots_standalone_number_unique' => ['material_lots', ['lot_number'], 'deleted_at IS NULL'],
        'serial_units_standalone_serial_unique' => ['serial_units', ['serial_no'], 'serial_no IS NOT NULL'],
        'unit_cartons_standalone_number_unique' => ['unit_cartons', ['carton_no'], null],
        'process_segments_standalone_code_unique' => ['process_segments', ['code'], 'deleted_at IS NULL'],
        'integration_configs_standalone_type_unique' => ['integration_configs', ['system_type'], 'deleted_at IS NULL'],
        'custom_field_definitions_standalone_key_unique' => ['custom_field_definitions', ['entity_type', 'key'], 'deleted_at IS NULL'],
        'employee_activity_custom_types_standalone_code_unique' => ['employee_activity_custom_types', ['code'], null],
        'lot_sequences_product_standalone_unique' => ['lot_sequences', ['product_type_id', 'purpose'], 'deleted_at IS NULL AND product_type_id IS NOT NULL'],
    ];

    public function up(): void
    {
        if (! in_array(DB::getDriverName(), ['pgsql', 'sqlite'], true)) {
            return;
        }

        DB::transaction(function () {
            foreach (self::INDEXES as $name => [$table, $columns, $condition]) {
                $where = 'tenant_id IS NULL'.($condition ? " AND $condition" : '');
                $keys = implode(', ', $columns);
                // A duplicate may already be referenced by a lot or work order. Never choose a survivor here.
                if (DB::table($table)->select($columns)->whereRaw($where)->groupBy($columns)->havingRaw('COUNT(*) > 1')->exists()) {
                    throw new RuntimeException("单机模式下 $table 表存在重复记录，请核对并处理重复的 $keys 后重试迁移。");
                }
                DB::statement("CREATE UNIQUE INDEX IF NOT EXISTS $name ON $table ($keys) WHERE $where");
            }
        });
    }

    public function down(): void
    {
        if (! in_array(DB::getDriverName(), ['pgsql', 'sqlite'], true)) {
            return;
        }

        foreach (array_keys(self::INDEXES) as $name) {
            DB::statement("DROP INDEX IF EXISTS $name");
        }
    }
};
