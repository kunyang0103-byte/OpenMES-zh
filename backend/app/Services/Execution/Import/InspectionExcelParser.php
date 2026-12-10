<?php

namespace App\Services\Execution\Import;

use App\Services\Execution\InspectionDefinition;

class InspectionExcelParser
{
    private const HEADERS = [
        'sequence' => '/^序号/u', 'step' => '/^工序(?:名称)?$/u', 'category' => '/^过程项目/u',
        'label' => '/^检验项目/u', 'standard' => '/^检验标准/u', 'method' => '/^检验方法/u',
        'self' => '/^自检/u', 'ipqc' => '/^专检/u',
    ];

    private const NUMBER = '-?[0-9]{1,12}(?:\.[0-9]{1,6})?';

    private const UNIT = '(?:[Nn]\s*[·⋅∙×・.‧]?\s*[mM]|[Mm][Pp][Aa]|[Mm][ΩΩ]|[ΩΩ]|mm|cm|mL|°C|℃|%)';

    public function __construct(private XlsxWorkbookReader $reader) {}

    public function parse(string $path, int|string|null $sheet = null): array
    {
        return $this->parseSheets($this->reader->read($path, $sheet));
    }

    public function parseSheets(array $sheets): array
    {
        $results = [];
        foreach ($sheets as $sheet) {
            $columns = [];
            $groups = [];
            $numbered = [];
            $itemCount = 0;
            foreach ($sheet['rows'] as $rowNo => $row) {
                if ($columns === []) {
                    $candidate = WorksheetCells::columns($row, self::HEADERS);
                    if (isset($candidate['step'], $candidate['label'], $candidate['standard'])) {
                        $columns = $candidate;
                    }

                    continue;
                }
                $sequence = WorksheetCells::text($row, $columns['sequence'] ?? null);
                $label = WorksheetCells::text($row, $columns['label']);
                $standard = WorksheetCells::text($row, $columns['standard']);
                $step = WorksheetCells::text($row, $columns['step']);
                if ($label === '' || $standard === '' || ($sequence !== '' && ! preg_match('/^\d+(?:\.0+)?$/D', $sequence))) {
                    continue;
                }
                if ($step === '') {
                    continue;
                }
                if ($sequence !== '') {
                    $numbered[(int) $sequence] = true;
                }
                $method = WorksheetCells::text($row, $columns['method'] ?? null);
                $category = WorksheetCells::text($row, $columns['category'] ?? null);
                $groups[$step][] = [
                    'id' => 'item_'.$rowNo, 'label' => $label, 'standard' => $standard,
                    'method' => $method ?: null, 'category' => $category ?: null,
                    'required' => true, 'ipqc_verify' => isset($columns['self'], $columns['ipqc']),
                    ...$this->specification($standard, $method),
                ];
                $itemCount++;
            }
            $drafts = [];
            foreach ($groups as $step => $items) {
                foreach (array_chunk($items, 100) as $index => $chunk) {
                    $title = (string) $step.($index > 0 ? ' ('.($index + 1).')' : '');
                    $drafts[] = ['step_name' => (string) $step, 'parameters' => ['title' => $title, 'items' => $chunk]];
                }
            }
            $results[] = [
                'name' => $sheet['name'], 'drafts' => $drafts,
                'numbered_item_count' => count($numbered), 'item_count' => $itemCount,
            ];
        }

        return ['sheets' => $results, 'summary' => [
            'sheet_count' => count($results), 'item_count' => array_sum(array_column($results, 'item_count')),
            'numbered_item_count' => array_sum(array_column($results, 'numbered_item_count')),
        ]];
    }

    private function specification(string $standard, string $method): array
    {
        $number = self::NUMBER;
        $unit = self::UNIT;
        if (preg_match('/(?<![\d.])('.$number.')\s*±\s*('.$number.')(?![\d.])\s*('.$unit.')?/u', $standard, $match)
            && ! str_starts_with($match[2], '-')) {
            [, $nominal, $tolerance] = $match;
            $precision = max($this->precision($nominal), $this->precision($tolerance));
            $center = InspectionDefinition::scaled(InspectionDefinition::decimal($nominal, 6));
            $radius = InspectionDefinition::scaled(InspectionDefinition::decimal($tolerance, 6));
            if (abs($center) + $radius <= 999_999_999_999_999_999) {
                return [
                    'type' => 'numeric', 'nominal' => $nominal, 'tolerance' => $tolerance, 'precision' => $precision,
                    'min' => $this->limit($center - $radius, $precision), 'max' => $this->limit($center + $radius, $precision),
                    'unit' => $this->unit($match[3] ?? ''),
                ];
            }
        }
        if (preg_match('/(<=|>=|≤|≥|<|>|＜|＞)\s*('.$number.')(?![\d.])\s*('.$unit.')?/u', $standard, $match)) {
            [, $operator, $value] = $match;
            $limit = in_array($operator, ['>=', '≥', '>', '＞'], true) ? 'min' : 'max';

            return [
                'type' => 'numeric', $limit => $value, $limit.'_inclusive' => in_array($operator, ['<=', '>=', '≤', '≥'], true),
                'unit' => $this->unit($match[3] ?? ''), 'precision' => $this->precision($value),
            ];
        }
        $text = $standard.' '.$method;
        if (preg_match('/电动(?:螺丝刀|起子|螺丝批)|电批/u', $text)
            && preg_match('/(?<![0-9０-９])([3-6３４５６三四五六])\s*[档挡]|[档挡]位?\s*(?:[:：=为]\s*)?([3-6３４５６三四五六])(?![0-9０-９])/u', $text, $match)) {
            $gear = strtr($match[1] ?: $match[2], ['三' => '3', '四' => '4', '五' => '5', '六' => '6',
                '３' => '3', '４' => '4', '５' => '5', '６' => '6']);

            return ['type' => 'enum', 'options' => ['3档', '4档', '5档', '6档'], 'ok_values' => [$gear.'档']];
        }

        return ['type' => preg_match('/记录|填写|抄录/u', $standard)
            && ! preg_match('/目视|无异常|合格|紧固|扭矩/u', $text) ? 'text' : 'boolean'];
    }

    private function precision(string $value): int
    {
        return strlen(explode('.', $value)[1] ?? '');
    }

    private function limit(int $scaled, int $precision): string
    {
        [$whole, $decimal] = explode('.', InspectionDefinition::formatScaled($scaled));

        return $precision === 0 ? $whole : $whole.'.'.substr($decimal, 0, $precision);
    }

    private function unit(string $unit): ?string
    {
        $unit = preg_replace('/\s+/u', '', $unit);

        return match (strtolower($unit)) {
            '' => null,
            'mpa' => 'MPa',
            'mΩ', 'mΩ' => 'MΩ',
            'Ω' => 'Ω',
            default => preg_match('/^n.*m$/iD', $unit) ? 'N·m' : $unit,
        };
    }
}
