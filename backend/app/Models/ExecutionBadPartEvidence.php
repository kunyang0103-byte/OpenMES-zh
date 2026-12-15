<?php

namespace App\Models;

use App\Models\Concerns\HasTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ExecutionBadPartEvidence extends Model
{
    use HasTenant;

    protected $table = 'execution_bad_part_evidences';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'uploaded_at' => 'datetime',
            'size_bytes' => 'integer',
        ];
    }

    public function badPartCase(): BelongsTo
    {
        return $this->belongsTo(ExecutionBadPartCase::class, 'bad_part_case_id');
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }
}
