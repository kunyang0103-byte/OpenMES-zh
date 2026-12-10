<?php

namespace App\Services\Execution\Import;

class WorksheetCells
{
    public static function text(array $row, ?int $column): string
    {
        return $column === null ? '' : trim((string) ($row[$column] ?? ''));
    }

    public static function columns(array $row, array $patterns): array
    {
        $columns = [];
        foreach ($row as $index => $value) {
            $label = preg_replace('/[\s　]+/u', '', (string) $value);
            foreach ($patterns as $key => $pattern) {
                if (! isset($columns[$key]) && preg_match($pattern, $label)) {
                    $columns[$key] = $index;
                }
            }
        }

        return $columns;
    }
}
