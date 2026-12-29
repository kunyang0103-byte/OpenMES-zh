<?php

namespace Tests\Feature\Api;

use App\Models\InspectionPlan;
use App\Models\IssueType;
use App\Models\PurchaseOrderLine;
use App\Models\PurchaseReceipt;
use App\Models\WorkOrder;
use App\Services\Execution\Execution;
use App\Services\Execution\InspectionSampleTemplates;
use App\Services\Execution\ProcessInspectionService;
use App\Services\Media\ExifOrientation;
use App\Services\Media\ImageSanitizer;
use App\Services\Quality\ReceivingSamplingService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\ExifJpegFixture;
use Tests\Support\MaterialVoucherFixture;
use Tests\Support\ProcessInspectionFixture;
use Tests\Support\SerialExecutionFixture;
use Tests\TestCase;

class MobilePhotoExifOrientationTest extends TestCase
{
    use MaterialVoucherFixture, RefreshDatabase;

    private const API = '/api/mes/v1';

    public function test_mobile_upload_endpoint_normalizes_exif_orientations_and_handles_edge_formats(): void
    {
        [$unitId, $step, $cycle, $releaseId, $stationId] = $this->prepareInspectionUnit();

        $issueToken = function () use ($unitId, $step, $cycle, $releaseId, $stationId): string {
            $grant = $this->useFixtureRole('operator')->postJson(self::API."/orders/units/{$unitId}/inspection/mobile-token", [
                'step' => $step,
                'cycle' => $cycle,
                'release' => $releaseId,
                'station_id' => $stationId,
                'action_id' => 'water',
                'item_id' => 'sensor_seated',
            ])->assertCreated()->json('data.url');

            return Str::after($grant, '#token=');
        };

        $cases = [
            'orientation 6 (portrait CW 90)' => [
                ExifJpegFixture::quadrantJpegBytes(ExifOrientation::ROTATE_90_CW, 40, 20),
                'portrait-cw.jpg',
                'image/jpeg',
                20, 40, 'blue', 'red', 'yellow', 'green',
            ],
            'orientation 8 (portrait CCW 90)' => [
                ExifJpegFixture::quadrantJpegBytes(ExifOrientation::ROTATE_90_CCW, 40, 20),
                'portrait-ccw.jpg',
                'image/jpeg',
                20, 40, 'green', 'yellow', 'red', 'blue',
            ],
            'orientation 3 (upside down 180)' => [
                ExifJpegFixture::quadrantJpegBytes(ExifOrientation::ROTATE_180, 40, 20),
                'upside-down.jpg',
                'image/jpeg',
                40, 20, 'yellow', 'blue', 'green', 'red',
            ],
            'orientation 1 (normal EXIF)' => [
                ExifJpegFixture::quadrantJpegBytes(ExifOrientation::NORMAL, 40, 20),
                'normal-exif.jpg',
                'image/jpeg',
                40, 20, 'red', 'green', 'blue', 'yellow',
            ],
            'plain JPEG without EXIF (Path A upright canvas export)' => [
                ExifJpegFixture::quadrantJpegBytes(null, 20, 40),
                'canvas-upright.jpg',
                'image/jpeg',
                20, 40, 'red', 'green', 'blue', 'yellow',
            ],
            'PNG without EXIF' => [
                ExifJpegFixture::quadrantPngBytes(40, 20),
                'plain.png',
                'image/png',
                40, 20, 'red', 'green', 'blue', 'yellow',
            ],
            'WebP with EXIF orientation 6' => [
                ExifJpegFixture::quadrantWebpBytes(ExifOrientation::ROTATE_90_CW, 40, 20),
                'oriented.webp',
                'image/webp',
                20, 40, 'blue', 'red', 'yellow', 'green',
            ],
            'malformed truncated EXIF APP1 JPEG degrades safely without 500' => [
                ExifJpegFixture::jpegWithMalformedExif("Exif\x00\x00II\x2A\x00\x08\x00", 40, 20),
                'malformed-exif.jpg',
                'image/jpeg',
                40, 20, 'red', 'green', 'blue', 'yellow',
            ],
        ];

        $token = $issueToken();
        $used = 0;

        foreach ($cases as $label => [$bytes, $filename, $mime, $expectedWidth, $expectedHeight, $tl, $tr, $bl, $br]) {
            if ($used >= 5) {
                $token = $issueToken();
                $used = 0;
            }
            $used++;

            $upload = $this->post(self::API.'/mobile-upload/upload', [
                'photo' => ExifJpegFixture::uploadedFile($bytes, $filename, $mime),
            ], [
                'X-Inspection-Token' => $token,
                'Accept' => 'application/json',
            ])->assertCreated();

            $evidenceId = $upload->json('data.evidence.id');
            $storedRow = DB::table(ProcessInspectionService::EVIDENCE)->find($evidenceId);
            $this->assertNotNull($storedRow, $label);

            $storedBytes = Storage::disk('local')->get($storedRow->path);
            $this->assertIsString($storedBytes, $label);
            $this->assertSame(ExifOrientation::NORMAL, ExifOrientation::readFromBytes($storedBytes), $label);
            $this->assertStringNotContainsString("Exif\x00\x00", $storedBytes, $label);

            $download = $this->useFixtureRole('operator')
                ->get(self::API."/orders/units/{$unitId}/inspection/evidence/{$evidenceId}")
                ->assertOk()
                ->assertHeader('Content-Type', $mime);

            $streamedBytes = $download->streamedContent();
            $this->assertSame($storedBytes, $streamedBytes, $label);
            $this->assertSame([
                'width' => $expectedWidth,
                'height' => $expectedHeight,
                'tl' => $tl,
                'tr' => $tr,
                'bl' => $bl,
                'br' => $br,
            ], ExifJpegFixture::inspectQuadrants($streamedBytes), $label);
        }
    }

    public function test_traveler_ipqc_bad_part_iqc_and_sop_media_uploads_all_normalize_exif_orientation(): void
    {
        [$unitId, $step, $cycle, $releaseId, $stationId, $order] = $this->prepareInspectionUnit();

        $images = new class extends ImageSanitizer
        {
            public array $levels = [];

            public function sanitize(string $sourcePath): array
            {
                $this->levels[] = DB::transactionLevel();

                return parent::sanitize($sourcePath);
            }
        };
        $this->app->instance(ImageSanitizer::class, $images);
        $baseline = DB::transactionLevel();

        $portraitBytes = ExifJpegFixture::quadrantJpegBytes(ExifOrientation::ROTATE_90_CW, 40, 20);
        $expectedPortrait = [
            'width' => 20,
            'height' => 40,
            'tl' => 'blue',
            'tr' => 'red',
            'bl' => 'yellow',
            'br' => 'green',
        ];

        // 1. Order traveler / IPQC inspection evidence direct upload
        $directId = $this->useFixtureRole('operator')->post(self::API."/orders/units/{$unitId}/inspection/evidence", [
            'step' => $step,
            'cycle' => $cycle,
            'release' => $releaseId,
            'station_id' => $stationId,
            'action_id' => 'water',
            'item_id' => 'visual_check',
            'photo' => ExifJpegFixture::uploadedFile($portraitBytes, 'traveler-portrait.jpg', 'image/jpeg'),
        ], ['Accept' => 'application/json', 'Idempotency-Key' => (string) Str::uuid()])->assertCreated()->json('data.evidence.id');

        $directBytes = $this->useFixtureRole('operator')
            ->get(self::API."/orders/units/{$unitId}/inspection/evidence/{$directId}")
            ->assertOk()
            ->streamedContent();
        $this->assertSame(ExifOrientation::NORMAL, ExifOrientation::readFromBytes($directBytes));
        $this->assertSame($expectedPortrait, ExifJpegFixture::inspectQuadrants($directBytes));

        // 2. Bad-part evidence upload
        $caseId = $this->useFixtureRole('operator')->postJson(self::API.'/quality/bad-parts', [
            'work_order_id' => $order->id,
            'material_id' => $this->fixture['material']->id,
            'material_lot_id' => DB::table('material_lots')->value('id'),
            'quantity' => 1,
            'step' => 1,
            'reason' => '拍照方向测试坏件',
        ])->assertCreated()->json('data.id');

        $badPartEvidenceId = $this->useFixtureRole('operator')->post(self::API."/quality/bad-parts/{$caseId}/evidences", [
            'photo' => ExifJpegFixture::uploadedFile($portraitBytes, 'bad-part-portrait.jpg', 'image/jpeg'),
        ], ['Accept' => 'application/json', 'Idempotency-Key' => (string) Str::uuid()])->assertCreated()->json('data.id');
        $this->assertSame([$baseline, $baseline], $images->levels);

        $badPartBytes = $this->useFixtureRole('operator')
            ->get(self::API."/quality/bad-parts/{$caseId}/evidences/{$badPartEvidenceId}")
            ->assertOk()
            ->getContent();
        $this->assertSame(ExifOrientation::NORMAL, ExifOrientation::readFromBytes($badPartBytes));
        $this->assertSame($expectedPortrait, ExifJpegFixture::inspectQuadrants($badPartBytes));

        // 3. Route SOP media upload + thumbnail generation from already-oriented bytes
        $revisionId = $this->fixture['revisions']['A']->id;
        $largePortraitBytes = ExifJpegFixture::quadrantJpegBytes(ExifOrientation::ROTATE_90_CW, 400, 200);
        $mediaId = $this->useFixtureRole('engineer')->post(self::API."/engineering/routes/{$revisionId}/sop-media", [
            'step_id' => 'operation_1',
            'caption' => '竖拍作业图',
            'photo' => ExifJpegFixture::uploadedFile($largePortraitBytes, 'sop-portrait.jpg', 'image/jpeg'),
        ], ['Accept' => 'application/json'])->assertCreated()->json('data.id');

        $sopBytes = $this->useFixtureRole('engineer')
            ->get(self::API."/engineering/routes/{$revisionId}/sop-media/{$mediaId}")
            ->assertOk()
            ->streamedContent();
        $this->assertSame(ExifOrientation::NORMAL, ExifOrientation::readFromBytes($sopBytes));
        $this->assertSame([
            'width' => 200,
            'height' => 400,
            'tl' => 'blue',
            'tr' => 'red',
            'bl' => 'yellow',
            'br' => 'green',
        ], ExifJpegFixture::inspectQuadrants($sopBytes));

        $thumbBytes = $this->useFixtureRole('engineer')
            ->get(self::API."/engineering/routes/{$revisionId}/sop-media/{$mediaId}?thumb=1")
            ->assertOk()
            ->streamedContent();
        $this->assertSame([
            'width' => 160,
            'height' => 320,
            'tl' => 'blue',
            'tr' => 'red',
            'bl' => 'yellow',
            'br' => 'green',
        ], ExifJpegFixture::inspectQuadrants($thumbBytes));
    }

    public function test_iqc_receiving_sampling_photo_upload_normalizes_exif_orientation(): void
    {
        $this->prepareVoucherFixture();
        Storage::fake('local');
        $quality = $this->fixture['users']['quality'];
        $quality->syncPermissions([Execution::QUALITY]);
        IssueType::factory()->create(['tenant_id' => $quality->tenant_id, 'code' => 'INBOUND_QC_FAIL']);
        $material = $this->fixture['material'];
        $plan = InspectionPlan::where('material_id', $material->id)->sole();

        app(ReceivingSamplingService::class)->publish($material, $plan, 'A', 'SIP-EXIF', '1.0', [
            ['min' => 1, 'max' => 2, 'size' => 1, 'accept' => 0, 'reject' => 1],
            ['min' => 3, 'max' => 10, 'size' => 2, 'accept' => 0, 'reject' => 1],
        ], true, $quality);

        $purchase = PurchaseOrderLine::where('order_no', 'CDU-PO')->sole();
        $this->useFixtureRole('receiving')->post('/operator/receiving', [
            'purchase_line_id' => $purchase->id,
            'order_no' => 'CDU-PO',
            'material_code' => $material->code,
            'supplier_code' => 'CDU-SUP',
            'delivery_no' => 'EXIF-SIP-1',
            'delivery_line_no' => '1',
            'received_qty' => 4,
            'material_revision' => 'A',
        ])->assertSessionHasNoErrors();

        $inspection = PurchaseReceipt::where('delivery_no', 'EXIF-SIP-1')->sole()->inspection;
        $url = self::API."/quality/iqc/{$inspection->id}";
        $portraitBytes = ExifJpegFixture::quadrantJpegBytes(ExifOrientation::ROTATE_90_CW, 40, 20);

        $this->useFixtureRole('quality')->post("{$url}/sampling", [
            'sampled_qty' => 2,
            'defective_qty' => 0,
            'photo' => ExifJpegFixture::uploadedFile($portraitBytes, 'iqc-portrait.jpg', 'image/jpeg'),
        ], ['Accept' => 'application/json'])->assertCreated();

        $downloaded = $this->get("{$url}/sampling/photo")
            ->assertOk()
            ->assertHeader('Content-Type', 'image/jpeg')
            ->getContent();

        $this->assertSame(ExifOrientation::NORMAL, ExifOrientation::readFromBytes($downloaded));
        $this->assertStringNotContainsString("Exif\x00\x00", $downloaded);
        $this->assertSame([
            'width' => 20,
            'height' => 40,
            'tl' => 'blue',
            'tr' => 'red',
            'bl' => 'yellow',
            'br' => 'green',
        ], ExifJpegFixture::inspectQuadrants($downloaded));
    }

    /**
     * @return array{int, int, int, int, int, WorkOrder}
     */
    private function prepareInspectionUnit(): array
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        Storage::fake('local');
        $this->fixture = SerialExecutionFixture::install(ProcessInspectionFixture::PASSWORD);
        ProcessInspectionFixture::qualify($this->fixture);
        $sheet = InspectionSampleTemplates::waterRefillUnit();
        $sheet['mutual_reauth'] = false;

        ProcessInspectionFixture::publish($this->fixture, ProcessInspectionFixture::design($this->fixture, [
            ['station' => 0, 'actions' => [['label', 'unit_label_confirm', []], ['install', 'material_bind', []]]],
            ['station' => 1, 'actions' => [['water', 'inspection_sheet', $sheet], ['finish', 'finish_step', []]]],
        ]));

        [$order, $lot] = ProcessInspectionFixture::order($this->fixture, 'EXIF-TEST-ORDER', quantity: 2);
        $firstStation = $this->fixture['stations'][0]->id;
        $secondStation = $this->fixture['stations'][1]->id;
        $serial = 'EXIF-SN-001';

        $unitId = $this->useFixtureRole('operator')->postJson(self::API."/orders/{$order->id}/units/launch", [
            'station_id' => $firstStation,
            'sn' => $serial,
            'request_key' => (string) Str::uuid(),
        ])->assertCreated()->json('data.id');

        $this->postJson(self::API."/orders/units/{$unitId}/label-confirm", [
            'station_id' => $firstStation,
            'scan' => $serial,
        ])->assertOk();

        $assembly = ['serial' => $serial, 'station_id' => $firstStation, 'number' => 1];
        $this->postJson(self::API.'/orders/execution/bind', [...$assembly, 'lot' => $lot->lot_number, 'quantity' => '1'])->assertOk();
        $this->postJson(self::API.'/orders/execution/finish', [...$assembly, 'checks' => []])->assertOk();

        return [$unitId, 2, 1, $order->execution_release_id, $secondStation, $order];
    }
}
