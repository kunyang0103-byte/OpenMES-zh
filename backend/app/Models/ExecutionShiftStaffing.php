<?php

namespace App\Models;

use App\Casts\CalendarDate;
use App\Models\Concerns\HasTenant;
use App\Models\Concerns\SoftDeletesWithAudit;
use Illuminate\Database\Eloquent\Model;

class ExecutionShiftStaffing extends Model
{
    use HasTenant, SoftDeletesWithAudit;

    public const DEFAULT_SHIFT = "\u{767D}\u{73ED}";

    protected $table = 'execution_shift_staffing';

    protected $fillable = [
        'tenant_id', 'business_date', 'shift_id', 'shift_name', 'line_id',
        'planned_headcount', 'actual_headcount', 'crew_multiplier', 'target_output',
        'notes', 'source', 'template_name', 'raw_payload', 'updated_by',
    ];

    protected $attributes = [
        'shift_name' => self::DEFAULT_SHIFT,
        'planned_headcount' => 0,
        'actual_headcount' => 0,
        'crew_multiplier' => '1.000',
        'source' => 'manual',
        'version' => 1,
    ];

    protected function casts(): array
    {
        return [
            'business_date' => CalendarDate::class,
            'crew_multiplier' => 'decimal:3',
            'planned_headcount' => 'integer',
            'actual_headcount' => 'integer',
            'target_output' => 'integer',
            'raw_payload' => 'array',
            'version' => 'integer',
        ];
    }
}
