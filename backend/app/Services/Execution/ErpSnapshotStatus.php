<?php

namespace App\Services\Execution;

use App\Models\WarehouseStock;
use App\Services\Erp\ErpTimestamp;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class ErpSnapshotStatus
{
    public const SOURCES = ['purchase', 'bom', 'sales', 'inventory', 'receiving', 'material_dispatch', 'finished_outbound'];

    /** @param  array<string, Carbon>  $sourceTimes */
    public function recordSuccess(?int $tenant, array $sourceTimes, string $digest, int $runId, ?string $error = null): void
    {
        $key = ['tenant_key' => $tenant ?? 0];
        DB::table('execution_erp_sync_states')->insertOrIgnore($key);
        $previous = DB::table('execution_erp_sync_states')->where($key)->lockForUpdate()->firstOrFail();
        $values = ['last_success_at' => now(), 'failed_at' => null, 'sha256' => $digest,
            'last_run_id' => $runId, 'last_error' => $error];
        foreach (self::SOURCES as $kind) {
            if (! isset($sourceTimes[$kind])) {
                continue;
            }
            $column = $kind.'_at';
            if (in_array($kind, ['purchase', 'bom', 'sales'], true)) {
                Execution::require(! $previous->$column || $sourceTimes[$kind]->gte(ErpTimestamp::local($previous->$column)),
                    '快照日期早于该来源最近一次成功同步。');
            }
            $values[$column] = ErpTimestamp::local($sourceTimes[$kind]);
        }
        DB::table('execution_erp_sync_states')->where($key)->update($values);
    }

    public function recordFailure(?int $tenant, int $runId, string $error): void
    {
        DB::table('execution_erp_sync_states')->upsert([
            'tenant_key' => $tenant ?? 0,
            'failed_at' => now(),
            'last_run_id' => $runId,
            'last_error' => $error,
        ], ['tenant_key'], ['failed_at', 'last_run_id', 'last_error']);
    }

    public function warning(?int $tenant, string $kind): ?array
    {
        $row = DB::table('execution_erp_sync_states')->where('tenant_key', $tenant ?? 0)->first();
        $source = $this->source($tenant, $kind, $row);

        return $source['condition'] ? $source : null;
    }

    public function source(?int $tenant, string $kind, ?object $row): array
    {
        $column = $kind.'_at';
        $date = $row?->$column;
        if (! $date) {
            // Previously imported data predates the health record. Report its actual age.
            $date = match ($kind) {
                'purchase' => DB::table('purchase_order_lines')->where('tenant_id', $tenant)->max('snapshot_at'),
                'bom' => DB::table('execution_boms as b')->join('product_revisions as r', 'r.id', '=', 'b.product_revision_id')
                    ->join('product_types as p', 'p.id', '=', 'r.product_type_id')->where('p.tenant_id', $tenant)->max('b.snapshot_at'),
                'sales' => DB::table('execution_sales_lines')->where('tenant_key', $tenant ?? 0)->max('snapshot_at'),
                'inventory' => WarehouseStock::where('tenant_id', $tenant)->max('erp_synced_at'),
                'receiving' => DB::table('execution_erp_inbound_links')->where('tenant_key', $tenant ?? 0)->max('received_at'),
                'material_dispatch' => DB::table('execution_transfers as t')->join('work_orders as o', 'o.id', '=', 't.work_order_id')
                    ->where('o.tenant_id', $tenant)->where('t.issued_source', 'erp')->max('t.created_at'),
                'finished_outbound' => DB::table('execution_erp_outbound_links')->where('tenant_key', $tenant ?? 0)->max('created_at'),
            };
        }
        $at = $date ? ErpTimestamp::local($date) : null;
        $condition = match (true) {
            $at === null => 'missing',
            (bool) $row?->failed_at => 'unavailable',
            $at->lt(now()->subHours(max(1, (int) config('execution.erp_snapshot_max_age_hours', 24)))) => 'stale',
            default => null,
        };

        return ['condition' => $condition, 'snapshotAt' => $at?->toIso8601String()];
    }
}
