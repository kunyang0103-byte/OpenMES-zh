<?php

namespace App\Models;

use App\Models\Concerns\HasTenant;
use App\Models\Concerns\SoftDeletesWithAudit;
use Illuminate\Database\Eloquent\Model;

class LinesideWarehouse extends Model
{
    use HasTenant, SoftDeletesWithAudit;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'high_value_threshold' => 'decimal:4',
            'is_active' => 'boolean',
        ];
    }
}
