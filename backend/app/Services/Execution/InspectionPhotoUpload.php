<?php

namespace App\Services\Execution;

use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

class InspectionPhotoUpload
{
    private ?string $path = null;

    public readonly string $sha256;

    public function __construct(public readonly string $bytes, public readonly string $mime, public readonly string $extension, public readonly string $originalName)
    {
        $this->sha256 = hash('sha256', $bytes);
    }

    public function store(string $directory): string
    {
        $this->path = $directory.'/'.Str::ulid().'.'.$this->extension;
        Execution::require(Storage::disk('local')->put($this->path, $this->bytes), 'The inspection photo could not be stored.');

        return $this->path;
    }

    public function transaction(Closure $operation): mixed
    {
        // Also attach cleanup to the caller's scope before a nested transaction commits.
        if (DB::transactionLevel() > 0) {
            DB::afterRollBack($this->discard(...));
        }
        try {
            return DB::transaction($operation);
        } catch (Throwable $exception) {
            $this->discard();
            throw $exception;
        }
    }

    private function discard(): void
    {
        if ($this->path !== null) {
            Storage::disk('local')->delete($this->path);
            $this->path = null;
        }
    }
}
