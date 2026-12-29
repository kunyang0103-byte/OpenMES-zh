<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    // All expressions are fixed migration literals. Keep names short enough for PostgreSQL.
    private const INDEXES = [
        'mes_cards_batch' => 'execution_cards (batch_id, completed_at)',
        'mes_cards_release' => 'execution_cards (release_id)',
        'mes_cards_order_completed' => 'execution_cards (work_order_id, completed_at)',
        'mes_cards_completed' => 'execution_cards (completed_at, work_order_id)',
        'mes_passes_card_valid' => 'execution_passes (card_id, invalidated_at, finished_at)',
        'mes_passes_finished' => 'execution_passes (finished_at, card_id)',
        'mes_runs_pass' => 'execution_time_runs (pass_id, id)',
        'mes_runs_station_state' => 'execution_time_runs (workstation_id, state, shift_ends_at)',
        'mes_segments_shift' => 'execution_time_segments (shift_id, business_date)',
        'mes_segments_day_live' => 'execution_time_segments (business_date, superseded_at, run_id)',
        'mes_holds_card_cleared' => 'execution_holds (card_id, cleared_at)',
        'mes_holds_cleared_batch' => 'execution_holds (cleared_at, batch_id)',
        'mes_reworks_card_status' => 'execution_reworks (card_id, status)',
        'mes_reworks_queue' => 'execution_reworks (status, closed_at)',
        'mes_transfers_lot' => 'execution_transfers (material_lot_id, work_order_id)',
        'mes_transfers_release' => 'execution_transfers (release_id)',
        'mes_transfers_order_signed' => 'execution_transfers (work_order_id, signed_at)',
        'mes_voucher_line_material' => 'execution_material_voucher_lines (material_id, voucher_id)',
        'mes_voucher_line_parent' => 'execution_material_voucher_lines (voucher_id, deleted_at)',
        'mes_movements_order' => 'lineside_movements (work_order_id, balance_id)',
        'mes_movements_unit' => 'lineside_movements (serial_unit_id)',
        'mes_movements_material' => 'lineside_movements (material_id, occurred_at)',
        'mes_movements_lot' => 'lineside_movements (material_lot_id)',
        'mes_units_batch' => 'serial_units (batch_id, status)',
        'mes_units_order_output' => 'serial_units (work_order_id, produced_at)',
        'mes_units_tenant_status' => 'serial_units (tenant_id, status, updated_at)',
        'mes_ipqc_card' => 'execution_ipqc (card_id, step_no, cycle)',
        'mes_ipqc_time' => 'execution_ipqc (created_at, card_id)',
        'mes_tests_time' => 'execution_tests (tested_at, card_id)',
        'mes_inspections_time' => 'execution_inspection_results (tenant_id, recorded_at, card_id)',
        'mes_shortages_order_status' => 'execution_unit_shortages (work_order_id, status)',
        'mes_identifiers_unit' => 'execution_identifiers (serial_unit_id)',
        'mes_counter_time' => 'machine_events (workstation_id, event_type, event_timestamp)',
    ];

    private const SCANS = [
        'mes_lot_scan' => "material_lots (UPPER(REPLACE(lot_number, ' ', '')))",
        'mes_voucher_scan' => "execution_material_vouchers (UPPER(REPLACE(voucher_no, ' ', '')))",
        'mes_component_scan' => "serial_unit_components (UPPER(REPLACE(identifier, ' ', '')))",
    ];

    private function indexes(): array
    {
        return DB::getDriverName() === 'pgsql' ? self::INDEXES + self::SCANS : self::INDEXES;
    }

    public function up(): void
    {
        foreach ($this->indexes() as $name => $target) {
            DB::statement("CREATE INDEX IF NOT EXISTS $name ON $target");
        }
    }

    public function down(): void
    {
        foreach (array_keys($this->indexes()) as $name) {
            DB::statement("DROP INDEX IF EXISTS $name");
        }
    }
};
