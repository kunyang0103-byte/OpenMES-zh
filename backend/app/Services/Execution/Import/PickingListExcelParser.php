<?php

namespace App\Services\Execution\Import;

class PickingListExcelParser
{
    private const STEPS = '/^(?:(?:在线|离线)工序(?:流程|名称)?|工序(?:名称|流程)?|工步)$/u';

    private const HEADERS = [
        'step' => self::STEPS, 'stage' => '/^(?:阶段|工序类别|在线[\/／]离线)$/u',
        'code' => '/^(?:物料编号|物料编码|物料号)$/u', 'name' => '/^物料名称$/u',
        'supplier' => '/^供应商(?:用量|数量)$/u', 'factory' => '/^工厂(?:用量|数量)$/u',
        'consumable_name' => '/^辅料名称$/u', 'consumable_code' => '/^(?:辅料(?:编号|编码|号)|物料号)$/u',
        'consumable_qty' => '/^辅料(?:用量|数量)$/u', 'qty' => '/^(?:用量|数量|每台用量)$/u',
    ];

    public function __construct(private XlsxWorkbookReader $reader) {}

    public function parse(string $path, int|string|null $sheet = null): array
    {
        return $this->parseSheets($this->reader->read($path, $sheet));
    }

    public function parseSheets(array $sheets): array
    {
        $results = [];
        foreach ($sheets as $sheet) {
            $sections = [];
            $previousRows = [];
            $steps = [];
            $items = [];
            $consumables = [];
            $unquantified = 0;
            foreach ($sheet['rows'] as $row) {
                $headers = $this->sections($row, $previousRows, $sheet['name']);
                array_unshift($previousRows, $row);
                $previousRows = array_slice($previousRows, 0, 3);
                if ($headers !== []) {
                    $sections = $headers;
                    $steps = [];

                    continue;
                }
                foreach ($sections as $index => $columns) {
                    $step = WorksheetCells::text($row, $columns['step']);
                    if ($step !== '') {
                        $steps[$index] = $step;
                    }
                    if (! isset($steps[$index])) {
                        continue;
                    }
                    $stage = $this->stage(WorksheetCells::text($row, $columns['stage'] ?? null), $columns['default_stage']);
                    $context = ['stage' => $stage, 'step_name' => $steps[$index]];
                    $code = WorksheetCells::text($row, $columns['code'] ?? null);
                    $name = WorksheetCells::text($row, $columns['name'] ?? null);
                    $supplier = $this->quantity(WorksheetCells::text($row, $columns['supplier'] ?? null)) ?? 0;
                    $qty = $this->quantity(WorksheetCells::text($row, $columns['factory'] ?? null)) ?? 0;
                    if ($code !== '' || $name !== '') {
                        if ($qty > 0 || $supplier > 0) {
                            $items[] = [...$context, 'material_code' => $code, 'material_name' => $name,
                                'supply_mode' => $qty > 0 ? 'factory_bind' : 'supplier_provided', 'qty' => $qty, 'supplier_qty' => $supplier];
                        } else {
                            $unquantified++;
                        }
                    }

                    $code = WorksheetCells::text($row, $columns['consumable_code'] ?? null);
                    $name = WorksheetCells::text($row, $columns['consumable_name'] ?? null);
                    if ($name === '' && $code === '') {
                        continue;
                    }
                    $note = WorksheetCells::text($row, $columns['consumable_qty'] ?? null);
                    $key = $stage."\0".$steps[$index];
                    $item = ['material_code' => $code, 'material_name' => $name, 'supply_mode' => 'factory_consumable',
                        'qty' => $this->quantity($note), 'supplier_qty' => 0, 'qty_note' => $note === '' ? '按需' : $note];
                    $consumables[$key] ??= [...$context, 'items' => []];
                    $itemKey = $code !== '' ? $code : $name;
                    if (! isset($consumables[$key]['items'][$itemKey]) || $item['qty'] !== null) {
                        $consumables[$key]['items'][$itemKey] = $item;
                    }
                }
            }
            foreach ($consumables as &$group) {
                $group['items'] = array_values($group['items']);
                foreach ($group['items'] as $item) {
                    $items[] = ['stage' => $group['stage'], 'step_name' => $group['step_name'], ...$item];
                }
            }
            unset($group);
            $results[] = ['name' => $sheet['name'], 'items' => $items, 'consumables' => array_values($consumables),
                'item_count' => count($items), 'unquantified_material_count' => $unquantified];
        }

        return ['sheets' => $results, 'summary' => [
            'sheet_count' => count($results), 'item_count' => array_sum(array_column($results, 'item_count')),
            'unquantified_material_count' => array_sum(array_column($results, 'unquantified_material_count')),
        ]];
    }

    private function sections(array $row, array $previousRows, string $sheetName): array
    {
        $boundaries = array_keys(array_filter($row, fn ($value) => preg_match(self::STEPS, preg_replace('/\s+/u', '', (string) $value))));
        $sections = [];
        foreach ($boundaries as $index => $start) {
            $end = $boundaries[$index + 1] ?? PHP_INT_MAX;
            // A single table may put a stage column immediately before its step column.
            $startAt = $index === 0 ? 0 : $start;
            $inSection = fn (int $column) => $column >= $startAt && $column < $end;
            $header = array_filter($row, $inSection, ARRAY_FILTER_USE_KEY);
            $columns = WorksheetCells::columns($header, self::HEADERS);
            if (! isset($columns['code'], $columns['name'])) {
                continue;
            }
            $afterMaterial = fn (int $column) => $column > $columns['name'] && $column < ($columns['consumable_name'] ?? $end);
            foreach ($previousRows as $previous) {
                $columns += WorksheetCells::columns(array_filter($previous, $afterMaterial, ARRAY_FILTER_USE_KEY), [
                    'supplier' => self::HEADERS['supplier'], 'factory' => self::HEADERS['factory'],
                ]);
            }
            $columns += WorksheetCells::columns(array_filter($row, $afterMaterial, ARRAY_FILTER_USE_KEY), ['factory' => self::HEADERS['qty']]);
            unset($columns['consumable_code']);
            if (isset($columns['consumable_name'])) {
                $auxiliary = array_filter($header, fn (int $column) => $column > $columns['consumable_name'], ARRAY_FILTER_USE_KEY);
                $columns += WorksheetCells::columns($auxiliary, [
                    'consumable_code' => self::HEADERS['consumable_code'],
                    'consumable_qty' => '/^(?:辅料)?(?:用量|数量)$/u',
                ]);
            }
            $columns['default_stage'] = $this->stage((string) $row[$start], $this->stage($sheetName));
            $sections[] = $columns;
        }

        return $sections;
    }

    private function stage(string $value, string $default = 'online'): string
    {
        return match (true) {
            str_contains($value, '离线'), strcasecmp($value, 'offline') === 0 => 'offline',
            str_contains($value, '在线'), strcasecmp($value, 'online') === 0 => 'online',
            default => $default,
        };
    }

    private function quantity(string $value): int|float|null
    {
        if (! preg_match('/^(?:\d+(?:\.\d+)?|\.\d+)(?:e[+-]?\d+)?$/iD', $value) || ! is_finite((float) $value)) {
            return null;
        }

        return $value + 0;
    }
}
