<?php

namespace App\Models;

use App\Models\Concerns\HasTenant;
use App\Models\Concerns\SoftDeletesWithAudit;
use Illuminate\Database\Eloquent\Model;

class LinesideStocktakeLine extends Model
{
    use HasTenant, SoftDeletesWithAudit;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'is_high_value' => 'boolean',
            'unit_price' => 'decimal:4',
            'book_qty' => 'decimal:4',
            'book_qty_at_confirm' => 'decimal:4',
            'counted_qty' => 'decimal:4',
            'variance_qty' => 'decimal:4',
            'counted_at' => 'datetime',
        ];
    }
}
