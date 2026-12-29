<?php

namespace App\Models;

use App\Models\Concerns\HasTenant;
use App\Models\Concerns\SoftDeletesWithAudit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class LinesideWarehouse extends Model
{
    use HasTenant, SoftDeletesWithAudit;

    public const SCOPE_LINES = 'lines';

    public const SCOPE_WORKSHOP = 'workshop';

    protected $guarded = ['id'];

    protected $attributes = [
        'scope' => self::SCOPE_LINES,
    ];

    // The pivot FK cascades on forceDelete. Soft deletion keeps the mapping for restore.
    public function lines(): BelongsToMany
    {
        return $this->belongsToMany(Line::class, 'lineside_warehouse_lines')
            ->withTimestamps()
            ->orderBy('lines.code')
            ->orderBy('lines.id');
    }

    protected function casts(): array
    {
        return [
            'high_value_threshold' => 'decimal:4',
            'is_active' => 'boolean',
        ];
    }
}
