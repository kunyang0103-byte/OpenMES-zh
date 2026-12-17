<?php

namespace Tests\Feature\Api;

use App\Enums\ApiScope;
use App\Models\ApiKey;
use App\Models\AuditLog;
use App\Models\Material;
use App\Models\StockDocument;
use App\Models\Tenant;
use App\Services\Execution\Execution;
use App\Services\Execution\MaterialVoucherService;
use App\Services\Execution\RouteCompiler;
use App\Services\Execution\RouteDesignService;
use App\Services\Execution\StepMaterials;
use App\Services\Material\BomService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\ProcessInspectionFixture;
use Tests\Support\StationExecutionFixture;
use Tests\TestCase;

class BomTwoTierSupplyDefaultTest extends TestCase
{
    use StationExecutionFixture;

    private const ENGINEERING = '/api/mes/v1/engineering';

    private const WAREHOUSE = '/api/mes/v1/warehouse';

    public function test_template_defaults_follow_live_tracking_and_snapshot_merge_preserves_an_explicit_override(): void
    {
        $revision = $this->fixture['revisions']['A'];
        $template = $revision->processTemplate;
        $url = self::ENGINEERING."/templates/{$template->id}/bom";
        $material = $this->fixture['material'];
        $foreign = Material::factory()->create(['tenant_id' => Tenant::factory()->create()->id]);
        $serial = Material::factory()->create(['tracking_type' => 'serial', 'is_active' => true]);
        $plain = Material::factory()->create(['tracking_type' => 'none', 'is_active' => true]);
        $payload = ['material_id' => $serial->id, 'quantity_per_unit' => 1];
        $this->postJson($url, $payload)->assertUnauthorized();
        $this->useFixtureRole('quality')->postJson($url, $payload)->assertForbidden();
        $this->useFixtureRole('engineer')->postJson($url, [...$payload, 'material_id' => $foreign->id])
            ->assertUnprocessable()->assertJsonValidationErrors('material_id');
        $this->postJson($url, [...$payload, 'supply_mode' => 'invalid'])->assertUnprocessable()->assertJsonValidationErrors('supply_mode');
        $this->postJson($url, [...$payload, 'capture_mode' => 'none'])->assertUnprocessable()->assertJsonValidationErrors('capture_mode');
        $this->postJson($url, $payload)->assertCreated()->assertJsonPath('data.supply_mode', null)
            ->assertJsonPath('data.effective_supply_mode', 'factory_bind');
        $item = $template->bomItems()->where('material_id', $material->id)->sole();
        $this->assertSame('factory_consumable', $item->effectiveSupplyMode());
        $this->patchJson($url.'/'.$item->id, ['supply_mode' => 'factory_bind'])->assertOk();

        $design = $this->assemblyDesign();
        array_splice($design['steps'][0]['actions'], 1, 1);
        unset($design['bom'][0]['supply_mode']);
        $design['bom'][0]['capture_mode'] = 'none';
        foreach ([$plain, $serial] as $part) {
            $design['bom'][] = ['id' => $part->id, 'qty' => 1, 'step_id' => 'operation_1', 'capture_mode' => 'none'];
        }
        [, $inspection] = ProcessInspectionFixture::save($this->fixture, $design);
        $this->assertArrayNotHasKey('errors', $inspection);
        $sync = ['source' => 'trial', 'revision_id' => $revision->id, 'version' => 0];
        $first = $this->postJson($url.'/sync-from-snapshot', $sync)->assertOk()->assertJsonPath('data.created', 1)->json('data.synced_ids');
        $this->postJson($url.'/sync-from-snapshot', $sync)->assertOk()->assertJsonPath('data.created', 0)->assertJsonPath('data.synced_ids', $first);
        $rows = app(BomService::class)->listForTemplate($template)->keyBy('material_id');
        $this->assertCount(3, $rows);
        foreach ($rows as $row) {
            $this->assertArrayNotHasKey('capture_mode', $row->getAttributes());
            $this->assertArrayNotHasKey('capture_mode', $row->extra_data ?? []);
        }
        $this->assertSame('factory_bind', $rows[$material->id]->supply_mode);
        $this->assertNull($rows[$serial->id]->supply_mode);
        $this->assertSame('factory_bind', $rows[$serial->id]->effectiveSupplyMode());
        $this->assertNull($rows[$plain->id]->supply_mode);
        $this->assertSame('factory_consumable', $rows[$plain->id]->effectiveSupplyMode());
        $plain->update(['tracking_type' => 'serial']);
        $this->assertSame('factory_bind', $rows[$plain->id]->fresh()->effectiveSupplyMode());
    }

    #[TestWith(['batch'])]
    #[TestWith(['none'])]
    public function test_automatic_consumables_need_no_scans_and_backflush_exactly_once(string $tracking): void
    {
        $this->fixture['material']->update(['tracking_type' => $tracking]);
        $design = $this->assemblyDesign();
        unset($design['bom'][0]['supply_mode']);
        $revision = $this->fixture['revisions']['A'];
        $this->assertThrows(fn () => app(RouteCompiler::class)->compile($revision, $design, $this->fixture['users']['engineer']),
            ValidationException::class, '工序 1 的扫码安装动作和 BOM 分配必须同时设置。');
        array_splice($design['steps'][0]['actions'], 1, 1);
        $order = $this->createOrder($design);
        $plan = Execution::plan($order->execution_release_id);
        $this->assertFalse(Execution::requiresMaterialBinding($plan['bom'][0]));
        $this->assertSame('factory_consumable', $plan['bom'][0]['supply_mode']);
        $voucher = $this->releaseVoucher($order);
        $line = $voucher->lines()->sole();
        $this->assertTrue($line->is_consumable);
        $this->assertSame('factory_consumable', $line->supply_mode);
        $this->supply($voucher, 'CONSUMABLE');
        $materials = app(StepMaterials::class);
        $this->assertSame([], $materials->progress($plan, 1, null, $materials->forOrder($order)));
        $unit = $this->launchUnit($order);
        $this->enterStation();
        $this->scan($unit->serial_no)->assertOk()->assertJsonPath('status', 'started')
            ->assertJsonPath('job.next.kind', 'finish')->assertJsonCount(0, 'job.materials');
        $this->travel(3)->seconds();
        $finish = ['operation' => (string) Str::uuid()];
        $this->scan($unit->serial_no, $finish)->assertOk()->assertJsonPath('status', 'completed');
        $this->scan($unit->serial_no, $finish)->assertOk()->assertJsonPath('replayed', true);
        $this->assertSame(0, $unit->components()->count());
        $movement = DB::table('lineside_movements')->where('serial_unit_id', $unit->id)->where('movement_type', 'consumable_backflush')->sole();
        $this->assertSame('consumable', $movement->category);
        $this->assertSame(-1.0, (float) $movement->quantity_delta);
        $this->assertEquals(0, DB::table('lineside_movements')->where('work_order_id', $order->id)
            ->where('category', 'consumable')->sum('quantity_delta'));
    }

    #[TestWith(['serial', false])]
    #[TestWith(['batch', true])]
    public function test_binding_survives_route_edit_compile_and_order_release(string $tracking, bool $explicit): void
    {
        $this->fixture['material']->update(['tracking_type' => $tracking]);
        $design = $this->assemblyDesign();
        if (! $explicit) {
            unset($design['bom'][0]['supply_mode']);
        }
        $order = $this->createOrder($design);
        $published = RouteDesignService::latest($this->fixture['revisions']['A']->id);
        $saved = RouteDesignService::definition($published)['bom'][0];
        $frozen = RouteDesignService::frozen($published)['bom'][0];
        $released = Execution::directBom(Execution::plan($order->execution_release_id))[0];
        $this->assertSame($explicit ? 'factory_bind' : null, $saved['supply_mode'] ?? null);
        foreach ([$frozen, $released] as $row) {
            $this->assertTrue(Execution::requiresMaterialBinding($row));
            if ($explicit) {
                $this->assertSame('factory_bind', $row['supply_mode']);
            }
        }
        $line = $this->releaseVoucher($order)->lines()->sole();
        $this->assertFalse($line->is_consumable);
        $this->assertSame('factory_bind', $line->supply_mode);
    }

    public function test_manual_voucher_evidence_stays_pending_until_the_erp_acknowledges_the_issue(): void
    {
        $order = $this->createOrder($this->assemblyDesign());
        $voucher = $this->releaseVoucher($order);
        $lot = $this->stockLot('RECONCILE', stockQuantity: 1);
        app(MaterialVoucherService::class)->issueLine($voucher, $voucher->lines()->sole(),
            ['lot' => $lot->lot_number, 'quantity' => 1], $this->fixture['users']['receiving']);
        $document = DB::table('execution_transfers')->where('work_order_id', $order->id)->sole()->stock_document_id;
        $index = self::WAREHOUSE.'/erp/reconciliation?work_order_id='.$order->id;
        $reconcile = self::WAREHOUSE."/erp/stock-documents/{$document}/reconcile";
        $this->useFixtureRole('operator')->postJson($reconcile, ['erp_reference' => 'MANUAL'])->assertForbidden();
        $this->useFixtureRole('receiving')->postJson(self::WAREHOUSE."/vouchers/{$voucher->id}/erp-voucher",
            ['erp_voucher_no' => 'PROVISIONAL', 'erp_sync_status' => 'posted'])->assertOk();
        $this->getJson($index)->assertOk()->assertJsonPath('data.stock_documents.0.id', $document)
            ->assertJsonPath('data.stock_documents.0.manual_reconciled', false)->assertJsonPath('data.stock_documents.0.erp_status', 'pending');
        foreach (range(1, 2) as $attempt) {
            $this->postJson($reconcile, ['erp_reference' => 'MANUAL'])->assertOk()->assertJsonPath('data.manual_reconciled', true)
                ->assertJsonPath('data.manual_erp_reference', 'MANUAL')->assertJsonPath('data.erp_status', 'pending')
                ->assertJsonPath('data.erp_synced_at', null)->assertJsonPath('data.erp_reference', 'PROVISIONAL');
        }
        $this->assertSame(1, AuditLog::where('entity_type', StockDocument::class)->where('entity_id', $document)
            ->where('action', 'stock_document.manual_reconcile')->count());
        $this->postJson($reconcile, ['erp_reference' => 'CONFLICT'])->assertConflict();
        [, $key] = ApiKey::issue(['name' => '库存回执', 'tenant_id' => $order->tenant_id, 'scopes' => [ApiScope::StockWrite->value]]);
        $this->postJson("/api/v1/erp/stock-documents/{$document}/ack", ['erp_reference' => 'ACK'], ['X-Api-Key' => $key])->assertOk();
        $this->useFixtureRole('receiving')->getJson($index)->assertOk()->assertJsonPath('data.stock_documents.0.erp_status', 'acknowledged')
            ->assertJsonPath('data.stock_documents.0.erp_reference', 'ACK')->assertJsonPath('data.stock_documents.0.manual_reconciled', true)
            ->assertJsonPath('data.stock_documents.0.manual_erp_reference', 'MANUAL');
    }
}
