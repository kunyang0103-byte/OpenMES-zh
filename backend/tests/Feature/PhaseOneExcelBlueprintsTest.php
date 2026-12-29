<?php

namespace Tests\Feature;

use App\Models\Line;
use App\Models\Material;
use App\Models\ProcessTemplate;
use App\Models\ProductRevision;
use App\Models\ProductType;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Workstation;
use App\Models\WorkstationType;
use App\Services\Execution\Execution;
use App\Services\Execution\Import\XlsxWorkbookReader;
use App\Services\Execution\InspectionDefinition;
use App\Services\Execution\InspectionSampleTemplates;
use App\Services\Execution\RouteCompiler;
use App\Services\Execution\RouteDesignService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use ZipArchive;

class PhaseOneExcelBlueprintsTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/mes/v1/engineering/';

    private const SHEET_NS = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';

    private const DOC_NS = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    private const XLSX_NS = 'http://schemas.openxmlformats.org/package/2006/relationships';

    private array $files = [];

    private Tenant $tenant;

    private User $engineer;

    private User $operator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->tenant = Tenant::factory()->create();
        $this->engineer = $this->user($this->tenant, Execution::ENGINEER);
        $this->operator = $this->user($this->tenant, Execution::OPERATE);
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $path) {
            unlink($path);
        }
        parent::tearDown();
    }

    public function test_workbook_reads_cached_scalars_rich_strings_merges_and_sheet_selections(): void
    {
        $path = $this->workbook([
            ['name' => '可见', 'xml' => $this->sheet([
                1 => ['A' => ['s', '0'], 'B' => ['b', '0'], 'C' => ['n', '12.50', '5*2.5']],
                3 => [],
            ], '<mergeCell ref="A1:A2"/>')],
            ['name' => '隐藏', 'state' => 'veryHidden', 'xml' => $this->sheet([1 => ['A' => '隐藏表']])],
        ], ['xl/sharedStrings.xml' => '<sst xmlns="'.self::SHEET_NS.'"><si><r><t>合</t></r><r><t>并</t></r><rPh><t>ignored</t></rPh></si></sst>']);
        $reader = app(XlsxWorkbookReader::class);
        $visible = $reader->read($path);
        $this->assertCount(1, $visible);
        $this->assertSame([1 => ['合并', false, '12.50'], 2 => ['合并']], $visible[0]['rows']);
        $this->assertSame(1, $reader->read($path, '隐藏', skipHiddenSheets: false)[0]['index']);
        $this->assertSame($visible[0]['rows'] + [3 => []], $reader->read($path, 0, trimTrailingEmpty: false)[0]['rows']);
        $this->expectException(InvalidArgumentException::class);
        $reader->read($path, '未知工作表');
    }

    public static function rejectedArchives(): array
    {
        return [
            'external entity' => ['entity', '工作簿的 XML 中含有不允许的声明或编码，请重新导出。'],
            'entity only' => ['entity_only', '工作簿的 XML 中含有不允许的声明或编码，请重新导出。'],
            'entry count' => ['entries', '工作簿内的文件数量超过 500 个，请精简后重试。'],
            'entry bytes' => ['entry_size', '工作簿解压后的大小或压缩比超出限制，请拆分后重试。'],
            'total bytes' => ['total_size', '工作簿解压后的大小或压缩比超出限制，请拆分后重试。'],
            'compression ratio' => ['ratio', '工作簿解压后的大小或压缩比超出限制，请拆分后重试。'],
            'uploaded bytes' => ['upload', '15 MB'],
            'merged area' => ['merge', '工作表中的合并单元格范围无效或过大，请检查后重试。'],
        ];
    }

    #[DataProvider('rejectedArchives')]
    public function test_invalid_archives_are_rejected(string $kind, string $message): void
    {
        $contents = $this->sheet([1 => ['A' => '合并']]);
        $extra = [];
        $stored = false;
        switch ($kind) {
            case 'entity':
                $contents = '<!DOCTYPE worksheet [<!ENTITY ext SYSTEM "file:///nonexistent-b3-test">]>'.$contents;
                break;
            case 'entity_only':
                $contents = '<!ENTITY invalid "synthetic">'.$contents;
                break;
            case 'entries':
                for ($index = 0; $index < 498; $index++) {
                    $extra["extra/{$index}.xml"] = '<ignored/>';
                }
                break;
            case 'entry_size':
                $extra['oversized.xml'] = str_repeat('x', 20 * 1024 * 1024 + 1);
                break;
            case 'total_size':
                // Repeated pseudorandom blocks compress below the upload limit,
                // without triggering the per-entry size or ratio guard.
                mt_srand(2026);
                $block = '';
                for ($index = 0; $index < 1024; $index++) {
                    $block .= hash('sha256', (string) mt_rand(), true);
                }
                $block = substr($block, 0, 16 * 1024);
                $extra = array_fill_keys(['one.xml', 'two.xml', 'three.xml'], str_repeat($block, 18 * 64));
                break;
            case 'ratio':
                $extra['ratio.xml'] = str_repeat('x', 1024 * 1024);
                break;
            case 'upload':
                $stored = true;
                $extra['upload.xml'] = str_repeat('x', XlsxWorkbookReader::MAX_UPLOAD_BYTES + 1);
                break;
            case 'merge':
                $contents = $this->sheet([1 => ['A' => '合并']], '<mergeCell ref="A1:XFD1048576"/>');
                break;
        }
        $path = $this->workbook([['name' => '安全验证', 'xml' => $contents]], $extra, $stored);
        if ($kind === 'total_size') {
            $zip = new ZipArchive;
            $this->assertTrue($zip->open($path, ZipArchive::RDONLY));
            $entry = $zip->statName('one.xml');
            $this->assertLessThanOrEqual(200, $entry['size'] / $entry['comp_size']);
            $this->assertLessThan(XlsxWorkbookReader::MAX_UPLOAD_BYTES, filesize($path));
            $zip->close();
        }
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        app(XlsxWorkbookReader::class)->read($path);
    }

    public function test_inspection_upload_preserves_merged_rows_and_freezes_typed_specs(): void
    {
        $xml = $this->sheet([
            1 => ['A' => '示例巡检表'],
            4 => ['A' => '序号', 'B' => '工序', 'C' => '过程项目', 'D' => '检验项目',
                'E' => '检验标准 / 技术要求（含判定值）', 'F' => '检验方法 / 工具', 'G' => '自检', 'I' => '专检'],
            5 => ['A' => '1', 'B' => '机械装配', 'C' => '扭矩', 'D' => '机架', 'E' => '按 30±2N·m 紧固', 'F' => '扭矩扳手'],
            6 => ['E' => '6.5±0.5N·m', 'F' => '扭矩起子'],
            7 => ['A' => '2', 'B' => '安规', 'C' => '电气', 'D' => '绝缘', 'E' => '500 V DC，＞2MΩ'],
            8 => ['A' => '3', 'D' => '接地', 'E' => '接地电阻＜0.1Ω'],
            9 => ['A' => '4', 'B' => '气密', 'C' => '二次侧', 'D' => '压降', 'E' => '保压后≤0.02Mpa'],
            10 => ['A' => '5', 'B' => '电控装配', 'C' => '导轨', 'D' => '档位', 'E' => '固定螺丝', 'F' => '电动螺丝刀，档位：四'],
            11 => ['A' => '签字栏', 'B' => '备注', 'D' => '签名', 'E' => '说明'],
        ], '<mergeCell ref="A5:A6"/><mergeCell ref="B5:B6"/><mergeCell ref="C5:C6"/><mergeCell ref="D5:D6"/><mergeCell ref="B7:B8"/><mergeCell ref="C7:C8"/>');
        $path = $this->workbook([['name' => '小功率', 'xml' => $xml], ['name' => '大功率', 'xml' => $xml]]);
        $result = $this->actingAs($this->engineer)->post(self::API.'import/inspection-excel', ['file' => $this->upload($path)])
            ->assertOk()->assertJsonPath('data.summary.sheet_count', 2)->assertJsonPath('data.summary.item_count', 12)
            ->assertJsonPath('data.summary.numbered_item_count', 10)->json('data.sheets.0.drafts');
        $mechanical = $result[0]['parameters']['items'];
        $this->assertSame('机架', $mechanical[1]['label']);
        $this->assertSame('扭矩', $mechanical[1]['category']);
        $this->assertSame(['30', '2', '28', '32', 'N·m', 0],
            array_map(fn ($key) => $mechanical[0][$key], ['nominal', 'tolerance', 'min', 'max', 'unit', 'precision']));
        $this->assertSame('6.0', $mechanical[1]['min']);
        $this->assertSame(1, $mechanical[1]['precision']);
        $this->assertTrue($mechanical[1]['ipqc_verify']);
        $this->assertSame('扭矩起子', $mechanical[1]['method']);
        $safety = $result[1]['parameters']['items'];
        $this->assertSame(['2', false, 'MΩ'], [$safety[0]['min'], $safety[0]['min_inclusive'], $safety[0]['unit']]);
        $this->assertSame(['0.1', false, 'Ω'], [$safety[1]['max'], $safety[1]['max_inclusive'], $safety[1]['unit']]);
        $pressure = $result[2]['parameters']['items'][0];
        $this->assertSame(['0.02', true, 'MPa'], [$pressure['max'], $pressure['max_inclusive'], $pressure['unit']]);
        $this->assertSame(['4档'], $result[3]['parameters']['items'][0]['ok_values']);
        foreach ($result as $draft) {
            $this->assertNotEmpty(InspectionDefinition::freeze($draft['parameters'])['items']);
        }
        $this->post(self::API.'import/inspection-excel?sheet='.rawurlencode('大功率'), ['file' => $this->upload($path)])
            ->assertOk()->assertJsonPath('data.summary.sheet_count', 1)->assertJsonPath('data.sheets.0.name', '大功率');
    }

    public function test_picking_upload_splits_parallel_sections_and_deduplicates_step_consumables(): void
    {
        $path = $this->workbook([['name' => '领料', 'xml' => $this->sheet([
            1 => ['D' => '供应商用量', 'E' => '工厂用量'],
            4 => ['A' => '在线工序流程', 'B' => '物料编号', 'C' => '物料名称', 'E' => '数量',
                'F' => '辅料名称', 'G' => '物料号', 'H' => '数量', 'I' => '离线工序流程', 'J' => '物料编号',
                'K' => '物料名称', 'L' => '数量', 'M' => '辅料名称', 'N' => '物料号'],
            5 => ['A' => '总装', 'B' => 'M-101', 'C' => '水泵', 'D' => '3', 'E' => '1',
                'F' => '密封带', 'G' => 'C-101', 'H' => '按需', 'I' => '预装', 'J' => 'M-201', 'K' => '电控模块', 'L' => '2',
                'M' => '标签', 'N' => 'C-201'],
            6 => ['B' => 'M-102', 'C' => '供应商预装件', 'D' => '2', 'E' => '0', 'F' => '密封带', 'G' => 'C-101', 'H' => '0.5'],
            9 => ['A' => '阶段', 'B' => '工序', 'C' => '物料号', 'D' => '物料名称', 'E' => '工厂用量'],
            10 => ['A' => '离线', 'B' => '管路预装', 'C' => 'M-301', 'D' => '管路', 'E' => '4'],
        ], '<mergeCell ref="A5:A6"/>')]]);
        $data = $this->actingAs($this->engineer)->post(self::API.'import/picking-excel', ['file' => $this->upload($path)])
            ->assertOk()->assertJsonPath('data.summary.item_count', 6)->json('data.sheets.0');
        $items = array_column($data['items'], null, 'material_code');
        $this->assertSame(['online', '总装', null, 1, 3], array_values(
            array_intersect_key($items['M-101'], array_flip(['stage', 'step_name', 'supply_mode', 'qty', 'supplier_qty']))));
        $this->assertSame('supplier_provided', $items['M-102']['supply_mode']);
        $this->assertSame(2, $items['M-102']['supplier_qty']);
        $this->assertSame('offline', $items['M-201']['stage']);
        $this->assertSame('offline', $items['M-301']['stage']);
        $this->assertSame('factory_consumable', $items['C-101']['supply_mode']);
        $this->assertSame(0.5, $items['C-101']['qty']);
        $this->assertSame('按需', $items['C-201']['qty_note']);
        $this->assertCount(2, $data['consumables']);
        $this->assertCount(1, $data['consumables'][0]['items']);
    }

    public function test_staffing_upload_returns_safety_requirements_and_redacts_personnel(): void
    {
        $path = $this->staffingWorkbook();
        $response = $this->actingAs($this->engineer)->post(self::API.'import/staffing-excel', ['file' => $this->upload($path)])
            ->assertOk()->assertJsonPath('data.summary.post_count', 1)
            ->assertJsonPath('data.sheets.0.posts.0.post_no', '1')
            ->assertJsonPath('data.sheets.0.posts.0.post_name', '安规测试')
            ->assertJsonPath('data.sheets.0.posts.0.role_headcount', 3)
            ->assertJsonPath('data.sheets.0.posts.0.min_operators', 2)
            ->assertJsonPath('data.sheets.0.posts.0.required_certifications', ['电工证'])
            ->assertJsonPath('data.sheets.0.posts.0.ppe', ['绝缘手套', '绝缘鞋', '护目镜'])
            ->assertJsonPath('data.sheets.0.cross_role_notes', ['兼岗由[人员]协调，须培训。']);
        $this->assertStringNotContainsString('Sample Operator', $response->getContent());
        $this->assertStringNotContainsString('Example Reviewer', $response->getContent());
        $this->assertStringNotContainsString('Demo Signer', $response->getContent());
        $this->assertArrayNotHasKey('personnel', $response->json('data.sheets.0.posts.0'));
    }

    public function test_preview_permissions_and_upload_validation_do_not_write_engineering_data(): void
    {
        $path = $this->staffingWorkbook();
        $before = $this->engineeringCounts();
        foreach (['inspection-excel', 'picking-excel', 'staffing-excel'] as $type) {
            $url = self::API.'import/'.$type;
            $this->actingAs($this->operator)->post($url, ['file' => $this->upload($path)])->assertForbidden();
            $this->actingAs($this->engineer)->post($url, ['file' => $this->upload($path)])->assertOk();
            $this->post($url, ['file' => $this->upload($path, 'preview.xls')])->assertUnprocessable()->assertJsonValidationErrors('file');
            $this->post($url.'?sheet=missing', ['file' => $this->upload($path)])->assertUnprocessable()->assertJsonValidationErrors('file');
        }
        $this->assertSame($before, $this->engineeringCounts());
    }

    public function test_all_seven_presets_freeze_and_legacy_water_refill_is_preserved(): void
    {
        $presets = $this->actingAs($this->engineer)->getJson(self::API.'inspection-presets')->assertOk()->assertJsonCount(7, 'data')->json('data');
        $this->assertSame(InspectionSampleTemplates::waterRefillUnit(), $presets[0]['parameters']);
        foreach ($presets as $preset) {
            $this->assertNotEmpty(InspectionDefinition::freeze($preset['parameters'])['items']);
        }
    }

    public static function blueprints(): array
    {
        return ['1.25 MW' => ['cdu_125_full', 50], '2.2 MW' => ['cdu_220_full', 37]];
    }

    #[DataProvider('blueprints')]
    public function test_apply_and_quick_start_blueprints_compile_and_round_trip_through_route_designer(string $blueprint, int $count): void
    {
        $line = Line::factory()->create(['tenant_id' => $this->tenant->id]);
        $station = Workstation::factory()->for($line)->create();
        $testCapability = WorkstationType::factory()->create(['tenant_key' => $this->tenant->id, 'code' => 'B3-TEST']);
        $station->executionCapabilities()->attach($testCapability);
        $revision = $this->revision($this->tenant);
        $draftRevision = $this->revision($this->tenant);

        $this->actingAs($this->engineer);
        $listing = $this->getJson(self::API.'route-blueprints')->assertOk()->assertJsonCount(2, 'data')->json('data');
        $preview = array_column($listing, 'preview', 'id')[$blueprint];
        $this->assertSame($count, $preview['inspection_item_count']);
        $materialIds = [];
        foreach ($preview['trial_bom'] as $sample) {
            $materialIds[] = Material::factory()->create([
                'tenant_id' => $this->tenant->id, 'code' => $sample['code'], 'name' => $sample['name'],
            ])->id;
        }

        $root = self::API.'routes/'.$revision->id;
        $initial = $this->postJson($root.'/draft')->assertCreated()->json('data.token');
        $applied = $this->postJson($root.'/apply-blueprint', ['blueprint' => $blueprint, 'line_id' => $line->id, 'edit_token' => $initial])
            ->assertOk()->assertJsonPath('data.inspection.valid', true)->json('data');
        $this->assertNotSame($initial, $applied['token']);
        $this->assertSame($line->id, $applied['design']['line_id']);
        $this->assertSame($materialIds, array_column($applied['design']['bom'], 'id'));
        foreach ($applied['design']['steps'] as $step) {
            $this->assertFalse(
                ($step['station_id'] ?? null) !== null && ($step['capability_id'] ?? null) !== null,
                "Blueprint step {$step['id']} should not set both station_id and capability_id."
            );
        }
        $appliedSteps = array_column($applied['design']['steps'], null, 'id');
        $this->assertNull($appliedSteps['hipot']['station_id']);
        $this->assertSame($testCapability->id, $appliedSteps['hipot']['capability_id']);
        $this->assertSame($station->id, $appliedSteps['prepare']['station_id']);
        $this->assertNull($appliedSteps['prepare']['capability_id']);
        $this->assertDatabaseCount('execution_route_versions', 1);
        $this->assertCompiled($revision, $count, $testCapability->id);

        $design = $applied['design'];
        $design['title'] .= ' 应用验证';
        $this->postJson($root.'/validate', ['design' => $design])->assertOk()->assertJsonPath('data.valid', true);
        $this->putJson($root.'/draft', ['design' => $design, 'token' => $applied['token']])
            ->assertOk()->assertJsonPath('data.inspection.valid', true);
        $registeredVersions = DB::table('execution_action_versions')->count();

        $this->postJson(self::API.'routes/'.$draftRevision->id.'/apply-blueprint', ['blueprint' => $blueprint])
            ->assertOk()->assertJsonPath('data.inspection.valid', true);
        $this->assertCompiled($draftRevision, $count, $testCapability->id);
        $id = $this->postJson(self::API.'products/quick-start', [
            'blueprint' => $blueprint, 'code' => 'B3-QUICK', 'name' => 'CDU 试制产品', 'revision_code' => 'A',
        ])->assertCreated()->json('data.route_revision_id');
        $this->assertCompiled(ProductRevision::findOrFail($id), $count, $testCapability->id);
        $this->assertDatabaseCount('execution_action_versions', $registeredVersions);
    }

    public function test_blueprint_permissions_unknown_id_and_tenant_boundaries(): void
    {
        $foreign = Tenant::factory()->create();
        $foreignLine = Line::factory()->create(['tenant_id' => $foreign->id]);
        $foreignRevision = $this->revision($foreign);
        $revision = $this->revision($this->tenant);
        $target = self::API.'routes/'.$revision->id.'/apply-blueprint';
        $blueprint = ['blueprint' => 'cdu_125_full'];
        $this->actingAs($this->operator)->getJson(self::API.'route-blueprints')->assertForbidden();
        $this->postJson($target, $blueprint)->assertForbidden();
        $this->postJson(self::API.'products/quick-start', $blueprint)->assertForbidden();
        $quality = $this->user($this->tenant, Execution::QUALITY);
        $this->actingAs($quality)->getJson(self::API.'route-blueprints')->assertOk();
        $this->postJson($target, $blueprint)->assertForbidden();
        $this->actingAs($this->engineer)->postJson(self::API.'routes/'.$foreignRevision->id.'/apply-blueprint', $blueprint)->assertNotFound();
        $this->postJson($target, [...$blueprint, 'line_id' => $foreignLine->id])->assertNotFound();
        $this->postJson($target, ['blueprint' => 'unknown'])->assertUnprocessable()->assertJsonValidationErrors('blueprint');
        $this->postJson(self::API.'products/quick-start', [
            'blueprint' => 'unknown', 'code' => 'INVALID-B3-QUICK', 'name' => 'invalid', 'revision_code' => 'A',
        ])->assertUnprocessable()->assertJsonValidationErrors('blueprint');
        $this->assertDatabaseMissing('product_types', ['code' => 'INVALID-B3-QUICK']);
        $this->assertDatabaseCount('execution_route_versions', 0);
        $this->assertDatabaseCount('execution_action_versions', 0);
    }

    private function assertCompiled(ProductRevision $revision, int $count, int $testCapability): void
    {
        $draft = RouteDesignService::versions($revision->id)->where('version', 0)->sole();
        $result = app(RouteCompiler::class)->compile($revision, RouteDesignService::definition($draft), $this->engineer);
        $steps = array_column($result['steps'], null, 'id');
        $this->assertCount(14, $steps);
        $this->assertCount(3, $result['bom']);
        $this->assertEqualsCanonicalizing(['heat_refill', 'pipe_module', 'control_unit'], $steps['assembly']['depends_on']);
        $this->assertSame(2, $steps['hipot']['min_operators']);
        $this->assertSame(['电工证'], $steps['hipot']['required_certifications']);
        $this->assertSame($testCapability, $steps['hipot']['capability_id']);
        $this->assertSame('route_back', $steps['hipot']['failure_routing']['mode']);
        $this->assertSame([80, 90], $steps['hipot']['failure_routing']['cascade_recheck_steps']);
        $this->assertSame([80, 120], $steps['clean']['failure_routing']['cascade_recheck_steps']);
        $sheets = collect($steps)->flatMap(fn ($step) => $step['actions'])->where('kind', InspectionDefinition::KIND);
        $this->assertSame($count, $sheets->sum(fn ($action) => count($action['parameters']['items'])));
        $this->assertTrue($sheets->firstWhere('id', 'hipot_inspection_sheet')['parameters']['supervisor_sign']);
    }

    private function user(Tenant $tenant, string $permission): User
    {
        $user = User::factory()->create(['tenant_id' => $tenant->id, 'force_password_change' => false, 'account_type' => 'user']);
        $user->givePermissionTo($permission);

        return $user;
    }

    private function revision(Tenant $tenant): ProductRevision
    {
        $product = ProductType::factory()->create(['tenant_id' => $tenant->id]);
        $template = ProcessTemplate::factory()->create(['product_type_id' => $product->id, 'tenant_id' => $tenant->id]);

        return ProductRevision::factory()->released()->create(['product_type_id' => $product->id, 'process_template_id' => $template->id]);
    }

    private function engineeringCounts(): array
    {
        return array_map(fn ($table) => DB::table($table)->count(), [
            'product_types', 'product_revisions', 'process_templates', 'execution_route_versions', 'execution_action_versions', 'materials',
        ]);
    }

    private function staffingWorkbook(): string
    {
        return $this->workbook([['name' => '定员定岗', 'xml' => $this->sheet([
            3 => ['A' => '序号', 'B' => '工序名称', 'C' => "定员\n(人)", 'D' => '作业人员', 'E' => '岗位操作内容',
                'F' => '关键操作要点 / 注意事项', 'G' => '质量自检点', 'H' => '安全注意事项', 'I' => '上岗要求 / 技能'],
            4 => ['A' => '1', 'B' => '安规测试', 'C' => '3', 'D' => 'Sample Operator / Example Reviewer',
                'E' => '由 Sample Operator 确认测试记录', 'F' => '先核对隔离区域', 'G' => '检查接地',
                'H' => '戴绝缘手套、绝缘鞋、护目镜。不得少于 2 人，一人操作一人监护。', 'I' => '持电工证'],
            7 => ['A' => '兼岗由Example Reviewer协调，须培训。'],
            8 => ['A' => '编制：Demo Signer'],
        ], '<mergeCell ref="A7:I7"/><mergeCell ref="A8:I8"/>')]]);
    }

    private function upload(string $path, string $name = 'preview.xlsx'): UploadedFile
    {
        return new UploadedFile($path, $name, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', test: true);
    }

    private function workbook(array $sheets, array $extra = [], bool $stored = false): string
    {
        $path = tempnam(sys_get_temp_dir(), 'mes-xlsx-');
        $this->files[] = $path;
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path, ZipArchive::OVERWRITE));
        $book = $relationships = '';
        foreach ($sheets as $index => $sheet) {
            $id = $index + 1;
            $name = $this->xml($sheet['name']);
            $state = $sheet['state'] ?? 'visible';
            $book .= "<sheet name=\"{$name}\" state=\"{$state}\" sheetId=\"{$id}\" r:id=\"rId{$id}\"/>";
            $target = ($index % 2 === 0 ? '' : '/xl/')."worksheets/sheet{$id}.xml";
            $relationships .= "<Relationship Id=\"rId{$id}\" Type=\"".self::DOC_NS."/worksheet\" Target=\"{$target}\"/>";
            $zip->addFromString("xl/worksheets/sheet{$id}.xml", $sheet['xml']);
        }
        $zip->addFromString('xl/workbook.xml', '<workbook xmlns="'.self::SHEET_NS.'" xmlns:r="'.self::DOC_NS.'"><sheets>'.$book.'</sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<Relationships xmlns="'.self::XLSX_NS.'">'.$relationships.'</Relationships>');
        foreach ($extra as $name => $content) {
            $zip->addFromString($name, $content);
            if ($stored) {
                $zip->setCompressionName($name, ZipArchive::CM_STORE);
            }
        }
        $this->assertTrue($zip->close());

        return $path;
    }

    private function sheet(array $rows, string $merges = ''): string
    {
        $xml = '<worksheet xmlns="'.self::SHEET_NS.'"><sheetData>';
        foreach ($rows as $number => $row) {
            $xml .= "<row r=\"{$number}\">";
            foreach ($row as $column => $value) {
                $ref = $column.$number;
                if (is_array($value)) {
                    [$type, $raw] = $value;
                    $formula = isset($value[2]) ? '<f>'.$this->xml($value[2]).'</f>' : '';
                    $xml .= "<c r=\"{$ref}\" t=\"{$type}\">{$formula}<v>".$this->xml($raw).'</v></c>';
                } else {
                    $xml .= "<c r=\"{$ref}\" t=\"inlineStr\"><is><t>".$this->xml($value).'</t></is></c>';
                }
            }
            $xml .= '</row>';
        }

        return $xml.'</sheetData>'.($merges === '' ? '' : '<mergeCells>'.$merges.'</mergeCells>').'</worksheet>';
    }

    private function xml(string $text): string
    {
        return htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
