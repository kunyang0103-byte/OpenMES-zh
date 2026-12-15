<?php

namespace App\Exports;

use App\Services\Execution\MaterialPrepListService;
use Brick\Math\BigDecimal;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\DefaultValueBinder;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class LinesideSheet extends DefaultValueBinder implements FromArray, ShouldAutoSize, WithCustomValueBinder, WithHeadings, WithStrictNullComparison, WithStyles, WithTitle
{
    public function __construct(private string $name, private array $columns, private array $rows) {}

    public function title(): string
    {
        return $this->name;
    }

    public function headings(): array
    {
        return $this->columns;
    }

    public function array(): array
    {
        return array_map(fn ($row) => array_map(
            fn ($value) => match (true) {
                $value instanceof BigDecimal => (string) $value,
                is_string($value) => MaterialPrepListService::sanitizeSpreadsheetCell($value),
                default => $value,
            },
            $row
        ), $this->rows);
    }

    public function bindValue(Cell $cell, $value): bool
    {
        // Excel rounds beyond 15 significant digits. Preserve long quantities and identifiers verbatim.
        if (is_string($value) && is_numeric($value) && strlen(preg_replace('/\D/', '', $value)) > 15) {
            $cell->setValueExplicit($value, DataType::TYPE_STRING);

            return true;
        }

        return parent::bindValue($cell, $value);
    }

    public function styles(Worksheet $sheet): array
    {
        $sheet->freezePane('A2');

        return [1 => ['font' => ['bold' => true]]];
    }
}
