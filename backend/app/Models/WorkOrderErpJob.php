<?php

namespace App\Models;

use App\Models\Concerns\HasTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WorkOrderErpJob extends Model
{
    use HasTenant;

    protected $fillable = ['tenant_id', 'tenant_key', 'work_order_id', 'erp_job_no', 'sort_order'];

    public function workOrder(): BelongsTo
    {
        return $this->belongsTo(WorkOrder::class);
    }
}
