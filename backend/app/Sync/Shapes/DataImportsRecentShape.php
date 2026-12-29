<?php

namespace App\Sync\Shapes;

use App\Models\User;
use App\Sync\Shape;

/**
 * Import runs (Admin → Import) from the last 90 days. The history list shows
 * the latest twenty and the run page one row, so a plant importing daily for
 * years must not ship every run to every admin on page load. Tenant scoping
 * is applied by CollectionController on top of this.
 */
class DataImportsRecentShape extends Shape
{
    public const DAYS = 90;

    public function table(): string
    {
        return 'csv_imports';
    }

    public function columns(): array
    {
        return [
            'id', 'tenant_id', 'user_id', 'entity', 'original_filename', 'filename', 'status', 'dry_run',
            'total_rows', 'processed_rows', 'created_rows', 'updated_rows', 'skipped_rows', 'failed_rows',
            'started_at', 'completed_at', 'created_at',
        ];
    }

    public function where(User $user): ?string
    {
        abort_unless($user->hasRole('Admin'), 403);

        return "created_at >= '".now()->subDays(self::DAYS)->toDateTimeString()."'";
    }

    // Shape::allows grants supervisors broad access. Channel auth also checks this key.
    public function tenantChannel(User $user): string
    {
        abort_unless($user->hasRole('Admin'), 403);

        return parent::tenantChannel($user);
    }

    public function tabs(): array
    {
        return ['import'];
    }
}
