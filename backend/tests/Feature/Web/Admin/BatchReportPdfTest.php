<?php

namespace Tests\Feature\Web\Admin;

use App\Models\Batch;
use App\Models\User;
use App\Models\WorkOrder;
use App\Services\Execution\ReleaseService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\SerialExecutionFixture;
use Tests\TestCase;

class BatchReportPdfTest extends TestCase
{
    use RefreshDatabase;

    public function test_batch_pdf_accepts_the_bom_frozen_by_an_execution_release(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $fixture = SerialExecutionFixture::install(Str::random(32));
        $revision = $fixture['revisions']['A'];
        $bom = SerialExecutionFixture::snapshot()['boms'][0];
        DB::table('execution_boms')->insert([
            'product_revision_id' => $revision->id,
            'source_ref' => $bom['source_ref'],
            'snapshot_at' => now(),
            'materials' => json_encode([['id' => $fixture['material']->id] + $bom['materials'][0]], JSON_THROW_ON_ERROR),
        ]);
        $release = app(ReleaseService::class);
        $release->configure($revision, SerialExecutionFixture::rules(), ['外观'], $fixture['users']['engineer']);
        $release->approve($revision, $fixture['users']['quality']);
        $order = WorkOrder::factory()->create([
            'product_type_id' => $revision->product_type_id,
            'product_revision_id' => $revision->id,
            'line_id' => $fixture['line']->id,
            'process_snapshot' => $revision->processTemplate->toSnapshot(),
        ]);
        $order->update(['status' => WorkOrder::STATUS_ACCEPTED]);
        $order->refresh();
        $this->assertNotNull($order->execution_release_id);
        $item = $order->process_snapshot['bom'][0];
        $this->assertSame('material', $item['component_kind']);
        $this->assertArrayNotHasKey('material_type', $item);

        $batch = Batch::factory()->create(['work_order_id' => $order->id]);
        $url = route('admin.batch-report.pdf', $batch);
        $this->get($url)->assertRedirect('/login');
        $response = $this->actingAs(User::factory()->admin()->create())->get($url);
        $response->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $response->getContent());
        $this->assertStringEndsWith('%%EOF', rtrim($response->getContent()));
        $this->get(route('admin.batch-report.pdf', $batch->id + 1))->assertNotFound();
    }

    public function test_report_keeps_legacy_material_types_and_handles_sparse_bom_lines(): void
    {
        app()->setLocale('zh-CN');
        $batch = Batch::factory()->create();
        $this->view('admin.reports._batch-report-content', [
            'batch' => $batch,
            'workOrder' => $batch->workOrder,
            'bom' => [
                ['material_name' => '旧物料', 'material_type' => 'raw_material', 'component_kind' => 'material',
                    'total_qty' => 0, 'scrap_percentage' => 2],
                ['name' => '新物料', 'code' => 'M-01', 'unit' => '件', 'total_quantity' => 12,
                    'material_type' => null, 'component_kind' => 'product_type', 'lot_number' => 'LOT-01'],
                ['material_name' => '执行物料', 'component_kind' => 'material'],
                [],
            ],
            'steps' => collect(),
            'confirmations' => collect(),
            'qualityChecks' => collect(),
            'checklist' => null,
        ])->assertSeeInOrder(['旧物料', 'Raw material', '<strong>0</strong>', '(+2%)',
            '新物料', 'M-01', '产品型号', '<strong>12</strong>', '件', 'LOT-01', '执行物料', '<td>物料</td>', '—'], false);
    }

    public function test_batch_pdf_controller_handles_sparse_bom_snapshot_without_quantity_per_unit(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $order = WorkOrder::factory()->create([
            'process_snapshot' => [
                'bom' => [
                    ['name' => '精简快照物料', 'code' => 'SP-01', 'component_kind' => 'material', 'total_quantity' => 5, 'unit' => '件'],
                ],
            ],
        ]);
        $batch = Batch::factory()->create(['work_order_id' => $order->id, 'produced_qty' => 2]);

        $response = $this->actingAs(User::factory()->admin()->create())
            ->get(route('admin.batch-report.pdf', $batch));

        $response->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $response->getContent());
    }
}
