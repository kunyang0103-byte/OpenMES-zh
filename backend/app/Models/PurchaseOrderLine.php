<?php

namespace App\Models;

use App\Models\Concerns\HasTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PurchaseOrderLine extends Model
{
    use HasTenant;

    protected $fillable = [
        'tenant_id', 'organization_code', 'order_no', 'line_no', 'material_id',
        'supplier_code', 'project_no', 'revision', 'ordered_qty', 'baseline_received_qty',
        'erp_receivable', 'snapshot_at', 'closed_at', 'closed_by_id', 'close_reason',
    ];

    protected function casts(): array
    {
        return [
            'ordered_qty' => 'decimal:3',
            'baseline_received_qty' => 'decimal:3',
            'erp_receivable' => 'boolean',
            'snapshot_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }

    public function material(): BelongsTo
    {
        return $this->belongsTo(Material::class);
    }

    public function receipts(): HasMany
    {
        return $this->hasMany(PurchaseReceipt::class);
    }

    public function remainingQuantity(string|float|null $received = null, ?int $excludingReceiptId = null): float
    {
        $included = $this->receipts()->when($excludingReceiptId !== null, fn ($rows) => $rows->whereKeyNot($excludingReceiptId));
        $received ??= (clone $included)->sum('received_qty');

        $returned = \Illuminate\Support\Facades\DB::table('receiving_supplier_returns')
            ->whereIn('purchase_receipt_id', $included->select('id'))->sum('quantity');

        return max(0, round((float) $this->ordered_qty - (float) $this->baseline_received_qty - (float) $received + (float) $returned, 3));
    }
}
