<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\WithMultipleSheets;

class ShiftTimeReportExport implements WithMultipleSheets
{
    private const END_REASONS = [
        'finish' => '完工', 'shift_end' => '班次结束', 'correction' => '补正', 'leave' => '离岗',
        'paused' => '暂停', 'handoff' => '交接', 'handoff_takeover' => '接班', 'crew_checkout' => '签退', 'returned' => '退回',
        'interrupted' => '中断', 'auto_paused_idle' => '空闲自动暂停', 'terminal_unbound' => '终端解绑',
        'terminal_replaced' => '终端更换', 'badge_leave' => '刷卡离岗', 'badge_transfer' => '转岗',
        'badge_handover' => '刷卡交接', 'badge_expired' => '工牌会话过期', 'badge_invalidated' => '工牌失效',
    ];

    public function __construct(private array $report) {}

    public function sheets(): array
    {
        $line = $this->report['line'];
        $date = $this->report['business_date'];
        $summary = $workers = [];
        foreach ($this->report['shifts'] as $row) {
            $shift = $row['shift'];
            $summary[] = [
                $line['code'], $line['name'], $date, $shift['name'], $shift['start'], $shift['end'],
                $row['crew_multiplier'], $row['completed_steps'], $row['completed_units'],
                $row['recorded_man_hours'], $row['crew_adjusted_man_hours'], $row['pending'],
            ];
            foreach ($row['workers'] as $worker) {
                $workers[] = [$line['code'], $date, $shift['name'], $worker['label'], $worker['seconds'], round($worker['seconds'] / 3600, 2)];
            }
        }

        return [
            new ShiftTimeReportSheet('班次汇总', [
                '产线编码', '产线名称', '生产日期', '班次名称', '开始时间', '结束时间', '定编系数',
                '完工工序数', '完工台数', '记录人时(h)', '折算班组人时(h)', '未结时段数',
            ], $summary),
            new ShiftTimeReportSheet('人员工时汇总', ['产线', '生产日期', '班次', '人员姓名', '累计秒数', '累计工时(h)'], $workers),
            $this->segmentsSheet(),
        ];
    }

    public function segmentsSheet(): ShiftTimeReportSheet
    {
        $segments = [];
        foreach ($this->report['shifts'] as $row) {
            foreach ($row['segments'] as $segment) {
                $segments[] = [
                    $this->report['line']['code'], $this->report['business_date'], $row['shift']['name'],
                    $segment['order_no'], $segment['serial_no'] ?? $segment['psn'], $segment['step'], $segment['cycle'],
                    $segment['workstation_code'], $segment['user_id'] === null ? '设备时段' : $segment['user_name'],
                    $segment['started_at'], $segment['ended_at'], $segment['source'] === 'correction' ? '补正' : '扫码',
                    $segment['end_reason'] === null ? null : (self::END_REASONS[$segment['end_reason']] ?? '其他'),
                    match ($segment['state']) {
                        'closed' => '已结束', 'missing_end' => '缺结束时间', 'active' => '进行中',
                    },
                ];
            }
        }

        return new ShiftTimeReportSheet('扫码工时段明细', [
            '产线', '生产日期', '班次', '工单号', '整机 SN/PSN', '工序', '轮次', '工位编码', '操作人/设备',
            '开始时间', '结束时间', '来源', '结束原因', '状态',
        ], $segments);
    }
}
