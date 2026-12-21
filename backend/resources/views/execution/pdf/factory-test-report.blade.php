<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <title>出厂测试报告 / Factory Test Report</title>
    <style>
        @page { size: A4 portrait; margin: 8mm 10mm 9mm; }
        body {
            margin: 0; padding: 0; color: #192f42;
            font-family: 'OpenMES Label Sans', DejaVu Sans, sans-serif;
            font-size: 8pt; line-height: 1.18;
        }
        h1, h2, h3, th, strong { font-weight: normal; }
        h1, h2, p { margin: 0; }
        h1 { font-size: 16pt; letter-spacing: .8pt; }
        h1 span { font-size: 9.5pt; letter-spacing: 0; color: #49687a; }
        h2 { margin: 7pt 0 3pt; border-left: 3pt solid #087369; padding-left: 5pt; font-size: 9.8pt; }
        h2 span { color: #526b7c; font-size: 7.8pt; }
        table { width: 100%; border-collapse: collapse; table-layout: fixed; }
        td, th { padding: 3pt; vertical-align: middle; word-wrap: break-word; }
        tr { page-break-inside: avoid; }
        .header { table-layout: auto; border-top: 3pt solid #17516a; margin-bottom: 4pt; }
        .header p { margin-top: 3pt; color: #49687a; }
        .qr { width: 14%; text-align: right; padding: 3pt 1pt; }
        .qr img { width: 16mm; height: 16mm; }
        .stamp { text-align: center; border: 1.4pt solid; padding: 3pt 1pt; font-size: 7.5pt; letter-spacing: .5pt; }
        .stamp strong { display: block; margin-top: 2pt; font-size: 10.5pt; letter-spacing: 0; }
        .pass { color: #076459; }
        .fail { color: #ac2e23; }
        .concession { color: #975213; }
        .pending { color: #4f6478; }
        .details td { width: 25%; border: .5pt solid #bdcdd5; padding: 2.5pt 4.5pt; }
        .details span, .signoff span { display: block; color: #526b7c; font-size: 6.8pt; margin-bottom: 1pt; }
        .details { background: #f4f8fa; }
        thead { display: table-header-group; }
        .results th { background: #1c465d; color: white; padding: 3.2pt 2pt; font-size: 7.8pt; }
        .results td { border: .5pt solid #c4d2db; padding: 2.8pt 2.5pt; }
        .results .stripe { background: #f4f8fa; }
        .center { text-align: center; }
        .empty { padding: 14pt; color: #526b7c; text-align: center; }
        .small { color: #49687a; font-size: 7pt; }
        .compact { font-size: 7.3pt; line-height: 1; }
        .compact td { padding: 2pt; }
        .compact .small { font-size: 6.5pt; }
        .summary { margin-bottom: 4pt; font-size: 8pt; }
        .summary p { margin: 3pt 0; }
        .summary strong { color: #17516a; }
        .signoff { page-break-inside: avoid; }
        .signoff td { border: .5pt solid #bdcdd5; padding: 5pt; }
        .signoff table { border-top: 1.1pt solid #17516a; }
        .footer { margin-top: 5pt; text-align: right; color: #526b7c; font-size: 7pt; }
    </style>
</head>
<body>
@php
    $tone = match ($conclusion) {
        '合格 PASS' => 'pass',
        '不合格 NG' => 'fail',
        '让步放行 CONCESSION' => 'concession',
        default => 'pending',
    };
    $details = [
        '产品名称' => $product, '产品编码' => $product_code, '产品版本' => $revision, '生产线' => $line,
        '产品 SN' => $serial, '过程 PSN' => $psn, '生产工单号' => $order_no, 'ERP 项目号' => $erp_project_no,
        '客户名称' => $customer, '客户订单号' => $customer_order_no,
        '完工日期' => $completed_at ? substr($completed_at, 0, 10) : null,
        '出厂日期' => $shipped_at ? substr($shipped_at, 0, 10) : null,
    ];
@endphp
<table class="header">
    <tr>
        <td style="width: {{ $qr ? '55%' : '70%' }}">
            <h1>出厂测试报告 <span>/ Factory Test Report</span></h1>
            <p>报告编号　{{ $report_no }}</p>
        </td>
        <td style="width: 30%"><div class="stamp {{ $tone }}">综合判定<strong>{{ $conclusion }}</strong></div></td>
        @if($qr)
            <td class="qr"><img src="{{ $qr }}" alt="产品 SN"></td>
        @endif
    </tr>
</table>
<table class="details">
    @foreach(array_chunk($details, 4, true) as $lineFields)
        <tr>
            @foreach($lineFields as $label => $value)
                <td><span>{{ $label }}</span>{{ filled($value) ? $value : '—' }}</td>
            @endforeach
        </tr>
    @endforeach
</table>
<h2>检验与测试结果　<span>共 {{ count($rows) }} 项</span></h2>
<table class="results {{ count($rows) > 10 ? 'compact' : '' }}">
    <thead>
    <tr>
        <th style="width: 17%">工序</th>
        <th style="width: 17%">检验 / 测试项目</th>
        <th style="width: 16%">判定标准</th>
        <th style="width: 12%">实测值</th>
        <th style="width: 8%">结论</th>
        <th style="width: 15%">检验时间</th>
        <th style="width: 15%">操作 / 质检人</th>
    </tr>
    </thead>
    <tbody>
    @forelse($rows as $row)
        <tr class="{{ $loop->even ? 'stripe' : '' }}">
            <td>{{ $row['step_no'] }} {{ $row['step_name'] }}
                @if($row['cycle'] > 1)
                    <span class="small">{{ $row['role'] === '测试' ? '复测' : '复检' }} 第{{ $row['cycle'] }}轮</span>
                @endif
            </td>
            <td>{{ $row['item'] }}</td>
            <td>{{ filled($row['standard']) ? $row['standard'] : '—' }}</td>
            <td>{{ filled($row['value']) ? $row['value'] : '—' }}</td>
            <td class="center {{ $row['verdict'] === '合格' ? 'pass' : ($row['verdict'] === '不合格' ? 'fail' : 'pending') }}">{{ $row['verdict'] }}</td>
            <td class="center">{{ $row['time'] ?? '—' }}</td>
            <td><span class="small">{{ $row['role'] }}</span> {{ implode('、', $row['people']) ?: '—' }}</td>
        </tr>
    @empty
        <tr><td colspan="7" class="empty">暂无关键测试或过程检验记录</td></tr>
    @endforelse
    </tbody>
</table>
<h2>检验签核与放行</h2>
<div class="summary">
    @if($signatures)
        <p><strong>工序签字　</strong>
            @foreach($signatures as $sign)
                {{ $sign['step_no'] }} {{ $sign['role'] }} {{ $sign['signer'] ?? '—' }} {{ $sign['signed_at'] }}{{ $loop->last ? '' : '　/　' }}
            @endforeach
        </p>
    @endif
    @if($ipqc)
        <p><strong>过程巡检　</strong>
            @foreach($ipqc as $check)
                {{ $check['step_no'] }} {{ $check['verdict'] }} {{ $check['inspector'] ?? '—' }} {{ $check['time'] }}{{ $loop->last ? '' : '　/　' }}
            @endforeach
        </p>
    @endif
    @foreach($concessions as $approval)
        <p class="concession">让步放行　工序 {{ $approval['step_no'] }}　批准单号 {{ $approval['reference'] }}　{{ $approval['approver'] ?? '—' }} {{ $approval['time'] }}</p>
    @endforeach
</div>
<div class="signoff">
    <table>
        <tr>
            <td style="width: 30%"><span>测试 / 操作人</span>{{ $operators ?: '—' }}</td>
            <td style="width: 27%"><span>过程质检 / IPQC</span>{{ $quality ?: '—' }}</td>
            <td style="width: 43%"><span>出厂终检 / FQC</span>{{ $fqc['verdict'] }}　{{ $fqc['inspector'] ?? '—' }} {{ $fqc['time'] }}</td>
        </tr>
    </table>
    <p class="footer">{{ $report_no }}　/　报告生成时间 {{ $generated_at }}</p>
</div>
</body>
</html>
