<?php

namespace App\Exports;

use App\Models\LinesideBalance;
use App\Models\LinesideWarehouse;
use App\Services\Execution\LinesideLedger;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;

class LinesideSummaryExport implements WithMultipleSheets
{
    private const IDENTITY = ['线边仓', '筛选项目', '物料编码', '物料名称', '版本', '类别', '单位', '高值', '账面数量'];

    public function __construct(private LinesideWarehouse $warehouse, private array $summary, private ?string $project) {}

    private function identity(LinesideBalance $row): array
    {
        return [
            $this->warehouse->name, $this->project, $row->material_code, $row->material_name, $row->material_revision,
            match ($row->category) {
                'consumable' => '辅料', 'semi_finished' => '半成品', 'main_material' => '主料',
            },
            $row->uom, $row->is_high_value ? '是' : '否', LinesideLedger::quantity($row->on_hand_qty),
        ];
    }

    public function summarySheet(): LinesideSheet
    {
        return new LinesideSheet('余料统计汇总', [
            ...self::IDENTITY, '单价', '累计入账', '累计耗用', '累计退料', '累计调整', '最近项目', '最近异动时间',
        ], $this->summary['balances']->map(fn ($row) => [
            ...$this->identity($row), $row->unit_price, LinesideLedger::quantity($row->total_received_qty),
            LinesideLedger::quantity($row->total_consumed_qty), LinesideLedger::quantity($row->total_returned_qty), LinesideLedger::quantity($row->total_adjusted_qty),
            $row->last_project_ref, $row->last_movement_at?->toDateTimeString(),
        ])->all());
    }

    public function sheets(): array
    {
        return [
            $this->summarySheet(),
            new LinesideSheet('在库预装半成品明细', ['线边仓', '批号', '预装件编码', '过程码', '工单号', '批次状态', '登记时间'],
                $this->summary['preassemblies']->map(fn ($part) => [
                    $this->warehouse->name, $part->batch_code, $part->part_code, $part->psn, $part->order_no,
                    match ($part->status) {
                        'released' => '已放行', 'inspection' => '待检', 'rejected' => '检验拒收', default => '接收中',
                    }, $part->recorded_at,
                ])->all()),
            new LinesideSheet('项目收尾盘点表', [...self::IDENTITY, '实盘数量', '差异', '处置方式', '备注', '盘点人', '日期'],
                $this->summary['balances']->map(fn ($row) => $this->identity($row))->all()),
        ];
    }
}
