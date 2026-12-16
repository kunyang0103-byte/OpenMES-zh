<?php

namespace App\Models;

use App\Models\Concerns\HasTenant;
use App\Models\Concerns\SoftDeletesWithAudit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ExecutionMaterialVoucher extends Model
{
    use HasTenant, SoftDeletesWithAudit;

    public const AUTO_ON_RELEASE = 'auto_on_release';

    public const PRODUCTION_REQUEST = 'production_request';

    public const EMERGENCY_REISSUE = 'emergency_reissue';

    public const REQUESTED = 'requested';

    public const PICKING = 'picking';

    public const ISSUED = 'issued';

    public const PARTIAL_RECEIVED = 'partial_received';

    public const RECEIVED = 'received';

    public const DISCREPANCY = 'discrepancy';

    public const CLOSED = 'closed';

    public const CANCELLED = 'cancelled';

    protected $guarded = ['id', 'deleted_at', 'deleted_by_id'];

    protected function casts(): array
    {
        return [
            'requested_at' => 'datetime',
            'issued_at' => 'datetime',
            'received_at' => 'datetime',
            'erp_synced_at' => 'datetime',
        ];
    }

    public function lines(): HasMany
    {
        return $this->hasMany(ExecutionMaterialVoucherLine::class, 'voucher_id')->orderBy('line_no');
    }

    public function workOrder(): BelongsTo
    {
        return $this->belongsTo(WorkOrder::class);
    }

    public function line(): BelongsTo
    {
        return $this->belongsTo(Line::class);
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function badPartCase(): BelongsTo
    {
        return $this->belongsTo(ExecutionBadPartCase::class, 'bad_part_case_id');
    }

    public function softDeleteCascades(): array
    {
        return [[ExecutionMaterialVoucherLine::class, 'voucher_id']];
    }
}
