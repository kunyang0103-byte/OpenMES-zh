<?php

namespace App\Models;

use App\Models\Concerns\HasTenant;
use App\Support\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EventLog extends Model
{
    use HasTenant;

    const UPDATED_AT = null; // Event logs are append-only

    protected $fillable = [
        'tenant_id',
        'event_type',
        'entity_type',
        'entity_id',
        'user_id',
        'payload',
    ];

    protected static function booted(): void
    {
        static::creating(function (EventLog $log) {
            if ($log->tenant_id !== null || app(TenantContext::class)->isEstablished() || auth()->hasUser()) {
                return;
            }

            $tenantId = AuditLog::resolveTenantIdFor($log->entity_type, $log->entity_id, $log->user_id);
            if ($tenantId !== null) {
                $log->tenant_id = $tenantId;
            }
        });
    }

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'created_at' => 'datetime',
        ];
    }

    /**
     * Get the tenant that owns this event log.
     */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    /**
     * Get the user associated with this event.
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Scope to filter by event type.
     */
    public function scopeEventType($query, string $eventType)
    {
        return $query->where('event_type', $eventType);
    }

    /**
     * Scope to filter by entity.
     */
    public function scopeEntity($query, string $entityType, int $entityId)
    {
        return $query->where('entity_type', $entityType)
            ->where('entity_id', $entityId);
    }
}
