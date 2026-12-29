<?php

namespace Tests\Feature\Packaging;

use App\Http\Controllers\Web\Admin\BatchReportController;
use App\Http\Controllers\Web\Admin\OeeController;
use App\Models\Batch;
use App\Models\BatchStep;
use App\Models\LabelTemplate;
use App\Models\Material;
use App\Models\MaterialLot;
use App\Models\Pallet;
use App\Models\ProductType;
use App\Models\SerialUnit;
use App\Models\Tenant;
use App\Models\UnitCarton;
use App\Models\User;
use App\Models\WorkOrder;
use App\Services\Packaging\LabelGenerator;
use App\Services\Packaging\SerialUnitPdfFontMetrics;
use Dompdf\Dompdf;
use Dompdf\FontMetrics;
use Dompdf\Options;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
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

    public function test_chinese_font_weights_resolve_without_changing_the_installed_registry(): void
    {
        $dir = sys_get_temp_dir().'/openmes-fonts-'.Str::uuid();
        File::ensureDirectoryExists($dir);
        try {
            $registry = $dir.'/'.FontMetrics::USER_FONTS_FILE;
            $installed = json_encode(['openmeschinese' => [
                'normal' => 'regular', 'bold' => 'bold', 'italic' => 'italic', 'bold_italic' => 'bold-italic',
            ]], JSON_THROW_ON_ERROR);
            File::put($registry, $installed);
            $dompdf = new Dompdf(new Options(['fontDir' => $dir, 'fontCache' => $dir]));
            $metrics = new SerialUnitPdfFontMetrics($dompdf->getCanvas(), $dompdf->getOptions());
            $bundled = resource_path('fonts/OpenMESLabelSans-Regular');

            foreach ([...range(100, 900, 100), 550, 650] as $weight) {
                $this->assertSame($bundled, $metrics->getFont("'OpenMES Label Sans'", $weight));
                $this->assertSame($bundled, $metrics->getFont('OpenMES Label Sans', $weight.'_italic'));
                $this->assertSame($dir.($weight >= 600 ? '/bold' : '/regular'), $metrics->getFont('OpenMESChinese', $weight));
                $this->assertSame($dir.($weight >= 600 ? '/bold-italic' : '/italic'), $metrics->getFont('OpenMESChinese', $weight.'_italic'));
            }
            $this->assertSame($dir.'/bold-italic', $metrics->getFont('OpenMESChinese', $metrics->getType('600 oblique')));
            $this->assertSame($dir.'/bold', $metrics->getFont('OpenMESChinese', $metrics->getType('700')));
            $this->assertSame($installed, File::get($registry));
        } finally {
            File::deleteDirectory($dir);
        }
    }

    public function test_all_seven_label_types_print_complete_chinese_product_or_material_names(): void
    {
        app()->setLocale('zh-CN');
        $empty = sys_get_temp_dir().'/openmes-empty-'.Str::uuid();
        config(['dompdf.options.font_dir' => $empty, 'dompdf.options.font_cache' => $empty]);
        $product = ProductType::factory()->create(['name' => '智能控制柜']);
        $material = Material::factory()->create(['code' => 'M-01', 'name' => '绝缘铜排']);
        $order = WorkOrder::factory()->create(['order_no' => 'WO-01', 'product_type_id' => $product->id]);
        $batch = Batch::factory()->create(['work_order_id' => $order->id]);
        $step = BatchStep::factory()->create(['batch_id' => $batch->id]);
        $unit = SerialUnit::factory()->create(['work_order_id' => $order->id]);
        $carton = UnitCarton::factory()->create(['work_order_id' => $order->id]);
        $pallet = Pallet::factory()->create(['work_order_id' => $order->id]);
        $lot = MaterialLot::factory()->create(['material_id' => $material->id]);
        $generator = app(LabelGenerator::class);
        $pdftotext = (new ExecutableFinder)->find('pdftotext');
        LabelTemplate::ensureDefaultsForScope(null);
        foreach (array_keys(LabelTemplate::TYPES) as $type) {
            $template = LabelTemplate::defaultFor($type);
            $pdf = match ($type) {
                LabelTemplate::TYPE_SERIAL_UNIT => $generator->pdfForSerialUnits(collect([$unit]), $template),
                LabelTemplate::TYPE_WORK_ORDER => $generator->pdfForWorkOrders(collect([$order]), $template),
                LabelTemplate::TYPE_FINISHED_GOODS => $generator->pdfForFinishedGoods(collect([$batch]), $template),
                LabelTemplate::TYPE_WORKSTATION_STEP => $generator->pdfForBatchSteps(collect([$step]), $template),
                LabelTemplate::TYPE_CARTON => $generator->pdfForCartons(collect([$carton]), $template),
                LabelTemplate::TYPE_PALLET => $generator->pdfForPallets(collect([$pallet]), $template),
                LabelTemplate::TYPE_MATERIAL_LOT => $generator->pdfForMaterialLots(collect([$lot]), $template),
            };
            $bytes = $pdf->output();
            $this->assertEmbedded($type, $bytes);
            $this->assertDoesNotMatchRegularExpression('~/BaseFont\s+/(?:Times-Bold|Times-Roman|Helvetica)~', $bytes, $type);
            if ($pdftotext !== null) {
                $text = (new Process([$pdftotext, '-enc', 'UTF-8', '-', '-']))->setInput($bytes)->mustRun()->getOutput();
                $expected = $type === LabelTemplate::TYPE_MATERIAL_LOT ? $material->name : $product->name;
                $this->assertStringContainsString($expected, $text, $type);
                $this->assertStringNotContainsString('???', $text, $type);
                if (getenv('OPENMES_PDF_PROBE')) {
                    fwrite(STDOUT, $type." pdftotext={$expected}\n");
                }
            }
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

    public function test_only_exact_legacy_default_names_are_localized_for_chinese_readers(): void
    {
        $names = [
            'serial_unit' => ['Standard Serial Unit', '标准整机标签'],
            'work_order' => ['Standard Work Order', '标准工单标签'],
            'finished_goods' => ['Standard Finished Goods', '标准成品标签'],
            'workstation_step' => ['Standard Workstation Step', '标准工位工序标签'],
            'carton' => ['Standard Carton', '标准箱标签'],
            'pallet' => ['Standard Pallet', '标准托盘标签'],
            'material_lot' => ['Standard Material Lot (IQC)', '标准来料检验批次标签'],
        ];
        LabelTemplate::ensureDefaultsForScope(null);
        foreach ($names as $type => [$english, $chinese]) {
            $template = LabelTemplate::defaultFor($type);
            $this->assertSame($chinese, $template->getRawOriginal('name'));
            $template->update(['name' => $english]);
        }

        DB::table('system_settings')->updateOrInsert(
            ['key' => 'language'],
            ['value' => json_encode('zh-CN'), 'description' => 'Application language', 'updated_at' => now()],
        );
        app()->setLocale('zh-CN');
        $admin = User::factory()->create()->assignRole(Role::findOrCreate('Admin', 'web'));
        $mes = $this->actingAs($admin)->getJson('/api/mes/v1/settings/label-templates')->assertOk()->json('data');
        $v1 = $this->actingAs($admin, 'sanctum')->getJson('/api/v1/label-templates')->assertOk()->json('data');
        foreach ($names as $type => [$english, $chinese]) {
            $this->assertSame($chinese, array_column($mes, 'name', 'type')[$type]);
            $this->assertSame($chinese, array_column($v1, 'name', 'type')[$type]);
            $this->assertDatabaseHas('label_templates', ['type' => $type, 'name' => $english]);
        }

        $carton = LabelTemplate::defaultFor('carton');
        $this->assertSame('标准箱标签', $carton->toArray()['name']);
        $carton->name = 'Standard Carton XL';
        $this->assertSame('Standard Carton XL', $carton->name);
        $carton->name = 'Standard Pallet';
        $this->assertSame('Standard Pallet', $carton->name);
        $carton->name = 'Standard Carton';
        $carton->is_default = false;
        $this->assertSame('Standard Carton', $carton->name);

        app()->setLocale('en');
        foreach ($names as $type => [$english]) {
            $this->assertSame($english, LabelTemplate::defaultFor($type)->toArray()['name']);
        }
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
