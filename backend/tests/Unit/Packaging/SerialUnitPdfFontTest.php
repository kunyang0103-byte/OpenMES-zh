<?php

namespace Tests\Unit\Packaging;

use App\Models\LabelTemplate;
use App\Models\ProductType;
use App\Models\SerialUnit;
use App\Models\WorkOrder;
use App\Services\Packaging\LabelGenerator;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SerialUnitPdfFontTest extends TestCase
{
    public static function locales(): array
    {
        return [['zh-CN'], ['en']];
    }

    #[DataProvider('locales')]
    public function test_serial_unit_pdf_embeds_chinese_font_without_an_installed_font(string $locale): void
    {
        app()->setLocale($locale);
        $fontDir = sys_get_temp_dir().'/openmes-font-test-'.Str::uuid();
        config(['dompdf.options.font_dir' => $fontDir, 'dompdf.options.font_cache' => $fontDir]);

        $template = new LabelTemplate([
            'type' => LabelTemplate::TYPE_SERIAL_UNIT,
            'size' => '80x40',
            'barcode_format' => 'code128',
            'fields_config' => LabelTemplate::defaultFieldsFor(LabelTemplate::TYPE_SERIAL_UNIT),
        ]);
        $order = new WorkOrder(['order_no' => 'WO-LABEL-001']);
        $order->setRelation('productType', new ProductType(['name' => '中压柜／阀组']));
        $unit = new SerialUnit(['serial_no' => 'SN-LABEL-001']);
        $unit->setRelation('workOrder', $order);

        $pdf = app(LabelGenerator::class)->pdfForSerialUnits(collect([$unit]), $template)->output();

        $this->assertMatchesRegularExpression('~/FontName /[A-Z]{6}\+OpenMESLabelSans-Regular[^<>]+/FontFile2 \d+ 0 R~', $pdf);
    }
}
