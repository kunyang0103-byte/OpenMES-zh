<?php

namespace App\Models;

use App\Models\Concerns\HasTenant;
use Illuminate\Database\Eloquent\Model;

class LinesideBalance extends Model
{
    use HasTenant;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'on_hand_qty' => 'decimal:4',
            'total_received_qty' => 'decimal:4',
            'total_consumed_qty' => 'decimal:4',
            'total_returned_qty' => 'decimal:4',
            'total_adjusted_qty' => 'decimal:4',
            'is_high_value_override' => 'boolean',
            'last_movement_at' => 'datetime',
        ];
    }
}
