<?php

use App\Enums\PalletStatus;
use App\Models\Pallet;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const OPEN_REWORKS_UNIQUE = 'execution_reworks_open_card_unique';

    public function up(): void
    {
        DB::statement(
            'CREATE UNIQUE INDEX IF NOT EXISTS '.self::OPEN_REWORKS_UNIQUE.' ON execution_reworks (card_id) WHERE closed_at IS NULL'
        );

        if (DB::getDriverName() === 'pgsql') {
            $palletStatuses = implode(', ', array_map(fn (string $v) => "'{$v}'", PalletStatus::values()));
            $qualityStatuses = implode(', ', array_map(fn (string $v) => "'{$v}'", Pallet::QUALITY_STATUSES));
            $badPartStatuses = "'registered', 'quarantined', 'reissue_requested', 'reissued', 'reinstalled', 'retested', 'closed', 'cancelled'";

            DB::statement('ALTER TABLE pallets DROP CONSTRAINT IF EXISTS pallets_status_check');
            DB::statement(
                "ALTER TABLE pallets ADD CONSTRAINT pallets_status_check CHECK (status IN ({$palletStatuses}))"
            );
            DB::statement('ALTER TABLE pallets DROP CONSTRAINT IF EXISTS pallets_quality_status_check');
            DB::statement(
                "ALTER TABLE pallets ADD CONSTRAINT pallets_quality_status_check CHECK (quality_status IN ({$qualityStatuses}))"
            );
            DB::statement('ALTER TABLE execution_bad_part_cases DROP CONSTRAINT IF EXISTS execution_bad_part_cases_status_check');
            DB::statement(
                "ALTER TABLE execution_bad_part_cases ADD CONSTRAINT execution_bad_part_cases_status_check CHECK (status IN ({$badPartStatuses}))"
            );
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE execution_bad_part_cases DROP CONSTRAINT IF EXISTS execution_bad_part_cases_status_check');
            DB::statement('ALTER TABLE pallets DROP CONSTRAINT IF EXISTS pallets_quality_status_check');
            DB::statement('ALTER TABLE pallets DROP CONSTRAINT IF EXISTS pallets_status_check');
        }

        DB::statement('DROP INDEX IF EXISTS '.self::OPEN_REWORKS_UNIQUE);
    }
};
