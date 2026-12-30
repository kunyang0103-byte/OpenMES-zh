@php($unit = $workOrder?->productType?->unit_of_measure ?? '件')
<div class="section">
    <h1>{{ __('Production Series Report') }}</h1>
    <p class="meta">{{ __('Generated:') }} {{ now()->format('Y-m-d H:i') }}</p>

    <h2>{{ __('General Information') }}</h2>
    <table>
        <tr><td style="width:35%"><strong>{{ __('Work Order') }}</strong></td><td>{{ $workOrder?->order_no ?? '-' }}</td></tr>
        <tr><td><strong>{{ __('Product') }}</strong></td><td>{{ $workOrder?->productType?->name ?? '-' }}</td></tr>
        <tr><td><strong>{{ __('Line') }}</strong></td><td>{{ $workOrder?->line?->name ?? '-' }}</td></tr>
        <tr><td><strong>{{ __('Workstation') }}</strong></td><td>{{ $batch->workstation?->name ?? '-' }}</td></tr>
        <tr><td><strong>{{ __('LOT Number') }}</strong></td><td><strong>{{ $batch->lot_number ?? '未分配' }}</strong></td></tr>
        <tr><td><strong>{{ __('Planned Quantity') }}</strong></td><td>{{ number_format($batch->target_qty, 2) }} {{ $unit }}</td></tr>
        <tr><td><strong>{{ __('Produced Quantity') }}</strong></td><td>{{ number_format($batch->produced_qty, 2) }} {{ $unit }}</td></tr>
        @if($batch->scrap_qty)
            <tr><td><strong>{{ __('Scrap') }}</strong></td><td>{{ number_format($batch->scrap_qty, 2) }} {{ $unit }}</td></tr>
        @endif
        <tr><td><strong>{{ __('Started') }}</strong></td><td>{{ $batch->started_at?->format('Y-m-d H:i') ?? '-' }}</td></tr>
        <tr><td><strong>{{ __('Completed') }}</strong></td><td>{{ $batch->completed_at?->format('Y-m-d H:i') ?? '-' }}</td></tr>
        @if($batch->released_at)
            <tr><td><strong>{{ __('Released') }}</strong></td><td>{{ $batch->released_at->format('Y-m-d H:i') }}（{{ $batch->release_type === 'for_sale' ? '销售放行' : '生产放行' }}）</td></tr>
            <tr><td><strong>{{ __('Released By') }}</strong></td><td>{{ $batch->releasedBy?->name ?? '-' }}</td></tr>
        @endif
        @if($batch->expiry_date)
            <tr><td><strong>{{ __('Expiry Date') }}</strong></td><td>{{ $batch->expiry_date->format('Y-m-d') }}</td></tr>
        @endif
    </table>
</div>

@if(count($bom) > 0)
<div class="section">
    <h2>{{ __('Materials (BOM)') }}</h2>
    <table>
        <thead>
            <tr>
                <th>{{ __('Material') }}</th>
                <th>{{ __('Code') }}</th>
                <th>{{ __('Type') }}</th>
                <th>{{ __('Qty/Unit') }}</th>
                <th>{{ __('Total') }}</th>
                <th>{{ __('Unit') }}</th>
                <th>{{ __('Supplier LOT') }}</th>
            </tr>
        </thead>
        <tbody>
            @foreach($bom as $item)
                @php($materialType = $item['material_type'] ?? $item['component_kind'] ?? '—')
                <tr>
                    <td>{{ $item['material_name'] ?? $item['name'] ?? '—' }}</td>
                    <td>{{ $item['material_code'] ?? $item['code'] ?? '—' }}</td>
                    <td>{{ match ($materialType) {
                        'material' => __('Material'),
                        'product_type' => __('Product Type'),
                        default => __(str_replace('_', ' ', ucfirst($materialType))),
                    } }}</td>
                    <td>{{ $item['quantity_per_unit'] ?? '—' }}</td>
                    <td>
                        <strong>{{ $item['total_qty'] ?? $item['total_quantity'] ?? '—' }}</strong>
                        @if(($item['scrap_percentage'] ?? 0) > 0)
                            <span class="meta">(+{{ $item['scrap_percentage'] }}%)</span>
                        @endif
                    </td>
                    <td>{{ $item['unit_of_measure'] ?? $item['unit'] ?? '—' }}</td>
                    <td class="meta">{{ $item['external_code'] ?? $item['lot_number'] ?? '—' }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
</div>
@endif

<div class="section">
    <h2>{{ __('Production Steps') }}</h2>
    <table>
        <thead>
            <tr>
                <th>#</th>
                <th>{{ __('Step') }}</th>
                <th>{{ __('Started') }}</th>
                <th>{{ __('Started By') }}</th>
                <th>{{ __('Completed') }}</th>
                <th>{{ __('Completed By') }}</th>
                <th>{{ __('Duration') }}</th>
                <th>{{ __('Status') }}</th>
            </tr>
        </thead>
        <tbody>
            @foreach($steps as $step)
                <tr>
                    <td>{{ $step->step_number }}</td>
                    <td>{{ $step->name }}</td>
                    <td>{{ $step->started_at?->format('Y-m-d H:i') ?? '-' }}</td>
                    <td>{{ $step->startedBy?->name ?? '-' }}</td>
                    <td>{{ $step->completed_at?->format('Y-m-d H:i') ?? '-' }}</td>
                    <td>{{ $step->completedBy?->name ?? '-' }}</td>
                    <td>{{ $step->duration_minutes ? $step->duration_minutes . ' 分钟' : '-' }}</td>
                    <td>
                        @if($step->status === 'DONE') <span class="pass">{{ __('DONE') }}</span>
                        @elseif($step->status === 'IN_PROGRESS') <span class="badge badge-blue">{{ __('IN PROGRESS') }}</span>
                        @else {{ __($step->status) }}
                        @endif
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table>
</div>

@if($confirmations->isNotEmpty())
<div class="section">
    <h2>{{ __('Process Confirmations') }}</h2>
    <table>
        <thead>
            <tr><th>{{ __('Date & Time') }}</th><th>{{ __('Type') }}</th><th>{{ __('Value') }}</th><th>{{ __('Confirmed By') }}</th><th>{{ __('Notes') }}</th></tr>
        </thead>
        <tbody>
            @foreach($confirmations as $c)
                <tr>
                    <td>{{ $c->confirmed_at->format('Y-m-d H:i') }}</td>
                    <td>{{ match ($c->confirmation_type) {
                        'parameters' => '参数确认', 'drying' => '干燥确认', 'custom' => '自定义确认',
                        default => $c->confirmation_type,
                    } }}</td>
                    <td>{{ $c->value ?? '-' }}</td>
                    <td>{{ $c->confirmedBy?->name ?? '-' }}</td>
                    <td>{{ $c->notes ?? '-' }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
</div>
@endif

@if($qualityChecks->isNotEmpty())
<div class="section">
    <h2>质量检查（{{ $qualityChecks->count() }}）</h2>
    @foreach($qualityChecks as $qc)
        <table style="margin-bottom: 8px;">
            <tr class="header-row">
                <td colspan="4">
                    <strong>第 {{ $loop->iteration }} 次检查</strong> — {{ $qc->checked_at->format('Y-m-d H:i') }}
                    | 检查人 {{ $qc->checkedBy?->name ?? '-' }}
                    | 生产数量 {{ $qc->production_quantity !== null ? number_format($qc->production_quantity, 2) . ' ' . $unit : '-' }}
                    | 结果 @if($qc->all_passed) <span class="pass">{{ __('PASS') }}</span> @else <span class="fail">{{ __('FAIL') }}</span> @endif
                </td>
            </tr>
            <tr>
                <th>{{ __('Sample #') }}</th>
                <th>{{ __('Parameter') }}</th>
                <th>{{ __('Value') }}</th>
                <th>{{ __('Result') }}</th>
            </tr>
            @foreach($qc->samples as $s)
                <tr>
                    <td>{{ $s->sample_number }}</td>
                    <td>{{ $s->parameter_name }}</td>
                    <td>{{ $s->parameter_type === 'measurement' ? $s->value_numeric : ($s->value_boolean ? '是' : '否') }}</td>
                    <td>@if($s->is_passed) <span class="pass">{{ __('PASS') }}</span> @else <span class="fail">{{ __('FAIL') }}</span> @endif</td>
                </tr>
            @endforeach
        </table>
    @endforeach
</div>
@endif

@if($checklist)
<div class="section">
    <h2>{{ __('Packaging Checklist') }}</h2>
    <table>
        <tr><td style="width:60%">{{ __('UDI code readable') }}</td><td>@if($checklist->udi_readable) <span class="pass">{{ __('PASS') }}</span> @else <span class="fail">{{ __('FAIL') }}</span> @endif</td></tr>
        <tr><td>{{ __('Packaging in good condition') }}</td><td>@if($checklist->packaging_condition) <span class="pass">{{ __('PASS') }}</span> @else <span class="fail">{{ __('FAIL') }}</span> @endif</td></tr>
        <tr><td>{{ __('Labels readable') }}</td><td>@if($checklist->labels_readable) <span class="pass">{{ __('PASS') }}</span> @else <span class="fail">{{ __('FAIL') }}</span> @endif</td></tr>
        <tr><td>{{ __('Label matches product') }}</td><td>@if($checklist->label_matches_product) <span class="pass">{{ __('PASS') }}</span> @else <span class="fail">{{ __('FAIL') }}</span> @endif</td></tr>
        <tr><td><strong>{{ __('Overall') }}</strong></td><td>@if($checklist->all_passed) <span class="pass">{{ __('ALL PASS') }}</span> @else <span class="fail">{{ __('FAILED') }}</span> @endif</td></tr>
    </table>
    <p class="meta">检查人 {{ $checklist->checkedBy?->name ?? '-' }} | {{ $checklist->checked_at?->format('Y-m-d H:i') }}</p>
</div>
@endif
