<?php

namespace App\Models;

use App\Models\Concerns\HasTenant;
use Illuminate\Database\Eloquent\Model;

class LinesideMovement extends Model
{
    use HasTenant;

    public $timestamps = false;

    protected $guarded = ['id'];

    protected $hidden = ['payload_hash', 'idempotency_key'];

    protected static function booted(): void
    {
        $immutable = static fn () => throw new \LogicException('线边流水不可修改或删除，请通过新流水更正。');
        static::updating($immutable);
        static::deleting($immutable);
    }

    protected function casts(): array
    {
        return [
            'quantity_delta' => 'decimal:4',
            'balance_after' => 'decimal:4',
            'occurred_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }
}
