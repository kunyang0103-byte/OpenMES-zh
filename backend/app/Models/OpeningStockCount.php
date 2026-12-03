<?php

namespace App\Models;

use App\Models\Concerns\HasTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OpeningStockCount extends Model
{
    use HasTenant;

    public const PENDING = 'pending';
    public const FROZEN = 'frozen';
    public const CLEARED = 'cleared';
    public const STATES = [self::PENDING, self::FROZEN, self::CLEARED];

    protected $fillable = [
        'tenant_id', 'tenant_key', 'source_reference', 'source_row', 'quality_state', 'initial_count',
        'review_count', 'initial_unit', 'review_unit', 'recorded_by_id', 'reviewed_by_id', 'reviewed_at',
        'lot_number', 'material_lot_id', 'stock_document_id',
    ];

    protected function casts(): array
    {
        return ['initial_count' => 'array', 'review_count' => 'array', 'reviewed_at' => 'datetime'];
    }

    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by_id')->withTrashed();
    }

    public function reviewedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by_id')->withTrashed();
    }

    public function lot(): BelongsTo
    {
        return $this->belongsTo(MaterialLot::class, 'material_lot_id')->withTrashed();
    }

    public function stockDocument(): BelongsTo
    {
        return $this->belongsTo(StockDocument::class)->withTrashed();
    }
}
