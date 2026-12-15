<?php

namespace App\Models;

use App\Models\Concerns\HasTenant;
use App\Models\Concerns\SoftDeletesWithAudit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class LinesideStocktake extends Model
{
    use HasTenant, SoftDeletesWithAudit;

    protected $guarded = ['id'];

    protected $hidden = ['request_hash'];

    protected function casts(): array
    {
        return [
            'confirmed_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public function lines(): HasMany
    {
        return $this->hasMany(LinesideStocktakeLine::class, 'stocktake_id')->orderBy('balance_id');
    }

    public function softDeleteCascades(): array
    {
        return [[LinesideStocktakeLine::class, 'stocktake_id']];
    }
}
