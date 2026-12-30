<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const INDEXES = [
        'mes_station_ops_recorded' => 'station_operations (recorded_at)',
        'mes_audit_tenant_created' => 'audit_logs (tenant_id, created_at)',
        'mes_audit_tenant_action' => 'audit_logs (tenant_id, action)',
        'mes_audit_tenant_entity' => 'audit_logs (tenant_id, entity_type)',
        'mes_events_tenant_created' => 'event_logs (tenant_id, created_at)',
        'mes_batches_status_completed' => 'batches (status, completed_at)',
        'mes_steps_completed' => 'batch_steps (completed_at)',
        'mes_orders_tenant_status_completed' => 'work_orders (tenant_id, status, completed_at)',
        'mes_orders_due' => 'work_orders (due_date)',
        'mes_issues_reported' => 'issues (reported_at)',
        'mes_bad_parts_order_reported' => 'execution_bad_part_cases (tenant_id, work_order_id, reported_at)',
        'mes_bad_parts_lot' => 'execution_bad_part_cases (material_lot_id)',
        'mes_machine_events_time' => 'machine_events (event_timestamp)',
        'mes_machine_messages_connection_id' => 'machine_messages (machine_connection_id, id)',
        'mes_failed_jobs_time' => 'failed_jobs (failed_at)',
    ];

    private const OPTIONAL_LOGS = [
        'execution_erp_sync_runs', 'ad_directory_sync_logs', 'ad_sync_runs', 'packaging_scan_logs',
    ];

    private const SOFT_DELETES = [
        'work_orders', 'batches', 'batch_steps', 'material_lots', 'pallets', 'shipments',
        'shipment_items', 'shipment_scans', 'stock_documents', 'stock_document_lines',
        'execution_bad_part_cases', 'execution_material_vouchers', 'issues', 'scrap_entries',
        'maintenance_events', 'batch_step_time_entries',
    ];

    private const SCANS = [
        'mes_pallet_no_upper' => 'pallets (UPPER(pallet_no))',
        'mes_carton_no_upper' => 'unit_cartons (UPPER(carton_no))',
        'mes_order_no_upper' => 'work_orders (UPPER(order_no))',
    ];

    public function up(): void
    {
        foreach ($this->indexes() as $name => $target) {
            DB::statement("CREATE INDEX IF NOT EXISTS {$name} ON {$target}");
        }
    }

    public function down(): void
    {
        foreach (array_keys($this->indexes()) as $name) {
            DB::statement("DROP INDEX IF EXISTS {$name}");
        }
    }

    private function indexes(): array
    {
        $indexes = self::INDEXES;
        foreach (self::OPTIONAL_LOGS as $table) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, 'created_at')) {
                $indexes["mes_{$table}_created"] = "{$table} (created_at)";
            }
        }
        foreach (self::SOFT_DELETES as $table) {
            if (Schema::hasColumn($table, 'deleted_at')) {
                $indexes["mes_{$table}_deleted"] = "{$table} (deleted_at) WHERE deleted_at IS NOT NULL";
            }
        }

        return DB::getDriverName() === 'pgsql' ? $indexes + self::SCANS : $indexes;
    }
};
