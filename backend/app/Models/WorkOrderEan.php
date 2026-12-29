<?php

namespace App\Models;

use App\Models\Concerns\SoftDeletesWithAudit;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WorkOrderEan extends Model
{
    use SoftDeletesWithAudit;

    protected $table = 'work_order_eans';

    protected $fillable = ['work_order_id', 'ean'];

    protected static function booted(): void
    {
        // TenantScope on the order applies to implicit binding, scans and trash alike.
        static::addGlobalScope('work_order_tenant', fn (Builder $query) => $query
            ->whereHas('workOrder', fn (Builder $order) => $order->withTrashed()));
    }

    public function workOrder(): BelongsTo
    {
        return $this->belongsTo(WorkOrder::class);
    }
}
