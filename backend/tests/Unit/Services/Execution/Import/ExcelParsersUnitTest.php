<?php

namespace Tests\Unit\Services\Execution\Import;

use App\Services\Execution\Import\InspectionExcelParser;
use App\Services\Execution\Import\PickingListExcelParser;
use App\Services\Execution\Import\StaffingExcelParser;
use App\Services\Execution\Import\XlsxWorkbookReader;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use ZipArchive;

class ExcelParsersUnitTest extends TestCase
{
    /** @var list<string> */
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }
        parent::tearDown();
    }

    private function sheetInput(array $rows, string $name = 'Sheet1', int $index = 0): array
    {
        return [['index' => $index, 'name' => $name, 'hidden' => false, 'rows' => $rows]];
    }

    private function createXlsx(array $entries): string
    {
        $path = sys_get_temp_dir().'/mes_xlsx_'.uniqid('', true).'.xlsx';
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true);
        foreach ($entries as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();
        $this->files[] = $path;

        return $path;
    }

    private function minimalWorkbookEntries(string $sheetXml, string $sharedStringsXml = '', bool $strict = false, string $extraSheet = ''): array
    {
        $ssNs = $strict
            ? 'http://purl.oclc.org/ooxml/spreadsheetml/main'
            : 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
        $relNs = $strict
            ? 'http://purl.oclc.org/ooxml/officeDocument/relationships'
            : 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

        $entries = [
            'xl/workbook.xml' => '<?xml version="1.0" encoding="UTF-8"?>'
                .'<workbook xmlns="'.$ssNs.'" xmlns:r="'.$relNs.'">'
                .'<sheets><sheet name="Main" sheetId="1" r:id="rId1"/>'.$extraSheet.'</sheets>'
                .'</workbook>',
            'xl/_rels/workbook.xml.rels' => '<?xml version="1.0" encoding="UTF-8"?>'
                .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
                .($extraSheet !== '' ? '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet2.xml"/>' : '')
                .'</Relationships>',
            'xl/worksheets/sheet1.xml' => $sheetXml,
        ];
        if ($sharedStringsXml !== '') {
            $entries['xl/sharedStrings.xml'] = $sharedStringsXml;
        }

        return $entries;
    }

    public static function inspectionSpecificationProvider(): array
    {
        return [
            'plus-minus torque normalized' => [
                '10.50 ± 0.25 N·m',
                '数显扭力扳手',
                [
                    'type' => 'numeric',
                    'nominal' => '10.50',
                    'tolerance' => '0.25',
                    'precision' => 2,
                    'min' => '10.25',
                    'max' => '10.75',
                    'unit' => 'N·m',
                ],
            ],
            'negative center plus-minus temp' => [
                '-5 ± 1.5 °C',
                '',
                [
                    'type' => 'numeric',
                    'nominal' => '-5',
                    'tolerance' => '1.5',
                    'precision' => 1,
                    'min' => '-6.5',
                    'max' => '-3.5',
                    'unit' => '°C',
                ],
            ],
            'plus-minus right at overflow boundary succeeds' => [
                '999999999999 ± 0.999999 mm',
                '',
                [
                    'type' => 'numeric',
                    'nominal' => '999999999999',
                    'tolerance' => '0.999999',
                    'precision' => 6,
                    'min' => '999999999998.000001',
                    'max' => '999999999999.999999',
                    'unit' => 'mm',
                ],
            ],
            'plus-minus overflow falls back without arithmetic crash' => [
                '999999999999 ± 2 mm',
                '',
                ['type' => 'boolean'],
            ],
            'negative tolerance rejected' => [
                '10 ± -2 mm',
                '',
                ['type' => 'boolean'],
            ],
            'ascii >= bound with MOhm' => [
                '>= 200 MΩ',
                '绝缘电阻测试仪',
                ['type' => 'numeric', 'min' => '200', 'min_inclusive' => true, 'unit' => 'MΩ', 'precision' => 0],
            ],
            'unicode ≥ bound with mpa lowercase' => [
                '≥ 0.50 mpa',
                '气密仪',
                ['type' => 'numeric', 'min' => '0.50', 'min_inclusive' => true, 'unit' => 'MPa', 'precision' => 2],
            ],
            'strict < bound with N.m unit' => [
                '< 150 N.m',
                '',
                ['type' => 'numeric', 'max' => '150', 'max_inclusive' => false, 'unit' => 'N·m', 'precision' => 0],
            ],
            'unicode ≤ bound with Ohm' => [
                '≤ 5.5 Ω',
                '',
                ['type' => 'numeric', 'max' => '5.5', 'max_inclusive' => true, 'unit' => 'Ω', 'precision' => 1],
            ],
            'fullwidth ＞ strict lower bound' => [
                '＞ 1.2',
                '',
                ['type' => 'numeric', 'min' => '1.2', 'min_inclusive' => false, 'unit' => null, 'precision' => 1],
            ],
            'electric screwdriver gear arabic' => [
                '锁紧到位',
                '电动螺丝刀4档紧固',
                ['type' => 'enum', 'options' => ['3档', '4档', '5档', '6档'], 'ok_values' => ['4档']],
            ],
            'electric screwdriver gear chinese numeral' => [
                '电批 档位：六',
                '固定面板',
                ['type' => 'enum', 'options' => ['3档', '4档', '5档', '6档'], 'ok_values' => ['6档']],
            ],
            'electric screwdriver fullwidth digit' => [
                '固定支架',
                '电动起子５挡',
                ['type' => 'enum', 'options' => ['3档', '4档', '5档', '6档'], 'ok_values' => ['5档']],
            ],
            'text record without visual/torque keyword' => [
                '记录实时序列号并抄录仪表读数',
                '',
                ['type' => 'text'],
            ],
            'text record with visual keyword defaults boolean' => [
                '记录外观目视无异常',
                '',
                ['type' => 'boolean'],
            ],
        ];
    }

    #[DataProvider('inspectionSpecificationProvider')]
    public function test_inspection_parser_specification_rules(string $standard, string $method, array $expectedSpec): void
    {
        $parser = app(InspectionExcelParser::class);
        $rows = [
            1 => [0 => '工序', 1 => '检验项目', 2 => '检验标准', 3 => '检验方法'],
            2 => [0 => '总装', 1 => '检查项', 2 => $standard, 3 => $method],
        ];

        $out = $parser->parseSheets($this->sheetInput($rows, '自检表'));
        $item = $out['sheets'][0]['drafts'][0]['parameters']['items'][0];

        foreach ($expectedSpec as $key => $value) {
            $this->assertSame($value, $item[$key] ?? null, "Mismatch for spec key '{$key}' on '{$standard}'");
        }
        $this->assertFalse($item['ipqc_verify']);
    }

    public function test_inspection_parser_paginates_over_100_items_skips_invalid_rows_and_handles_missing_columns(): void
    {
        $parser = app(InspectionExcelParser::class);

        // Missing required '检验标准' column yields 0 drafts cleanly
        $missing = $parser->parseSheets($this->sheetInput([
            1 => [0 => '序号', 1 => '工序', 2 => '检验项目'],
            2 => [0 => '1', 1 => '装泵', 2 => '泵体外观'],
        ]));
        $this->assertSame(0, $missing['summary']['item_count']);
        $this->assertSame([], $missing['sheets'][0]['drafts']);

        // 205 items -> chunks of 100, 100, 5 named '装配', '装配 (2)', '装配 (3)'
        $rows = [
            1 => [0 => '检验规范标题'],
            2 => [0 => '序号', 1 => '工序名称', 2 => '过程项目', 3 => '检验项目', 4 => '检验标准', 5 => '检验方法', 6 => '自检', 7 => '专检'],
            3 => [0 => '说明', 1 => '装配', 3 => '注记行', 4 => '跳过'],
            4 => [0 => '1.0', 1 => '', 3 => '缺工序名', 4 => '跳过'],
        ];
        for ($i = 1; $i <= 205; $i++) {
            $rows[4 + $i] = [0 => (string) $i.'.0', 1 => '装配', 2 => '扭矩', 3 => "紧固点{$i}", 4 => '10 ± 1 N·m', 5 => '扳手'];
        }

        $parsed = $parser->parseSheets($this->sheetInput($rows, '装配检验'));
        $this->assertSame(205, $parsed['summary']['item_count']);
        $this->assertSame(205, $parsed['summary']['numbered_item_count']);
        $drafts = $parsed['sheets'][0]['drafts'];
        $this->assertCount(3, $drafts);
        $this->assertSame('装配', $drafts[0]['parameters']['title']);
        $this->assertCount(100, $drafts[0]['parameters']['items']);
        $this->assertSame('装配 (2)', $drafts[1]['parameters']['title']);
        $this->assertCount(100, $drafts[1]['parameters']['items']);
        $this->assertSame('装配 (3)', $drafts[2]['parameters']['title']);
        $this->assertCount(5, $drafts[2]['parameters']['items']);
        $this->assertTrue($drafts[0]['parameters']['items'][0]['ipqc_verify']);
    }

    public function test_inspection_parser_reads_real_xlsx_via_reader(): void
    {
        $path = $this->createXlsx($this->minimalWorkbookEntries(
            '<?xml version="1.0" encoding="UTF-8"?>'
            .'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'
            .'<row r="1"><c r="A1" t="inlineStr"><is><t>工序</t></is></c><c r="B1" t="inlineStr"><is><t>检验项目</t></is></c><c r="C1" t="inlineStr"><is><t>检验标准</t></is></c></row>'
            .'<row r="2"><c r="A2" t="inlineStr"><is><t>测试</t></is></c><c r="B2" t="inlineStr"><is><t>耐压</t></is></c><c r="C2" t="inlineStr"><is><t>≥ 1.5 MPa</t></is></c></row>'
            .'</sheetData></worksheet>'
        ));

        $result = app(InspectionExcelParser::class)->parse($path, 'Main');
        $this->assertSame(1, $result['summary']['sheet_count']);
        $this->assertSame('1.5', $result['sheets'][0]['drafts'][0]['parameters']['items'][0]['min']);
    }

    public static function pickingQuantityProvider(): array
    {
        return [
            'integer' => ['2', 2],
            'decimal' => ['1.25', 1.25],
            'scientific' => ['1.5e2', 150.0],
            'negative rejected as unquantified' => ['-3', null],
            'non-numeric word rejected' => ['按需', null],
            'inf rejected' => ['INF', null],
        ];
    }

    #[DataProvider('pickingQuantityProvider')]
    public function test_picking_list_quantity_parsing(string $rawQty, int|float|null $expectedFactoryQty): void
    {
        $parser = app(PickingListExcelParser::class);
        $rows = [
            1 => [0 => '工序', 1 => '物料编码', 2 => '物料名称', 3 => '用量'],
            2 => [0 => '装配', 1 => 'MAT-01', 2 => '螺栓', 3 => $rawQty],
        ];

        $out = $parser->parseSheets($this->sheetInput($rows, '配料表'));
        if ($expectedFactoryQty !== null && $expectedFactoryQty > 0) {
            $this->assertSame(1, $out['summary']['item_count']);
            $this->assertSame(0, $out['summary']['unquantified_material_count']);
            $this->assertEquals($expectedFactoryQty, $out['sheets'][0]['items'][0]['qty']);
        } else {
            $this->assertSame(0, $out['summary']['item_count']);
            $this->assertSame(1, $out['summary']['unquantified_material_count']);
        }
    }

    public function test_picking_list_dual_sections_missing_columns_and_consumable_deduplication(): void
    {
        $parser = app(PickingListExcelParser::class);

        // Missing '物料名称' ignores section cleanly
        $missing = $parser->parseSheets($this->sheetInput([
            1 => [0 => '工序', 1 => '物料编号', 2 => '用量'],
            2 => [0 => 'Step1', 1 => 'P-01', 2 => '1'],
        ]));
        $this->assertSame(0, $missing['summary']['item_count']);

        // Side-by-side online + offline sections with split header rows & consumable dedupe
        $headerRow = [0 => '阶段', 1 => '在线工序', 2 => '物料编号', 3 => '物料名称', 6 => '辅料名称', 7 => '辅料编号', 8 => '辅料用量',
            9 => '离线工序', 10 => '物料编码', 11 => '物料名称', 12 => '数量'];
        ksort($headerRow);
        $cleanRows = [
            1 => [4 => '供应商数量', 5 => '工厂数量'],
            2 => $headerRow,
            3 => [0 => '在线', 1 => 'Step A', 2 => 'MAT-A', 3 => '水泵', 4 => '0', 5 => '1', 6 => '导热硅脂', 7 => 'CON-1', 8 => '按需',
                9 => 'Sub B', 10 => 'MAT-SUP', 11 => '阀体', 12 => '2'],
            4 => [0 => '在线', 1 => '', 2 => 'MAT-UNQ', 3 => '未定量垫片', 4 => '0', 5 => '0', 6 => '导热硅脂', 7 => 'CON-1', 8 => '0.5'],
            5 => [0 => '离线', 1 => 'Step A', 2 => 'MAT-SUP2', 3 => '厂商自带传感器', 4 => '1', 5 => '0'],
        ];

        $out = $parser->parseSheets($this->sheetInput($cleanRows));
        $sheet = $out['sheets'][0];
        $this->assertSame(1, $sheet['unquantified_material_count']);
        // Items: MAT-A (online factory_bind), MAT-SUP (offline factory_bind), MAT-SUP2 (offline supplier_provided), plus deduped CON-1 (qty 0.5 overrides '按需')
        $this->assertSame(4, $sheet['item_count']);
        $this->assertCount(1, $sheet['consumables']);
        $this->assertCount(1, $sheet['consumables'][0]['items']);
        $this->assertSame(0.5, $sheet['consumables'][0]['items'][0]['qty']);

        $byCode = collect($sheet['items'])->keyBy('material_code');
        $this->assertSame('online', $byCode['MAT-A']['stage']);
        $this->assertSame('factory_bind', $byCode['MAT-A']['supply_mode']);
        $this->assertSame('offline', $byCode['MAT-SUP']['stage']);
        $this->assertSame('offline', $byCode['MAT-SUP2']['stage']);
        $this->assertSame('supplier_provided', $byCode['MAT-SUP2']['supply_mode']);
    }

    public static function staffingRulesProvider(): array
    {
        return [
            'ppe + electrician cert + double operator' => [
                '穿戴防割手套、绝缘手套与护目镜。需持有电工证。',
                '必须双人操作或一人操作、一人监护。',
                ['防割手套', '绝缘手套', '护目镜'],
                ['电工证'],
                2,
            ],
            'at least 2 people variant' => [
                '佩戴防静电手环，不得少于2人上岗。',
                '',
                ['防静电手环'],
                [],
                2,
            ],
            'single operator without cert' => [
                '常规紧固作业，穿防砸鞋。',
                '保持台面整洁。',
                ['防砸鞋'],
                [],
                1,
            ],
        ];
    }

    #[DataProvider('staffingRulesProvider')]
    public function test_staffing_parser_extracts_ppe_certs_and_min_operators(
        string $qualifications,
        string $safetyNotes,
        array $expectedPpe,
        array $expectedCerts,
        int $expectedMinOps,
    ): void {
        $parser = app(StaffingExcelParser::class);
        $rows = [
            1 => [0 => '序号', 1 => '岗位名称', 2 => '岗位定员', 3 => '作业人员', 4 => '上岗要求', 5 => '安全注意事项', 6 => '岗位职责'],
            2 => [0 => 'GW-01', 1 => '高压装配', 2 => '2人', 3 => '张三（白班）、Alice Chen', 4 => $qualifications, 5 => $safetyNotes, 6 => '由张三完成接电并通知Alice Chen复核'],
        ];

        $out = $parser->parseSheets($this->sheetInput($rows, '定员表'));
        $post = $out['sheets'][0]['posts'][0];

        $this->assertSame(2, $post['role_headcount']);
        $this->assertSame($expectedPpe, $post['ppe']);
        $this->assertSame($expectedCerts, $post['required_certifications']);
        $this->assertSame($expectedMinOps, $post['min_operators']);
        $this->assertArrayNotHasKey('personnel', $post);
        $this->assertStringNotContainsString('张三', $post['responsibilities']);
        $this->assertStringNotContainsString('Alice Chen', $post['responsibilities']);
        $this->assertStringContainsString('[人员]', $post['responsibilities']);
    }

    public function test_staffing_parser_handles_missing_columns_and_redacts_signatures_and_notes(): void
    {
        $parser = app(StaffingExcelParser::class);

        $missing = $parser->parseSheets($this->sheetInput([
            1 => [0 => '序号', 1 => '岗位名称'],
            2 => [0 => '1', 1 => '预装岗'],
        ]));
        $this->assertSame(0, $missing['summary']['post_count']);

        $out = $parser->parseSheets($this->sheetInput([
            1 => [0 => '编制：王五', 1 => '审核：李四'],
            2 => [0 => '岗位编号', 1 => '岗位名称', 2 => '定员', 3 => '工作职责', 4 => '跨岗人员', 5 => '跨岗协作说明'],
            3 => [0 => '1.0', 1 => '总装一岗', 2 => '1', 3 => '李四负责核对管路，王五签字', 4 => '赵六', 5 => '赵六可支援总装二岗'],
            4 => [0 => '备注', 1 => '定员培训及跨岗调配需李四批准'],
            5 => [0 => '批准：陈七'],
        ]));

        $sheet = $out['sheets'][0];
        $this->assertSame(1, $sheet['post_count']);
        $post = $sheet['posts'][0];
        $this->assertSame('[人员]负责核对管路，[人员]签字', $post['responsibilities']);
        $this->assertSame(['[人员]可支援总装二岗', '定员培训及跨岗调配需[人员]批准'], $sheet['cross_role_notes']);
        $this->assertSame(['备注', '定员培训及跨岗调配需[人员]批准'], $sheet['footer_notes']);
    }

    public static function malformedWorkbookProvider(): array
    {
        return [
            'non-zip random file' => ['raw', 'not a zip archive', 'The file is not a valid XLSX archive.'],
            'missing workbook.xml' => ['zip', ['xl/_rels/workbook.xml.rels' => '<Relationships/>'], 'missing a required XML part'],
            'missing workbook.xml.rels' => ['zip', ['xl/workbook.xml' => '<workbook/>'], 'missing a required XML part'],
            'xml nul byte forbidden' => ['workbook_xml', "<?xml version=\"1.0\"?><workbook>\0</workbook>", 'forbidden declaration'],
            'doctype forbidden' => ['workbook_xml', '<?xml version="1.0"?><!DOCTYPE foo><workbook/>', 'forbidden declaration'],
            'entity forbidden' => ['sheet_xml', '<?xml version="1.0"?><!ENTITY x "1"><worksheet/>', 'forbidden declaration'],
            'malformed unclosed xml' => ['sheet_xml', '<?xml version="1.0"?><worksheet><sheetData>', 'malformed XML'],
            'path traversal worksheet target' => ['rels_target', '../secret/sheet.xml', 'invalid worksheet reference'],
            'invalid cell coordinate syntax' => ['sheet_cell', 'A0', 'invalid cell reference'],
            'column index exceeds excel max 16384' => ['sheet_cell', 'XFE1', 'out-of-bounds cell reference'],
            'row index exceeds excel max 1048576' => ['sheet_cell', 'A1048577', 'out-of-bounds cell reference'],
            'invalid shared string index' => [
                'entries',
                [
                    'xl/sharedStrings.xml' => '<?xml version="1.0"?><sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><si><t>OnlyZero</t></si></sst>',
                    'sheet' => '<?xml version="1.0"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData><row r="1"><c r="A1" t="s"><v>9</v></c></row></sheetData></worksheet>',
                ],
                'invalid shared string reference',
            ],
            'inverted merge cell range' => [
                'sheet_xml',
                '<?xml version="1.0"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
                .'<sheetData><row r="3"><c r="C3" t="inlineStr"><is><t>X</t></is></c></row></sheetData>'
                .'<mergeCells><mergeCell ref="C3:A1"/></mergeCells></worksheet>',
                'invalid or oversized merged range',
            ],
        ];
    }

    #[DataProvider('malformedWorkbookProvider')]
    public function test_workbook_reader_rejects_malformed_or_unsafe_files(string $mode, mixed $payload, string $expectedMessage): void
    {
        $reader = app(XlsxWorkbookReader::class);

        if ($mode === 'raw') {
            $path = sys_get_temp_dir().'/mes_bad_'.uniqid('', true).'.xlsx';
            file_put_contents($path, $payload);
            $this->files[] = $path;
        } elseif ($mode === 'zip') {
            $path = $this->createXlsx($payload);
        } elseif ($mode === 'workbook_xml') {
            $entries = $this->minimalWorkbookEntries('<worksheet/>');
            $entries['xl/workbook.xml'] = $payload;
            $path = $this->createXlsx($entries);
        } elseif ($mode === 'sheet_xml') {
            $path = $this->createXlsx($this->minimalWorkbookEntries($payload));
        } elseif ($mode === 'rels_target') {
            $entries = $this->minimalWorkbookEntries('<worksheet/>');
            $entries['xl/_rels/workbook.xml.rels'] = '<?xml version="1.0"?>'
                .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="'.$payload.'"/>'
                .'</Relationships>';
            $path = $this->createXlsx($entries);
        } elseif ($mode === 'sheet_cell') {
            $path = $this->createXlsx($this->minimalWorkbookEntries(
                '<?xml version="1.0"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'
                .'<row r="1"><c r="'.$payload.'"><v>1</v></c></row></sheetData></worksheet>'
            ));
        } else {
            $path = $this->createXlsx($this->minimalWorkbookEntries($payload['sheet'], $payload['sharedStrings'] ?? $payload['xl/sharedStrings.xml']));
        }

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($expectedMessage);
        $reader->read($path);
    }

    public function test_workbook_reader_missing_oversized_unknown_sheet_and_rich_strict_ooxml(): void
    {
        $reader = app(XlsxWorkbookReader::class);

        // Missing path
        try {
            $reader->read(sys_get_temp_dir().'/does_not_exist_'.uniqid('', true).'.xlsx');
            $this->fail('Expected InvalidArgumentException for missing file.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('no larger than 15 MB', $e->getMessage());
        }

        // > 15MB sparse file
        $hugePath = sys_get_temp_dir().'/mes_huge_'.uniqid('', true).'.xlsx';
        $fh = fopen($hugePath, 'wb');
        ftruncate($fh, XlsxWorkbookReader::MAX_UPLOAD_BYTES + 1);
        fclose($fh);
        $this->files[] = $hugePath;
        try {
            $reader->read($hugePath);
            $this->fail('Expected InvalidArgumentException for >15MB file.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('no larger than 15 MB', $e->getMessage());
        }

        // Strict OOXML + rich shared string + boolean + error + merged cells + hidden sheet
        $entries = $this->minimalWorkbookEntries(
            '<?xml version="1.0" encoding="UTF-8"?>'
            .'<worksheet xmlns="http://purl.oclc.org/ooxml/spreadsheetml/main"><sheetData>'
            .'<row r="1"><c r="A1" t="s"><v>0</v></c><c r="C1" t="b"><v>1</v></c><c r="D1" t="e"><v>#DIV/0!</v></c></row>'
            .'<row r="2"><c r="A2" t="inlineStr"><is><r><t>Hello </t></r><r><t>World</t></r></is></c></row>'
            .'</sheetData><mergeCells><mergeCell ref="A1:B2"/></mergeCells></worksheet>',
            '<?xml version="1.0" encoding="UTF-8"?>'
            .'<sst xmlns="http://purl.oclc.org/ooxml/spreadsheetml/main"><si><r><t>富文本</t></r><r><t>表头</t></r></si></sst>',
            strict: true,
            extraSheet: '<sheet name="HiddenData" sheetId="2" state="hidden" r:id="rId2"/>'
        );
        $entries['xl/worksheets/sheet2.xml'] = '<?xml version="1.0" encoding="UTF-8"?>'
            .'<worksheet xmlns="http://purl.oclc.org/ooxml/spreadsheetml/main"><sheetData>'
            .'<row r="1"><c r="A1" t="inlineStr"><is><t>Secret</t></is></c></row></sheetData></worksheet>';
        $path = $this->createXlsx($entries);

        // Default skips hidden sheet
        $visible = $reader->read($path);
        $this->assertCount(1, $visible);
        $this->assertSame('Main', $visible[0]['name']);
        $this->assertSame('富文本表头', $visible[0]['rows'][1][0]);
        $this->assertSame('富文本表头', $visible[0]['rows'][1][1]);
        $this->assertTrue($visible[0]['rows'][1][2]);
        $this->assertArrayNotHasKey(3, $visible[0]['rows'][1]); // t="e" ignored
        $this->assertSame('Hello World', $visible[0]['rows'][2][0]);
        $this->assertSame('富文本表头', $visible[0]['rows'][2][1]); // merge fill

        // Include hidden sheets
        $all = $reader->read($path, skipHiddenSheets: false);
        $this->assertCount(2, $all);
        $this->assertTrue($all[1]['hidden']);
        $this->assertSame('Secret', $all[1]['rows'][1][0]);

        // Select unknown sheet
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('selected worksheet could not be found');
        $reader->read($path, 'MissingSheet');
    }
}
