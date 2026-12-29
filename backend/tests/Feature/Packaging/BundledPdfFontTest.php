<?php

namespace Tests\Feature\Packaging;

use App\Http\Controllers\Web\Admin\BatchReportController;
use App\Http\Controllers\Web\Admin\OeeController;
use App\Models\Batch;
use App\Models\LabelTemplate;
use App\Models\MaterialLot;
use App\Models\Pallet;
use App\Models\Tenant;
use App\Models\UnitCarton;
use App\Models\User;
use App\Models\WorkOrder;
use App\Services\Packaging\LabelGenerator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class BundledPdfFontTest extends TestCase
{
    use RefreshDatabase;

    private function assertEmbedded(string $kind, string $content): void
    {
        $this->assertStringStartsWith('%PDF-', $content, $kind);
        $this->assertMatchesRegularExpression('~/FontName /[A-Z]{6}\+OpenMESLabelSans-Regular[^<>]+/FontFile2 \d+ 0 R~', $content, $kind);
        if (getenv('OPENMES_PDF_PROBE')) {
            fwrite(STDOUT, $kind." hasCJKFont=YES\n");
        }
    }

    public function test_all_labels_and_reports_embed_the_bundled_font_without_installed_fonts(): void
    {
        app()->setLocale('zh-CN');
        $empty = sys_get_temp_dir().'/openmes-empty-'.Str::uuid();
        config(['dompdf.options.font_dir' => $empty, 'dompdf.options.font_cache' => $empty]);
        $this->assertDirectoryDoesNotExist($empty);
        $generator = app(LabelGenerator::class);
        foreach (array_keys(LabelTemplate::TYPES) as $type) {
            $template = new LabelTemplate(['type' => $type, 'size' => '100x50', 'barcode_format' => 'code128',
                'fields_config' => LabelTemplate::defaultFieldsFor($type)]);
            $this->assertEmbedded($type, $generator->pdfPreview($template)->output());
        }

        $order = WorkOrder::factory()->create();
        $pallet = Pallet::factory()->create(['work_order_id' => $order->id, 'destination' => '成品仓']);
        $batch = Batch::factory()->create(['work_order_id' => $order->id]);
        $admin = User::factory()->create()->assignRole(Role::findOrCreate('Admin', 'web'));
        $packingList = $this->actingAs($admin)->get(route('packaging.labels.pallet.packing-list', $pallet))
            ->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->assertEmbedded('packing-list', $packingList->getContent());
        $this->assertEmbedded('oee', app(OeeController::class)->printPdf(request())->getContent());
        $this->assertEmbedded('batch-report', app(BatchReportController::class)->pdf($batch)->getContent());
    }

    public function test_multiple_cartons_and_lots_support_pdf_and_zpl_and_reject_bad_scope_and_size(): void
    {
        $url = route('packaging.labels.print-multiple');
        $this->post($url)->assertRedirect('/login');
        $operator = User::factory()->create();
        $operator->assignRole(Role::findOrCreate('Operator', 'web'));
        $order = WorkOrder::factory()->create();
        $operator->lines()->attach($order->line_id);
        $carton = UnitCarton::create(['carton_no' => 'box_01', 'work_order_id' => $order->id,
            'status' => UnitCarton::STATUS_OPEN, 'qty' => 0, 'created_by_id' => $operator->id]);
        $lot = MaterialLot::factory()->create(['lot_number' => 'lot_02']);
        $foreign = MaterialLot::factory()->create(['tenant_id' => Tenant::factory()->create()->id]);
        $this->actingAs($operator);
        foreach ([
            [LabelTemplate::TYPE_CARTON, $carton->id, 'code39', $carton->carton_no],
            [LabelTemplate::TYPE_MATERIAL_LOT, $lot->id, 'ean13', $lot->lot_number],
        ] as [$type, $id, $format, $value]) {
            $template = LabelTemplate::create(['type' => $type, 'size' => '100x50', 'name' => '测试'.$type,
                'fields_config' => LabelTemplate::defaultFieldsFor($type), 'barcode_format' => $format, 'is_active' => true]);
            $input = ['type' => $type, 'ids' => [$id], 'template_id' => $template->id];
            $this->post($url, $input + ['format' => 'pdf'])->assertOk()->assertHeader('content-type', 'application/pdf');
            $this->post($url, $input + ['format' => 'zpl'])->assertOk()->assertSee('^BCN,60,Y,N,N^FD'.$value, false);
        }
        $this->postJson($url, ['type' => 'material_lot', 'format' => 'pdf', 'ids' => range(1, 201)])
            ->assertUnprocessable()->assertJsonValidationErrors('ids');
        $this->postJson($url, ['type' => 'material_lot', 'format' => 'pdf', 'ids' => [$foreign->id]])->assertNotFound();
    }
}
