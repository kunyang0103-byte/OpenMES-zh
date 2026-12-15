<?php

namespace App\Models;

use App\Models\Concerns\HasTenant;
use App\Models\Concerns\SoftDeletesWithAudit;
use Illuminate\Database\Eloquent\Model;

class ExecutionDefectCode extends Model
{
    use HasTenant, SoftDeletesWithAudit;

    public const CATEGORIES = ['assembly', 'electrical', 'piping', 'leak_test', 'appearance', 'incoming', 'other'];

    public const SEVERITIES = ['minor', 'major', 'critical'];

    protected $guarded = ['id', 'tenant_key', 'deleted_at', 'deleted_by_id'];

    protected $attributes = [
        'severity' => 'major',
        'is_active' => true,
        'sort_order' => 0,
    ];

    protected static function booted(): void
    {
        $syncTenantKey = static function (self $model): void {
            // A partial select without tenant_id must not move an existing code to key 0.
            if (! $model->exists || array_key_exists('tenant_id', $model->getAttributes())) {
                $model->tenant_key = (int) ($model->tenant_id ?? 0);
            }
        };

        static::saving($syncTenantKey);
        // HasTenant can supply an implicit tenant during creating, after saving.
        static::creating($syncTenantKey);
    }

    protected function casts(): array
    {
        return [
            'tenant_key' => 'integer',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }
}
