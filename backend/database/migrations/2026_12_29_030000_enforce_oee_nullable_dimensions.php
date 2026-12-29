<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    // The original unique constraint covers the fourth case (both dimensions present).
    private const INDEXES = [
        'oee_line_day_unique' => '(line_id, record_date) WHERE workstation_id IS NULL AND shift_id IS NULL',
        'oee_line_shift_day_unique' => '(line_id, shift_id, record_date) WHERE workstation_id IS NULL AND shift_id IS NOT NULL',
        'oee_station_day_unique' => '(line_id, workstation_id, record_date) WHERE workstation_id IS NOT NULL AND shift_id IS NULL',
    ];

    public function up(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('LOCK TABLE oee_records IN SHARE ROW EXCLUSIVE MODE');
        }

        // Rows are recalculations of the same period, never additive. Retain the newest.
        DB::statement('DELETE FROM oee_records WHERE id IN (
            SELECT id FROM (
                SELECT id, ROW_NUMBER() OVER (
                    PARTITION BY line_id, workstation_id, shift_id, record_date
                    ORDER BY updated_at DESC NULLS LAST, id DESC
                ) AS rn
                FROM oee_records WHERE workstation_id IS NULL OR shift_id IS NULL
            ) AS ranked WHERE rn > 1
        )');
        foreach (self::INDEXES as $name => $definition) {
            DB::statement("CREATE UNIQUE INDEX IF NOT EXISTS $name ON oee_records $definition");
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::INDEXES) as $name) {
            DB::statement("DROP INDEX IF EXISTS $name");
        }
    }
};
