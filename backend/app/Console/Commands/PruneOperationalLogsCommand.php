<?php

namespace App\Console\Commands;

use App\Models\WebhookDelivery;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class PruneOperationalLogsCommand extends Command
{
    protected $signature = 'mes:prune-operational-logs
                            {--days=30 : 请求日志、终态 Webhook 和设备事件的保留天数}
                            {--machine-days= : 单独指定设备事件保留天数}';

    protected $description = '分批清理过期请求日志、已结束的 Webhook 投递和设备事件。';

    public function handle(): int
    {
        $options = ['options' => ['min_range' => 1, 'max_range' => 36500]];
        $days = filter_var($this->option('days'), FILTER_VALIDATE_INT, $options);
        $machineDays = filter_var($this->option('machine-days') ?? $days, FILTER_VALIDATE_INT, $options);
        if ($days === false || $machineDays === false) {
            $this->error('保留天数必须是 1 至 36500 之间的整数。');

            return self::INVALID;
        }

        $now = now()->toImmutable();
        $cutoff = $now->subDays($days);
        $this->prune('request_logs', DB::table('request_logs')->where('created_at', '<', $cutoff));
        $this->prune('webhook_deliveries', DB::table('webhook_deliveries')
            ->whereIn('status', [WebhookDelivery::STATUS_SUCCESS, WebhookDelivery::STATUS_FAILED])
            ->where('updated_at', '<', $cutoff));
        $this->prune('machine_events', DB::table('machine_events')
            ->where('event_timestamp', '<', $now->subDays($machineDays)));

        return self::SUCCESS;
    }

    private function prune(string $table, Builder $eligible): void
    {
        $deleted = 0;
        // Bound each transaction and recheck eligibility at delete time.
        (clone $eligible)->select('id')->chunkById(500, function ($rows) use ($eligible, &$deleted) {
            $deleted += (clone $eligible)->whereIn('id', $rows->pluck('id'))->delete();
        });
        $this->info("{$table} 已清理 {$deleted} 条。");
    }
}
