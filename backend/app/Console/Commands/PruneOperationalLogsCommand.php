<?php

namespace App\Console\Commands;

use App\Models\WebhookDelivery;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class PruneOperationalLogsCommand extends Command
{
    protected $signature = 'mes:prune-operational-logs
                            {--days=30 : 请求日志、终态 Webhook 和设备事件的保留天数}
                            {--machine-days= : 单独指定设备事件保留天数}
                            {--station-ops-days=30 : 工位幂等回执保留天数}
                            {--event-days=90 : 事件日志保留天数}
                            {--scan-days=180 : 包装扫码日志保留天数}
                            {--sync-days=90 : ERP 和 AD 同步日志保留天数}
                            {--audit-days=0 : 审计日志保留天数，0 表示不清理，启用时至少保留 365 天}';

    protected $description = '分批清理过期运维日志、幂等回执和 Webhook 投递，默认保留全部审计日志。';

    private const BATCH_SIZE = 500;

    public function handle(): int
    {
        // Validate every window before deleting anything, including when optional tables are absent.
        $windows = [];
        foreach (['days', 'machine-days', 'station-ops-days', 'event-days', 'scan-days', 'sync-days', 'audit-days'] as $name) {
            $value = $this->option($name);
            if ($name === 'machine-days' && $value === null) {
                $value = $windows['days'];
            }
            $audit = $name === 'audit-days';
            $days = filter_var($value, FILTER_VALIDATE_INT, [
                'options' => ['min_range' => $audit ? 0 : 1, 'max_range' => 36500],
            ]);
            if ($days === false || ($audit && $days !== 0 && $days < 365)) {
                $this->error($audit
                    ? '--audit-days 必须为 0（不清理）或 365 至 36500 之间的整数。'
                    : "--{$name} 保留天数必须是 1 至 36500 之间的整数。");

                return self::INVALID;
            }
            $windows[$name] = $days;
        }

        $now = now()->toImmutable();
        $cutoff = $now->subDays($windows['days']);
        $stale = $now->subDays(max($windows['days'], 90));
        $this->prune('request_logs', DB::table('request_logs')->where('created_at', '<', $cutoff));
        $this->prune('webhook_deliveries', DB::table('webhook_deliveries')
            ->where('updated_at', '<', $cutoff)
            ->where(fn (Builder $q) => $q->whereIn('status', [WebhookDelivery::STATUS_SUCCESS, WebhookDelivery::STATUS_FAILED])
                ->orWhere('updated_at', '<', $stale)));
        $this->prune('machine_events', DB::table('machine_events')
            ->where('event_timestamp', '<', $now->subDays($windows['machine-days'])));
        $this->pruneStationOperations($now->subDays($windows['station-ops-days']));
        $this->pruneStaffingReceipts($now);
        $this->prune('event_logs', DB::table('event_logs')->where('created_at', '<', $now->subDays($windows['event-days'])));

        foreach (['packaging_scan_logs', 'execution_erp_sync_runs', 'ad_sync_runs', 'ad_directory_sync_logs'] as $table) {
            if (! Schema::hasTable($table) || ! Schema::hasColumns($table, ['id', 'created_at'])) {
                continue;
            }
            $days = $windows[$table === 'packaging_scan_logs' ? 'scan-days' : 'sync-days'];
            $query = DB::table($table)->where('created_at', '<', $now->subDays($days));
            if ($table !== 'packaging_scan_logs' && Schema::hasColumn($table, 'status')) {
                $query->where('status', '<>', 'running');
            }
            $this->prune($table, $query);
        }
        if ($windows['audit-days'] > 0) {
            $this->prune('audit_logs', DB::table('audit_logs')->where('created_at', '<', $now->subDays($windows['audit-days'])));
        }

        return self::SUCCESS;
    }

    private function pruneStationOperations(\DateTimeInterface $cutoff): void
    {
        // The row-value subquery keeps the composite key intact and avoids 1,500 SQLite bindings.
        $eligible = DB::table('station_operations')->where('recorded_at', '<', $cutoff);
        $batch = (clone $eligible)->select('tenant_key', 'actor_id', 'operation_id')
            ->orderBy('recorded_at')->limit(self::BATCH_SIZE);
        $deleted = 0;
        do {
            $count = (clone $eligible)->whereIn(DB::raw('(tenant_key, actor_id, operation_id)'), $batch)->delete();
            $deleted += $count;
        } while ($count === self::BATCH_SIZE);
        $this->info("station_operations 已清理 {$deleted} 条。");
    }

    private function pruneStaffingReceipts(\DateTimeImmutable $now): void
    {
        // Old receipts have no creation date. Give them one final replay window.
        $receipts = DB::table('cache')->where('key', 'like', 'mes-staffing-receipt:%');
        $legacy = (clone $receipts)->where('expiration', 2147483647);
        $expires = $now->modify('+30 days')->getTimestamp();
        (clone $legacy)->select('key')->chunkById(self::BATCH_SIZE, function ($rows) use ($legacy, $expires) {
            (clone $legacy)->whereIn('key', $rows->pluck('key'))->update(['expiration' => $expires]);
        }, 'key');

        $this->prune('看板幂等回执', $receipts->where('expiration', '<=', $now->getTimestamp()), 'key');
    }

    private function prune(string $table, Builder $eligible, string $key = 'id'): void
    {
        $deleted = 0;
        // Bound each transaction and recheck eligibility at delete time.
        (clone $eligible)->select($key)->chunkById(self::BATCH_SIZE, function ($rows) use ($eligible, $key, &$deleted) {
            $deleted += (clone $eligible)->whereIn($key, $rows->pluck($key))->delete();
        }, $key);
        $this->info("{$table} 已清理 {$deleted} 条。");
    }
}
