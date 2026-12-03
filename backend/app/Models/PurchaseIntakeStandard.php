<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PurchaseIntakeStandard extends Model
{
    public const MODE_ORDINARY = 'ordinary';

    public const MODE_QUALITY = 'quality';

    public const UPDATED_AT = null;

    protected $fillable = ['material_id', 'revision', 'mode', 'certificate_name', 'published_by_id'];
}
