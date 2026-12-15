<?php

namespace App\Models;

use App\Models\Concerns\HasTenant;
use App\Support\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AuditLog extends Model
{
    use HasTenant;

    const UPDATED_AT = null; // Audit logs are immutable, no updated_at

    /**
     * Enforce immutability and populate tenant_id when created outside an authenticated request.
     */
    protected static function booted(): void
    {
        static::creating(function (AuditLog $log) {
            if ($log->tenant_id !== null || app(TenantContext::class)->isEstablished() || auth()->hasUser()) {
                return;
            }

            $tenantId = self::resolveTenantIdFor($log->entity_type, $log->entity_id, $log->user_id);
            if ($tenantId !== null) {
                $log->tenant_id = $tenantId;
            }
        });

        static::updating(function () {
            throw new \RuntimeException('Audit logs are immutable and cannot be modified.');
        });

        static::deleting(function () {
            throw new \RuntimeException('Audit logs are immutable and cannot be deleted.');
        });
    }

    protected $fillable = [
        'tenant_id',
        'user_id',
        'entity_type',
        'entity_id',
        'action',
        'before_state',
        'after_state',
        'ip_address',
        'user_agent',
    ];

    protected function casts(): array
    {
        return [
            'before_state' => 'array',
            'after_state' => 'array',
            'created_at' => 'datetime',
        ];
    }

    /**
     * Get the tenant that owns this audit log.
     */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    /**
     * Get the user who performed the action.
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Resolve a tenant_id from a user id or polymorphic entity reference.
     */
    public static function resolveTenantIdFor(?string $entityType, mixed $entityId, mixed $userId = null): ?int
    {
        if ($userId !== null) {
            $userTenant = User::withoutGlobalScopes()->whereKey($userId)->value('tenant_id');
            if ($userTenant !== null) {
                return (int) $userTenant;
            }
        }

        if (! $entityType || ! $entityId) {
            return null;
        }

        $class = match ($entityType) {
            'work_order' => WorkOrder::class,
            'batch' => Batch::class,
            'issue' => Issue::class,
            'maintenance_event' => MaintenanceEvent::class,
            default => $entityType,
        };

        if (! class_exists($class) || ! is_subclass_of($class, Model::class)) {
            return null;
        }

        $entity = $class::withoutGlobalScopes()->find($entityId);
        if ($entity === null) {
            return null;
        }

        $directTenant = $entity->getAttribute('tenant_id');
        if ($directTenant !== null) {
            return (int) $directTenant;
        }

        if ($entity instanceof Batch) {
            $val = $entity->workOrder()->withoutGlobalScopes()->value('tenant_id');

            return $val !== null ? (int) $val : null;
        }

        if ($entity instanceof BatchStep) {
            $batch = $entity->batch()->withoutGlobalScopes()->first();
            $val = $batch?->workOrder()->withoutGlobalScopes()->value('tenant_id');

            return $val !== null ? (int) $val : null;
        }

        if ($entity instanceof Issue) {
            $val = $entity->workOrder()->withoutGlobalScopes()->value('tenant_id')
                ?? $entity->material()->withoutGlobalScopes()->value('tenant_id')
                ?? $entity->productionDowntime()->withoutGlobalScopes()->value('tenant_id')
                ?? $entity->issueType()->withoutGlobalScopes()->value('tenant_id');

            return $val !== null ? (int) $val : null;
        }

        if ($entity instanceof IssueAction) {
            $issue = $entity->issue()->withoutGlobalScopes()->first();

            return $issue ? self::resolveTenantIdFor(Issue::class, $issue->getKey()) : null;
        }

        if ($entity instanceof MaintenanceEvent) {
            // A standalone target owns its audit even when its tenant is null.
            // Tools inherit ownership from their type, where 0 denotes the standalone factory.
            $owner = match (true) {
                $entity->line_id !== null => $entity->line()->withoutGlobalScopes()->value('tenant_id'),
                $entity->workstation_id !== null => $entity->workstation()->withoutGlobalScopes()->value('tenant_id'),
                $entity->tool_id !== null => $entity->tool()->withoutGlobalScopes()->first()
                    ?->workstationType()->withoutGlobalScopes()->value('tenant_key'),
                default => $entity->assignedTo()->withoutGlobalScopes()->value('tenant_id'),
            };

            return $owner ? (int) $owner : null;
        }

        return null;
    }

    /**
     * Get a human-readable entity name.
     */
    public function getEntityNameAttribute(): string
    {
        $parts = explode('\\', $this->entity_type);

        return end($parts);
    }

    /**
     * Scope to filter by entity type.
     */
    public function scopeEntity($query, string $entityType)
    {
        return $query->where('entity_type', 'like', "%{$entityType}%");
    }

    /**
     * Scope to filter by user.
     */
    public function scopeByUser($query, int $userId)
    {
        return $query->where('user_id', $userId);
    }

    /**
     * Scope to filter by date range.
     */
    public function scopeDateRange($query, string $startDate, string $endDate)
    {
        return $query->whereBetween('created_at', [$startDate, $endDate]);
    }
}
