<?php

namespace App\Models;

use App\Models\Concerns\HasTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PurchaseReceipt extends Model
{
    use HasTenant;

    protected $fillable = [
        'tenant_id', 'purchase_order_line_id', 'inspection_id', 'supplier_code', 'delivery_no',
        'delivery_line_no', 'delivery_date', 'material_revision', 'received_qty', 'received_by_id',
        'receiving_location_id', 'stock_document_id', 'put_away_by_id', 'put_away_at',
    ];

    protected function casts(): array
    {
        return ['received_qty' => 'decimal:3', 'put_away_at' => 'datetime'];
    }

    public function purchaseOrderLine(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrderLine::class);
    }

    public function inspection(): BelongsTo
    {
        return $this->belongsTo(Inspection::class);
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(ReceivingLocation::class, 'receiving_location_id');
    }

    public function stockDocument(): BelongsTo
    {
        return $this->belongsTo(StockDocument::class);
    }

    public function resolution(): ?object
    {
        return \Illuminate\Support\Facades\DB::table('receiving_resolutions')->where('purchase_receipt_id', $this->id)->first();
    }

    public function putAwayLotNumber(): string
    {
        return $this->inspection->lot_number.($this->resolution() ? '-P' : '');
    }

    public function clearedQuantity(): float
    {
        return (float) ($this->resolution()?->accepted_qty ?? $this->received_qty);
    }

    public function canPutAway(): bool
    {
        if ($resolution = $this->resolution()) {
            return ! $this->put_away_at && ! $this->inspection->isRejected() && $resolution->accepted_qty > 0
                && (! $resolution->deviation || ($resolution->engineering_by && $resolution->purchasing_by));
        }

        return $this->put_away_at === null && (
            $this->inspection->isAccepted()
            || ($this->inspection->status === Inspection::STATUS_PASS && ! $this->inspection->hasDecision())
        );
    }
}
