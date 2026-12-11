<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StationTerminal extends Model
{
    protected $fillable = [
        'tenant_id', 'workstation_id', 'label', 'token_hash', 'bound_at',
        'active_user_id', 'session_id', 'revision', 'opened_at', 'expires_at',
        'last_badge_id', 'last_badge_at', 'last_activity_at',
    ];

    protected $hidden = ['token_hash', 'session_id', 'last_badge_id', 'last_badge_at'];

    protected function casts(): array
    {
        return [
            'bound_at' => 'datetime',
            'opened_at' => 'integer',
            'expires_at' => 'integer',
            'revision' => 'integer',
            'last_badge_id' => 'integer',
            'last_badge_at' => 'integer',
            'last_activity_at' => 'integer',
        ];
    }

    public function workstation(): BelongsTo
    {
        return $this->belongsTo(Workstation::class);
    }
}
