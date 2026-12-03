<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StationBadge extends Model
{
    protected $fillable = ['tenant_id', 'user_id', 'worker_id', 'fingerprint'];

    protected $hidden = ['fingerprint'];
}
