<?php

namespace App\Services\Execution;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class ErpSnapshotStatus
{
    private const SOURCES = ['purchase' => 'lines', 'bom' => 'boms', 'sales' => 'sales'];

    public function recordSuccess(?int $tenant, Carbon $sourceTime, string $digest, array $payload): void
    {
        $key = ['tenant_key' => $tenant ?? 0];
        DB::table('execution_erp_sync_states')->insertOrIgnore($key);
        $previous = DB::table('execution_erp_sync_states')->where($key)->lockForUpdate()->firstOrFail();
        $values = ['last_success_at' => now()->utc(), 'failed_at' => null, 'sha256' => $digest];
        foreach (self::SOURCES as $kind => $source) {
            if (! empty($payload[$source])) {
                $column = $kind.'_at';
                Execution::require(! $previous->$column || $sourceTime->gte(Carbon::parse($previous->$column, 'UTC')),
                    '快照日期早于该来源最近一次成功同步。');
                $values[$column] = $sourceTime;
            }
        }
        DB::table('execution_erp_sync_states')->where($key)->update($values);
    }

    public function recordFailure(?int $tenant): void
    {
        DB::table('execution_erp_sync_states')->upsert([
            'tenant_key' => $tenant ?? 0,
            'failed_at' => now()->utc(),
        ], ['tenant_key'], ['failed_at']);
    }

    public function warning(?int $tenant, string $kind): ?array
    {
        $row = DB::table('execution_erp_sync_states')->where('tenant_key', $tenant ?? 0)->first();
        $column = $kind.'_at';
        $date = $row?->$column;
        if (! $date) {
            // Previously imported data predates the health record. Report its actual age.
            $date = match ($kind) {
                'purchase' => DB::table('purchase_order_lines')->where('tenant_id', $tenant)->max('snapshot_at'),
                'bom' => DB::table('execution_boms as b')->join('product_revisions as r', 'r.id', '=', 'b.product_revision_id')
                    ->join('product_types as p', 'p.id', '=', 'r.product_type_id')->where('p.tenant_id', $tenant)->max('b.snapshot_at'),
                'sales' => DB::table('execution_sales_lines')->where('tenant_key', $tenant ?? 0)->max('snapshot_at'),
            };
        }
        $at = $date ? Carbon::parse($date, 'UTC') : null;
        $condition = match (true) {
            $at === null => 'missing',
            (bool) $row?->failed_at => 'unavailable',
            $at->lt(now()->subHours(max(1, (int) config('execution.erp_snapshot_max_age_hours', 24)))) => 'stale',
            default => null,
        };

        return $condition ? ['condition' => $condition, 'snapshotAt' => $at?->toIso8601String()] : null;
    }
}
