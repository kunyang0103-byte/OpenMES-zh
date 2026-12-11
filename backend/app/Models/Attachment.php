<?php

namespace App\Models;

use App\Models\Concerns\HasTenant;
use App\Models\Concerns\SoftDeletesWithAudit;
use App\Support\TenantContext;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class Attachment extends Model
{
    use HasFactory;
    use HasTenant;
    use SoftDeletesWithAudit;

    protected $fillable = [
        'tenant_id',
        'entity_type',
        'entity_id',
        'original_name',
        'storage_path',
        'mime_type',
        'file_size',
        'uploaded_by_id',
    ];

    protected static function booted(): void
    {
        static::creating(function (Attachment $attachment) {
            if ($attachment->tenant_id !== null || app(TenantContext::class)->isEstablished() || auth()->hasUser()) {
                return;
            }

            $tenantId = AuditLog::resolveTenantIdFor($attachment->entity_type, $attachment->entity_id, $attachment->uploaded_by_id);
            if ($tenantId !== null) {
                $attachment->tenant_id = $tenantId;
            }
        });
    }

    protected function casts(): array
    {
        return [
            'file_size' => 'integer',
        ];
    }

    /**
     * Get the tenant that owns this attachment.
     */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    /**
     * Get the user who uploaded this attachment.
     */
    public function uploadedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by_id');
    }

    /**
     * Get the owning entity model (polymorphic).
     */
    public function entity(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * Get a human-readable file size string.
     */
    public function getFileSizeHumanAttribute(): string
    {
        $bytes = $this->file_size ?? 0;

        if ($bytes < 1024) {
            return $bytes.' B';
        }

        if ($bytes < 1_048_576) {
            return round($bytes / 1024, 1).' KB';
        }

        return round($bytes / 1_048_576, 1).' MB';
    }
}
