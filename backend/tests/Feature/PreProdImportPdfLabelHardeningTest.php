<?php

namespace Tests\Feature;

use App\Http\Controllers\Web\Packaging\LabelPrintController;
use App\Http\Requests\Api\Mes\Engineering\BomImportRequest;
use App\Http\Requests\Api\Mes\Engineering\BomItemRequest;
use App\Import\Importers\BomImporter;
use App\Import\Importers\MaterialImporter;
use App\Import\Importers\ProductTypeImporter;
use App\Import\Importers\WorkOrderImporter;
use App\Models\Batch;
use App\Models\BatchStep;
use App\Models\LabelTemplate;
use App\Models\Line;
use App\Models\Material;
use App\Models\MaterialLot;
use App\Models\MaterialType;
use App\Models\ProcessTemplate;
use App\Models\ProductType;
use App\Models\SerialUnit;
use App\Models\Tenant;
use App\Models\UnitCarton;
use App\Models\User;
use App\Models\WorkOrder;
use App\Services\CsvImport\CsvParserService;
use App\Services\CsvImport\WorkOrderImportService;
use App\Services\Erp\BomImportService;
use App\Services\Erp\MaterialImportService;
use App\Services\Execution\Import\XlsxWorkbookReader;
use App\Services\Execution\UnitLabelService;
use App\Services\Import\ParseHealth;
use App\Services\Import\RowMapper;
use App\Services\Import\SpreadsheetReader;
use App\Services\Packaging\LabelGenerator;
use App\Services\Packaging\SerialUnitPdfFontMetrics;
use Barryvdh\DomPDF\Facade\Pdf;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use PhpOffice\PhpSpreadsheet\Calculation\Exception as CalculationException;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use ReflectionMethod;
use RuntimeException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\TestCase;
use ZipArchive;

class PreProdImportPdfLabelHardeningTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('zh-CN');
        Storage::fake('local');
    }

    private function archive(array $entries): string
    {
        $path = Storage::disk('local')->path('import.xlsx');
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE));
        foreach ($entries as $name => $xml) {
            $zip->addFromString($name, $xml);
            $zip->setCompressionName($name, ZipArchive::CM_DEFLATE);
        }
        $this->assertTrue($zip->close());

        return $path;
    }

    private function bomUpload(UploadedFile $file): BomImportRequest
    {
        $request = new BomImportRequest;
        $request->files->set('file', $file);

        return $request;
    }

    public function test_csv_preview_and_mapping_preserve_chinese_and_a_quoted_trailing_backslash(): void
    {
        $header = "工单号,备注\n";
        $csv = $header."A,\"甲\\\"\nB,齿\0轮\n";
        $path = Storage::disk('local')->path('orders.csv');
        foreach (['GBK', 'GB18030'] as $encoding) {
            file_put_contents($path, iconv('UTF-8', $encoding, $csv));
            $result = app(SpreadsheetReader::class)->read($path);
            $this->assertSame(2, $result['total']);
            $this->assertSame(['甲\\', '齿轮'], array_column($result['rows'], '备注'));
            $this->assertSame([], app(ParseHealth::class)->inspect($path, ['encoding' => 'utf-8'], $result));

            $parser = app(CsvParserService::class);
            $this->assertSame([['A', '甲\\'], ['B', '齿轮']], $parser->parse($path)['preview']);
            $mapped = $parser->parseWithMapping($path, ['description' => ['csv_column' => '备注']]);
            $this->assertSame(['甲\\', '齿轮'], array_column($mapped, 'description'));
        }
    }

    public function test_invalid_csv_upload_is_removed_even_when_the_parser_throws_an_error(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $parser = $this->partialMock(CsvParserService::class);
        $parser->shouldReceive('parse')->once()->andThrow(new \Error('internal parser failure'));
        $this->actingAs(User::factory()->admin()->create(), 'sanctum')->postJson('/api/v1/csv-imports/upload', [
            'file' => UploadedFile::fake()->createWithContent('orders.csv', "a,b\n1,2\n"),
        ])->assertUnprocessable()->assertJsonPath('message', '无法处理上传的文件，请检查格式。');
        $this->assertSame([], Storage::disk('local')->allFiles('csv-imports'));
    }

    public function test_csv_execution_keeps_the_file_for_correction_or_another_job_and_cleans_it_on_failure(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $parser = $this->partialMock(CsvParserService::class);
        $parser->shouldReceive('validateMapping')->once()->andReturn(['请指定数量列。']);
        $parser->shouldReceive('validateMapping')->once()->andThrow(new \Error('mapping error'));
        $this->actingAs(User::factory()->admin()->create(), 'sanctum');
        $upload = $this->postJson('/api/v1/csv-imports/upload', [
            'file' => UploadedFile::fake()->createWithContent('orders.csv', "a,b\n1,2\n"),
        ])->assertOk()->json('data.upload_id');
        $key = 'csv_upload_'.$upload;
        $path = cache()->get($key)['file_path'];
        $payload = ['upload_id' => $upload, 'mapping' => [
            'import_strategy' => 'update_or_create', 'columns' => ['order_no' => ['csv_column' => 'a']],
        ]];
        $url = '/api/v1/csv-imports/execute';
        cache()->put('csv_import_started_'.$upload, true);
        $this->postJson($url, $payload)->assertConflict();
        $this->assertFileExists($path);
        cache()->forget('csv_import_started_'.$upload);
        $this->postJson($url, $payload)->assertUnprocessable()->assertJsonPath('message', '列映射无效。');
        $this->assertFileExists($path);
        $this->postJson($url, $payload)->assertUnprocessable()->assertJsonPath('message', '导入启动失败，请联系管理员查看日志。');
        $this->assertFileDoesNotExist($path);
        $this->assertFalse(cache()->has($key));
    }

    public function test_excel_merge_fills_only_populated_data_rows_and_keeps_source_line_numbers(): void
    {
        $book = new Spreadsheet;
        $path = Storage::disk('local')->path('bom.xlsx');
        try {
            $sheet = $book->getActiveSheet();
            $sheet->fromArray([['产品编码', '物料编码', '用量'], ['P', 'A', 1], [null, 'B', 2]]);
            $sheet->mergeCells('A2:A4');
            $sheet->setCellValue('B5', 'C');
            (new Xlsx($book))->save($path);
        } finally {
            $book->disconnectWorksheets();
        }
        $rows = app(SpreadsheetReader::class)->read($path)['rows'];
        $this->assertSame([2, 3, 5], array_column($rows, '_row'));
        $this->assertSame(['P', 'P', ''], array_column($rows, '产品编码'));
    }

    public function test_bad_formula_uses_cached_result_or_formula_text_and_unexpected_errors_become_422(): void
    {
        $reader = app(SpreadsheetReader::class);
        $text = new ReflectionMethod($reader, 'cellText');
        foreach ([[0, '0'], [3.25, '3.25'], [null, '=1+)'], ['', '=1+)']] as [$cached, $expected]) {
            $cell = $this->createMock(Cell::class);
            $cell->expects($this->once())->method('getCalculatedValue')->willThrowException(new CalculationException('invalid formula'));
            $cell->method('getOldCalculatedValue')->willReturn($cached);
            $cell->method('getValue')->willReturn('=1+)');
            $this->assertSame($expected, $text->invoke($reader, $cell));
        }
        $broken = $this->createMock(SpreadsheetReader::class);
        $broken->method('read')->willThrowException(new \Error('unexpected XML failure'));
        $request = $this->bomUpload(UploadedFile::fake()->createWithContent('bom.xlsx', 'invalid'));
        $this->assertThrows(fn () => $request->parsedRows($broken), fn (ValidationException $e) => $e->status === 422
            && str_contains($e->errors()['file'][0], '无法读取物料清单') && ! str_contains($e->getMessage(), 'XML failure'));
    }

    public function test_archive_preflight_rejects_unsafe_xml_bad_xml_high_ratios_and_excess_entries(): void
    {
        $reader = app(SpreadsheetReader::class);
        foreach (['<!DOCTYPE worksheet><worksheet/>', '<!ENTITY x "1"><worksheet/>', '<worksheet><sheetData>'] as $xml) {
            $path = $this->archive(['xl/worksheets/sheet1.xml' => $xml]);
            $this->assertThrows(fn () => $reader->read($path), RuntimeException::class, 'XML');
            $request = $this->bomUpload(new UploadedFile($path, 'bom.xlsx', test: true));
            $this->assertThrows(fn () => $request->parsedRows($reader), ValidationException::class, '无法读取物料清单');
        }
        $path = $this->archive(['xl/sharedStrings.xml' => '<t>'.str_repeat('a', 300000).'</t>']);
        $this->assertThrows(fn () => $reader->read($path), InvalidArgumentException::class, '压缩比');
        $path = $this->archive(array_fill_keys(array_map(fn ($i) => "part-{$i}.xml", range(1, 501)), '<t/>'));
        $this->assertThrows(fn () => $reader->read($path), InvalidArgumentException::class, '文件数量');
    }

    public function test_dot_relative_sheet_target_and_uncached_formula_diagnostics(): void
    {
        $entries = [
            'xl/workbook.xml' => '<workbook xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
                .'<sheets><sheet name="检验" r:id="r1"/></sheets></workbook>',
            'xl/_rels/workbook.xml.rels' => '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                .'<Relationship Id="r1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="./worksheets/sheet1.xml"/></Relationships>',
        ];
        $sheet = fn (string $cache) => '<worksheet><sheetData><row r="2"><c r="A2"><f>1-1</f>'.$cache.'</c></row></sheetData></worksheet>';
        $reader = app(XlsxWorkbookReader::class);
        $path = $this->archive($entries + ['xl/worksheets/sheet1.xml' => $sheet('<v>0</v>')]);
        $this->assertSame('0', $reader->read($path)[0]['rows'][2][0]);
        $emptyStringFormula = '<worksheet><sheetData><row r="2"><c r="A2" t="str"><f>IF(1=1,"","x")</f><v/></c><c r="B2" t="inlineStr"><is><t>ok</t></is></c></row></sheetData></worksheet>';
        $path = $this->archive($entries + ['xl/worksheets/sheet1.xml' => $emptyStringFormula]);
        $row = $reader->read($path)[0]['rows'][2];
        $this->assertSame('ok', $row[1]);
        $this->assertSame('', $row[0] ?? '');
        $path = $this->archive($entries + ['xl/worksheets/sheet1.xml' => $sheet('')]);
        $this->assertThrows(fn () => $reader->read($path), InvalidArgumentException::class, 'A2 的公式缺少有效的缓存结果');
    }

    public function test_bom_ignores_description_columns_but_rejects_duplicate_physical_fields_and_long_notes(): void
    {
        $upload = fn (string $csv) => $this->bomUpload(UploadedFile::fake()->createWithContent('bom.csv', $csv))
            ->parsedRows(app(SpreadsheetReader::class));
        $rows = $upload("物料编码,物料名称,单台用量,损耗率,备注\nM-01,电机,２．５,３,测试\n");
        $this->assertSame([], $rows[0]['errors']);
        $this->assertSame('M-01', $rows[0]['values']['material_code']);
        $this->assertSame('2.5', $rows[0]['values']['quantity_per_unit']);
        $this->assertSame('3', $rows[0]['values']['scrap_percentage']);
        $this->assertArrayNotHasKey('物料名称', $rows[0]['values']);
        $this->assertThrows(fn () => $upload("物料编码,qty,用量\nM,1,2\n"), ValidationException::class, '重复');
        $this->assertThrows(fn () => $upload("物料编码,qty,qty\nM,1,2\n"), ValidationException::class, '重复');
        foreach ([str_repeat('字', 1001), "甲\0乙"] as $notes) {
            $this->assertTrue(Validator::make(['quantity_per_unit' => 1, 'notes' => $notes], BomItemRequest::AMOUNTS)
                ->errors()->has('notes'));
        }
        $this->assertTrue(Validator::make(['quantity_per_unit' => 1, 'notes' => str_repeat('字', 1000)], BomItemRequest::AMOUNTS)->passes());
    }

    public function test_importer_aliases_and_chinese_values_are_typed_without_changing_codes(): void
    {
        foreach ([
            [MaterialImporter::class, 'code', '物料编码'], [BomImporter::class, 'quantity_per_unit', '单台用量'],
            [ProductTypeImporter::class, 'name', '产品名称'], [WorkOrderImporter::class, 'order_no', '工单号'],
        ] as [$class, $field, $alias]) {
            $this->assertContains($alias, app($class)->fields()[$field]['aliases']);
        }
        $mapper = app(RowMapper::class);
        $importer = app(WorkOrderImporter::class);
        $row = ['工单号' => 'Ａ０１', '数量' => '３．５', '优先级' => '２', '交期' => '２０２４年２月２９日'];
        $mapping = ['工单号' => 'order_no', '数量' => 'quantity', '优先级' => 'priority', '交期' => 'due_date'];
        $this->assertSame(['order_no' => 'Ａ０１', 'quantity' => 3.5, 'priority' => 2, 'due_date' => '2024-02-29'],
            $mapper->map($row, $mapping, $importer));
        $bad = ['数量' => '1e999', '优先级' => '99999999999999999999999', '交期' => '2025年02月29日'];
        $this->assertSame(array_keys($bad), array_keys($mapper->problems($bad, $mapping, $importer)));
        foreach (['-1e-999', '1.2.3', '1,2.33'] as $number) {
            $this->assertArrayHasKey('数量', $mapper->problems(['数量' => $number], $mapping, $importer));
        }
        foreach (['是' => true, '否' => false] as $word => $value) {
            $this->assertSame(['is_active' => $value], $mapper->map(['启用' => $word], ['启用' => 'is_active'], app(MaterialImporter::class)));
        }
    }

    public function test_invalid_material_numbers_cannot_create_types_or_change_stock(): void
    {
        $material = Material::factory()->create(['code' => 'MAT', 'stock_quantity' => 8]);
        $types = MaterialType::count();
        $bad = [
            ['stock_quantity' => -1], ['min_stock_level' => -1], ['unit_price' => -0.01],
            ['stock_quantity' => 0.00001], ['unit_price' => INF], ['min_stock_level' => NAN],
            ['default_scrap_percentage' => -1], ['default_scrap_percentage' => 100.01],
        ];
        $report = app(MaterialImportService::class)->import(array_map(fn ($values) => [
            'code' => 'MAT', 'name' => '无效更新', 'material_type' => 'UNKNOWN',
        ] + $values, $bad));
        $this->assertSame(array_map('array_key_first', $bad), array_column($report['errors'], 'field'));
        $this->assertSame(0, $report['updated']);
        $this->assertSame($types, MaterialType::count());
        $this->assertEquals(8, $material->refresh()->stock_quantity);
        $this->assertNotSame('无效更新', $material->name);
    }

    public function test_invalid_recipe_is_atomic_and_the_smallest_storable_quantity_is_kept(): void
    {
        $product = ProductType::factory()->create();
        $template = ProcessTemplate::factory()->create(['product_type_id' => $product->id, 'is_active' => true]);
        $first = Material::factory()->create();
        $second = Material::factory()->create();
        $import = fn (array $changes) => app(BomImportService::class)->import([[
            'product_type_code' => $product->code,
            'components' => [
                ['material_code' => $first->code, 'quantity_per_unit' => 1],
                $changes + ['material_code' => $second->code, 'quantity_per_unit' => 1],
            ],
        ]]);
        foreach ([['quantity_per_unit' => 0.00001], ['quantity_per_unit' => INF], ['quantity_per_unit' => -1],
            ['scrap_percentage' => 100.01], ['scrap_percentage' => NAN], ['scrap_percentage' => -1]] as $changes) {
            $this->assertSame('components', $import($changes)['errors'][0]['field']);
            $this->assertSame(0, $template->bomItems()->count());
        }
        $this->assertSame(1, $import(['quantity_per_unit' => 0.00006, 'scrap_percentage' => 100])['imported']);
        $this->assertEquals(0.0001, $template->bomItems()->where('material_id', $second->id)->value('quantity_per_unit'));
    }

    public function test_work_order_quantities_lengths_and_piece_constraints_apply_to_all_three_entry_points(): void
    {
        foreach (['台', '个', '件', '套', '只', '支', '把', '张', '盒', '箱', '条', '颗', '片', '块', '根'] as $unit) {
            $this->assertTrue((new ProductType(['unit_of_measure' => $unit]))->isCountedInPieces(), $unit);
        }
        $service = app(WorkOrderImportService::class);
        $pieces = ProductType::factory()->create(['unit_of_measure' => '台']);
        $mass = ProductType::factory()->create(['unit_of_measure' => 'kg']);
        $order = WorkOrder::factory()->create(['product_type_id' => $pieces->id, 'planned_qty' => 5]);
        $bad = [
            ['quantity' => 0.001], ['quantity' => INF], ['quantity' => -1], ['quantity' => 1.5, 'product_type_code' => $pieces->code],
            ['quantity' => 1.5, 'order_no' => $order->order_no], ['unit_price' => -1], ['unit_price' => NAN],
            ['order_no' => str_repeat('单', 101)], ['customer_order_no' => str_repeat('号', 101)], ['description' => str_repeat('长', 2001)],
        ];
        $rows = array_map(fn ($row) => $row + ['order_no' => 'INVALID', 'quantity' => 1], $bad);
        $rows[] = ['order_no' => 'MASS', 'product_type_code' => $mass->code, 'quantity' => 1.125];
        $report = $service->importFromFile($rows);
        $this->assertSame(array_map('array_key_first', $bad), array_column($report['errors'], 'field'));
        $this->assertSame(1, $report['imported']);
        $this->assertEquals(1.13, WorkOrder::where('order_no', 'MASS')->value('planned_qty'));
        $this->assertEquals(5, $order->refresh()->planned_qty);
        $row = ['order_no' => 'FRACTION', 'product_type_code' => $pieces->code, 'line_code' => $order->line->code, 'planned_qty' => 1.5];
        $this->assertSame('planned_qty', $service->importErp([$row], 'update_or_create')['errors'][0]['field']);
        $this->assertSame(1, $service->import([$row + ['row_number' => 2]], 'update_or_create')['failed']);
        $this->assertDatabaseMissing('work_orders', ['order_no' => 'FRACTION']);
    }

    public function test_legacy_work_order_failure_hides_internal_errors(): void
    {
        $line = Line::factory()->create();
        $product = ProductType::factory()->create();
        $result = app(WorkOrderImportService::class)->import([[
            'row_number' => 8, 'order_no' => 'NO-PROCESS', 'line_code' => $line->code,
            'product_type_code' => $product->code, 'planned_qty' => 2,
        ]], 'update_or_create');
        $this->assertSame([['row' => 8, 'error' => '该行工单导入失败，请核对数据或联系管理员。']], $result['error_log']);
    }

    private function template(string $type, string $size = '100x50'): LabelTemplate
    {
        return new LabelTemplate([
            'type' => $type, 'name' => '测试标签', 'size' => $size, 'barcode_format' => 'code128',
            'fields_config' => LabelTemplate::defaultFieldsFor($type), 'is_active' => true,
        ]);
    }

    public function test_long_chinese_thermal_labels_have_one_nonblank_page_per_record(): void
    {
        $name = '精密泵'.str_repeat('中文名称', 20);
        $product = ProductType::factory()->create(['name' => $name, 'unit_of_measure' => '套']);
        $order = WorkOrder::factory()->create(['order_no' => 'WO-01', 'product_type_id' => $product->id]);
        $material = Material::factory()->create(['code' => 'M01', 'name' => $name]);
        $lot = MaterialLot::factory()->create(['material_id' => $material->id, 'lot_number' => 'LOT-01']);
        $batch = Batch::factory()->create(['work_order_id' => $order->id, 'lot_number' => 'FG-01']);
        $step = BatchStep::factory()->create(['batch_id' => $batch->id, 'name' => $name]);
        $carton = UnitCarton::factory()->create(['work_order_id' => $order->id]);
        SerialUnit::factory()->count(12)->create(['work_order_id' => $order->id, 'carton_id' => $carton->id]);
        $labels = app(LabelGenerator::class);
        $extractor = (new ExecutableFinder)->find('pdftotext');
        foreach ([
            ['material_lot', 'pdfForMaterialLots', $lot, '100x50'],
            ['finished_goods', 'pdfForFinishedGoods', $batch, '100x50'],
            ['workstation_step', 'pdfForBatchSteps', $step, '80x40'],
            ['carton', 'pdfForCartons', $carton, '62x29'],
            ['carton', 'pdfForCartons', $carton, '100x50'],
        ] as [$type, $method, $record, $size]) {
            $template = $this->template($type, $size);
            if ($type === 'workstation_step') {
                $template->fields_config = array_fill_keys(LabelTemplate::fieldsForType($type), true);
            }
            $pdf = $labels->$method(collect([$record, $record]), $template);
            $bytes = $pdf->output();
            $this->assertStringStartsWith('%PDF-', $bytes);
            $this->assertSame(2, $pdf->getDomPDF()->getCanvas()->get_page_count(), $type.' '.$size);
            if ($extractor !== null) {
                $text = (new Process([$extractor, '-enc', 'UTF-8', '-', '-']))->setInput($bytes)->mustRun()->getOutput();
                $pages = explode("\f", rtrim($text));
                foreach ([0, 1] as $index) {
                    $this->assertStringContainsString('精密泵', $pages[$index], $type.' '.$size);
                }
                if ($size === '62x29') {
                    $this->assertStringContainsString('另有', $pages[0]);
                }
            }
        }
    }

    public function test_zpl_has_bounded_text_configurable_cjk_font_and_no_injected_lines(): void
    {
        $product = ProductType::factory()->create(['unit_of_measure' => '台']);
        $order = WorkOrder::factory()->create(['product_type_id' => $product->id, 'planned_qty' => 7]);
        $order->productType->name = "泵\r\n^XZ~JA\\".str_repeat('超长产品', 30);
        $template = $this->template('work_order', '80x40');
        $template->fields_config = ['product' => true, 'quantity' => true, 'barcode' => true, 'qr' => true];
        $generator = app(LabelGenerator::class);
        config(['openmmes.zpl_cjk_font' => 'E:CJK.TTF']);
        $zpl = $generator->zplForWorkOrders(collect([$order]), $template);
        $this->assertSame(1, substr_count($zpl, '^XZ'));
        $this->assertStringNotContainsString("\r", $zpl);
        $this->assertStringNotContainsString('~JA', $zpl);
        $this->assertStringContainsString('^A@N,22,22,E:CJK.TTF^FB440,1,0,L,0^FD泵 XZ JA/', $zpl);
        $this->assertStringContainsString('7 台', $zpl);
        $this->assertStringContainsString('^FO480,10^BQN', $zpl);
        config(['openmmes.zpl_cjk_font' => "E:BAD.TTF\n^XZ"]);
        $fallback = $generator->zplForWorkOrders(collect([$order]), $template);
        $this->assertStringContainsString('^A0N', $fallback);
        $this->assertSame(1, substr_count($fallback, '^XZ'));
    }

    public function test_non_ascii_codes_fall_back_to_qr_and_excessive_qr_payloads_do_not_throw(): void
    {
        $labels = app(LabelGenerator::class);
        $this->assertNull($labels->barcodePng('工单一', 'code128'));
        $this->assertNull($labels->barcodePng("ABC\n123", 'code128'));
        $this->assertNull($labels->qrPng(str_repeat('中', 1500)));
        $template = $this->template('work_order');
        $template->fields_config = ['barcode' => true];
        $order = WorkOrder::factory()->create(['order_no' => '工单一']);
        $zpl = $labels->zplForWorkOrders(collect([$order]), $template);
        $this->assertStringNotContainsString('^BCN', $zpl);
        $this->assertStringContainsString('^FDQA,工单一^FS', $zpl);
        $this->assertStringContainsString('/Subtype /Image', $labels->pdfForWorkOrders(collect([$order]), $template)->output());

        $order->order_no = str_repeat('ABC', 30);
        $template->size = '62x29';
        $zpl = $labels->zplForWorkOrders(collect([$order]), $template);
        $this->assertStringNotContainsString('^BCN', $zpl);
        $this->assertStringContainsString('^FDQA,'.$order->order_no.'^FS', $zpl);
    }

    public function test_authorized_carton_zpl_uses_the_selected_tenant_layout_and_matches_the_generator(): void
    {
        $user = User::factory()->create();
        $carton = UnitCarton::factory()->closed()->create(['work_order_id' => WorkOrder::factory()]);
        $template = $this->template('carton', '62x29');
        $template->fields_config = ['carton_no' => true, 'qr' => true];
        $template->save();
        $request = Request::create('/labels', 'GET');
        $request->setUserResolver(fn () => $user);
        $response = app(LabelPrintController::class)->renderContainerForAuthorized($request, $carton, 'zpl');
        $zpl = $response->getContent();
        $this->assertSame('application/zpl', $response->headers->get('Content-Type'));
        $this->assertSame(app(LabelGenerator::class)->zplForCartons(collect([$carton]), $template), $zpl);
        $this->assertStringContainsString('^PW496', $zpl);
        $this->assertStringContainsString('^BQN', $zpl);
        $this->assertStringNotContainsString('^BCN', $zpl);
    }

    public function test_web_template_guard_rejects_the_default_or_last_template_and_fallback_is_tenant_local(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->actingAs(User::factory()->admin()->create());
        $template = $this->template('serial_unit');
        $template->is_default = true;
        $template->save();
        $alternative = $this->template('serial_unit');
        $alternative->name = '备选模板';
        $alternative->save();
        $url = '/packaging/label-templates/';
        $this->deleteJson($url.$template->id)->assertUnprocessable()->assertJsonValidationErrors('is_default');
        $this->delete($url.$alternative->id)->assertRedirect();
        $this->assertSoftDeleted($alternative);
        $template->update(['is_default' => false]);
        $this->deleteJson($url.$template->id)->assertUnprocessable()->assertJsonValidationErrors('type');
        $this->assertNotSoftDeleted($template);

        $tenant = Tenant::factory()->create();
        $fallback = app(UnitLabelService::class)->printTemplate($tenant->id);
        $this->assertFalse($fallback->exists);
        $this->assertSame($tenant->id, $fallback->tenant_id);
        $this->assertTrue($fallback->hasField('qr'));
        $this->assertNull(LabelTemplate::defaultFor('serial_unit', $tenant->id));

        $empty = $this->template('material_lot');
        $empty->fields_config = ['material' => false];
        $empty->save();
        $layout = LabelGenerator::defaultTemplate('material_lot', null);
        $this->assertFalse($layout->exists);
        $this->assertTrue($layout->hasField('barcode'));
        $this->assertSame(['material' => false], $empty->fresh()->fields_config);
    }

    public function test_oee_starts_each_line_on_its_own_page_and_does_not_append_a_blank_page(): void
    {
        $lineData = fn ($name) => [
            'line' => (object) ['name' => $name, 'code' => 'A'],
            'records' => collect(), 'downtimeByReason' => [],
            'summary' => [
                'avg_oee' => null, 'avg_availability' => null, 'avg_performance' => null, 'avg_quality' => null,
                'total_produced' => 0, 'total_scrap' => 0, 'total_downtime' => 0, 'days' => 0,
            ],
        ];
        $data = [
            'dateFrom' => '2026-01-01', 'dateTo' => '2026-01-02', 'singleLine' => false, 'generatedAt' => now(),
            'perLine' => collect([3 => $lineData('第一产线'), 8 => $lineData('第二产线')]),
        ];
        $html = view('admin.oee.print-pdf', $data)->render();
        $this->assertSame(1, substr_count($html, 'class="page-break"'));
        $this->assertStringContainsString('暂无数据', $html);
        $this->assertStringContainsString('计入时间开动率损失', $html);
        $pdf = SerialUnitPdfFontMetrics::register(Pdf::loadHTML($html)->setPaper('a4'));
        $pdf->render();
        $this->assertSame(2, $pdf->getDomPDF()->getCanvas()->get_page_count());
    }
}
