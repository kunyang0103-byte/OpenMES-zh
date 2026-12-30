<?php

namespace App\Models;

use App\Models\Concerns\HasTenant;
use App\Models\Concerns\SoftDeletesWithAudit;
use App\Scopes\TenantScope;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class IssueType extends Model
{
    use HasFactory, HasTenant;
    use SoftDeletesWithAudit;

    protected $fillable = [
        'code',
        'name',
        'severity',
        'is_blocking',
        'is_active',
        'tenant_id',
    ];

    protected function casts(): array
    {
        return [
            'is_blocking' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    /** Only quality automation may fall back to seeded types. Keep admin queries tenant-scoped. */
    public static function qualityFailure(?int $tenantId, array $codes): ?self
    {
        $types = self::withoutGlobalScope(TenantScope::class)->whereIn('code', $codes)->active()
            ->where(fn ($q) => $q->where('tenant_id', $tenantId)->orWhereNull('tenant_id'))
            ->orderByRaw('CASE WHEN tenant_id IS NULL THEN 1 ELSE 0 END')->orderBy('id')->get();
        foreach ($codes as $code) {
            if ($type = $types->firstWhere('code', $code)) {
                return $type;
            }
        }

        return null;
    }

    /**
     * Get the issues of this type.
     */
    public function issues(): HasMany
    {
        return $this->hasMany(Issue::class);
    }

    /**
     * Scope to get only active issue types.
     */
    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    /**
     * Scope to get only blocking issue types.
     */
    public function scopeBlocking($query)
    {
        return $query->where('is_blocking', true);
    }
}
