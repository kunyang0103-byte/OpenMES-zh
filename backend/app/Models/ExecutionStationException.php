<?php

namespace App\Models;

use App\Models\Concerns\HasTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ExecutionStationException extends Model
{
    use HasTenant;

    public const STATUS_OPEN = 'open';

    public const STATUS_RESOLVED = 'resolved';

    public const CATEGORIES = ['barcode_unreadable', 'material_shortage', 'equipment_fault', 'process_quality', 'other_stop'];

    public const CATEGORY_LABELS = [
        'barcode_unreadable' => '条码无法识别/污损',
        'material_shortage' => '缺料/待料',
        'equipment_fault' => '设备/工装异常',
        'process_quality' => '工艺/品质异常待确认',
        'other_stop' => '其他停工暂停',
    ];

    protected $fillable = [
        'tenant_id', 'line_id', 'workstation_id', 'work_order_id', 'serial_unit_id', 'step_no', 'cycle', 'time_run_id',
        'category', 'status', 'paused_clock', 'unit_code_input', 'description', 'reported_by', 'started_at',
        'resolved_by', 'resolved_at', 'resolution_note', 'duration_seconds',
    ];

    protected $casts = [
        'paused_clock' => 'boolean',
        'started_at' => 'datetime',
        'resolved_at' => 'datetime',
        'step_no' => 'integer',
        'cycle' => 'integer',
        'duration_seconds' => 'integer',
    ];

    public function line(): BelongsTo
    {
        return $this->belongsTo(Line::class);
    }

    public function workstation(): BelongsTo
    {
        return $this->belongsTo(Workstation::class);
    }

    public function workOrder(): BelongsTo
    {
        return $this->belongsTo(WorkOrder::class);
    }

    public function serialUnit(): BelongsTo
    {
        return $this->belongsTo(SerialUnit::class);
    }

    public function reporter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reported_by');
    }

    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }
}
