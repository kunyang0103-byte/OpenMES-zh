<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ExecutionErpSyncRun extends Model
{
    public const TRIGGERS = ['schedule', 'manual', 'cli'];

    public const STATUSES = ['running', 'succeeded', 'partial', 'failed'];

    public const SCOPES = ['all', 'inventory', 'stock', 'receiving', 'material_dispatch', 'finished_outbound', 'purchase', 'bom', 'sales'];

    protected $table = 'execution_erp_sync_runs';

    protected $fillable = [
        'tenant_key', 'tenant_id', 'trigger', 'source_scope', 'status', 'triggered_by',
        'snapshot_at', 'sha256', 'summary', 'meta', 'error_samples', 'error_message',
        'started_at', 'finished_at', 'duration_ms',
    ];

    protected function casts(): array
    {
        return [
            'tenant_key' => 'integer',
            'tenant_id' => 'integer',
            'triggered_by' => 'integer',
            'summary' => 'array',
            'meta' => 'array',
            'error_samples' => 'array',
            'snapshot_at' => 'datetime',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'duration_ms' => 'integer',
        ];
    }

    public function triggeredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'triggered_by');
    }
}
