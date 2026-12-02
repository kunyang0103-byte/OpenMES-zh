<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Translate the labels of a built-in example company once its seeders have
 * finished. The seeders use English labels in some of their internal lookups;
 * doing this last keeps those lookups and the example relationships intact.
 */
final class DemoChineseText
{
    private const FIELDS = [
        'batch_steps' => ['name', 'instruction'],
        'customers' => ['name', 'notes'],
        'dashboard_widgets' => ['name', 'description'],
        'downtime_reasons' => ['name'],
        'inspection_plans' => ['name', 'description'],
        'issue_types' => ['name'],
        'issues' => ['title', 'description', 'resolution_notes'],
        'label_templates' => ['name'],
        'line_statuses' => ['name'],
        'lines' => ['name', 'description'],
        'lot_sequences' => ['name'],
        'maintenance_events' => ['title', 'description'],
        'maintenance_schedules' => ['name', 'description'],
        'material_types' => ['name'],
        'materials' => ['name', 'description'],
        'process_segments' => ['name', 'description'],
        'process_templates' => ['name'],
        'product_revisions' => ['description'],
        'product_types' => ['name', 'description'],
        'production_downtimes' => ['notes'],
        'quality_checks' => ['notes'],
        'scrap_reasons' => ['name'],
        'shifts' => ['name'],
        'template_steps' => ['name', 'instruction'],
        'tools' => ['name', 'description'],
        'unit_step_history' => ['notes'],
        'users' => ['name'],
        'view_templates' => ['name', 'description'],
        'work_orders' => ['description', 'process_snapshot'],
        'workstations' => ['name'],
    ];

    private const SNAPSHOT_LABELS = ['name', 'label', 'title', 'description', 'instruction', 'instructions', 'note', 'notes', 'caption'];

    public static function duringSeeding(callable $seed): void
    {
        if (app()->getLocale() !== 'zh-CN') {
            $seed();

            return;
        }

        DB::transaction(function () use ($seed) {
            // Keep concurrent work out of the captured sample-row set.
            if (DB::getDriverName() === 'pgsql' && DB::transactionLevel() === 1) {
                DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            }

            $boundary = self::markExisting();
            $seed();
            self::translateNewRows($boundary);
        });
    }

    /** @return array<string,int> Last existing row ID for each translatable table. */
    public static function markExisting(): array
    {
        if (app()->getLocale() !== 'zh-CN') {
            return [];
        }

        $boundary = [];
        foreach (self::FIELDS as $table => $_) {
            $boundary[$table] = (int) DB::table($table)->max('id');
        }

        return $boundary;
    }

    /** @param array<string,int> $boundary */
    public static function translateNewRows(array $boundary): void
    {
        if ($boundary === []) {
            return;
        }

        $catalog = json_decode(file_get_contents(database_path('seeders/data/demo.zh-CN.json')), true, flags: JSON_THROW_ON_ERROR);
        DB::transaction(function () use ($boundary, $catalog) {
            foreach ($boundary as $table => $previousId) {
                $fields = self::FIELDS[$table];
                DB::table($table)->select(['id', ...$fields])->where('id', '>', $previousId)
                    ->chunkById(250, function ($rows) use ($table, $fields, $catalog) {
                        foreach ($rows as $row) {
                            $changes = [];
                            foreach ($fields as $field) {
                                $text = $row->{$field};
                                if (! is_string($text)) {
                                    continue;
                                }

                                $translated = $field === 'process_snapshot'
                                    ? self::translateSnapshot($text, $catalog)
                                    : ($catalog[$text] ?? $text);
                                if ($text !== $translated) {
                                    $changes[$field] = $translated;
                                }
                            }
                            if ($changes !== []) {
                                DB::table($table)->where('id', $row->id)->update($changes);
                            }
                        }
                    });
            }
        });
    }

    private static function translateSnapshot(string $json, array $catalog): string
    {
        $value = json_decode($json);
        if (! is_object($value) && ! is_array($value)) {
            return $json;
        }

        $changed = false;
        self::translateLabels($value, $catalog, $changed);

        return $changed ? json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) : $json;
    }

    private static function translateLabels(object|array &$node, array $catalog, bool &$changed): void
    {
        foreach ($node as $key => &$value) {
            if (is_object($value) || is_array($value)) {
                self::translateLabels($value, $catalog, $changed);
            } elseif (in_array($key, self::SNAPSHOT_LABELS, true) && is_string($value) && isset($catalog[$value])) {
                $value = $catalog[$value];
                $changed = true;
            }
        }
        unset($value);
    }
}
