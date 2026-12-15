<?php

namespace App\Models;

use App\Models\Concerns\HasTenant;
use App\Models\Concerns\SoftDeletesWithAudit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ExecutionMaterialVoucherLine extends Model
{
    use HasTenant, SoftDeletesWithAudit;

    protected $guarded = ['id', 'deleted_at', 'deleted_by_id'];

    protected function casts(): array
    {
        return [
            'is_consumable' => 'boolean',
            'requires_line_sign' => 'boolean',
            'qty_requested' => 'decimal:4',
            'qty_issued' => 'decimal:4',
            'qty_received' => 'decimal:4',
            'qty_returned' => 'decimal:4',
            'qty_discrepancy' => 'decimal:4',
            'linked_transfer_ids' => 'array',
            'linked_stock_document_ids' => 'array',
        ];
    }

    public function voucher(): BelongsTo
    {
        return $this->belongsTo(ExecutionMaterialVoucher::class, 'voucher_id');
    }

    public function replacementBinding(): BelongsTo
    {
        return $this->belongsTo(SerialUnitComponent::class, 'replacement_binding_id');
    }
}
