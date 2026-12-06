<?php

namespace App\Models;

use App\Models\Concerns\HasTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ReceivingLocation extends Model
{
    use HasTenant;

    protected $fillable = ['tenant_id', 'warehouse_id', 'code', 'name', 'is_active', 'is_quarantine'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'is_quarantine' => 'boolean'];
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }
}
