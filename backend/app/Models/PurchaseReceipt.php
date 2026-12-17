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
        'intake_code', 'source_line', 'supplier_lots', 'expected_qty', 'intake_hold', 'intake_standard_id', 'intake_mode',
        'purchase_reviewed_by_id', 'purchase_reviewed_at', 'purchase_review_note', 'certificate_ref',
        'certificate_recorded_by_id', 'certificate_recorded_at',
        'receiving_location_id', 'stock_document_id', 'put_away_by_id', 'put_away_at',
    ];

    protected function casts(): array
    {
        return [
            'received_qty' => 'decimal:3', 'expected_qty' => 'decimal:3', 'put_away_at' => 'datetime',
            'source_line' => 'array', 'supplier_lots' => 'array',
            'purchase_reviewed_at' => 'datetime', 'certificate_recorded_at' => 'datetime',
        ];
    }

    public function purchaseOrderLine(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrderLine::class);
    }

    public function inspection(): BelongsTo
    {
        return $this->belongsTo(Inspection::class);
    }

    public function intakeStandard(): BelongsTo
    {
        return $this->belongsTo(PurchaseIntakeStandard::class);
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(ReceivingLocation::class, 'receiving_location_id');
    }

    public function stockDocument(): BelongsTo
    {
        return $this->belongsTo(StockDocument::class);
    }

    public function receivedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by_id');
    }

    public function resolution(): ?object
    {
        $resolution = \Illuminate\Support\Facades\DB::table('receiving_resolutions')->where('purchase_receipt_id', $this->id)->first();
        if ($resolution?->batch_allocations) {
            $resolution->batch_allocations = json_decode($resolution->batch_allocations, true, flags: JSON_THROW_ON_ERROR);
        }

        return $resolution;
    }

    public function putAwayLotNumber(): ?string
    {
        return $this->inspection ? $this->inspection->lot_number.($this->resolution() ? '-P' : '') : $this->intake_code;
    }

    public function clearedQuantity(): float
    {
        return (float) ($this->resolution()?->accepted_qty ?? $this->received_qty);
    }

    public function putAwayBatches(): array
    {
        $batches = $this->supplier_lots ?? [];
        if (count($batches) <= 1) {
            return [[
                'reference' => $batches[0]['reference'] ?? $this->inspection?->supplier_lot_ref,
                'quantity' => $this->clearedQuantity(),
            ]];
        }

        $allocation = $this->resolution()?->batch_allocations;
        if ($allocation === null) {
            return $batches;
        }

        return array_filter(array_map(fn ($batch) => [
            'reference' => $batch['reference'], 'quantity' => $batch['accepted_qty'],
        ], $allocation), fn ($batch) => (float) $batch['quantity'] > 0);
    }

    public function canPutAway(): bool
    {
        if ($this->put_away_at || $this->intake_hold || ! $this->purchase_order_line_id) {
            return false;
        }
        if (! $this->inspection) {
            $mode = $this->intakeStandard?->mode ?? $this->intake_mode;

            return $mode === null || $mode === PurchaseIntakeStandard::MODE_ORDINARY;
        }
        if ($resolution = $this->resolution()) {
            return ! $this->inspection->isRejected() && $resolution->accepted_qty > 0
                && (! $resolution->deviation || ($resolution->engineering_by && $resolution->purchasing_by));
        }

        return $this->inspection->isAccepted()
            || (! $this->source_line && $this->inspection->status === Inspection::STATUS_PASS && ! $this->inspection->hasDecision());
    }

    public function receivingState(): string
    {
        $inspection = $this->inspection;

        return match (true) {
            $this->put_away_at !== null => 'put_away',
            $this->intake_hold !== null => $this->intake_hold,
            $this->canPutAway() => 'ready_to_put_away',
            $inspection?->status === Inspection::STATUS_PENDING => 'inspection_pending',
            $inspection?->isRejected() === true => $inspection->disposition,
            (bool) $this->resolution()?->deviation => 'approvals_pending',
            $inspection?->disposition === Inspection::DISPOSITION_QUARANTINE => 'quarantine',
            $inspection?->status === Inspection::STATUS_PASS && ! $inspection->hasDecision() => 'release_pending',
            default => 'quality_decision_pending',
        };
    }
}
