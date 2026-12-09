<?php

namespace App\Models;

use App\Models\Concerns\HasTenant;
use App\Scopes\TenantScope;
use App\Support\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;

class MaterialType extends Model
{
    use HasFactory, HasTenant;

    protected $fillable = [
        'code',
        'name',
        'tenant_id',
    ];

    protected static function booted(): void
    {
        // Older admin forms created unowned categories even for tenant materials.
        static::addGlobalScope(TenantScope::class, function (Builder $query) {
            $tenant = app(TenantContext::class);
            if ($tenant->isEstablished() || auth()->hasUser()) {
                static::constrainAvailable($query, $tenant->isEstablished() ? $tenant->id() : auth()->user()->tenant_id);
            }
        });
    }

    public static function referenceRule(?int $tenantId, string $column = 'id'): Exists
    {
        return Rule::exists('material_types', $column)->where(fn ($query) => static::constrainAvailable($query, $tenantId));
    }

    public function scopeAvailableTo(Builder $query, ?int $tenantId): Builder
    {
        $query->withoutGlobalScope(TenantScope::class);
        static::constrainAvailable($query, $tenantId);

        return $query;
    }

    public static function constrainAvailable(Builder|QueryBuilder $query, ?int $tenantId): void
    {
        $query->where(fn ($types) => $types->whereNull('material_types.tenant_id')
            ->when($tenantId !== null, fn ($owned) => $owned->orWhere('material_types.tenant_id', $tenantId)));
    }

    public function materials(): HasMany
    {
        return $this->hasMany(Material::class);
    }
}
