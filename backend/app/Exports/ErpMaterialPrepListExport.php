<?php

namespace App\Exports;

use App\Services\Execution\MaterialPrepListService;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\DefaultValueBinder;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class ErpMaterialPrepListExport extends DefaultValueBinder implements FromArray, ShouldAutoSize, WithCustomValueBinder, WithHeadings, WithStyles, WithTitle
{
    public function __construct(private readonly array $list) {}

    public function headings(): array
    {
        if (($this->list['mode'] ?? 'summary') === 'by_workstation') {
            return ['工位/工序', 'ERP项目号', 'ERP任务号', 'MES工单号', '发料单号', '物料编码', '物料名称', '版本', '供料属性',
                '签收方式', '单位', '单台用量', '应备总数', '已发数量', '待备数量', 'ERP参考可用量', '推荐批次/库位'];
        }

        $quantities = ($this->list['split_applied'] ?? false) === true
            ? ['每任务应备数', '整单已发数量', '整单待备数量']
            : ['应备总数', '已发数量', '待备数量'];

        return ['ERP项目号', 'ERP任务号', 'MES工单号', '发料单号', '物料编码', '物料名称', '版本', '供料属性', '单位',
            ...$quantities, 'ERP参考可用量', '推荐批次/库位', '涉及工序'];
    }

    public function bindValue(Cell $cell, $value): bool
    {
        $quantities = ($this->list['mode'] ?? 'summary') === 'by_workstation'
            ? ['L', 'M', 'N', 'O', 'P'] : ['J', 'K', 'L', 'M'];
        if (is_string($value) && ! in_array($cell->getColumn(), $quantities, true)) {
            $cell->setValueExplicit($value, DataType::TYPE_STRING);

            return true;
        }

        return parent::bindValue($cell, $value);
    }

    public function title(): string
    {
        return 'ERP 备料清单';
    }

    public function styles(Worksheet $sheet): array
    {
        $sheet->freezePane('A2');

        return [1 => ['font' => ['bold' => true]]];
    }

    public function array(): array
    {
        $order = $this->list['work_order'];
        $jobs = implode('、', $order['erp_job_nos']);
        $rows = [];
        foreach ($this->list['items'] as $item) {
            $supplyMode = match ($item['supply_mode'] ?? null) {
                'factory_bind' => '主材扫码绑定',
                'factory_consumable' => '工厂领料辅料',
                'supplier_provided' => '供应商随件',
                default => '—',
            };
            $lots = array_map(fn ($lot) => implode('/', array_filter([
                $lot['lot_number'], $lot['warehouse_code'], $lot['bin_code'],
            ], fn ($value) => $value !== null)).' × '.$lot['quantity_available'], $item['suggested_lots']);
            if (($this->list['mode'] ?? 'summary') === 'by_workstation') {
                $label = (string) ($item['workstation_label'] ?? '');
                if (($item['issue_step_no'] ?? null) !== null && (int) $item['issue_step_no'] !== (int) ($item['step_no'] ?? 0)) {
                    $installTarget = trim('工序 '.$item['step_no'].' '.($item['install_step_name'] ?? ''));
                    $label .= "（供{$installTarget}安装）";
                }
                $rows[] = array_map(fn ($value) => MaterialPrepListService::sanitizeSpreadsheetCell((string) $value), [
                    $label, $order['erp_project_no'], $jobs, $order['order_no'], $this->list['voucher']['voucher_no'],
                    $item['material_code'], $item['material_name'], $item['material_revision'], $supplyMode,
                    $item['requires_line_sign'] ? '需产线签收' : '发料自动签收', $item['uom'], $item['per_unit_qty'] ?? '',
                    $item['qty_requested'], $item['qty_issued'], $item['qty_pending_issue'], $item['warehouse_available_qty'], implode('、', $lots),
                ]);

                continue;
            }
            $rows[] = array_map(fn ($value) => MaterialPrepListService::sanitizeSpreadsheetCell((string) $value), [
                $order['erp_project_no'], $item['erp_job_no'] ?? $jobs, $order['order_no'], $this->list['voucher']['voucher_no'],
                $item['material_code'], $item['material_name'], $item['material_revision'], $supplyMode, $item['uom'],
                $item['per_job_qty'] ?? $item['qty_requested'], $item['qty_issued'], $item['qty_pending_issue'],
                $item['warehouse_available_qty'], implode('、', $lots), implode('、', $item['step_nos']),
            ]);
        }

        return $rows;
    }
}
