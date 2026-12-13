<?php

namespace App\Models;

use App\Models\Concerns\HasTenant;
use App\Models\Concerns\SoftDeletesWithAudit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ExecutionBadPartCase extends Model
{
    use HasTenant, SoftDeletesWithAudit;

    public const REGISTERED = 'registered';

    public const QUARANTINED = 'quarantined';

    public const REISSUE_REQUESTED = 'reissue_requested';

    public const REISSUED = 'reissued';

    public const REINSTALLED = 'reinstalled';

    public const CLOSED = 'closed';

    public const CANCELLED = 'cancelled';

    protected $guarded = ['id', 'deleted_at', 'deleted_by_id'];

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:4',
            'replacement_binding_ids' => 'array',
            'verified_pass_id' => 'integer',
            'quarantine_scanned_at' => 'datetime',
            'reported_at' => 'datetime',
            'reinstalled_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }

    public function emergencyVoucher(): BelongsTo
    {
        return $this->belongsTo(ExecutionMaterialVoucher::class, 'emergency_voucher_id');
    }

    public function serialUnit(): BelongsTo
    {
        return $this->belongsTo(SerialUnit::class);
    }

    public function removedComponent(): BelongsTo
    {
        return $this->belongsTo(SerialUnitComponent::class, 'removed_component_id');
    }

    public function replacementBinding(): BelongsTo
    {
        return $this->belongsTo(SerialUnitComponent::class, 'replacement_binding_id');
    }

    public function installedReplacementIds(): array
    {
        return $this->replacement_binding_ids ?? ($this->replacement_binding_id ? [$this->replacement_binding_id] : []);
    }

    public function quarantineLocation(): BelongsTo
    {
        return $this->belongsTo(ReceivingLocation::class, 'quarantine_location_id');
    }
}
