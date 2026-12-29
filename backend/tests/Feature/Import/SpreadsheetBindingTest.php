<?php

namespace Tests\Feature\Import;

use App\Exports\ErpMaterialPrepListExport;
use App\Exports\LinesideSheet;
use App\Exports\ShiftTimeReportSheet;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Tests\TestCase;

class SpreadsheetBindingTest extends TestCase
{
    public function test_text_columns_are_explicit_strings_while_quantities_stay_numeric(): void
    {
        $book = new Spreadsheet;
        try {
            foreach ([
                [new ErpMaterialPrepListExport([]), 'E', 'J'],
                [new ErpMaterialPrepListExport(['mode' => 'by_workstation']), 'F', 'L'],
                [new LinesideSheet('线边仓', ['物料编码', '账面数量'], []), 'A', 'B'],
                [new ShiftTimeReportSheet('工时', ['产线', '累计秒数'], []), 'A', 'B'],
            ] as [$export, $text, $numeric]) {
                $sheet = $book->getActiveSheet();
                foreach (['001234', '123456', '1E10', '=1+1'] as $code) {
                    $cell = $sheet->getCell($text.'2');
                    $export->bindValue($cell, $code);
                    $this->assertSame(DataType::TYPE_STRING, $cell->getDataType());
                    $this->assertSame($code, $cell->getValue());
                }
                $cell = $sheet->getCell($numeric.'2');
                $export->bindValue($cell, 12.5);
                $this->assertSame(DataType::TYPE_NUMERIC, $cell->getDataType());
            }
        } finally {
            $book->disconnectWorksheets();
        }
    }
}
