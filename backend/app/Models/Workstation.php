<?php

namespace App\Models;

use App\Models\Concerns\HasCustomFields;
use App\Models\Concerns\SoftDeletesWithAudit;
use App\Scopes\TenantScope;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Workstation extends Model
{
    use HasCustomFields, HasFactory;
    use SoftDeletesWithAudit;

    protected $fillable = [
        'line_id',
        'workstation_type_id',
        'code',
        'name',
        'workstation_type',
        'operator_screens',
        'unit_label_actions',
        'ideal_rate_per_hour',
        'is_active',
        'execution_capacity',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'ideal_rate_per_hour' => 'decimal:2',
            'operator_screens' => 'array',
            'unit_label_actions' => 'array',
            'execution_capacity' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::addGlobalScope(new TenantScope);

        static::saving(function (self $workstation) {
            if (! $workstation->exists || $workstation->isDirty('line_id')) {
                $workstation->tenant_id = Line::withoutGlobalScopes()->whereKey($workstation->line_id)->value('tenant_id');
            }
        });
    }

    /**
     * Get the line that owns this workstation.
     */
    public function line(): BelongsTo
    {
        return $this->belongsTo(Line::class);
    }

    /**
     * Get the workstation type for this workstation.
     */
    public function workstationType(): BelongsTo
    {
        return $this->belongsTo(WorkstationType::class);
    }

    public function executionCapabilities(): BelongsToMany
    {
        return $this->belongsToMany(WorkstationType::class, 'execution_workstation_capabilities');
    }

    /**
     * Get the template steps for this workstation.
     */
    public function templateSteps(): HasMany
    {
        return $this->hasMany(TemplateStep::class);
    }

    /**
     * Get the workers assigned to this workstation.
     */
    public function workers(): HasMany
    {
        return $this->hasMany(Worker::class);
    }

    /**
     * Time-sliced machine state history — the timeline behind the shift monitor
     * and the machine monitor's availability figures.
     */
    public function states(): HasMany
    {
        return $this->hasMany(WorkstationState::class);
    }

    /**
     * Scope to get only active workstations.
     */
    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    public function scopeOnActiveLine($query, ?int $tenantId)
    {
        return $query->whereHas('line', fn ($line) => $line->active()->where('tenant_id', $tenantId));
    }
}
