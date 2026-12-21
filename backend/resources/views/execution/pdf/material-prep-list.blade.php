<!doctype html>
<html lang="zh-CN">
<head>
    <meta charset="utf-8">
    <title>生产备料单</title>
    <style>
        @page { margin: 28pt 30pt 46pt; }
        body { font-family: 'OpenMES Label Sans', DejaVu Sans, sans-serif; color: #14283b; font-size: 9pt; line-height: 1.45; }
        h1, h2, h3, th, strong { font-weight: normal; }
        h1 { font-size: 19pt; margin: 0 0 5pt; }
        .meta { border-top: 1.5pt solid #294159; padding: 6pt 0 8pt; word-wrap: break-word; }
        .notice { padding: 5pt; margin-bottom: 7pt; background: #f3f5f7; }
        table { width: 100%; border-collapse: collapse; table-layout: fixed; font-size: 8pt; }
        td, th { text-align: left; vertical-align: top; padding: 4pt; border: .6pt solid #91a4b5; word-wrap: break-word; }
        th { background: #e7eef4; }
        .group { background: #f1f6f8; }
        .muted { color: #455d72; }
        .total { text-align: right; margin: 10pt 0; }
        .sign { margin-top: 20pt; }
    </style>
</head>
<body>
<h1>生产备料单　{{ ['summary' => '整单汇总', 'by_job' => '按 ERP 任务', 'by_workstation' => '按工位配送'][$mode] }}</h1>
<div class="meta">
    发料单号　{{ $voucher['voucher_no'] }}　　工单号　{{ $work_order['order_no'] }}<br>
    ERP 项目号　{{ $work_order['erp_project_no'] ?: '—' }}　　计划数量　{{ $work_order['planned_qty'] }}<br>
    ERP 任务号　{{ implode('、', $work_order['erp_job_nos']) ?: '—' }}
</div>
@if ($split_notice)<div class="notice">{{ $split_notice }}</div>@endif
@if ($split_applied)<div class="notice">需求量按任务均分，已发和待发为整单物料数量，不重复累加。</div>@endif
<table>
    <thead><tr>
        <th style="width: 5%">序号</th>
        <th style="width: 22%">物料编码 / 名称<br>版本 / 单位</th>
        <th style="width: 21%">领料 / 装配工序</th>
        <th style="width: 25%">推荐批次 / 库位<br>可用量</th>
        <th style="width: 9%">{{ $split_applied ? '任务需求' : '需求量' }}</th>
        <th style="width: 9%">已发</th>
        <th style="width: 9%">待发</th>
    </tr></thead>
    <tbody>
    @forelse ($items as $index => $item)
        @if ($split_applied && ($index === 0 || $items[$index - 1]['erp_job_no'] !== $item['erp_job_no']))
            <tr><td colspan="7" class="group">ERP 任务　{{ $item['erp_job_no'] }}</td></tr>
        @endif
        @if ($mode === 'by_workstation' && ($index === 0 || $items[$index - 1]['delivery_step_no'] !== $item['delivery_step_no']))
            <tr><td colspan="7" class="group">配送至　{{ $item['workstation_label'] }}　{{ $item['step_name'] }}</td></tr>
        @endif
        <tr>
            <td>{{ $index + 1 }}</td>
            <td>{{ $item['material_code'] }}<br>{{ $item['material_name'] }}<br>
                <span class="muted">{{ $item['material_revision'] ?? '无版本' }} / {{ $item['uom'] }}</span></td>
            <td>
                @if ($mode === 'by_workstation')
                    领 {{ $item['delivery_step_no'] ?? '—' }} {{ $item['step_name'] }}<br>装 {{ $item['step_no'] ?? '—' }} {{ $item['install_step_name'] }}
                    <br>{{ $item['workstation_label'] }}
                @else
                    领 {{ implode('、', $item['issue_step_nos']) ?: '—' }}<br>装 {{ implode('、', $item['step_nos']) ?: '—' }}
                @endif
                <br><span class="muted">{{ $item['requires_line_sign'] ? '产线签收' : '发料自动签收' }}</span>
            </td>
            <td>
                @forelse ($item['suggested_lots'] as $lot)
                    {{ $lot['lot_number'] }}<br>{{ $lot['warehouse_code'] }} / {{ $lot['bin_code'] ?: '未指定库位' }} · {{ $lot['quantity_available'] }}<br>
                @empty
                    暂无推荐批次
                @endforelse
            </td>
            <td>{{ $item['per_job_qty'] ?? $item['qty_requested'] }}</td>
            <td>{{ $item['qty_issued'] }}</td>
            <td>{{ $item['qty_pending_issue'] }}</td>
        </tr>
    @empty
        <tr><td colspan="7">暂无备料明细</td></tr>
    @endforelse
    </tbody>
</table>
<div class="total">整单合计　需求 {{ $summary['total_requested'] }}　已发 {{ $summary['total_issued'] }}　待发 {{ $summary['total_pending_issue'] }}</div>
<div class="sign">备料人 __________________　　复核人 __________________　　日期 __________________</div>
</body>
</html>
