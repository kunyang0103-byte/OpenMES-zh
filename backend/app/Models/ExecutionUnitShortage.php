<?php

namespace App\Models;

use App\Models\Concerns\HasTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ExecutionUnitShortage extends Model
{
    use HasTenant;

    public const KIND_MISSING_MATERIAL = 'missing_material';

    public const KIND_DEFERRED_SN = 'deferred_sn';

    public const STATUS_PENDING = 'pending';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_OPEN = 'open';

    public const STATUS_RESOLVED = 'resolved';

    public const STATUS_CANCELLED = 'cancelled';

    protected $fillable = [
        'tenant_id', 'work_order_id', 'serial_unit_id', 'card_id', 'step_no', 'cycle', 'kind',
        'material_id', 'material_code', 'material_revision', 'qty_short', 'qty_resolved', 'reason', 'status',
        'authorized_by', 'authorized_at', 'resolved_by', 'resolved_at', 'resolution_binding_ids',
        'cancelled_by', 'cancelled_at', 'cancel_reason', 'requested_by', 'requested_at', 'rejected_by', 'rejected_at', 'reject_reason',
    ];

    protected $attributes = [
        'cycle' => 1,
        'qty_resolved' => 0,
        'status' => self::STATUS_OPEN,
    ];

    protected function casts(): array
    {
        return [
            'qty_short' => 'decimal:4',
            'qty_resolved' => 'decimal:4',
            'resolution_binding_ids' => 'array',
            'requested_by' => 'integer', 'requested_at' => 'datetime',
            'rejected_by' => 'integer', 'rejected_at' => 'datetime', 'reject_reason' => 'string',
            'authorized_at' => 'datetime',
            'resolved_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public function workOrder(): BelongsTo
    {
        return $this->belongsTo(WorkOrder::class);
    }

    public function serialUnit(): BelongsTo
    {
        return $this->belongsTo(SerialUnit::class);
    }

    public function material(): BelongsTo
    {
        return $this->belongsTo(Material::class);
    }

    public function authorizer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'authorized_by');
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function rejector(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rejected_by');
    }

    public function canceller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }
}
