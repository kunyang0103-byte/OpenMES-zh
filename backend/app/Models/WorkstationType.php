<?php

namespace App\Models;

use App\Models\Concerns\SoftDeletesWithAudit;
use App\Support\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;
use Illuminate\Validation\Rules\Unique;

class WorkstationType extends Model
{
    use HasFactory;
    use SoftDeletesWithAudit;

    protected $fillable = [
        'code',
        'name',
        'description',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'tenant_key' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::addGlobalScope('available_workstation_types', function (Builder $query) {
            $tenant = app(TenantContext::class);
            if ($tenant->isEstablished() || auth()->hasUser()) {
                $query->availableTo($tenant->isEstablished() ? $tenant->id() : auth()->user()->tenant_id);
            }
        });
    }

    public function scopeAvailableTo(Builder $query, ?int $tenantId): Builder
    {
        return $query->where(fn ($types) => $types->whereNull('workstation_types.tenant_key')
            ->orWhere('workstation_types.tenant_key', $tenantId ?? 0));
    }

    public function isAvailableTo(?int $tenantId): bool
    {
        return $this->tenant_key === null || $this->tenant_key === ($tenantId ?? 0);
    }

    public function isOwnedBy(?int $tenantId): bool
    {
        return $this->tenant_key === $tenantId || ($tenantId === null && $this->tenant_key === 0);
    }

    public static function referenceRule(?int $tenantId, bool $active = false, ?int $currentId = null): Exists
    {
        return Rule::exists('workstation_types', 'id')->withoutTrashed()
            ->where(fn ($query) => $query->where(function ($scope) use ($tenantId) {
                $scope->whereNull('tenant_key')->orWhere('tenant_key', $tenantId ?? 0);
            })->when($active, fn ($scope) => $scope->where(fn ($types) => $types
                ->where('is_active', true)->orWhere('id', $currentId))));
    }

    public static function sharedReferenceRule(): Exists
    {
        return Rule::exists('workstation_types', 'id')->withoutTrashed()->whereNull('tenant_key');
    }

    public static function uniqueCode(?int $tenantKey, ?int $id = null): Unique
    {
        return Rule::unique('workstation_types', 'code')->withoutTrashed()->where('tenant_key', $tenantKey)->ignore($id);
    }

    /**
     * Get the workstations of this type.
     */
    public function workstations(): HasMany
    {
        return $this->hasMany(Workstation::class);
    }

    /**
     * Get the tools associated with this workstation type.
     */
    public function tools(): HasMany
    {
        return $this->hasMany(Tool::class);
    }

    /**
     * Scope to get only active workstation types.
     */
    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }
}
