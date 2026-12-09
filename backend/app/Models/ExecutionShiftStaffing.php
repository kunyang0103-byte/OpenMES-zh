<?php

namespace App\Models;

use App\Casts\CalendarDate;
use App\Models\Concerns\HasTenant;
use App\Models\Concerns\SoftDeletesWithAudit;
use App\Scopes\TenantScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class ExecutionShiftStaffing extends Model
{
    use HasTenant;
    use SoftDeletesWithAudit { restore as private restoreWithAudit; }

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

    public function restore()
    {
        return DB::transaction(function () {
            // Saving and restoring staffing serialize on the same line, including
            // when there is no active row for this occurrence to lock.
            Line::withTrashed()->withoutGlobalScope(TenantScope::class)->lockForUpdate()->findOrFail($this->line_id);
            $occurrence = static::withoutGlobalScope(TenantScope::class)->where([
                'tenant_id' => $this->tenant_id,
                'business_date' => $this->getRawOriginal('business_date'),
                'line_id' => $this->line_id,
                'shift_name' => $this->shift_name,
            ]);
            abort_if((clone $occurrence)->exists(), 409, 'An active staffing entry already exists for this shift.');

            $this->version = 1 + (int) $occurrence->withTrashed()->max('version');

            return $this->restoreWithAudit();
        }, 3);
    }
}
