<?php

namespace App\Console\Commands;

use App\Models\Line;
use App\Services\Production\OeeCalculationService;
use Carbon\Carbon;
use Illuminate\Console\Command;

class CalculateOeeCommand extends Command
{
    protected $signature = 'oee:calculate
                            {--date= : Date to calculate (YYYY-MM-DD, default: yesterday)}
                            {--line= : Specific line ID (default: all active lines)}';

    protected $description = 'Calculate OEE records for production lines';

    public function handle(OeeCalculationService $service): int
    {
        $explicit = $this->option('date');
        if ($explicit !== null && (! Carbon::canBeCreatedFromFormat($explicit, 'Y-m-d')
            || Carbon::parse($explicit)->toDateString() !== $explicit || str_starts_with($explicit, '0000'))) {
            $this->error('日期须使用有效的 YYYY-MM-DD 格式。');

            return self::FAILURE;
        }
        $date = $explicit ? Carbon::parse($explicit) : Carbon::yesterday();
        $line = null;
        if ($lineId = $this->option('line')) {
            $line = Line::find($lineId);
            if (! $line) {
                $this->error("未找到产线 #{$lineId}。");

                return self::FAILURE;
            }
        }

        $records = $service->calculateAll($date, $line, scheduled: $explicit === null);
        foreach ($records as $record) {
            $this->line($record->record_date->toDateString().' '.($record->line?->name ?? '未知产线')
                .' ['.($record->shift?->name ?? '全天').'] OEE = '.($record->oee_pct ?? '暂无数据').'%');
        }
        $this->info('已计算 '.count($records).' 条 OEE 记录。');

        return self::SUCCESS;
    }
}
