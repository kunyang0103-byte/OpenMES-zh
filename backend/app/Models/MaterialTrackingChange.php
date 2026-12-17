<?php

namespace App\Models;

use App\Models\Concerns\HasTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class MaterialTrackingChange extends Model
{
    use HasTenant;

    protected $fillable = [
        'tenant_id', 'material_id', 'from_type', 'to_type', 'reason', 'source',
        'impact', 'performed_by', 'performed_at',
    ];

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected function casts(): array
    {
        return ['impact' => 'array', 'performed_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(function () {
            throw new LogicException('追溯方式变更记录不可修改。');
        });

        static::deleting(function () {
            throw new LogicException('追溯方式变更记录不可删除。');
        });
    }

    public function material(): BelongsTo
    {
        return $this->belongsTo(Material::class);
    }

    public function performer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'performed_by')->withTrashed();
    }

    public function scopeForMaterial(Builder $query, Material $material): void
    {
        $query->where('tenant_id', $material->tenant_id)->where('material_id', $material->id)
            ->with(['performer' => fn ($performer) => $performer->withTrashed()
                ->where('tenant_id', $material->tenant_id)->select(['id', 'name'])])
            ->orderByDesc('performed_at')->orderByDesc('id');
    }
}
