<?php

namespace Tests\Feature\Api;

use App\Models\Tenant;
use App\Models\User;
use App\Services\Execution\Execution;
use App\Support\TenantContext;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ProcessInspectionFixture;
use Tests\Support\SerialExecutionFixture;
use Tests\TestCase;
use ZipArchive;

class PrelaunchEngineeringImportMediaZhTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/mes/v1/engineering';

    private User $engineer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->engineer = User::factory()->create(['tenant_id' => Tenant::factory()->create()->id])
            ->givePermissionTo(Execution::ENGINEER);
    }

    public function test_all_previews_reject_invalid_archives_in_chinese_after_authorization(): void
    {
        $operator = User::factory()->create(['tenant_id' => $this->engineer->tenant_id])->givePermissionTo(Execution::OPERATE);
        $file = UploadedFile::fake()->createWithContent('preview.xlsx', '无效工作簿');
        $this->post(self::API.'/import/inspection-excel', ['file' => $file])->assertUnauthorized();
        foreach (['inspection', 'staffing', 'picking'] as $type) {
            $url = self::API."/import/{$type}-excel";
            $this->actingAs($operator)->post($url, ['file' => $file])->assertForbidden();
            $this->actingAs($this->engineer)->post($url, ['file' => $file])
                ->assertUnprocessable()->assertJsonPath('errors.file.0', '文件不是有效的 XLSX 工作簿，请检查文件格式或重新导出。');
        }
    }

    public function test_workbook_xml_and_sheet_errors_do_not_block_a_corrected_preview(): void
    {
        $this->actingAs($this->engineer);
        $url = self::API.'/import/inspection-excel';
        $path = tempnam(sys_get_temp_dir(), 'xlsx-');
        try {
            $zip = new ZipArchive;
            $this->assertTrue($zip->open($path, ZipArchive::OVERWRITE | ZipArchive::CREATE));
            $zip->addFromString('xl/workbook.xml', '<workbook xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
                .'<sheets><sheet name="检验" r:id="r1"/></sheets></workbook>');
            $zip->addFromString('xl/_rels/workbook.xml.rels', '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                .'<Relationship Id="r1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/></Relationships>');
            $zip->addFromString('xl/worksheets/sheet1.xml', '<!DOCTYPE worksheet><worksheet/>');
            $this->assertTrue($zip->close());
            $upload = fn () => new UploadedFile($path, 'preview.xlsx', test: true);
            $this->post($url, ['file' => $upload()])->assertUnprocessable()
                ->assertJsonPath('errors.file.0', '工作簿的 XML 中含有不允许的声明或编码，请重新导出。');
            $this->post($url.'?sheet=missing', ['file' => $upload()])->assertUnprocessable()
                ->assertJsonPath('errors.file.0', '未找到指定的工作表，请检查名称或确认工作表是否隐藏。');

            $this->assertTrue($zip->open($path));
            $zip->addFromString('xl/worksheets/sheet1.xml', '<worksheet><sheetData>'
                .'<row><c><v>工序</v></c><c><v>检验项目</v></c><c><v>检验标准</v></c></row>'
                .'<row><c><v>装配</v></c><c><v>外观</v></c><c><v>无划伤</v></c></row>'
                .'</sheetData></worksheet>');
            $this->assertTrue($zip->close());
            $this->post($url, ['file' => $upload()])->assertOk()->assertJsonPath('data.summary.item_count', 1)
                ->assertJsonPath('data.sheets.0.drafts.0.step_name', '装配');
        } finally {
            unlink($path);
        }
    }

    public function test_sop_image_errors_are_scoped_and_only_a_valid_retry_stores_media(): void
    {
        Storage::fake('local');
        $revision = $this->actingAs($this->engineer)->postJson(self::API.'/products/quick-start', [
            'code' => 'SOP-IMAGE', 'name' => '图片校验样件', 'revision_code' => 'A',
        ])->assertCreated()->json('data.route_revision_id');
        $url = self::API."/routes/{$revision}/sop-media";
        $other = User::factory()->create(['tenant_id' => Tenant::factory()->create()->id])->givePermissionTo(Execution::ENGINEER);
        $this->actingAs($other)->postJson($url)->assertNotFound();
        $this->actingAs($this->engineer);
        foreach ([
            [6001, 1, '图片宽度和高度均不能超过 6000 像素。'],
            [5000, 5000, '图片总像素不能超过 2000 万，请降低分辨率后重试。'],
            [10, 10, '无法解码图片，请检查文件是否损坏。'],
        ] as [$width, $height, $message]) {
            // Headers alone exercise dimension limits without allocating a large bitmap.
            $header = 'IHDR'.pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0);
            $photo = UploadedFile::fake()->createWithContent('guide.png', "\x89PNG\r\n\x1a\n".pack('N', 13).$header.pack('N', crc32($header)));
            $this->post($url, ['step_id' => 'inspect', 'photo' => $photo])->assertUnprocessable()
                ->assertJsonPath('errors.photo.0', $message);
        }
        $this->assertDatabaseCount('execution_route_sop_media', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->post($url, ['step_id' => 'inspect', 'photo' => UploadedFile::fake()->image('guide.png', 10, 10)])
            ->assertCreated()->assertJsonPath('data.mime_type', 'image/png')->assertJsonPath('data.step_id', 'inspect');
        $this->assertDatabaseCount('execution_route_sop_media', 1);
    }

    public function test_publish_prunes_unlinked_step_uploads_only_after_commit_and_preserves_referenced_images(): void
    {
        Storage::fake('local');
        $fixture = app(TenantContext::class)->within($this->engineer->tenant_id,
            fn () => SerialExecutionFixture::install(ProcessInspectionFixture::PASSWORD));
        $this->actingAs($fixture['users']['engineer']);
        $route = self::API.'/routes/'.$fixture['revisions']['A']->id;
        $token = $this->postJson($route.'/draft')->assertCreated()->json('data.token');
        $design = ProcessInspectionFixture::design($fixture, [
            ['station' => 0, 'actions' => [['label', 'unit_label_confirm', []], ['install', 'material_bind', []]]],
            ['station' => 1, 'actions' => [['finish', 'finish_step', []]]],
        ]);
        $upload = function (string $name) use ($route): object {
            $id = $this->post($route.'/sop-media', [
                'step_id' => 'operation_2', 'photo' => UploadedFile::fake()->image($name, 12, 12),
            ])->assertCreated()->json('data.id');

            return DB::table('execution_route_sop_media')->where('id', $id)->firstOrFail();
        };
        $kept = $upload('kept.png');
        $removed = $upload('removed.png');
        $design['steps'][1]['sop_media_ids'] = [$kept->id, $removed->id];
        $linkedToken = $this->putJson($route.'/draft', ['token' => $token, 'design' => $design])
            ->assertOk()->assertJsonPath('data.draft.design.steps.1.sop_media_ids', [$kept->id, $removed->id])->json('data.save.token');

        // Removing the draft reference alone must leave the upload available for undo.
        $design['steps'][1]['sop_media_ids'] = [$kept->id];
        $publishToken = $this->putJson($route.'/draft', ['token' => $linkedToken, 'design' => $design])
            ->assertOk()->assertJsonPath('data.draft.design.steps.1.sop_media_ids', [$kept->id])->json('data.save.token');
        $this->postJson($route.'/publish', ['token' => $linkedToken])->assertConflict();
        $this->assertDatabaseHas('execution_route_sop_media', ['id' => $removed->id, 'step_id' => 'operation_2']);
        Storage::disk('local')->assertExists($removed->path);

        DB::transaction(function () use ($route, $publishToken, $kept, $removed) {
            $this->postJson($route.'/publish', ['token' => $publishToken])->assertCreated()
                ->assertJsonPath('data.frozen.steps.1.sop_media_ids', [$kept->id]);
            $this->assertDatabaseMissing('execution_route_sop_media', ['id' => $removed->id]);
            Storage::disk('local')->assertExists($removed->path);
        });
        Storage::disk('local')->assertMissing($removed->path);
        $this->assertDatabaseHas('execution_route_sop_media', ['id' => $kept->id, 'step_id' => 'operation_2']);
        Storage::disk('local')->assertExists($kept->path);
        $this->assertSame($kept->sha256, hash('sha256', Storage::disk('local')->get($kept->path)));
    }
}
