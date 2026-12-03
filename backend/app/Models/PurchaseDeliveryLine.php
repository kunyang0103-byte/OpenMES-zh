<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PurchaseDeliveryLine extends Model
{
    public $timestamps = false;

    protected $fillable = ['tenant_key', 'supplier_code', 'delivery_no', 'delivery_line_no', 'source_line', 'snapshot_at'];

    protected function casts(): array
    {
        return ['source_line' => 'array', 'snapshot_at' => 'datetime'];
    }
}
