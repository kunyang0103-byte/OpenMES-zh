<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Localize the default English display name of the built-in `auxiliary` material
 * type ("Auxiliary Material" / "auxiliary") to Simplified Chinese ("辅料").
 *
 * Strictly idempotent and non-destructive: any tenant or standalone record whose
 * display name has already been customized is left untouched.
 */
return new class extends Migration
{
    private const LEGACY_DEFAULT_NAMES = [
        'auxiliary material',
        'auxiliary',
    ];

    private const LOCALIZED_NAME = '辅料';

    public function up(): void
    {
        if (! Schema::hasTable('material_types')) {
            return;
        }

        $ids = DB::table('material_types')
            ->where('code', 'auxiliary')
            ->get(['id', 'name'])
            ->filter(function (object $row): bool {
                $normalized = strtolower(trim((string) $row->name));

                return $normalized === '' || in_array($normalized, self::LEGACY_DEFAULT_NAMES, true);
            })
            ->pluck('id')
            ->all();

        if ($ids === []) {
            return;
        }

        DB::table('material_types')
            ->whereIn('id', $ids)
            ->update([
                'name' => self::LOCALIZED_NAME,
                'updated_at' => now(),
            ]);
    }

    public function down(): void
    {
        // Keep localized display names intact on rollback to avoid overwriting user-facing data.
    }
};
