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

    public const STATUS_OPEN = 'open';

    public const STATUS_RESOLVED = 'resolved';

    public const STATUS_CANCELLED = 'cancelled';

    protected $guarded = ['id'];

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

    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }
}
