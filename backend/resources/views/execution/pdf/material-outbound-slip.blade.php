<!doctype html>
<html lang="zh-CN">
<head>
    <meta charset="utf-8">
    <title>仓库生产出库单</title>
    <style>
        @page { margin: 28pt 30pt 46pt; }
        body { font-family: 'OpenMES Label Sans', DejaVu Sans, sans-serif; font-size: 9pt; color: #14283b; line-height: 1.45; }
        h1, h2, h3, th, strong { font-weight: normal; }
        h1 { margin: 0; font-size: 19pt; letter-spacing: 2pt; }
        table { width: 100%; border-collapse: collapse; table-layout: fixed; }
        td, th { text-align: left; padding: 5pt; word-wrap: break-word; vertical-align: top; }
        .head td { padding: 0 0 6pt; vertical-align: middle; }
        .number { font-size: 11pt; }
        .meta { border-top: 1.5pt solid #294159; margin-bottom: 10pt; }
        .meta td { padding: 3pt 4pt; border-bottom: .5pt solid #bdcbd6; }
        .items { font-size: 8pt; }
        .items th, .items td, .sign td { border: .6pt solid #91a4b5; }
        th { background: #e7eef4; }
        .items td { padding: 4pt; }
        .muted { color: #455d72; font-size: 8pt; }
        .items .serials { padding: 3pt 6pt; background: #f5f8fa; }
        .total { margin: 8pt 0; text-align: right; font-size: 10pt; }
        .finish { page-break-inside: avoid; }
        .sign td { height: 42pt; }
        .sign .review { height: 28pt; }
    </style>
</head>
<body>
<table class="head">
    <tr>
        <td>
            <h1>仓库生产出库单</h1>
            <span class="number">发料单号　{{ $voucher->voucher_no }}</span><br>
            {{ $type }}　/　{{ $status }}　/　{{ $filtered ? '指定出库批次' : '整张发料单' }}
        </td>
        <td style="width: 68pt; text-align: right"><img width="76" height="76" src="{{ $qr }}" alt="发料单二维码"></td>
    </tr>
</table>
<table class="meta">
    <tr><td>工单号　{{ $order->order_no }}</td><td>出库时间　{{ $issuedAt }}</td></tr>
    <tr><td>产品　{{ $order->productType?->code }} {{ $order->productType?->name ?? '—' }}　版本 {{ $order->productRevision?->revision_code ?? '—' }}</td>
        <td>产线　{{ $productionLine?->code }} {{ $productionLine?->name ?? '—' }}</td></tr>
    <tr><td>ERP 项目号　{{ $projects ?: '—' }}</td><td>ERP 发料凭证号　{{ $references ?: '—' }}</td></tr>
    <tr><td colspan="2">ERP 任务号　{{ $jobs ?: '—' }}</td></tr>
</table>
<table class="items">
    <thead>
    <tr>
        <th style="width: 5%">序号</th>
        <th style="width: 18%">领料工序<br>装配工序</th>
        <th style="width: 25%">物料编码 / 名称<br>规格 / 版本</th>
        <th style="width: 19%">批次号<br>出库时间</th>
        <th style="width: 12%">行应发</th>
        <th style="width: 11%">实发</th>
        <th style="width: 10%">签收</th>
    </tr>
    </thead>
    <tbody>
    @foreach ($rows as $row)
        <tr>
            <td>{{ $loop->iteration }}</td>
            <td>领 {{ $row['delivery_step_no'] ?? '—' }} {{ $row['delivery_step_name'] }}<br>装 {{ $row['step_no'] ?? '—' }} {{ $row['install_step_name'] }}</td>
            <td>{{ $row['code'] }}<br>{{ $row['name'] }}
                <br><span class="muted">{{ $row['specification'] ?: '—' }} / {{ $row['revision'] ?? '无版本' }}</span>
                @if ($row['primary_code'])<br>替代 {{ $row['primary_code'] }}@endif
            </td>
            <td>{{ $row['lot'] }}<br><span class="muted">{{ $row['issued_at'] }}</span>
                @if (!$row['serials'])<br>零件 SN　—@endif
            </td>
            <td>{{ $row['requested'] ?? '同上' }}</td>
            <td>{{ $row['issued'] }}</td>
            <td>{{ $row['status'] }}</td>
        </tr>
        @foreach ($row['serials'] as $label => $serials)
            @foreach (array_chunk($serials, 8) as $chunk)
                <tr><td colspan="7" class="serials">序号 {{ $loop->parent->parent->iteration }} · {{ $label }}　{{ implode('、', $chunk) }}</td></tr>
            @endforeach
        @endforeach
    @endforeach
    </tbody>
</table>
<div class="finish">
    <div class="total">合计 {{ count($rows) }} 笔出库　实发 {{ $totals }}</div>
    <table class="sign">
        <tr><td>发料人签名<br><br>日期</td><td>产线领料签收人签名<br><br>日期</td></tr>
        <tr><td colspan="2" class="review">复核 / 备注</td></tr>
    </table>
</div>
</body>
</html>
