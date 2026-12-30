<?php

namespace Tests\Feature;

use App\Models\InspectionPlan;
use App\Models\Line;
use App\Models\Material;
use App\Models\MaterialLot;
use App\Models\Pallet;
use App\Models\PurchaseOrderLine;
use App\Models\PurchaseReceipt;
use App\Models\ScrapReason;
use App\Models\SerialUnit;
use App\Models\Shift;
use App\Models\Shipment;
use App\Models\StockDocument;
use App\Models\TemplateStep;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WorkOrder;
use App\Models\Workstation;
use App\Models\WorkstationType;
use App\Services\Execution\EngineeringChangeService;
use App\Services\Execution\Execution;
use App\Services\Execution\MaterialHandoffService;
use App\Services\Execution\MaterialReadiness;
use App\Services\Execution\ProductionTimeService;
use App\Services\Execution\ReleaseService;
use App\Services\Execution\ShiftSupport;
use App\Services\Execution\StationAssignments;
use App\Services\Execution\SubstituteApprovals;
use App\Services\Execution\Testing\TestReportService;
use App\Services\Execution\UnitProductionService;
use App\Services\Execution\UnitWorklist;
use App\Services\Warehouse\StockDocumentService;
use App\Services\Warehouse\WarehouseStockService;
use App\Services\WorkOrder\ChangeRequestService;
use App\Services\WorkOrder\WorkOrderService;
use Database\Seeders\IssueTypesSeeder;
use Database\Seeders\LabelTemplatesSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Support\SerialExecutionFixture;
use Tests\TestCase;

class SerialExecutionWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private const TEST_PASSWORD = 'synthetic-test-password';

    private array $fixture;

    private WorkOrder $order;

    private string $lot;

    private array $stations;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->seed(IssueTypesSeeder::class);
        $this->fixture = SerialExecutionFixture::install(self::TEST_PASSWORD);
        $this->stations = array_map(fn ($s) => $s->id, $this->fixture['stations']);
        $this->sync(SerialExecutionFixture::snapshot());
    }

    public function test_regular_change_then_engineering_change_appends_distinct_snapshots(): void
    {
        $this->setupOrder(3);
        $requester = $this->fixture['users']['pmc'];
        $reviewer = $this->fixture['users']['supervisor']->givePermissionTo('approve work order changes');
        $requests = app(ChangeRequestService::class);
        $draft = $requests->create($this->order, ['title' => '补充说明', 'reason' => '交付备注',
            'proposed' => ['description' => '分批交付']], $requester);
        $requests->submit($draft, $requester);
        $requests->approve($draft, $reviewer);
        $this->assertSame(2, $requests->apply($draft, $reviewer)->resulting_snapshot_version);

        $revision = $this->fixture['revisions']['B'];
        $bom = DB::table('execution_boms')->where('product_revision_id', $this->fixture['revisions']['A']->id)->value('materials');
        DB::table('execution_boms')->where('product_revision_id', $revision->id)->update(['materials' => $bom]);
        $fixed = ['order_id' => $this->order->id];
        $this->act('engineer', 'engineering-change/propose', [...$fixed, 'revision_id' => $revision->id, 'reason' => '更换版本']);
        $change = app(EngineeringChangeService::class)->workbench($this->order->fresh());
        $fixed['change_id'] = $change['id'];
        $this->act('supervisor', 'engineering-change/approve', $fixed);
        if ($change['quality_required']) {
            $this->act('quality', 'engineering-change/quality', $fixed);
        }
        $this->act('supervisor', 'engineering-change/apply', [...$fixed, 'impact_token' => $change['impact_token'], 'confirm_units' => true]);
        $this->assertSame(3, $this->order->fresh()->snapshot_version);
        $this->assertSame($revision->id, $this->order->fresh()->product_revision_id);
        $this->assertSame([$draft->id, $change['id']], $this->order->snapshots()->where('version', '>', 1)
            ->reorder('version')->pluck('change_request_id')->all());

        // Subsequent launches under the ECO release must share one batch and honor batch holds.
        $receipt = $this->receive(3, 10.0, 'eco-batch');
        $this->lot = $receipt->inspection->lot_number;
        $this->asRole('receiving')->post("/operator/receiving/{$receipt->id}/put-away", ['lot_code' => $this->lot, 'location_code' => 'CDU-R01'])->assertSessionHasNoErrors();
        $this->transfer(3, 'ECO-BATCH-T');
        $this->order->refresh();
        $first = app(UnitProductionService::class)->launch($this->order, 'ECO-U1', $this->fixture['users']['operator']);
        $second = app(UnitProductionService::class)->launch($this->order->fresh(), 'ECO-U2', $this->fixture['users']['operator']);
        $this->assertSame($first->batch_id, $second->batch_id);
        $this->assertSame(3, (int) $first->batch->snapshot_version);

        DB::table('execution_holds')->insert([
            'batch_id' => $first->batch_id,
            'card_id' => null,
            'step_no' => 1,
            'kind' => 'ipqc',
            'reason' => '批次巡检冻结',
            'raised_by' => $this->fixture['users']['quality']->id,
            'created_at' => now(),
        ]);
        $this->expectException(ValidationException::class);
        app(UnitProductionService::class)->launch($this->order->fresh(), 'ECO-U3', $this->fixture['users']['operator']);
    }

    public function test_a_locked_revision_cannot_be_submitted_as_an_ordinary_change(): void
    {
        $this->setupOrder();
        $actor = $this->fixture['users']['pmc'];
        $requests = app(ChangeRequestService::class);
        $draft = $requests->create($this->order, ['title' => '换版', 'reason' => '工艺调整',
            'proposed' => ['product_revision_id' => $this->fixture['revisions']['B']->id]], $actor);
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('已锁版');
        $requests->submit($draft, $actor);
    }

    private function sync(array $payload, bool $successful = true): void
    {
        config(['execution.erp_snapshot_url' => 'https://erp.example.test/snapshot']);
        Http::preventStrayRequests();
        Http::swap(new Factory);
        Http::fake(['erp.example.test/*' => Http::response($payload)]);
        $status = Artisan::call('execution:sync-erp');
        $this->assertSame($successful ? 0 : 1, $status, Artisan::output());
        Http::assertSent(fn (ClientRequest $r) => $r->method() === 'GET');
    }

    private function asRole(string $key): self
    {
        unset($this->defaultCookies[config('session.cookie')]);
        $this->app['session']->flush();
        $this->app['auth']->forgetGuards();
        $this->actingAs($this->fixture['users'][$key], 'web');

        return $this;
    }

    private function act(string $role, string $action, array $data, bool $ok = true)
    {
        $this->asRole($role);
        if ($ok && in_array($action, ['clear-hold', 'fqc'], true)) {
            $challenge = $this->postJson('/operator/execution/'.$action.'/signature', $data)->assertOk()->json('challenge');
            $this->withCookie(config('session.cookie'), session()->getId());
            $data += ['quality_method' => 'password', 'quality_credential' => self::TEST_PASSWORD, 'quality_challenge' => $challenge];
        }
        $response = $this->post('/operator/execution/'.$action, $data);
        if ($ok) {
            $response->assertRedirect()->assertSessionHasNoErrors();
            $this->assertStringContainsString($action === 'shipment' ? '/logistics/loading/' : '/operator/execution', (string) $response->headers->get('Location'), $role.' '.$action);
        } else {
            $response->assertSessionHasErrors();
        }

        return $response;
    }

    private function setupOrder(int $qty = 4, ?array $rules = null): void
    {
        foreach ($this->fixture['revisions'] as $rev) {
            $this->act('engineer', 'configure', ['revision_id' => $rev->id, 'rules' => $rules ?? SerialExecutionFixture::rules(), 'fqc' => ['外观', '铭牌']]);
            $this->act('quality', 'approve-recipe', ['revision_id' => $rev->id]);
        }
        foreach (['operator', 'tester', 'quality', 'fqc'] as $role) {
            foreach ($this->stations as $station) {
                $this->act('supervisor', 'qualify', ['person_id' => $this->fixture['users'][$role]->id, 'station_id' => $station, 'expiry' => today()->addYear()->toDateString()]);
                $this->act('engineer', 'certify', ['qualification_id' => DB::table('execution_qualifications')->latest('id')->value('id')]);
            }
        }
        $this->act('pmc', 'create-order', ['order_no' => 'E2E', 'sales_order' => 'CDU-SO', 'revision_id' => $this->fixture['revisions']['A']->id,
            'line_id' => $this->fixture['line']->id, 'quantity' => $qty]);
        $this->order = WorkOrder::where('order_no', 'E2E')->sole();
        $this->assertNotNull($this->order->execution_release_id);
    }

    private function receive(int $qty, float $measurement, string $row): PurchaseReceipt
    {
        $line = PurchaseOrderLine::where('order_no', 'CDU-PO')->sole();
        $this->asRole('receiving')->post('/operator/receiving', ['purchase_line_id' => $line->id, 'order_no' => 'CDU-PO', 'material_code' => 'CDU-PUMP',
            'supplier_code' => 'CDU-SUP', 'delivery_no' => 'D-E2E', 'delivery_line_no' => $row, 'received_qty' => $qty, 'material_revision' => 'A'])->assertSessionHasNoErrors();
        $receipt = PurchaseReceipt::where('delivery_line_no', $row)->sole();
        $inspection = $receipt->inspection;
        $base = '/operator/inspections/'.$inspection->id;
        $this->patch($base.'/results/'.$inspection->results->sole()->id, ['value_numeric' => $measurement])->assertSessionHasNoErrors();
        $this->post($base.'/complete')->assertSessionHasNoErrors();

        return $receipt->fresh();
    }

    private function launch(int $n, bool $ok = true): void
    {
        $this->act('operator', 'launch', ['order_id' => $this->order->id, 'psn' => 'E-PSN-'.$n, 'station_id' => $this->stations[0]], $ok);
    }

    private function transfer(int $qty, string $ref): int
    {
        $this->act('receiving', 'dispatch-material', ['order_id' => $this->order->id, 'lot' => $this->lot, 'quantity' => $qty, 'reference' => $ref]);
        $id = DB::table('execution_transfers')->where('reference', $ref)->value('id');
        $this->act('operator', 'sign-material', ['order_id' => $this->order->id, 'transfer_id' => $id, 'lot' => $this->lot, 'quantity' => $qty]);

        return $id;
    }

    private function runTest(int $n, string $key, string $verdict, ?string $endedAt = null)
    {
        $payload = ['serial_no' => 'E-PSN-'.$n, 'station' => 'CDU-S2', 'run_id' => $key, 'verdict' => $verdict, 'ended_at' => $endedAt ?? now()->utc()->toIso8601String(),
            'steps' => [['id' => 'P', 'verdict' => $verdict, 'measurements' => [['name' => '压力', 'value' => $verdict === 'pass' ? 1.1 : 0.8, 'unit' => 'MPa', 'low' => 1.0]]]]];

        return $this->asRole('tester')->postJson('/api/v1/test-runs', $payload);
    }

    private function assemble(int $i, bool $bind = true): void
    {
        $p = ['serial' => 'E-PSN-'.$i, 'number' => 1, 'station_id' => $this->stations[0]];
        if ($bind) {
            $this->act('operator', 'bind', [...$p, 'lot' => $this->lot, 'quantity' => 1]);
        }
        $this->act('quality', 'ipqc', [...$p, 'scope' => 'unit', 'passed' => true, 'reason' => '逐件核对']);
        $this->act('operator', 'finish', [...$p, 'checks' => ['装配方向正确', '已阅读作业指导']]);
        $this->act('operator', 'start', [...$p, 'number' => 2, 'station_id' => $this->stations[1]]);
    }

    private function leaveAutomatedTest(int $number): void
    {
        $unit = SerialUnit::findByIdentifier('E-PSN-'.$number);
        $clock = app(ProductionTimeService::class)->status(Execution::card($unit), 2, $this->fixture['users']['operator']);
        $this->asRole('operator')->post('/operator/production-time/stop', [
            'serial' => $unit->psn, 'run_id' => $clock['id'], 'revision' => $clock['revision'], 'action' => 'leave',
        ])->assertSessionHasNoErrors();
    }

    private function substituteRegistration(string $scope): array
    {
        return [
            'order_id' => $this->order->id, 'area' => 'materials', 'scope' => $scope,
            'bom_line' => json_encode(['step_no' => 1, 'primary_material_id' => $this->fixture['material']->id, 'primary_revision' => 'A']),
            'actual_material_code' => 'CDU-WRONG', 'actual_revision' => 'R2', 'primary_quantity' => 1, 'actual_quantity' => 2,
            'valid_from' => today()->toDateString(), 'valid_until' => today()->addDay()->toDateString(),
            'engineering_reference' => 'ENG-ALT-01', 'requires_quality' => false, 'reason' => '经验证的采购替代',
        ];
    }

    public function test_substitute_is_issued_and_fitted_as_the_actual_lot_against_the_same_bom_quantity(): void
    {
        $this->setupOrder(1);
        $this->act('engineer', 'register-substitute', $this->substituteRegistration('order'));
        $approval = DB::table('execution_substitute_approvals')->sole();
        $this->assertTrue((bool) $approval->requires_quality);
        $confirm = ['order_id' => $this->order->id, 'substitute_approval_id' => $approval->id, 'quality_reference' => 'QA-ALT-01'];
        $this->fixture['users']['engineer']->givePermissionTo(Execution::QUALITY);
        $this->act('engineer', 'confirm-substitute-quality', $confirm, false);

        $alt = Material::where('code', 'CDU-WRONG')->sole();
        $alt->update(['stock_quantity' => 8]);
        $warehouseId = $this->fixture['line']->warehouse_id;
        foreach (['R1', 'R2'] as $revision) {
            $lot = MaterialLot::factory()->create(['material_id' => $alt->id, 'lot_number' => 'ALT-'.$revision, 'warehouse_id' => $warehouseId,
                'quantity_received' => 4, 'extra_data' => ['revision' => $revision]]);
            app(WarehouseStockService::class)->adjust([
                'warehouse_id' => $warehouseId, 'material_id' => $alt->id, 'material_lot_id' => $lot->id,
            ], 4);
        }
        $issue = ['order_id' => $this->order->id, 'lot' => 'ALT-R2', 'quantity' => 2, 'reference' => 'ALT-ISSUE', 'substitute_approval_id' => $approval->id];
        $this->act('receiving', 'dispatch-material', $issue, false);
        $this->act('quality', 'confirm-substitute-quality', $confirm);
        $this->act('receiving', 'dispatch-material', [...$issue, 'lot' => 'ALT-R1'], false);
        $this->act('receiving', 'dispatch-material', [...$issue, 'substitute_approval_id' => null], false);
        $this->act('receiving', 'dispatch-material', $issue);
        $this->act('receiving', 'dispatch-material', $issue);
        $transfer = DB::table('execution_transfers')->sole();
        $this->assertSame('R2', $transfer->actual_revision);
        $this->assertSame($approval->id, $transfer->substitute_approval_id);
        $this->act('receiving', 'dispatch-material', [...$issue, 'reference' => 'ALT-DUPLICATE-CAP'], false);
        $primary = $this->receive(2, 10, 'ALT-PRIMARY');
        $this->asRole('receiving')->post("/operator/receiving/{$primary->id}/put-away", ['lot_code' => $primary->putAwayLotNumber(), 'location_code' => 'CDU-R01'])
            ->assertSessionHasNoErrors();
        $this->act('receiving', 'dispatch-material', [...$issue, 'lot' => $primary->putAwayLotNumber(), 'quantity' => 1,
            'reference' => 'PRIMARY-CAP', 'substitute_approval_id' => null], false);
        $this->launch(1, false);
        $this->act('operator', 'sign-material', ['order_id' => $this->order->id, 'transfer_id' => $transfer->id, 'lot' => 'ALT-R2', 'quantity' => 2]);
        $this->launch(1);
        $return = ['order_id' => $this->order->id, 'transfer_id' => $transfer->id, 'lot' => 'ALT-R2', 'quantity' => 1, 'reference' => 'ALT-RETURN', 'reason' => '尝试退料'];
        $this->act('receiving', 'return-material', $return, false);
        $binding = ['serial' => 'E-PSN-1', 'station_id' => $this->stations[0], 'lot' => 'ALT-R2', 'quantity' => 2, 'substitute_approval_id' => $approval->id];
        $this->act('operator', 'bind', [...$binding, 'station_id' => $this->stations[1]], false);
        $this->act('operator', 'bind', [...$binding, 'substitute_approval_id' => null], false);
        $this->act('operator', 'bind', $binding);
        $this->act('operator', 'bind', $binding);
        $unit = SerialUnit::where('psn', 'E-PSN-1')->sole();
        $component = $unit->components()->sole();
        $this->assertSame($alt->id, $component->material_id);
        $this->assertSame('R2', $component->actual_revision);
        $this->assertSame($approval->id, $component->substitute_approval_id);
        $this->assertSame(2.0, (float) $component->quantity);
        $plan = Execution::plan($this->order->execution_release_id);
        app(UnitProductionService::class)->verifyFinalAssembly($unit, $plan);
        $this->act('receiving', 'return-material', $return, false);
    }

    public function test_temporary_substitute_cannot_escape_its_release_and_long_approval_requires_the_same_frozen_bom(): void
    {
        $this->setupOrder(2);
        $orderData = ['line_id' => $this->fixture['line']->id, 'revision_id' => $this->fixture['revisions']['A']->id, 'quantity' => 2];
        $this->act('pmc', 'create-order', [...$orderData, 'order_no' => 'SAME-SCOPE']);
        $same = WorkOrder::where('order_no', 'SAME-SCOPE')->sole();
        $service = app(SubstituteApprovals::class);
        $this->act('engineer', 'register-substitute', $this->substituteRegistration('order'));
        $this->act('engineer', 'register-substitute', $this->substituteRegistration('long'));
        $ids = DB::table('execution_substitute_approvals')->orderBy('id')->pluck('id');
        foreach ($ids as $id) {
            $this->act('quality', 'confirm-substitute-quality', ['order_id' => $this->order->id, 'substitute_approval_id' => $id, 'quality_reference' => 'ALT-QA']);
        }
        $this->assertSame($ids->reverse()->values()->all(), $service->list($this->order, $this->order->execution_release_id)->pluck('id')->all());
        $this->assertSame([$ids[1]], $service->list($same, $same->execution_release_id)->pluck('id')->all());

        DB::table('execution_boms')->where('product_revision_id', $orderData['revision_id'])->update(['source_ref' => 'CHANGED-BOM']);
        $this->act('pmc', 'create-order', [...$orderData, 'order_no' => 'NEW-SCOPE']);
        $different = WorkOrder::where('order_no', 'NEW-SCOPE')->sole();
        $this->assertEmpty($service->list($different, $different->execution_release_id));
        $this->travel(2)->days();
        $this->assertEmpty($service->list($same, $same->execution_release_id));
    }

    public function test_frozen_step_materials_are_reserved_only_for_work_that_has_reached_the_step(): void
    {
        $bom = DB::table('execution_boms')->where('product_revision_id', $this->fixture['revisions']['A']->id);
        $rows = json_decode($bom->value('materials'), true, 512, JSON_THROW_ON_ERROR);
        $bom->update(['materials' => json_encode([$rows[0], [...$rows[0], 'step' => 2]], JSON_THROW_ON_ERROR)]);
        $this->setupOrder(2);
        $receipt = $this->receive(3, 10, '1');
        $this->lot = $receipt->inspection->lot_number;
        $this->asRole('receiving')->post("/operator/receiving/{$receipt->id}/put-away", ['lot_code' => $this->lot, 'location_code' => 'CDU-R01'])->assertSessionHasNoErrors();
        $firstTransfer = $this->transfer(2, 'CURRENT-STEPS');
        DB::table('execution_transfers')->where('id', $firstTransfer)->update(['received_qty' => null]);
        $this->launch(1);
        $this->launch(2);
        foreach ([1, 2] as $number) {
            $assembly = ['serial' => 'E-PSN-'.$number, 'number' => 1, 'station_id' => $this->stations[0]];
            $this->act('operator', 'bind', [...$assembly, 'lot' => $this->lot, 'quantity' => 1]);
            $this->act('quality', 'ipqc', [...$assembly, 'scope' => 'unit', 'passed' => true, 'reason' => '检验合格']);
            $this->act('operator', 'finish', [...$assembly, 'checks' => ['装配方向正确', '已阅读作业指导']]);
        }
        $first = ['serial' => 'E-PSN-1', 'number' => 2, 'station_id' => $this->stations[1]];
        $second = [...$first, 'serial' => 'E-PSN-2'];
        $panel = '/operator/work-order/'.$this->order->id.'/panel?line='.$this->fixture['line']->id;
        $this->asRole('operator')->getJson($panel)->assertJsonCount(2, 'serial_work.material_waits')
            ->assertJsonPath('serial_work.material_waits.0.shortages.0.revision', 'A');
        $unit = SerialUnit::findByIdentifier('E-PSN-1');
        $this->get('/operator/work-order/'.$this->order->id.'/traveler?unit='.$unit->id)
            ->assertInertia(fn ($page) => $page->where('progress.material_shortages.0.code', 'CDU-PUMP'));
        $this->act('operator', 'start', $first, false);
        $this->transfer(1, 'LATER-STEP');
        $this->act('operator', 'start', $first);
        $this->act('operator', 'start', $second, false);
        $this->asRole('operator')->getJson($panel)->assertJsonCount(1, 'serial_work.material_waits')
            ->assertJsonPath('serial_work.material_waits.0.identifier', 'E-PSN-2');
        $this->act('operator', 'bind', [...$first, 'number' => 1, 'lot' => $this->lot, 'quantity' => 1], false);
        $this->act('operator', 'bind', [...$first, 'lot' => $this->lot, 'quantity' => 1]);
        $this->act('operator', 'bind', [...$first, 'lot' => $this->lot, 'quantity' => 1]);
        $this->assertSame([1, 2], $unit->components()->orderBy('id')->get()->map(fn ($part) => $unit->batch->steps()->findOrFail($part->batch_step_id)->step_number)->all());
        $this->act('operator', 'bind', [...$second, 'lot' => $this->lot, 'quantity' => 1], false);
    }

    public function test_final_label_claims_the_selected_first_station_without_waiting_for_later_materials(): void
    {
        $bom = DB::table('execution_boms')->where('product_revision_id', $this->fixture['revisions']['A']->id);
        $rows = json_decode($bom->value('materials'), true, 512, JSON_THROW_ON_ERROR);
        $bom->update(['materials' => json_encode([$rows[0], [...$rows[0], 'step' => 2]], JSON_THROW_ON_ERROR)]);
        $this->setupOrder(1);
        $release = $this->order->execution_release_id;
        $plan = Execution::plan($release);
        $plan['steps'][0]['actions'] = [['id' => 'first-label', 'kind' => 'unit_label_confirm']];
        $plan['steps'][0]['stations'] = [$this->stations[0], $this->stations[1]];
        DB::table('execution_releases')->where('id', $release)->update(['plan' => json_encode($plan, JSON_THROW_ON_ERROR)]);

        $receipt = $this->receive(1, 10, '1');
        $this->lot = $receipt->inspection->lot_number;
        $this->asRole('receiving')->post("/operator/receiving/{$receipt->id}/put-away", [
            'lot_code' => $this->lot, 'location_code' => 'CDU-R01',
        ])->assertSessionHasNoErrors();
        $this->transfer(1, 'FIRST-ONLY');
        $chosen = $this->stations[1];
        $traveler = '/operator/work-order/'.$this->order->id.'/traveler';
        $this->asRole('operator')->withSession(['selected_workstation_id' => $chosen])->get($traveler)
            ->assertInertia(fn ($page) => $page->where('desk.first_stations', [$chosen])->where('desk.shortages', []));
        $this->act('operator', 'launch', ['order_id' => $this->order->id, 'station_id' => $chosen,
            'request_key' => (string) Str::uuid()]);
        $unit = SerialUnit::where('work_order_id', $this->order->id)->sole();
        $confirm = '/operator/execution/unit-label/'.$unit->id.'/confirm';
        $this->asRole('operator')->postJson($confirm, ['station_id' => $this->stations[0], 'scan' => $unit->serial_no])
            ->assertUnprocessable();
        $this->assertDatabaseCount('execution_station_claims', 0);
        $this->asRole('operator')->post($confirm, ['station_id' => $chosen, 'scan' => $unit->serial_no])
            ->assertSessionHasNoErrors();
        $this->assertDatabaseHas('execution_unit_labels', ['serial_no' => $unit->serial_no, 'workstation_id' => $chosen]);
        $this->assertDatabaseHas('execution_station_claims', ['step_no' => 1, 'workstation_id' => $chosen]);

        $first = ['serial' => $unit->serial_no, 'station_id' => $chosen, 'number' => 1];
        $this->act('operator', 'bind', [...$first, 'station_id' => $this->stations[0], 'lot' => $this->lot, 'quantity' => 1], false);
        $this->act('operator', 'bind', [...$first, 'lot' => $this->lot, 'quantity' => 1]);
        $this->act('quality', 'ipqc', [...$first, 'scope' => 'unit', 'passed' => true, 'reason' => '核对']);
        $this->act('operator', 'finish', [...$first, 'checks' => ['装配方向正确', '已阅读作业指导']]);
        $this->asRole('operator')->get($traveler.'?unit='.$unit->id)
            ->assertInertia(fn ($page) => $page->where('progress.material_shortages.0.code', 'CDU-PUMP'));
        $this->act('operator', 'start', [...$first, 'number' => 2], false);
    }

    public function test_short_material_receipts_keep_original_quantities_and_allow_audited_adjustments_once(): void
    {
        $this->setupOrder(20);
        $receipt = $this->receive(20, 10, '1');
        $this->lot = $receipt->inspection->lot_number;
        $this->asRole('receiving')->post("/operator/receiving/{$receipt->id}/put-away", ['lot_code' => $this->lot, 'location_code' => 'CDU-R01'])->assertSessionHasNoErrors();
        $transfer = ['order_id' => $this->order->id, 'lot' => $this->lot, 'quantity' => 10];
        $issue = fn ($ref) => $this->act('receiving', 'dispatch-material', [...$transfer, 'reference' => $ref]);
        $issue('SUPPLEMENT-ORIGINAL');
        $signed = [...$transfer, 'transfer_id' => DB::table('execution_transfers')->value('id'), 'quantity' => 9];
        $this->act('operator', 'sign-material', $signed);
        $this->act('operator', 'sign-material', $signed);
        $this->act('operator', 'sign-material', [...$signed, 'quantity' => 10], false);
        $this->asRole('receiving')->get('/operator/execution?area=materials&order=E2E')
            ->assertInertia(fn ($page) => $page->where('order.transfers.0.quantity', fn ($quantity) => is_numeric($quantity) && (float) $quantity === 10.0)
                ->where('order.transfers.0.initial_received_qty', 9)->where('order.transfers.0.pending_qty', 1));
        for ($i = 1; $i <= 9; $i++) {
            $this->launch($i);
        }
        $this->launch(10, false);
        $extra = [...$signed, 'quantity' => 1, 'reference' => 'SUPPLEMENT-1', 'reason' => '核对补到一件'];
        $this->act('operator', 'supplement-material', $extra);
        $this->act('operator', 'supplement-material', $extra);
        $this->act('operator', 'supplement-material', [...$extra, 'quantity' => 0.5], false);
        $this->launch(10);

        $issue('WRITE-OFF-ORIGINAL');
        $writeOffId = DB::table('execution_transfers')->where('reference', 'WRITE-OFF-ORIGINAL')->value('id');
        $this->act('operator', 'sign-material', [...$signed, 'transfer_id' => $writeOffId]);
        $writeOff = [...$extra, 'transfer_id' => $writeOffId, 'reference' => 'WRITE-OFF-1', 'reason' => '仓库查明一件已丢失'];
        $this->act('receiving', 'write-off-material', $writeOff);
        $this->act('receiving', 'write-off-material', $writeOff);
        $this->act('operator', 'supplement-material', [...$writeOff, 'reference' => 'LATE-RX'], false);
        $this->assertDatabaseCount('execution_transfer_adjustments', 2);
        $this->assertDatabaseHas('execution_transfers', ['id' => $writeOffId, 'quantity' => 10, 'received_qty' => 9, 'written_off_qty' => 1]);
        $this->assertDatabaseHas('execution_transfers', ['id' => $signed['transfer_id'], 'quantity' => 10, 'received_qty' => 9, 'supplemented_qty' => 1]);
        $lot = MaterialLot::where('lot_number', $this->lot)->sole();
        $handoff = app(MaterialHandoffService::class);
        $this->assertSame(19.0, $handoff->netSigned($this->order->id, $lot->id));
        $this->assertEquals(0, $lot->quantity_available);
        $this->act('receiving', 'return-material', [...$writeOff, 'reference' => 'RETURN-AFTER-WRITE-OFF', 'reason' => '退回一件实物']);
        $this->assertSame(18.0, $handoff->netSigned($this->order->id, $lot->id));
        $this->assertEquals(1, $lot->fresh()->quantity_available);
    }

    public function test_sales_plan_warning_is_non_blocking_and_identical_requests_are_idempotent(): void
    {
        $this->setupOrder(2);
        $salesId = DB::table('execution_sales_lines')->where(['order_no' => 'CDU-SO', 'line_no' => '10'])->value('id');
        $revisionId = $this->fixture['revisions']['A']->id;
        $this->asRole('pmc')->getJson('/operator/execution/sales-lines?'.http_build_query(['order_no' => 'CDU-SO', 'revision_id' => $revisionId]))
            ->assertOk()->assertJsonPath('0.remaining', 98);

        $params = ['order_no' => 'MORE', 'sales_line_id' => $salesId, 'revision_id' => $revisionId,
            'splits' => [['line_id' => $this->fixture['line']->id, 'quantity' => 100]]];
        $warning = '销售行 CDU-SO/10 计划余量 98 台，本次下达 100 台，超出 2 台。工单已下达。';
        $this->act('pmc', 'create-order', $params)->assertSessionHas('warning', $warning);
        $this->act('pmc', 'create-order', $params)->assertSessionHas('warning', $warning);
        $this->assertSame(1, WorkOrder::where('order_no', 'MORE')->count());
        $params['splits'][0]['quantity'] = 101;
        $this->act('pmc', 'create-order', $params, false);

        unset($params['sales_line_id']);
        $params['order_no'] = 'UNLINKED';
        $this->act('pmc', 'create-order', $params)->assertSessionMissing('warning');
        $this->assertNull(WorkOrder::where('order_no', 'UNLINKED')->sole()->execution_sales_line_id);
    }

    public function test_split_to_an_incompatible_line_leaves_no_partial_plan(): void
    {
        $this->setupOrder(2);
        $otherLine = Line::factory()->create(['is_active' => true]);
        $this->fixture['users']['pmc']->lines()->attach($otherLine->id);
        $this->act('pmc', 'create-order', ['order_no' => 'SPLIT', 'revision_id' => $this->fixture['revisions']['A']->id,
            'splits' => [['line_id' => $this->fixture['line']->id, 'quantity' => 2], ['line_id' => $otherLine->id, 'quantity' => 3]]], false);
        $this->assertDatabaseMissing('execution_order_groups', ['reference' => 'SPLIT']);
        $this->assertDatabaseMissing('work_orders', ['order_no' => 'SPLIT-01']);
        $this->assertDatabaseMissing('work_orders', ['order_no' => 'SPLIT-02']);
    }

    public function test_engineering_change_moves_selected_unexecuted_units_and_holds_affected_units_on_the_prior_release(): void
    {
        $this->setupOrder(3);
        $this->fixture['users']['supervisor']->givePermissionTo('approve work order changes');
        $target = $this->fixture['revisions']['B'];
        $source = $this->fixture['revisions']['A'];
        $oldRelease = $this->order->execution_release_id;
        $bom = DB::table('execution_boms')->where('product_revision_id', $source->id)->value('materials');
        DB::table('execution_boms')->where('product_revision_id', $target->id)->update(['materials' => $bom]);
        $target->processTemplate->steps()->where('step_number', 2)->update(['instruction' => '修订第二工序操作指导']);
        $receipt = $this->receive(3, 10.0, 'engineering');
        $this->lot = $receipt->inspection->lot_number;
        $this->asRole('receiving')->post('/operator/receiving/'.$receipt->id.'/put-away', ['lot_code' => $this->lot, 'location_code' => 'CDU-R01'])->assertSessionHasNoErrors();
        $this->transfer(3, 'ISSUE-ENGINEERING');
        $this->launch(1);
        $this->launch(2);
        $this->assemble(1);
        $step = ['serial' => 'E-PSN-2', 'number' => 1, 'station_id' => $this->stations[0]];
        $this->act('operator', 'bind', [...$step, 'lot' => $this->lot, 'quantity' => 1]);
        $this->act('quality', 'ipqc', [...$step, 'scope' => 'unit', 'passed' => true, 'reason' => '已执行第一道工序检验']);
        $this->act('operator', 'finish', [...$step, 'checks' => ['装配方向正确', '已阅读作业指导']]);
        $first = SerialUnit::where('psn', 'E-PSN-1')->sole();
        $second = SerialUnit::where('psn', 'E-PSN-2')->sole();
        $binding = $second->components()->sole();

        $fixed = ['order_id' => $this->order->id];
        $this->act('engineer', 'engineering-change/propose', [...$fixed, 'revision_id' => $target->id, 'reason' => '第二工序指导更新']);
        $this->assertSame(WorkOrder::STATUS_CHANGE_HOLD, $this->order->fresh()->status);
        $this->launch(3, false);
        $service = app(EngineeringChangeService::class);
        $change = $service->workbench($this->order->fresh());
        $this->assertFalse($change['quality_required']);
        $this->assertSame(['affected', 'arrived'], array_column($change['units'], 'state'));
        $fixed['change_id'] = $change['id'];
        $this->act('supervisor', 'engineering-change/approve', $fixed);
        $apply = [...$fixed, 'impact_token' => $change['impact_token'], 'confirm_units' => true];
        $this->act('supervisor', 'engineering-change/apply', [...$apply, 'migrate_cards' => [$change['units'][0]['card']]], false);
        $this->act('supervisor', 'engineering-change/apply', [...$apply, 'migrate_cards' => [$change['units'][1]['card']]]);
        $this->assertSame(WorkOrder::STATUS_IN_PROGRESS, $this->order->fresh()->status);
        $this->assertSame($binding->batch_step_id, $binding->fresh()->batch_step_id);
        $this->assertNotSame($second->batch_id, $second->fresh()->batch_id);
        $firstCard = Execution::card($first);
        $secondCard = Execution::card($second);
        $this->assertSame($oldRelease, $firstCard->release_id);
        $this->assertSame($this->order->fresh()->execution_release_id, $secondCard->release_id);
        $this->assertDatabaseHas('execution_passes', ['card_id' => $secondCard->id, 'step_no' => 1, 'invalidated_at' => null]);
        $this->assertTrue(Execution::holds($firstCard)->where('kind', 'engineering_change')->exists());
        $this->act('supervisor', 'engineering-change/resolve', [...$fixed, 'card_id' => $firstCard->id, 'resolution' => 'retain', 'notes' => '保留已执行的原版第二工序']);
        $this->assertFalse(Execution::holds($firstCard)->exists());
    }

    public function test_engineering_change_to_final_inspection_requires_independent_quality_signoff(): void
    {
        $this->setupOrder(2);
        $this->fixture['users']['supervisor']->givePermissionTo('approve work order changes');
        $revision = $this->fixture['revisions']['B'];
        DB::table('execution_recipes')->where('product_revision_id', $revision->id)->update(['fqc_checks' => json_encode(['外观', '铭牌复核'])]);
        $fixed = ['order_id' => $this->order->id];
        $this->act('engineer', 'engineering-change/propose', [...$fixed, 'revision_id' => $revision->id, 'reason' => '修改终检条件']);
        $change = app(EngineeringChangeService::class)->workbench($this->order->fresh());
        $this->assertTrue($change['quality_required']);
        $fixed['change_id'] = $change['id'];
        $this->act('supervisor', 'engineering-change/approve', $fixed);
        $apply = [...$fixed, 'impact_token' => $change['impact_token'], 'confirm_units' => true];
        $this->act('supervisor', 'engineering-change/apply', $apply, false);
        $this->act('quality', 'engineering-change/quality', $fixed);
        $this->act('supervisor', 'engineering-change/apply', $apply);
        $this->assertSame($revision->id, $this->order->fresh()->product_revision_id);
        $this->assertSame(WorkOrder::STATUS_ACCEPTED, $this->order->fresh()->status);
    }

    public function test_cancelling_the_unlaunched_remainder_preserves_genealogy_and_approved_scrap_gets_one_new_unit(): void
    {
        $this->setupOrder(2);
        $receipt = $this->receive(2, 10.0, 'plan');
        $this->lot = $receipt->inspection->lot_number;
        $this->asRole('receiving')->post('/operator/receiving/'.$receipt->id.'/put-away', ['lot_code' => $this->lot, 'location_code' => 'CDU-R01'])->assertSessionHasNoErrors();
        $this->transfer(2, 'ISSUE-PLAN');
        $this->launch(1);
        $this->act('operator', 'bind', ['serial' => 'E-PSN-1', 'station_id' => $this->stations[0], 'lot' => $this->lot, 'quantity' => 1]);
        $unit = SerialUnit::where('psn', 'E-PSN-1')->sole();
        $fixed = ['order_id' => $this->order->id];
        $this->act('pmc', 'adjust-plan', [...$fixed, 'request_key' => 'too-low', 'new_target' => 0, 'reason' => '计划减少'], false);
        $cancel = [...$fixed, 'request_key' => 'cancel-unlaunched', 'cancel_remaining' => 1, 'reason' => '客户减量'];
        $this->act('pmc', 'adjust-plan', $cancel);
        $this->act('pmc', 'adjust-plan', $cancel);
        $this->assertDatabaseCount('execution_plan_adjustments', 1);
        $this->assertEquals(1, $this->order->fresh()->planned_qty);
        $this->assertSame(WorkOrder::STATUS_IN_PROGRESS, $this->order->fresh()->status);
        $this->assertEquals(1, $unit->batch->target_qty);
        $this->launch(2, false);

        $serial = [...$fixed, 'serial' => $unit->psn];
        $this->act('pmc', 'authorize-replacement', $serial, false);
        $this->assertSame(SerialUnit::STATUS_IN_PRODUCTION, $unit->fresh()->status);
        $proof = [...$serial, 'approval_reference' => 'QA-DECISION-42', 'approved_by_name' => '企业批准人',
            'approved_on' => today()->toDateString(), 'reason' => '登记企业终审凭据'];
        $this->act('quality', 'register-scrap', $proof);
        $this->act('quality', 'register-scrap', $proof);
        $this->assertSame(SerialUnit::STATUS_SCRAPPED, $unit->fresh()->status);
        $this->assertCount(1, $unit->components()->whereNull('unbound_at')->get());
        $this->launch(2, false);

        $this->act('pmc', 'authorize-replacement', $serial);
        $this->act('pmc', 'authorize-replacement', $serial);
        $this->launch(2);
        $this->launch(2);
        $this->launch(3, false);
        $new = SerialUnit::where('psn', 'E-PSN-2')->sole();
        $this->assertSame($this->order->id, $new->work_order_id);
        $this->assertDatabaseHas('execution_scrap_decisions', ['original_card_id' => Execution::card($unit)->id,
            'replacement_card_id' => Execution::card($new)->id, 'approval_reference' => 'QA-DECISION-42']);
        $this->assertDatabaseCount('execution_scrap_decisions', 1);
    }

    public function test_station_recovery_confirms_once_and_rejects_changed_intents(): void
    {
        $this->setupOrder(2);
        $received = $this->receive(2, 10, 'STATION-RECOVERY');
        $this->lot = $received->inspection->lot_number;
        $warehouse = $this->fixture['users']['receiving'];
        $actor = ($warehouse->tenant_id ?? 0).':'.$warehouse->id;
        $putawayKey = (string) Str::uuid();
        $putaway = '/operator/receiving/'.$received->id.'/put-away';
        $params = ['lot_code' => $this->lot, 'location_code' => 'CDU-R01'];
        $this->asRole('receiving')->postJson($putaway, $params, [
            'Idempotency-Key' => $putawayKey, 'X-MES-Actor' => $actor, 'Referer' => url('/operator/receiving'),
        ])->assertOk()->assertJsonPath('status', 'recorded')->assertJsonPath('redirect', '/operator/receiving');
        $this->postJson($putaway, $params, ['Idempotency-Key' => $putawayKey])->assertOk();
        $this->assertTrue($received->fresh()->stockDocument->isPosted());

        $key = (string) Str::uuid();
        $status = '/operator/execution/operations/'.$key;
        $url = '/operator/execution/dispatch-material';
        $headers = ['Idempotency-Key' => $key, 'X-MES-Actor' => $actor];
        $intent = ['order_id' => $this->order->id, 'lot' => $this->lot, 'quantity' => 1, 'reference' => 'FL-RECOVERY'];
        $this->getJson($status)->assertOk()->assertJsonPath('status', 'unknown');
        $this->postJson($url, [...$intent, 'quantity' => 3], $headers)->assertUnprocessable();
        $this->getJson($status)->assertOk()->assertJsonPath('status', 'unknown');

        // Treat the first HTTP reply as lost. The reconnect check and replay see the same receipt.
        $this->postJson($url, $intent, $headers)->assertOk()->assertJsonPath('status', 'recorded');
        $this->getJson($status)->assertOk()->assertJsonPath('status', 'recorded')->assertHeader('Cache-Control', 'no-store, private');
        $this->postJson($url, array_reverse($intent, true), $headers)->assertOk();
        $this->postJson($url, [...$intent, 'quantity' => 2], $headers)->assertConflict();
        $this->assertDatabaseCount('execution_transfers', 1);
        $this->assertEquals(1, MaterialLot::where('lot_number', $this->lot)->sole()->quantity_available);

        $transfer = DB::table('execution_transfers')->sole();
        $signKey = (string) Str::uuid();
        $sign = ['order_id' => $this->order->id, 'transfer_id' => $transfer->id, 'lot' => $this->lot, 'quantity' => 1];
        $this->asRole('operator')->getJson($status)->assertOk()->assertJsonPath('status', 'unknown');
        $this->getJson($status, ['X-MES-Actor' => $actor])->assertConflict();
        $this->postJson('/operator/execution/sign-material', $sign, ['Idempotency-Key' => $signKey])->assertOk();
        $before = DB::table('execution_transfers')->sole();
        $this->travel(1)->minute();
        $this->postJson('/operator/execution/sign-material', $sign, ['Idempotency-Key' => $signKey])->assertOk();
        $after = DB::table('execution_transfers')->sole();
        $this->assertSame($this->fixture['users']['operator']->id, $after->signed_by);
        $this->assertSame($before->signed_at, $after->signed_at);
        $this->assertDatabaseCount('station_operations', 3);
    }

    public function test_erp_failure_keeps_last_sources_and_does_not_block_locked_station_work(): void
    {
        $this->setupOrder(1);
        $release = $this->order->execution_release_id;
        $receipt = $this->receive(1, 10, 'ERP-OUTAGE');
        $this->lot = $receipt->inspection->lot_number;
        $this->asRole('receiving')->post('/operator/receiving/'.$receipt->id.'/put-away', [
            'lot_code' => $this->lot, 'location_code' => 'CDU-R01',
        ])->assertSessionHasNoErrors();
        $this->transfer(1, 'FL-ERP-OUTAGE');
        $before = DB::table('execution_erp_sync_states')->sole();

        Http::swap(new Factory);
        Http::fake(['erp.example.test/*' => Http::response(status: 503)]);
        $this->assertSame(1, Artisan::call('execution:sync-erp'));
        Http::assertSent(fn (ClientRequest $request) => $request->method() === 'GET');
        $after = DB::table('execution_erp_sync_states')->sole();
        $this->assertNotNull($after->failed_at);
        $this->assertSame($before->sha256, $after->sha256);
        $this->assertSame($before->purchase_at, $after->purchase_at);
        $this->asRole('receiving')->get('/operator/receiving')->assertInertia(fn ($page) => $page
            ->where('erpWarning.condition', 'unavailable'));
        $this->asRole('pmc')->get('/operator/execution?area=setup')->assertInertia(fn ($page) => $page
            ->where('erpWarning.condition', 'unavailable'));
        $this->launch(1);
        $this->assertSame($release, $this->order->fresh()->execution_release_id);

        $this->travelTo(Carbon::parse('2026-12-04T03:00:00Z'));
        $this->sync(SerialExecutionFixture::snapshot());
        $this->asRole('shipping')->get('/operator/execution?area=shipping')->assertInertia(fn ($page) => $page
            ->where('erpWarning.condition', 'stale'));
    }

    public function test_personal_workspace_and_legacy_unit_links_open_the_correct_role_and_traveler(): void
    {
        $this->setupOrder(2);
        $line = $this->fixture['line']->id;
        foreach (['receiving' => '/operator/receiving', 'pmc' => '/operator/execution?area=setup', 'shipping' => '/operator/execution?area=shipping'] as $role => $destination) {
            $this->app['session']->flush();
            $this->app['auth']->forgetGuards();
            $response = $this->post('/login', ['username' => $this->fixture['users'][$role]->username, 'password' => 'synthetic-test-password']);
            $response->assertRedirect();
            $this->assertStringContainsString($destination, $response->headers->get('Location'));
        }
        $panel = '/operator/work-order/'.$this->order->id.'/panel?line='.$line;
        $this->asRole('operator')->getJson($panel)->assertOk()->assertJsonPath('serial_work.can_launch', true)
            ->assertJsonPath('serial_work.remaining', 2)->assertJsonCount(1, 'serial_work.shortages')->assertJsonCount(0, 'steps');
        $this->asRole('tester')->getJson($panel)->assertOk()->assertJsonPath('serial_work.can_launch', false);
        $this->asRole('pmc')->get('/operator/execution?area=setup')->assertOk()
            ->assertInertia(fn ($page) => $page->where('operatorTabs.0.key', 'setup')->where('areaLabel', '生产计划'));
        $this->asRole('operator')->get('/operator/work-order/'.$this->order->id.'?line='.$line)
            ->assertRedirect(route('operator.work-order.traveler', $this->order->id));
        $receipt = $this->receive(2, 10, 'UI');
        $this->lot = $receipt->inspection->lot_number;
        $this->asRole('receiving')->post('/operator/receiving/'.$receipt->id.'/put-away', ['lot_code' => $this->lot, 'location_code' => 'CDU-R01'])->assertSessionHasNoErrors();
        $this->transfer(2, 'UI-ISSUE');
        $this->asRole('operator')->getJson($panel)->assertJsonCount(0, 'serial_work.shortages');
        $this->post('/operator/execution/launch', ['order_id' => $this->order->id, 'station_id' => $this->stations[0],
            'psn' => 'UI-001', 'return_traveler' => 1, 'traveler_node' => 'm-1', 'traveler_tab' => '工艺流程'])->assertSessionHasNoErrors();
        $unit = SerialUnit::findByIdentifier('UI-001');
        $url = route('operator.work-order.traveler', ['workOrder' => $this->order->id, 'unit' => $unit->id, 'tab' => '生产记录']);
        $this->get('/operator/execution?area=trace&serial=UI-001')->assertRedirect($url);
        $this->get($url)->assertOk()->assertInertia(fn ($page) => $page->component('production/WorkOrderTraveler')
            ->where('desk.launched', 1)->where('unit.psn', 'UI-001')->has('firstTask'));
        $this->getJson($panel)->assertOk()->assertJsonPath('serial_work.tasks.0.unit', $unit->id);
        $this->asRole('tester')->getJson($panel)->assertJsonCount(0, 'serial_work.tasks');
        $this->get('/operator/work-order/'.$this->order->id.'/traveler?unit=0')->assertNotFound();
        $this->fixture['users']['operator']->lines()->detach();
        $this->asRole('operator')->get('/operator/execution')->assertRedirect(route('operator.select-line'));
    }

    public function test_planning_desk_matches_released_routes_and_survives_a_supervisor_login(): void
    {
        $this->setupOrder(2);
        $planner = $this->fixture['users']['pmc'];
        $planner->syncRoles(['Supervisor']);
        $extra = Line::factory()->create(['tenant_id' => $planner->tenant_id, 'is_active' => true]);
        $lineId = $this->fixture['line']->id;
        $revA = $this->fixture['revisions']['A']->id;
        $revB = $this->fixture['revisions']['B']->id;
        $count = DB::table('execution_releases')->count();

        $this->asRole('pmc')->get('/operator/execution?area=setup')->assertInertia(fn ($page) => $page
            ->where('areaLabel', '生产计划')->has('productionDeskTabs', 1)
            ->where('planningOptions.0.id', $revA)->where('planningOptions.0.line_ids', [$lineId])
            ->where('planningOptions.1.id', $revB)->where('planningOptions.1.line_ids', [$lineId])
            ->where('lines', fn ($lines) => $lines->pluck('id')->contains($extra->id)));
        $this->assertSame($count, DB::table('execution_releases')->count());
        $this->getJson('/operator/execution/sales-lines?order_no=CDU-OTHER')
            ->assertOk()->assertJsonCount(1)->assertJsonPath('0.revision_id', $revA);
        $this->getJson('/operator/execution/sales-lines?order_no=CDU-SO')
            ->assertOk()->assertJsonCount(2)->assertJsonPath('1.revision_id', $revB);
        $this->get('/supervisor/work-orders/create')->assertRedirect('/operator/execution?area=setup');

        $this->app['session']->flush();
        $this->app['auth']->forgetGuards();
        $this->post('/login', ['username' => $planner->username, 'password' => self::TEST_PASSWORD])
            ->assertRedirect('/operator/execution?area=setup');
        $this->asRole('supervisor');
        $this->fixture['users']['supervisor']->syncRoles(['Supervisor']);
        $this->app['session']->flush();
        $this->app['auth']->forgetGuards();
        $this->post('/login', ['username' => $this->fixture['users']['supervisor']->username, 'password' => self::TEST_PASSWORD])
            ->assertRedirect('/supervisor/dashboard');
        $this->asRole('supervisor')->get('/supervisor/dashboard')->assertInertia(fn ($page) => $page
            ->where('productionDeskHome', null)->where('productionDeskTabs.0.action', '下达生产工单')
            ->where('productionDeskTabs.0.url', '/operator/execution?area=setup'));
    }

    public function test_quality_desk_uses_personal_authorization_and_preserves_an_intended_link(): void
    {
        $this->setupOrder(1);
        $actor = $this->fixture['users']['quality'];
        $actor->syncRoles(['Supervisor']);
        $this->app['session']->flush();
        $this->app['auth']->forgetGuards();
        $this->post('/login', ['username' => $actor->username, 'password' => self::TEST_PASSWORD])
            ->assertRedirect('/operator/execution?area=quality');

        $this->asRole('quality')->get('/operator/execution?area=quality')->assertInertia(fn ($page) => $page
            ->where('areaLabel', '质量与返工')->has('qualityQueue.ready', 0)
            ->has('productionDeskTabs', 2)->where('productionDeskTabs.1.area', 'quality'));
        $this->asRole('pmc')->get('/operator/execution?area=setup')->assertInertia(fn ($page) => $page
            ->where('qualityQueue', null)->has('productionDeskTabs', 0));
        $this->app['session']->flush();
        $this->app['auth']->forgetGuards();
        $this->withSession(['url.intended' => url('/supervisor/work-orders/E2E')])->post('/login',
            ['username' => $actor->username, 'password' => self::TEST_PASSWORD])
            ->assertRedirect('/supervisor/work-orders/E2E');
    }

    public function test_controlled_order_cannot_be_accepted_without_product_in_managed_only_site(): void
    {
        $order = WorkOrder::create(['order_no' => 'UNCONFIGURED', 'planned_qty' => 2, 'tenant_id' => $this->fixture['product']->tenant_id,
            'status' => WorkOrder::STATUS_PENDING, 'product_type_id' => null, 'product_revision_id' => null]);
        try {
            $order->update(['status' => WorkOrder::STATUS_ACCEPTED]);
            $this->fail('Missing configuration must block acceptance.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('product_type_id', $e->errors());
        }
        $this->assertSame(WorkOrder::STATUS_PENDING, $order->fresh()->status);
    }

    public function test_late_configuration_of_an_accepted_order_keeps_untouched_steps_and_locks_once(): void
    {
        $this->setupOrder();
        $revision = $this->fixture['revisions']['A'];
        $service = app(ReleaseService::class);
        $order = WorkOrder::factory()->create(['status' => WorkOrder::STATUS_PENDING,
            'product_type_id' => $revision->product_type_id, 'product_revision_id' => $revision->id,
            'line_id' => $this->fixture['line']->id, 'planned_qty' => 2, 'produced_qty' => 0,
            'process_snapshot' => $revision->processTemplate->toSnapshot()]);
        DB::table('work_orders')->where('id', $order->id)->update(['status' => WorkOrder::STATUS_ACCEPTED]);
        $batch = app(WorkOrderService::class)->createBatch($order->refresh(), 2);
        $stepIds = $batch->steps()->orderBy('id')->pluck('id')->all();
        $actor = $this->fixture['users']['pmc'];
        $step = $batch->steps()->orderBy('id')->firstOrFail();
        DB::table('batch_steps')->where('id', $step->id)->update(['started_at' => now()]);
        try {
            $service->reconcileAccepted($order, $actor, '补全历史草稿');
            $this->fail('A previously started route must not be relocked.');
        } catch (ValidationException $e) {
            $this->assertNull($order->fresh()->execution_release_id);
        }
        DB::table('batch_steps')->where('id', $step->id)->update(['started_at' => null]);
        $locked = $service->reconcileAccepted($order, $actor, '补全历史草稿');
        $this->assertNotNull($locked->execution_release_id);
        $again = $service->reconcileAccepted($order, $actor, '再次保存');
        $this->assertSame($locked->execution_release_id, $again->execution_release_id);
        $this->assertSame(1, DB::table('execution_releases')->where('work_order_id', $order->id)->count());
        $this->assertSame($stepIds, $batch->steps()->orderBy('id')->pluck('id')->all());
        $this->assertSame(0, $order->serialUnits()->count());
    }

    public function test_four_units_through_receiving_rework_individual_release_and_sales_shipment(): void
    {
        $this->setupOrder();
        $this->launch(1, false);
        $receipt = $this->receive(6, 10, '1');
        $this->lot = $receipt->inspection->lot_number;
        $this->asRole('receiving')->post("/operator/receiving/{$receipt->id}/put-away", ['lot_code' => $this->lot, 'location_code' => 'CDU-R01'])->assertSessionHasNoErrors();
        $this->transfer(4, 'ISSUE-1');
        for ($i = 1; $i <= 4; $i++) {
            $this->launch($i);
        }
        $this->launch(1);
        $this->launch(5, false);
        $this->assertDatabaseCount('execution_cards', 4);
        $psn = ['serial' => 'E-PSN-1'];
        $this->act('operator', 'finish', [...$psn, 'number' => 2, 'station_id' => $this->stations[1], 'checks' => []], false);
        $this->act('operator', 'bind', [...$psn, 'station_id' => $this->stations[0], 'lot' => 'UNREGISTERED', 'quantity' => 1], false);
        $wrong = MaterialLot::factory()->create(['lot_number' => 'WRONG-PART', 'material_id' => Material::where('code', 'CDU-WRONG')->value('id')]);
        $this->act('operator', 'bind', [...$psn, 'station_id' => $this->stations[0], 'lot' => $wrong->lot_number, 'quantity' => 1], false);
        for ($i = 1; $i <= 4; $i++) {
            $this->assemble($i);
            $this->leaveAutomatedTest($i);
        }
        $this->act('operator', 'finish', [...$psn, 'number' => 2, 'station_id' => $this->stations[1], 'checks' => []], false);
        $this->runTest(1, 'R1', 'fail')->assertCreated();
        $this->runTest(1, 'R1', 'fail')->assertOk()->assertJsonPath('status', 'duplicate');
        $this->assertSame('blocked', SerialUnit::findByIdentifier('E-PSN-1')->status);
        $this->assertSame('in_production', SerialUnit::findByIdentifier('E-PSN-2')->status);
        $this->act('receiving', 'store-product', [...$psn, 'bin' => 'CDU-F01'], false);
        $stock = app(StockDocumentService::class);
        $draft = $stock->createDraft(['type' => StockDocument::TYPE_PRODUCT_RECEIPT, 'warehouse_id' => Warehouse::where('code', 'CDU-FG')->value('id'),
            'work_order_id' => $this->order->id, 'lines' => [['product_type_id' => $this->order->product_type_id, 'quantity' => 4]]], $this->fixture['users']['receiving']);
        try {
            $stock->post($draft, $this->fixture['users']['receiving']);
            $this->fail('Unlinked aggregate finished-goods receipt passed');
        } catch (ValidationException) {
            $this->assertTrue($draft->fresh()->isDraft());
        }
        for ($i = 2; $i <= 4; $i++) {
            $this->runTest($i, 'FIRST-'.$i, 'pass')->assertCreated();
            $this->finishStore($i);
        }
        $this->assertDatabaseCount('execution_stock_units', 3);
        $this->act('quality', 'rework', [...$psn, 'number' => 1, 'test_step' => 2, 'reason' => '检查并更换水泵']);
        $this->act('operator', 'claim', $psn);
        $bound = SerialUnit::findByIdentifier('E-PSN-1')->components()->installed()->sole();
        $this->act('operator', 'remove', [...$psn, 'component_id' => $bound->id, 'station_id' => $this->stations[0], 'reason' => '气密不合格']);
        $this->act('operator', 'repair', [...$psn, 'reason' => '换件没有装齐'], false);
        $this->assertSame('claimed', DB::table('execution_reworks')->value('status'));
        $m = ['order_id' => $this->order->id, 'lot' => $this->lot, 'quantity' => 1, 'reference' => 'EX-1'];
        $this->act('receiving', 'dispatch-material', $m, false);
        $this->act('operator', 'extra', ['order_id' => $this->order->id, 'material_id' => $this->fixture['material']->id, 'quantity' => 1, 'reason' => '返工换件']);
        $approval = ['order_id' => $this->order->id, 'request_id' => DB::table('execution_extra_requests')->value('id')];
        $this->act('engineer', 'approve-extra', [...$approval, 'side' => 'engineering']);
        $this->act('receiving', 'dispatch-material', $m, false);
        $this->act('quality', 'approve-extra', [...$approval, 'side' => 'quality']);
        $this->transfer(1, 'EX-1');
        $this->act('operator', 'bind', [...$psn, 'station_id' => $this->stations[0], 'lot' => $this->lot, 'quantity' => 1]);
        $this->act('operator', 'repair', [...$psn, 'reason' => '已记录拆装与换件']);
        $this->assemble(1, false);
        $this->runTest(1, 'R2', 'pass')->assertCreated();
        $this->assertSame('closed', DB::table('execution_reworks')->value('status'));
        $this->finishStore(1);
        $this->assertSame('DONE', $this->order->fresh()->status);
        $this->assertDatabaseCount('execution_stock_units', 4);
        $this->asRole('operator');
        $pallet = Pallet::create(['work_order_id' => $this->order->id, 'batch_id' => $this->order->batches()->firstOrFail()->id, 'status' => 'open', 'qty' => 0]);
        for ($i = 1; $i <= 4; $i++) {
            $this->postJson('/packaging/scan-unit', ['psn' => 'E-SN-'.$i, 'pallet_id' => $pallet->id])->assertOk();
        }
        $this->postJson('/packaging/pallets/'.$pallet->id.'/close')->assertOk();
        $parts = array_map(fn ($i) => ['line' => '10', 'serial' => 'E-SN-'.$i], range(1, 4));
        $packRead = '/operator/execution/dispatch-scan?barcode='.$pallet->pallet_no;
        $shipper = $this->fixture['users']['shipping'];
        $shipper->lines()->detach();
        $this->asRole('shipping')->getJson($packRead)->assertUnprocessable()->assertJsonValidationErrors('execution');
        $shipper->lines()->attach($this->fixture['line']->id);
        $this->asRole('shipping')->getJson($packRead)->assertOk()->assertJsonCount(4, 'rows')
            ->assertJsonPath('rows.0.choices.0.order_no', 'CDU-SO')
            ->assertJsonPath('rows.0.choices.0.remaining_qty', fn ($quantity) => (int) $quantity === 100);
        $this->act('shipping', 'shipment', ['sales_order' => 'CDU-SO', 'shipment_no' => 'INCOMPLETE', 'rows' => [$parts[0]]], false);
        $this->assertDatabaseMissing('shipments', ['shipment_no' => 'INCOMPLETE']);
        $this->act('shipping', 'shipment', ['sales_order' => 'CDU-OTHER', 'shipment_no' => 'WRONG', 'rows' => $parts], false);
        $this->assertDispatchLockOrder(fn () => $this->act('shipping', 'shipment', [
            'sales_order' => 'CDU-SO', 'shipment_no' => 'LOAD', 'rows' => array_reverse($parts),
        ]));
        $ship = Shipment::where('shipment_no', 'LOAD')->sole();
        $dock = '/logistics/loading/'.$ship->id;
        $this->postJson($dock.'/scan', ['code' => $pallet->pallet_no])->assertOk()->assertJsonPath('data.scan.result', 'loaded');
        $this->postJson($dock.'/scan', ['code' => $pallet->pallet_no])->assertOk()->assertJsonPath('data.scan.result', 'duplicate');
        $this->assertDispatchLockOrder(fn () => $this->postJson($dock.'/confirm')->assertOk());
        $this->assertSame('confirmed', $ship->fresh()->getRawOriginal('status'));
        $this->assertSame(4, SerialUnit::where('work_order_id', $this->order->id)->where('status', 'shipped')->count());
        $this->assertSame(4, DB::table('execution_dispatch_units')->whereNotNull('issue_document_id')->count());
    }

    private function assertDispatchLockOrder(callable $operation): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            $operation();

            return;
        }

        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $operation();
            $tables = [];
            foreach (DB::getQueryLog() as $entry) {
                if (preg_match('/from "(work_orders|execution_sales_lines|pallets|serial_units)" .*for (?:no key )?update/i', $entry['query'], $match)) {
                    $tables[$match[1]] ??= $entry['query'];
                }
            }
            $this->assertSame(['work_orders', 'execution_sales_lines', 'pallets', 'serial_units'], array_keys($tables));
            foreach ($tables as $sql) {
                $this->assertStringContainsString('order by "id" asc', $sql);
            }
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
    }

    public function test_qualified_workers_bom_revision_native_entrypoints_and_unstarted_change_boundary(): void
    {
        $this->setupOrder(4);
        $r = $this->receive(4, 10, '1');
        $this->lot = $r->inspection->lot_number;
        $this->asRole('receiving')->post("/operator/receiving/{$r->id}/put-away", ['lot_code' => $this->lot, 'location_code' => 'CDU-R01'])->assertSessionHasNoErrors();
        $this->transfer(2, 'A-ISSUE');
        $operator = $this->fixture['users']['operator'];
        $release = DB::table('execution_releases')->where('id', $this->order->execution_release_id);
        $plan = Execution::plan($this->order->execution_release_id);
        $craft = DB::table('execution_crafts')->insertGetId([
            'tenant_key' => 0, 'name' => '上线装配', 'created_by' => $this->fixture['users']['supervisor']->id, 'created_at' => now(),
        ]);
        $plan['steps'][0]['craft_id'] = $craft;
        $release->update(['plan' => Execution::json($plan)]);
        $this->launch(1, false);
        DB::table('execution_user_crafts')->insert([
            'user_id' => $operator->id, 'craft_id' => $craft, 'assigned_by' => $this->fixture['users']['supervisor']->id,
        ]);
        $this->launch(1);
        $unit = SerialUnit::findByIdentifier('E-PSN-1');
        $last = $unit->batch->steps()->where('step_number', 2)->sole();
        $this->asRole('operator')->postJson("/api/v1/serial-units/{$unit->id}/steps", ['batch_step_id' => $last->id, 'workstation_id' => $this->stations[1]])->assertUnprocessable();
        $this->asRole('operator')->postJson("/api/v1/batch-steps/{$last->id}/start")->assertUnprocessable();
        $wrong = MaterialLot::factory()->create(['material_id' => $this->fixture['material']->id, 'lot_number' => 'WRONG-REV', 'status' => 'released', 'extra_data' => ['revision' => 'B']]);
        $this->act('operator', 'bind', ['serial' => 'E-PSN-1', 'station_id' => $this->stations[0], 'lot' => $wrong->lot_number, 'quantity' => 1], false);
        $this->act('engineer', 'change-revision', ['order_id' => $this->order->id, 'revision_id' => $this->fixture['revisions']['B']->id, 'reason' => '未上线范围换用 B 版']);
        $this->assertSame('B', $this->order->fresh()->productRevision->revision_code);
        $this->assertSame('B', $this->order->fresh()->process_snapshot['bom'][0]['material_revision']);
        $this->assertSame('batch', $this->order->fresh()->process_snapshot['bom'][0]['capture_mode']);
        $old = DB::table('execution_cards')->where('serial_unit_id', $unit->id)->sole()->release_id;
        $this->assertSame('A', Execution::plan($old)['revision']);
        $this->assertEquals(1, $unit->batch->fresh()->target_qty);
        $this->launch(2, false);
        $this->act('receiving', 'return-material', ['order_id' => $this->order->id, 'transfer_id' => DB::table('execution_transfers')->value('id'),
            'lot' => $this->lot, 'quantity' => 1, 'reference' => 'RETURN-1', 'reason' => '退未使用余料']);
        $this->act('receiving', 'return-material', ['order_id' => $this->order->id, 'transfer_id' => DB::table('execution_transfers')->value('id'),
            'lot' => $this->lot, 'quantity' => 5, 'reference' => 'RETURN-EXCESS', 'reason' => '测试'], false);
    }

    public function test_sampling_photo_is_pinned_and_only_sorted_good_pieces_enter_stock(): void
    {
        Storage::fake('local');
        $plan = InspectionPlan::where('material_id', $this->fixture['material']->id)->sole();
        $rule = ['plan_id' => $plan->id, 'revision' => 'A', 'sip_ref' => 'SIP-TEST-1', 'aql' => '企业样例', 'photo' => true, 'bands' => [
            ['min' => 1, 'max' => 4, 'size' => 1, 'accept' => 0, 'reject' => 1], ['min' => 5, 'max' => 100, 'size' => 3, 'accept' => 0, 'reject' => 1]]];
        $this->asRole('quality')->post('/operator/execution/sampling-rule', $rule)->assertSessionHasNoErrors();
        $line = PurchaseOrderLine::where('order_no', 'CDU-PO')->sole();
        $this->asRole('receiving')->post('/operator/receiving', ['purchase_line_id' => $line->id, 'order_no' => 'CDU-PO', 'material_code' => 'CDU-PUMP',
            'supplier_code' => 'CDU-SUP', 'delivery_no' => 'SIP-D', 'delivery_line_no' => '1', 'received_qty' => 8, 'material_revision' => 'A'])->assertSessionHasNoErrors();
        $receipt = PurchaseReceipt::sole();
        $inspection = $receipt->inspection;
        $base = '/operator/inspections/'.$inspection->id;
        $this->patch($base.'/results/'.$inspection->results->sole()->id, ['value_numeric' => 10])->assertSessionHasNoErrors();
        $this->post($base.'/complete')->assertSessionHasErrors();
        $this->post($base.'/sampling', ['sampled_qty' => 3, 'defective_qty' => 1, 'defect_category' => '外观'])->assertSessionHasErrors();
        $photo = UploadedFile::fake()->image('sample.jpg');
        $this->post($base.'/sampling', ['sampled_qty' => 3, 'defective_qty' => 1, 'defect_category' => '外观', 'photo' => $photo])->assertSessionHasNoErrors();
        $this->post($base.'/complete')->assertSessionHasNoErrors();
        $this->assertSame('fail', $inspection->fresh()->status);
        $this->get($base.'/sampling/photo')->assertOk();
        $this->act('quality', 'resolution', ['receipt_id' => $receipt->id, 'quantity' => 7, 'deviation' => false, 'reason' => '逐件分拣后 7 件合格']);
        $this->asRole('receiving')->post("/operator/receiving/{$receipt->id}/put-away", ['lot_code' => $receipt->fresh()->putAwayLotNumber(), 'location_code' => 'CDU-R01'])->assertSessionHasNoErrors();
        foreach (['-P', '-H'] as $suffix) {
            $this->get('/operator/receiving?lot_code='.$inspection->lot_number.$suffix)
                ->assertInertia(fn ($page) => $page->has('receipts', 1)->where('receipts.0.id', $receipt->id));
        }
        $this->assertEquals(7, $this->fixture['material']->fresh()->stock_quantity);
        $this->assertEquals(1, MaterialLot::where('status', 'quarantine')->sole()->quantity_received);
    }

    public function test_component_serials_are_linked_to_inbound_lot_and_cannot_be_used_twice(): void
    {
        $this->fixture['material']->update(['tracking_type' => 'serial']);
        $this->setupOrder(2);
        $r = $this->receive(2, 10, '1');
        $this->lot = $r->inspection->lot_number;
        $put = ['lot_code' => $this->lot, 'location_code' => 'CDU-R01'];
        $this->asRole('receiving')->post("/operator/receiving/{$r->id}/put-away", $put)->assertSessionHasErrors();
        $this->post("/operator/receiving/{$r->id}/put-away", [...$put, 'serials' => ['PART-A', 'PART-B']])->assertSessionHasNoErrors();
        $this->transfer(2, 'SERIAL-ISSUE');
        $this->launch(1);
        $this->launch(2);
        $bind = ['serial' => 'E-PSN-1', 'station_id' => $this->stations[0], 'quantity' => 1];
        $this->act('operator', 'bind', [...$bind, 'lot' => $this->lot], false);
        $this->act('operator', 'bind', [...$bind, 'lot' => 'PART-A']);
        $this->act('operator', 'bind', [...$bind, 'serial' => 'E-PSN-2', 'lot' => 'PART-A'], false);
        $link = SerialUnit::findByIdentifier('E-PSN-1')->components()->sole();
        $this->assertSame($r->inspection->id, $link->materialLot->inspection_id);
        $this->assertSame('PART-A', $link->identifier);
        $this->assertSame('serial', $link->captured_tracking_type);
    }

    public function test_batch_hold_and_quality_supplement_need_independent_clearance_and_evidence(): void
    {
        $this->travelTo(now()->startOfSecond());
        Storage::fake('local');
        $this->setupOrder(2);
        $r = $this->receive(2, 10, '1');
        $this->lot = $r->inspection->lot_number;
        $this->asRole('receiving')->post("/operator/receiving/{$r->id}/put-away", ['lot_code' => $this->lot, 'location_code' => 'CDU-R01'])->assertSessionHasNoErrors();
        $this->transfer(2, 'ISSUE');
        $this->launch(1);
        $this->launch(2);
        $this->asRole('quality')->get('/operator/execution?area=quality')->assertInertia(fn ($page) => $page
            ->has('qualityQueue.ready', 1)->where('qualityQueue.ready.0.order_no', $this->order->order_no)
            ->where('qualityQueue.ready.0.reason', fn ($reason) => str_contains($reason, '登记必检 IPQC')));
        $this->act('quality', 'ipqc', ['serial' => 'E-PSN-1', 'number' => 1, 'passed' => false, 'scope' => 'batch', 'reason' => '影响范围待核对']);
        $this->act('operator', 'bind', ['serial' => 'E-PSN-2', 'station_id' => $this->stations[0], 'lot' => $this->lot, 'quantity' => 1], false);
        $hold = ['serial' => 'E-PSN-1', 'hold_id' => DB::table('execution_holds')->value('id'), 'reason' => '已全批复核'];
        $this->act('quality', 'clear-hold', $hold, false)->assertSessionHasErrors('quality_challenge');
        $actor = $this->fixture['users']['quality'];
        $pin = '742019';
        $actor->update(['pin' => Hash::make($pin)]);
        $challenge = $this->postJson('/operator/execution/clear-hold/signature', $hold)->assertOk()
            ->assertJsonPath('methods.0', 'pin')->json('challenge');
        $sessionId = session()->getId();
        $signed = [...$hold, 'quality_challenge' => $challenge, 'quality_method' => 'pin', 'quality_credential' => $pin];
        $this->withCookie(config('session.cookie'), Str::random(40))->post('/operator/execution/clear-hold', $signed)
            ->assertSessionHasErrors('quality_challenge');
        $this->withCookie(config('session.cookie'), $sessionId);
        $this->post('/operator/execution/clear-hold', [...$signed, 'quality_credential' => '111111'])->assertSessionHasErrors('quality_credential');
        $this->assertNull(session()->getOldInput('quality_credential'));
        $this->assertNull(session()->getOldInput('quality_challenge'));
        $this->post('/operator/execution/clear-hold', [...$signed, 'reason' => '复核内容发生变化'])->assertSessionHasErrors('quality_challenge');
        $this->post('/operator/execution/clear-hold', [...$signed, 'serial' => 'E-PSN-2'])->assertSessionHasErrors('quality_challenge');
        $this->assertNull(DB::table('execution_holds')->value('cleared_at'));
        $this->post('/operator/execution/clear-hold', $signed)->assertSessionHasNoErrors();
        $this->post('/operator/execution/clear-hold', $signed)->assertSessionHasNoErrors();
        $receipt = DB::table('execution_signatures')->sole();
        $this->assertSame($actor->id, $receipt->user_id);
        $this->assertSame('pin', $receipt->method);
        $this->assertArrayNotHasKey('quality_credential', (array) $receipt);
        $history = SerialUnit::findByIdentifier('E-PSN-1')->history()->where('parameters->event', 'ipqc_hold_cleared')->sole();
        $this->assertSame($receipt->id, $history->parameters['signature_id']);
        $this->assemble(1);
        $data = ['serial' => 'E-PSN-1', 'station_id' => $this->stations[1], 'run_id' => 'SUP-1', 'verdict' => 'pass', 'ended_at' => now()->toIso8601String(), 'reason' => '设备离线，核对原记录'];
        $this->act('quality', 'supplement', $data, false);
        $this->act('quality', 'supplement', [...$data, 'original' => UploadedFile::fake()->createWithContent('raw.txt', 'SYNTHETIC PRESSURE PASS')]);
        $stored = DB::table('execution_tests')->sole();
        $this->assertSame('manual', $stored->source);
        $this->assertSame(hash('sha256', 'SYNTHETIC PRESSURE PASS'), $stored->evidence_sha256);
        $this->asRole('quality')->get('/operator/execution/evidence/'.$stored->id)->assertOk();
        $this->asRole('operator')->get('/operator/execution/evidence/'.$stored->id)->assertForbidden();
        $this->finishStore(1);
    }

    private function setupReportTasks(string $mode, int $reports = 1): SerialUnit
    {
        $this->travelTo(now()->startOfSecond());
        $rules = SerialExecutionFixture::rules();
        $rules[1]['test_report'] = ['mode' => $mode, 'min_reports' => $reports,
            'measurements' => [['id' => '压力', 'unit' => 'MPa', 'min' => 1, 'max' => 1.5]]];
        $this->setupOrder(2, $rules);
        $receipt = $this->receive(2, 10, 'REPORTS');
        $this->lot = $receipt->inspection->lot_number;
        $this->asRole('receiving')->post('/operator/receiving/'.$receipt->id.'/put-away', ['lot_code' => $this->lot, 'location_code' => 'CDU-R01']);
        $this->transfer(2, 'REPORTS');
        $this->launch(1);
        $this->launch(2);
        foreach ([1, 2] as $i) {
            $this->assemble($i);
            $this->leaveAutomatedTest($i);
            $this->act('operator', 'label', ['serial' => 'E-PSN-'.$i, 'sn' => 'REPORT-SN-'.$i, 'station_id' => $this->stations[1]]);
        }

        return SerialUnit::findByIdentifier('REPORT-SN-1');
    }

    private function openReportTask(SerialUnit $unit): string
    {
        $this->asRole('tester')->post('/operator/execution/test-reports/tasks', [
            'sn' => $unit->serial_no, 'unit_id' => $unit->id, 'number' => 2, 'station_id' => $this->stations[1],
        ])->assertRedirect()->assertSessionHasNoErrors();

        return DB::table('execution_test_tasks as t')->join('execution_cards as c', 'c.id', '=', 't.card_id')
            ->where('c.serial_unit_id', $unit->id)->where('t.active_slot', 1)->value('t.id');
    }

    private function instrumentReport(string $run, float $value = 1.1): array
    {
        return ['run_id' => $run, 'station' => 'CDU-S2', 'verdict' => 'pass', 'ended_at' => now()->utc()->toIso8601String(),
            'steps' => [['id' => 'press', 'measurements' => [['name' => '压力', 'value' => $value, 'unit' => 'MPa']]]]];
    }

    public function test_unidentified_report_requires_exact_run_link_and_multiple_reports_gate_finish(): void
    {
        $unit = $this->setupReportTasks('device', 2);
        $task = $this->openReportTask($unit);
        $other = SerialUnit::findByIdentifier('REPORT-SN-2');
        $this->asRole('tester')->post('/operator/execution/test-reports/tasks', [
            'sn' => $other->serial_no, 'unit_id' => $unit->id, 'number' => 2, 'station_id' => $this->stations[1],
        ])->assertSessionHasErrors('execution');
        $otherTask = $this->openReportTask($other);
        $first = $this->instrumentReport('RUN-1');
        $this->asRole('tester')->postJson('/api/v1/test-reports', $first)->assertAccepted()->assertJsonPath('status', 'pending');
        $report = DB::table('execution_test_reports')->sole();
        $this->assertNull($report->task_id);
        $this->assertDatabaseCount('execution_tests', 0);
        $this->asRole('tester')->get('/operator/execution/test-reports/'.$report->id.'/original')->assertOk()
            ->assertContent(json_encode($first, JSON_THROW_ON_ERROR));
        $this->postJson('/api/v1/test-reports', $first)->assertOk()->assertJsonPath('status', 'duplicate');
        $this->postJson('/api/v1/test-reports', $this->instrumentReport('RUN-1', 1.2))->assertUnprocessable();
        $this->asRole('tester')->post('/operator/execution/test-reports/tasks/'.$task.'/match', ['run_key' => 'RUN-1'])->assertSessionHasErrors('confirmed');
        $this->post('/operator/execution/test-reports/tasks/'.$task.'/match', ['run_key' => 'RUN-1', 'confirmed' => true])->assertSessionHasNoErrors();
        $this->post('/operator/execution/test-reports/tasks/'.$otherTask.'/match', ['run_key' => 'RUN-1', 'confirmed' => true])
            ->assertSessionHasErrors('execution');
        $this->assertDatabaseHas('execution_test_reports', ['id' => $report->id, 'task_id' => $task,
            'attached_by' => $this->fixture['users']['tester']->id, 'status' => 'recorded']);
        $finish = ['serial' => $unit->serial_no, 'number' => 2, 'station_id' => $this->stations[1], 'checks' => []];
        $this->act('operator', 'finish', $finish, false);
        $this->asRole('tester')->postJson('/api/v1/test-reports', [...$this->instrumentReport('RUN-2'), 'task_id' => $task])
            ->assertCreated()->assertJsonPath('status', 'recorded');
        $this->act('operator', 'finish', $finish);
        $this->asRole('tester')->postJson('/api/v1/test-reports', [...$this->instrumentReport('RUN-LATE'), 'task_id' => $task])
            ->assertAccepted()->assertJsonPath('status', 'pending');
        $this->assertDatabaseCount('execution_tests', 2);
        $this->asRole('tester')->post('/operator/execution/test-reports/tasks/'.$task.'/match', ['run_key' => 'RUN-LATE', 'confirmed' => true])
            ->assertSessionHasErrors('execution');
        $this->post('/operator/execution/test-reports/upload', ['station_id' => $this->stations[1],
            'original' => UploadedFile::fake()->createWithContent('unreadable.txt', 'Original unparsed bytes')])
            ->assertSessionHasNoErrors();
        $this->assertDatabaseHas('execution_test_reports', ['sha256' => hash('sha256', 'Original unparsed bytes'),
            'status' => 'pending', 'run_key' => null, 'intake' => 'upload']);
        $this->asRole('tester')->postJson('/api/v1/test-reports', [...$this->instrumentReport('RUN-EXACT-SN'), 'serial_no' => $other->serial_no])
            ->assertCreated()->assertJsonPath('data.status', 'recorded');
        $this->assertDatabaseHas('execution_test_reports', ['run_key' => 'RUN-EXACT-SN', 'task_id' => $otherTask, 'intake' => 'api']);
    }

    public function test_final_inspector_and_original_tester_can_download_linked_reports_without_station_qualification(): void
    {
        $unit = $this->setupReportTasks('device');
        $task = $this->openReportTask($unit);
        $original = [...$this->instrumentReport('LINKED-HISTORY'), 'task_id' => $task];
        $this->asRole('tester')->postJson('/api/v1/test-reports', $original)->assertCreated()
            ->assertJsonPath('status', 'recorded');
        $this->postJson('/api/v1/test-reports', $this->instrumentReport('PENDING-HISTORY'))->assertAccepted()
            ->assertJsonPath('status', 'pending');
        $linked = DB::table('execution_test_reports')->where('task_id', $task)->sole();
        $pending = DB::table('execution_test_reports')->whereNull('task_id')->sole();
        $linkedUrl = "/api/mes/v1/orders/testing/reports/$linked->id/original";
        $pendingUrl = "/api/mes/v1/orders/testing/reports/$pending->id/original";
        $traveler = "/api/mes/v1/orders/{$this->order->id}/traveler?unit_id=$unit->id&step=2";
        $bytes = json_encode($original, JSON_THROW_ON_ERROR);

        $fqc = $this->fixture['users']['fqc'];
        DB::table('execution_qualifications')->where(['user_id' => $fqc->id, 'workstation_id' => $this->stations[1]])->delete();
        $this->asRole('fqc')->getJson($traveler)->assertOk()
            ->assertJsonPath('data.test_reports.0.reports.0.id', $linked->id)
            ->assertJsonPath('data.test_reports.0.reports.0.can_download_original', true);
        $this->get($linkedUrl)->assertOk()->assertContent($bytes);
        $this->getJson($pendingUrl)->assertForbidden();

        $tester = $this->fixture['users']['tester'];
        DB::table('execution_qualifications')->where(['user_id' => $tester->id, 'workstation_id' => $this->stations[1]])->delete();
        $this->asRole('tester')->getJson($traveler)->assertOk()
            ->assertJsonPath('data.test_reports.0.reports.1.id', $linked->id)
            ->assertJsonPath('data.test_reports.0.reports.1.can_download_original', true);
        $this->get($linkedUrl)->assertOk()->assertContent($bytes);
        $this->get($pendingUrl)->assertOk()->assertSee('PENDING-HISTORY');
        $tester->lines()->detach($this->fixture['line']->id);
        $this->asRole('tester')->getJson($linkedUrl)->assertNotFound();
        $this->getJson($pendingUrl)->assertForbidden();

        $this->fixture['stations'][1]->delete();
        $this->asRole('fqc')->getJson($traveler)->assertOk()
            ->assertJsonPath('data.test_reports.0.reports.0.can_download_original', true);
        $this->get($linkedUrl)->assertOk()->assertContent($bytes);
        $this->getJson($pendingUrl)->assertForbidden();

        $otherLine = Line::factory()->create(['tenant_id' => $fqc->tenant_id]);
        $fqc->lines()->sync([$otherLine->id]);
        $this->asRole('fqc')->getJson($linkedUrl)->assertNotFound();
    }

    public function test_capability_station_allows_unlinked_reports_only_on_permanent_lines(): void
    {
        $this->travelTo(now()->setTime(10, 0));
        $unit = $this->setupReportTasks('device');
        $tester = $this->fixture['users']['tester'];
        $tester->givePermissionTo(Execution::OPERATE);
        $bench = Workstation::findOrFail($this->stations[1]);
        $primary = WorkstationType::factory()->create();
        $additional = WorkstationType::factory()->create();
        $bench->update(['workstation_type_id' => $primary->id]);
        $bench->executionCapabilities()->attach($additional->id);
        $card = Execution::card($unit);
        $plan = Execution::plan($card->release_id);
        $plan['steps'][1]['capability_id'] = $additional->id;
        DB::table('execution_releases')->where('id', $card->release_id)->update(['plan' => json_encode($plan, JSON_THROW_ON_ERROR)]);
        DB::table('execution_qualifications')->where(['user_id' => $tester->id, 'workstation_id' => $bench->id])->delete();

        $this->asRole('tester')->postJson('/api/v1/test-reports', $this->instrumentReport('UNLINKED-CAPABILITY'))
            ->assertAccepted()->assertJsonPath('status', 'pending');
        $report = DB::table('execution_test_reports')->sole();
        $download = '/operator/execution/test-reports/'.$report->id.'/original';
        $this->asRole('tester')->get($download)->assertOk()->assertSee('UNLINKED-CAPABILITY');
        $this->openReportTask($unit);

        $otherLine = Line::factory()->create(['tenant_id' => $tester->tenant_id]);
        $tester->lines()->sync([$otherLine->id]);
        Shift::create([
            'line_id' => $bench->line_id, 'name' => '临时支援班次', 'start_time' => '06:00', 'end_time' => '18:00',
            'days_of_week' => range(1, 7), 'is_active' => true,
        ]);
        $support = app(ShiftSupport::class);
        $support->grant($this->fixture['users']['supervisor'], $bench->line_id, $tester->id, '测试班次临时支援');
        $this->assertTrue($support->allows($tester, $bench->line_id));
        $this->assertFalse($support->permanent($tester, $bench->line_id));
        $this->asRole('tester')->getJson($download)->assertForbidden();
        $this->asRole('tester')->postJson('/api/v1/test-reports', $this->instrumentReport('UNLINKED-OTHER-LINE'))->assertUnprocessable();
        $this->asRole('tester')->postJson('/operator/execution/test-reports/upload', [
            'station_id' => $bench->id, 'original' => UploadedFile::fake()->createWithContent('other.txt', 'Other line'),
        ])->assertUnprocessable()->assertJsonValidationErrors('execution');
        $this->assertDatabaseCount('execution_test_reports', 1);

        $this->expectException(ModelNotFoundException::class);
        $step = $plan['steps'][1];
        unset($step['capability_id'], $step['stations'], $step['craft_id']);
        app(StationAssignments::class)->qualify($this->order, $step, $bench->id, $tester);
    }

    public function test_test_measurement_conflict_blocks_production_and_keeps_the_instrument_verdict(): void
    {
        $unit = $this->setupReportTasks('device');
        $task = $this->openReportTask($unit);
        $incoming = [...$this->instrumentReport('RUN-CONFLICT', 0.5), 'task_id' => $task];
        $this->asRole('tester')->postJson('/api/v1/test-runs', $incoming)->assertAccepted()->assertJsonPath('status', 'review');
        $report = DB::table('execution_test_reports')->sole();
        $this->assertDatabaseCount('execution_tests', 0);
        $this->asRole('tester')->post('/operator/execution/test-reports/'.$report->id.'/review', ['reason' => '复核原件'])->assertForbidden();
        $this->asRole('quality')->get('/operator/work-order/'.$this->order->id.'/traveler?unit='.$unit->id)->assertOk()
            ->assertInertia(fn ($page) => $page->where('testReports.reports.0.status', 'review')->where('testReports.satisfied', false));
        $this->post('/operator/execution/test-reports/'.$report->id.'/review', ['reason' => '压差超限，要求复测'])->assertSessionHasNoErrors();
        $test = DB::table('execution_tests')->sole();
        $this->assertSame('fail', $test->verdict);
        $this->assertSame('pass', $unit->history()->findOrFail($test->history_id)->result);
        $this->assertSame($report->sha256, $test->evidence_sha256);
        $this->assertDatabaseHas('execution_test_reports', ['id' => $report->id, 'reviewed_by' => $this->fixture['users']['quality']->id]);
        $this->assertSame(SerialUnit::STATUS_BLOCKED, $unit->fresh()->status);
    }

    public function test_only_quality_approved_manual_mode_accepts_operator_measurements_and_original_evidence(): void
    {
        $unit = $this->setupReportTasks('manual');
        $task = $this->openReportTask($unit);
        $this->asRole('tester')->postJson('/api/v1/test-reports', [...$this->instrumentReport('AUTO-WRONG'), 'task_id' => $task])
            ->assertAccepted()->assertJsonPath('status', 'pending');
        $manual = ['run_key' => 'MANUAL-1', 'verdict' => 'pass', 'ended_at' => now()->toIso8601String(), 'reason' => '原始读数',
            'measurements' => ['1.2']];
        $url = '/operator/execution/test-reports/tasks/'.$task.'/manual';
        $this->asRole('tester')->post($url, $manual)->assertSessionHasErrors('original');
        $this->asRole('operator')->post($url, [
            ...$manual, 'original' => UploadedFile::fake()->createWithContent('original.txt', 'observed 1.2 MPa'),
        ])->assertForbidden();
        $this->asRole('tester')->post($url, [
            ...$manual, 'original' => UploadedFile::fake()->createWithContent('original.txt', 'observed 1.2 MPa'),
        ])->assertSessionHasNoErrors();
        $test = DB::table('execution_tests')->sole();
        $this->assertSame('manual', $test->source);
        $this->assertSame(hash('sha256', 'observed 1.2 MPa'), $test->evidence_sha256);
        $this->act('operator', 'finish', ['serial' => $unit->serial_no, 'number' => 2, 'station_id' => $this->stations[1], 'checks' => []]);
    }

    public function test_controlled_manual_unit_hold_uses_the_same_signer_for_web_and_api(): void
    {
        $this->setupOrder(1);
        $receipt = $this->receive(1, 10, '1');
        $this->lot = $receipt->inspection->lot_number;
        $this->asRole('receiving')->post("/operator/receiving/{$receipt->id}/put-away", ['lot_code' => $this->lot, 'location_code' => 'CDU-R01'])->assertSessionHasNoErrors();
        $this->transfer(1, 'ISSUE');
        $this->launch(1);
        $unit = SerialUnit::findByIdentifier('E-PSN-1');
        $reason = ScrapReason::factory()->create(['is_active' => true]);
        $supervisor = $this->fixture['users']['supervisor'];
        $supervisor->assignRole('Supervisor');
        $line = '?line='.$this->fixture['line']->id;
        $web = '/operator/unit-labels/'.$unit->id;
        $api = '/api/v1/serial-units/'.$unit->id;
        $review = ['note' => '已复核本台外观'];
        $this->asRole('operator')->postJson($web.'/block'.$line, ['scrap_reason_id' => $reason->id])
            ->assertOk()->assertJsonPath('unit.requires_release_signature', true);
        $this->getJson('/operator/unit-labels/units'.$line.'&work_order_id='.$this->order->id)
            ->assertOk()->assertJsonPath('units.0.requires_release_signature', true);
        $this->postJson($web.'/unblock/signature'.$line, $review)->assertForbidden();
        $this->asRole('supervisor')->postJson($web.'/unblock'.$line, $review)->assertUnprocessable()->assertJsonValidationErrors('quality_challenge');
        $challenge = $this->postJson($web.'/unblock/signature'.$line, $review)->assertOk()->json('challenge');
        $this->withCredentials()->withCookie(config('session.cookie'), session()->getId());
        $signed = [...$review, 'quality_challenge' => $challenge, 'quality_method' => 'password', 'quality_credential' => self::TEST_PASSWORD];
        $this->postJson($web.'/unblock', $signed)->assertOk()->assertJsonPath('unit.hold', null);
        $this->postJson($web.'/unblock', $signed)->assertOk();
        $this->assertDatabaseCount('execution_signatures', 1);

        $this->postJson($web.'/block', ['scrap_reason_id' => $reason->id])->assertOk();
        $this->postJson($web.'/unblock', $signed)
            ->assertUnprocessable()->assertJsonValidationErrors('quality_challenge');
        $token = $supervisor->createToken('fixture-supervisor')->plainTextToken;
        $postApi = function (string $path, array $data) use ($token) {
            $this->app['auth']->forgetGuards();
            $this->app['auth']->shouldUse('web');

            return $this->postJson($path, $data, ['Authorization' => 'Bearer '.$token]);
        };
        $postApi($api.'/unblock', $review)->assertUnprocessable()->assertJsonValidationErrors('quality_challenge');
        $this->assertSame(SerialUnit::STATUS_BLOCKED, $unit->fresh()->status);
        $signed['quality_challenge'] = $postApi($api.'/unblock/signature', $review)->assertOk()->json('challenge');
        $postApi($api.'/unblock', $signed)->assertOk()->assertJsonPath('data.status', SerialUnit::STATUS_IN_PRODUCTION);
        $postApi($api.'/unblock', $signed)->assertOk();
        $this->assertDatabaseCount('execution_signatures', 2);
        foreach ($unit->history()->where('parameters->event', 'unblocked')->get() as $event) {
            $this->assertDatabaseHas('execution_signatures', ['id' => $event->parameters['signature_id'],
                'action' => 'unblock-unit', 'user_id' => $supervisor->id, 'serial_unit_id' => $unit->id]);
        }
        $this->assertSame(2, $unit->history()->where('parameters->event', 'unblocked')->count());
    }

    public function test_unused_test_task_can_be_returned_but_started_instrument_task_needs_audited_interruption(): void
    {
        $unit = $this->setupReportTasks('device');
        $first = $this->openReportTask($unit);
        $card = Execution::card($unit);
        $step = Execution::step(Execution::plan($card->release_id), 2);
        $reports = app(TestReportService::class);
        $return = fn () => DB::transaction(fn () => $reports->cancelUnused($unit, $card, $step, $this->fixture['users']['operator']));
        $return();
        $this->assertDatabaseHas('execution_test_tasks', ['id' => $first, 'active_slot' => null, 'void_reason' => '工位认领退回']);
        $this->asRole('tester')->postJson('/api/v1/test-reports', [...$this->instrumentReport('LATE-RETURN'), 'task_id' => $first])
            ->assertAccepted()->assertJsonPath('status', 'pending');

        $started = $this->openReportTask($unit);
        $this->assertNotSame($first, $started);
        $path = '/operator/execution/test-reports/tasks/'.$started;
        $this->post($path.'/start')->assertSessionHasNoErrors();
        $this->assertNotNull(DB::table('execution_test_tasks')->where('id', $started)->value('started_at'));
        try {
            $return();
            $this->fail('A running instrument task must be interrupted before returning the station.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('登记中断', $e->getMessage());
        }
        $this->post($path.'/interrupt')->assertSessionHasErrors('reason');
        $this->post($path.'/interrupt', ['reason' => '停机未取得判定',
            'original' => UploadedFile::fake()->createWithContent('stopped.txt', 'INSTRUMENT STOPPED')])->assertSessionHasNoErrors();
        $stopped = DB::table('execution_test_tasks')->find($started);
        $this->assertNull($stopped->active_slot);
        $this->assertSame($this->fixture['users']['tester']->id, $stopped->voided_by);
        $this->get('/operator/execution/test-reports/'.$stopped->void_evidence_id.'/original')->assertOk()->assertContent('INSTRUMENT STOPPED');

        $next = $this->openReportTask($unit);
        $this->assertNotContains($next, [$first, $started]);
        $this->postJson('/api/v1/test-reports', [...$this->instrumentReport('LATE-INTERRUPT'), 'task_id' => $started])
            ->assertAccepted()->assertJsonPath('status', 'pending');
        $this->postJson('/api/v1/test-reports', [...$this->instrumentReport('UNCERTAIN'), 'serial_no' => $unit->serial_no])
            ->assertAccepted()->assertJsonPath('status', 'pending');
        $this->postJson('/api/v1/test-reports', [...$this->instrumentReport('FRESH-TEST'), 'task_id' => $next])
            ->assertCreated()->assertJsonPath('status', 'recorded');
        $this->assertDatabaseCount('execution_tests', 1);
    }

    public function test_return_to_supplier_restores_only_the_physically_returned_balance_once(): void
    {
        $receipt = $this->receive(5, 11, '1');
        $this->act('quality', 'resolution', ['receipt_id' => $receipt->id, 'quantity' => 3, 'deviation' => false, 'reason' => '分拣出两件不合格']);
        $handoff = ['receipt_id' => $receipt->id, 'reference' => 'RTN-SUP-1', 'quantity' => 2, 'reason' => '退货交接'];
        $this->act('receiving', 'supplier-return', $handoff, false);
        $this->act('quality', 'allow-return', ['receipt_id' => $receipt->id]);
        $this->act('receiving', 'supplier-return', $handoff);
        $this->act('receiving', 'supplier-return', $handoff);
        $this->act('receiving', 'supplier-return', [...$handoff, 'reference' => 'RTN-SUP-2', 'quantity' => 1], false);
        $this->assertDatabaseCount('receiving_supplier_returns', 1);
        $this->assertSame(97.0, $receipt->purchaseOrderLine->remainingQuantity());
        $this->assertSame('rejected', MaterialLot::where('id', $receipt->resolution()->held_lot_id)->value('status'));
        $this->asRole('receiving')->post("/operator/receiving/{$receipt->id}/put-away", ['lot_code' => $receipt->putAwayLotNumber(), 'location_code' => 'CDU-R01'])->assertSessionHasNoErrors();
        $this->assertEquals(3, $this->fixture['material']->fresh()->stock_quantity);
    }

    public function test_parallel_supply_joint_work_and_pack_to_stock_are_visible_on_the_native_order(): void
    {
        foreach ($this->fixture['revisions'] as $revision) {
            $steps = $revision->processTemplate->steps();
            $steps->where('step_number', 1)->firstOrFail()->update(['config' => ['traveler' => [
                'class' => 'key', 'responsible' => '装配岗与复核岗',
                'feeders' => [['key' => 'sub', 'label' => '子件预装', 'responsible' => '预装岗', 'class' => 'key', 'station' => $this->stations[1]]],
                'signers' => [['key' => 'primary', 'label' => '装配签认', 'responsible' => '装配岗', 'station' => $this->stations[0]],
                    ['key' => 'peer', 'label' => '复核签认', 'responsible' => '复核岗', 'station' => $this->stations[1]]],
                'fields' => [['key' => 'reference', 'label' => '作业记录号']],
            ]]]);
            TemplateStep::create(['process_template_id' => $revision->process_template_id, 'step_number' => 3, 'name' => '包装入库演练',
                'workstation_id' => $this->stations[1], 'config' => ['traveler' => ['class' => 'general', 'responsible' => '包装岗', 'pack_to_stock' => true]]]);
        }
        $rules = SerialExecutionFixture::rules();
        $rules[0]['ipqc_every'] = 0;
        $rules[] = ['number' => 3, 'critical' => false, 'timed' => false, 'test' => false, 'ipqc_every' => 0, 'checks' => []];
        $this->fixture['users']['tester']->givePermissionTo(Execution::OPERATE);
        $this->setupOrder(1, $rules);
        $receipt = $this->receive(1, 10, '1');
        $this->lot = $receipt->inspection->lot_number;
        $this->asRole('receiving')->post("/operator/receiving/{$receipt->id}/put-away", ['lot_code' => $this->lot, 'location_code' => 'CDU-R01'])->assertSessionHasNoErrors();
        $this->transfer(1, 'TRANSFER');
        $this->launch(1);
        $u = ['serial' => 'E-PSN-1'];
        $at = ['number' => 1, 'station_id' => $this->stations[0]];
        $bind = [...$u, 'station_id' => $this->stations[0], 'lot' => $this->lot, 'quantity' => 1];
        $this->act('operator', 'bind', $bind, false);
        $branch = [...$u, 'number' => 1, 'station_id' => $this->stations[1], 'kind' => 'feeder', 'key' => 'sub', 'reference' => 'SUB-001'];
        $this->act('tester', 'route-task', $branch);
        $this->act('tester', 'route-task', $branch);
        $this->act('operator', 'bind', $bind);
        $this->act('operator', 'route-task', [...$u, ...$at, 'kind' => 'signer', 'key' => 'primary']);
        $peer = [...$u, 'number' => 1, 'station_id' => $this->stations[1], 'kind' => 'signer', 'key' => 'peer'];
        $this->act('operator', 'route-task', $peer, false);
        $this->act('tester', 'route-task', $peer);
        $finish = [...$u, ...$at, 'checks' => ['装配方向正确', '已阅读作业指导'], 'records' => ['reference' => 'SYN-EVIDENCE']];
        $this->act('operator', 'finish', [...$finish, 'feeders' => ['sub' => 'WRONG']], false);
        $this->act('operator', 'finish', [...$finish, 'feeders' => ['sub' => 'SUB-001']]);
        $step2 = [...$u, 'number' => 2, 'station_id' => $this->stations[1]];
        $this->act('operator', 'start', $step2);
        $this->runTest(1, 'ROUTE-T1', 'pass')->assertCreated();
        $this->act('operator', 'finish', [...$step2, 'checks' => []]);
        $this->act('operator', 'label', [...$u, 'station_id' => $this->stations[1], 'sn' => 'E-SN-1']);
        $this->act('operator', 'finish', [...$u, 'number' => 3, 'station_id' => $this->stations[1], 'checks' => []], false);
        $pallet = Pallet::create(['work_order_id' => $this->order->id, 'batch_id' => $this->order->batches()->sole()->id, 'status' => 'open', 'qty' => 0]);
        $this->asRole('operator')->postJson('/packaging/pallets/'.$pallet->id.'/close')->assertUnprocessable();
        $pack = ['psn' => 'E-SN-1'];
        $this->asRole('operator')->postJson('/packaging/scan-unit', $pack)->assertUnprocessable();
        $this->signThroughApi([...$u, 'checks' => ['外观', '铭牌']]);
        $this->act('operator', 'store-product', [...$u, 'bin' => 'CDU-F01'], false);
        $this->asRole('operator')->postJson('/packaging/scan-unit', $pack)->assertOk()
            ->assertJsonPath('package.pallet_id', $pallet->id)->assertJsonPath('package.state', 'open');
        $this->postJson('/packaging/scan-unit', $pack)->assertOk()->assertJsonPath('already_packed', true);
        $this->assertEquals(1, $pallet->fresh()->qty);
        $this->assertEquals(0, $this->order->fresh()->produced_qty);
        $this->act('operator', 'store-product', [...$u, 'bin' => 'CDU-F01'], false);
        $this->assertDatabaseCount('execution_stock_units', 0);
        $this->asRole('operator')->postJson('/packaging/pallets/'.$pallet->id.'/close')->assertOk();
        $this->postJson('/packaging/pallets/'.$pallet->id.'/close')->assertOk();
        $this->assertSame('closed', $pallet->fresh()->status->value);
        $this->act('operator', 'store-product', [...$u, 'bin' => 'CDU-F01']);
        $this->act('operator', 'store-product', [...$u, 'bin' => 'CDU-F01']);
        $this->assertSame('DONE', $this->order->fresh()->status);
        $this->assertDatabaseCount('execution_route_tasks', 3);
        $this->assertDatabaseCount('execution_stock_units', 1);
        $admin = User::factory()->create();
        $admin->assignRole('Admin');
        $this->app['session']->flush();
        $this->actingAs($admin, 'web')->get('/admin/work-orders/'.$this->order->id.'/traveler')->assertOk()
            ->assertInertia(fn ($page) => $page->component('production/WorkOrderTraveler')->where('shell', 'admin')->has('passes', 3)
                ->has('tasks', 3)->has('tests', 1)->where('passes.0.production_record.fields.reference', 'SYN-EVIDENCE')->where('stock.status', 'posted'));
        $this->get('/admin/work-orders/'.$this->order->id.'/traveler?unit=99999999')->assertNotFound();
    }

    private function signThroughApi(array $inspection): void
    {
        $endpoint = '/api/v1/execution/fqc';
        $signer = $this->fixture['users']['fqc'];
        $token = $signer->createToken('fixture-a')->plainTextToken;
        $otherToken = $signer->createToken('fixture-b')->plainTextToken;
        $post = function (string $url, array $data, string $bearer) {
            $this->app['auth']->forgetGuards();
            $this->app['auth']->shouldUse('web');

            return $this->postJson($url, $data, ['Authorization' => 'Bearer '.$bearer]);
        };
        $post($endpoint, $inspection, $token)->assertUnprocessable()->assertJsonValidationErrors('quality_challenge');
        $challenge = $post($endpoint.'/signature', $inspection, $token)->assertOk()->json('challenge');
        $signed = [...$inspection, 'quality_challenge' => $challenge, 'quality_method' => 'password', 'quality_credential' => self::TEST_PASSWORD];
        $post($endpoint, $signed, $otherToken)->assertUnprocessable()->assertJsonValidationErrors('quality_challenge');
        $this->travel(121)->seconds();
        try {
            $post($endpoint, $signed, $token)->assertUnprocessable()->assertJsonValidationErrors('quality_challenge');
        } finally {
            $this->travelBack();
        }
        $signed['quality_challenge'] = $post($endpoint.'/signature', $inspection, $token)->assertOk()->json('challenge');
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $post($endpoint, [...$signed, 'quality_credential' => 'invalid-fixture-password'], $token)
                ->assertUnprocessable()->assertJsonValidationErrors('quality_credential');
        }
        $post($endpoint, $signed, $token)->assertTooManyRequests()->assertJsonValidationErrors('quality_credential');
        $this->assertNull(DB::table('execution_cards')->value('fqc_at'));
        $this->travel(301)->seconds();
        try {
            $signed['quality_challenge'] = $post($endpoint.'/signature', $inspection, $token)->assertOk()->json('challenge');
            $post($endpoint, $signed, $token)->assertOk();
            $post($endpoint, $signed, $token)->assertOk();
        } finally {
            $this->travelBack();
        }
        $this->assertDatabaseHas('execution_signatures', ['user_id' => $signer->id, 'action' => 'fqc', 'method' => 'password']);
        $this->assertDatabaseCount('execution_signatures', 1);
    }

    public function test_available_lots_and_local_simulation_support_an_independent_trial(): void
    {
        $this->setupOrder(1);
        $receipt = $this->receive(2, 10, '1');
        $this->lot = $receipt->inspection->lot_number;
        $this->asRole('receiving')->post("/operator/receiving/{$receipt->id}/put-away", ['lot_code' => $this->lot, 'location_code' => 'CDU-R01'])->assertSessionHasNoErrors();
        $plan = Execution::plan($this->order->execution_release_id);
        $stock = app(MaterialReadiness::class);
        $available = $stock->forPlan($plan, $this->fixture['users']['receiving']);
        $this->assertSame(2, $available['capacity']);
        $this->assertEquals(2, $available['items'][0]['available']);
        $this->assertSame($this->lot, $available['items'][0]['lots'][0]['code']);
        $this->transfer(1, 'TRIAL-ISSUE');
        $this->assertSame(1, $stock->forPlan($plan, $this->fixture['users']['operator'])['capacity']);
        $this->launch(1);
        $this->assemble(1);
        $input = ['serial' => 'E-PSN-1', 'number' => 2, 'verdict' => 'pass'];
        $this->asRole('tester')->postJson('/operator/execution/training-test', $input)->assertForbidden();
        config(['execution.local_training_product' => 'CDU-SERIAL', 'app.url' => 'http://127.0.0.1:18767']);
        $this->asRole('operator')->postJson('/operator/execution/training-test', $input)->assertForbidden();
        $this->act('tester', 'training-test', $input);
        $this->act('tester', 'training-test', $input);
        $run = DB::table('execution_tests')->sole();
        $this->assertSame('simulation', $run->source);
        $this->assertSame('pass', $run->verdict);
        $this->finishStore(1);
        $this->asRole('receiving')->get('/operator/execution?area=inventory')->assertOk()
            ->assertInertia(fn ($page) => $page->has('stockedUnits.data', 1)->where('stockedUnits.data.0.serial_no', 'E-SN-1'));
        $this->act('receiving', 'reverse-product', ['serial' => 'E-PSN-1', 'reason' => '库位与实物复核后撤销']);
        $this->assertDatabaseCount('execution_stock_units', 0);
    }

    private function finishStore(int $i): void
    {
        $psn = ['serial' => 'E-PSN-'.$i];
        $this->act('operator', 'finish', [...$psn, 'number' => 2, 'station_id' => $this->stations[1], 'checks' => []]);
        $this->act('operator', 'label', [...$psn, 'sn' => 'E-SN-'.$i, 'station_id' => $this->stations[1]]);
        $this->act('receiving', 'store-product', [...$psn, 'bin' => 'CDU-F01'], false);
        $this->act('fqc', 'fqc', [...$psn, 'checks' => ['外观', '铭牌']]);
        $this->act('receiving', 'store-product', [...$psn, 'bin' => 'CDU-F01']);
        $this->act('receiving', 'store-product', [...$psn, 'bin' => 'CDU-F01']);
    }

    public function test_repeated_rule_approval_keeps_the_original_approver_and_future_ipqc_is_rejected(): void
    {
        $this->setupOrder(1);
        $revision = $this->fixture['revisions']['A'];
        $rule = DB::table('execution_recipes')->where('product_revision_id', $revision->id)->firstOrFail();
        $fingerprint = ReleaseService::approvalFingerprint($rule);
        $other = User::factory()->create();
        $other->assignRole('Operator');
        $other->givePermissionTo(Execution::QUALITY);
        $this->actingAs($other)->post('/operator/execution/approve-recipe', ['revision_id' => $revision->id, 'recipe' => $fingerprint])
            ->assertSessionHasNoErrors();
        $this->assertEquals($rule, DB::table('execution_recipes')->where('id', $rule->id)->first());
        $this->act('engineer', 'configure', ['revision_id' => $revision->id, 'rules' => SerialExecutionFixture::rules(), 'fqc' => ['外观', '铭牌']]);
        $this->assertEquals($rule, DB::table('execution_recipes')->where('id', $rule->id)->first());

        $receipt = $this->receive(1, 10, '1');
        $this->lot = $receipt->inspection->lot_number;
        $this->asRole('receiving')->post('/operator/receiving/'.$receipt->id.'/put-away', ['lot_code' => $this->lot, 'location_code' => 'CDU-R01'])->assertSessionHasNoErrors();
        $this->transfer(1, 'IPQC-ISSUE');
        $this->launch(1);
        $this->act('quality', 'ipqc', ['serial' => 'E-PSN-1', 'number' => 2, 'passed' => 1, 'scope' => 'unit', 'reason' => '预先巡检'], false);
        $this->assertDatabaseCount('execution_ipqc', 0);
    }

    public function test_first_station_requires_the_physical_final_label_and_reprints_the_original_number(): void
    {
        $this->setupOrder(2);
        $this->seed(LabelTemplatesSeeder::class);
        // Exercise execution against the frozen first-station action contract.
        $releaseId = $this->order->execution_release_id;
        $plan = Execution::plan($releaseId);
        $plan['steps'][0]['actions'] = [['id' => 'first-label', 'kind' => 'unit_label_confirm']];
        DB::table('execution_releases')->where('id', $releaseId)->update(['plan' => json_encode($plan, JSON_THROW_ON_ERROR)]);
        $receipt = $this->receive(2, 10, '1');
        $this->lot = $receipt->inspection->lot_number;
        $this->asRole('receiving')->post('/operator/receiving/'.$receipt->id.'/put-away', ['lot_code' => $this->lot, 'location_code' => 'CDU-R01'])->assertSessionHasNoErrors();
        $this->transfer(2, 'LABEL-ISSUE');

        $atFirst = ['station_id' => $this->stations[0]];
        $prepare = [...$atFirst, 'order_id' => $this->order->id, 'request_key' => (string) Str::uuid()];
        $this->launch(1, false);
        $this->act('operator', 'launch', [...$prepare, 'station_id' => $this->stations[1]], false);
        $this->act('operator', 'launch', $prepare);
        $this->act('operator', 'launch', $prepare);
        $unit = SerialUnit::where('work_order_id', $this->order->id)->sole();
        $this->assertSame('CS-00001', $unit->serial_no);
        $this->assertSame($unit->serial_no, $unit->psn);
        $this->assertDatabaseCount('execution_unit_labels', 1);
        $this->act('operator', 'launch', [...$prepare, 'request_key' => (string) Str::uuid(), 'sn' => $unit->serial_no], false);
        $this->act('operator', 'launch', [...$prepare, 'sn' => 'WRONG-SN'], false);

        $address = '/operator/execution/unit-label/'.$unit->id;
        $print = '/packaging/labels/serial-unit/'.$unit->id.'/zpl';
        $this->assertStringContainsString($unit->serial_no, $this->asRole('operator')->get($print)->assertOk()->getContent());
        $this->asRole('operator')->get($print)->assertOk();
        $this->assertDatabaseHas('execution_unit_labels', ['serial_no' => $unit->serial_no, 'confirmed_at' => null]);
        $step = [...$atFirst, 'serial' => $unit->serial_no, 'number' => 1];
        $this->act('operator', 'bind', [...$step, 'lot' => $this->lot, 'quantity' => 1], false);
        $this->act('operator', 'finish', [...$step, 'checks' => []], false);
        $this->assertDatabaseCount('execution_passes', 0);
        $this->act('quality', 'ipqc', [...$step, 'scope' => 'unit', 'passed' => true, 'reason' => '核对'], false);
        $this->asRole('operator')->postJson($address.'/confirm', [...$atFirst, 'scan' => 'WRONG-SN'])->assertUnprocessable();
        $this->asRole('operator')->postJson($address.'/confirm', ['station_id' => $this->stations[1], 'scan' => $unit->serial_no])->assertUnprocessable();
        $this->asRole('operator')->withSession(['selected_workstation_id' => $this->stations[1]])
            ->postJson($address.'/confirm', [...$atFirst, 'scan' => $unit->serial_no])->assertUnprocessable();
        $outsider = User::factory()->create(['tenant_id' => Tenant::factory()->create()->id]);
        $outsider->assignRole('Operator')->givePermissionTo(Execution::OPERATE);
        $this->app['session']->flush();
        $this->app['auth']->forgetGuards();
        $this->actingAs($outsider, 'web')->postJson($address.'/confirm', [...$atFirst, 'scan' => $unit->serial_no])->assertNotFound();
        $this->asRole('operator')->post($address.'/confirm', [...$atFirst, 'scan' => $unit->serial_no])->assertSessionHasNoErrors();
        $this->asRole('operator')->post($address.'/confirm', [...$atFirst, 'scan' => $unit->serial_no])->assertSessionHasNoErrors();
        $this->assertSame(1, $unit->history()->where('parameters->event', 'unit_label_confirmed')->count());
        $this->asRole('operator')->get($print)->assertForbidden();
        $this->asRole('operator')->get('/packaging/labels/serial-units/zpl?ids='.$unit->id)->assertForbidden();
        $this->asRole('operator')->withSession(['selected_line_id' => $unit->workOrder->line_id])
            ->postJson('/operator/unit-labels/apply', ['serial_no' => 'OTHER-SN', 'psn' => $unit->serial_no])->assertUnprocessable();

        $replacement = [...$atFirst, 'mode' => 'unreadable', 'reason' => '标签受损', 'evidence' => '核对本台装配卡及框架编号',
            'request_key' => (string) Str::uuid()];
        $this->asRole('operator')->postJson($address.'/reprint', $replacement)->assertForbidden();
        $this->asRole('supervisor')->postJson($address.'/reprint', [...$replacement, 'evidence' => ''])->assertUnprocessable();
        $reprint = $this->asRole('supervisor')->postJson($address.'/reprint', $replacement)->assertOk()->json();
        $this->assertSame($reprint, $this->asRole('supervisor')->postJson($address.'/reprint', $replacement)->assertOk()->json());
        $this->asRole('operator')->get($reprint['zpl'])->assertNotFound();
        $this->assertStringContainsString($unit->serial_no, $this->asRole('supervisor')->get($reprint['zpl'])->assertOk()->getContent());
        $this->asRole('supervisor')->get($reprint['pdf'])->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $audit = $unit->history()->where('parameters->event', 'unit_label_reprint_authorized')->sole();
        $this->assertSame($this->fixture['users']['supervisor']->id, $audit->operator_id);
        $this->assertSame($replacement['evidence'], $audit->parameters['evidence']);
        $this->assertSame($unit->serial_no, $unit->fresh()->serial_no);
        $this->assertDatabaseCount('execution_unit_labels', 1);

        $this->act('operator', 'bind', [...$step, 'lot' => $this->lot, 'quantity' => 1]);
        $this->act('quality', 'ipqc', [...$step, 'scope' => 'unit', 'passed' => true, 'reason' => '逐件核对']);
        $this->act('operator', 'finish', [...$step, 'checks' => ['装配方向正确', '已阅读作业指导']]);
        $this->assertDatabaseHas('execution_passes', ['step_no' => 1, 'finished_by' => $this->fixture['users']['operator']->id]);
    }

    public function test_published_actions_gate_material_scans_test_ingest_and_completion_in_their_frozen_order(): void
    {
        $this->setupOrder(1);
        $releaseId = $this->order->execution_release_id;
        $plan = Execution::plan($releaseId);
        $action = fn (string $id, string $kind, string $name, array $parameters = [], array $dependsOn = []) => [
            'id' => $id, 'kind' => $kind, 'name' => $name, 'parameters' => $parameters, 'depends_on' => $dependsOn,
        ];
        $plan['steps'][0]['id'] = 'assembly';
        $plan['steps'][0]['actions'] = [
            $action('read', 'instruction', '核对装配指导', ['text' => '核对装配基准。']),
            $action('direction', 'check_item', '核对方向', ['label' => '装配方向正确'], ['read']),
            $action('fit', 'material_bind', '扫描安装', [], ['direction']),
            $action('finish_assembly', 'finish_step', '扫码完工', [], ['fit']),
        ];
        $plan['steps'][1]['id'] = 'test';
        $plan['steps'][1]['traveler']['fields'] = [
            ['key' => 'setting', 'label' => '夹具设定'], ['key' => 'remark', 'label' => '压力实测备注'],
        ];
        $plan['steps'][1]['actions'] = [
            $action('setting', 'record_field', '录入夹具设定', ['label' => '夹具设定'], ['finish_assembly']),
            $action('run', 'device_test', '气密测试', [], ['setting']),
            $action('clock', 'timed_operation', '登记计时', [], ['run']),
            $action('remark', 'record_field', '录入实测备注', ['label' => '压力实测备注'], ['clock']),
            $action('finish_test', 'finish_step', '扫码完工', [], ['remark']),
        ];
        DB::table('execution_releases')->where('id', $releaseId)->update(['plan' => json_encode($plan, JSON_THROW_ON_ERROR)]);
        $receipt = $this->receive(1, 10, '1');
        $this->lot = $receipt->inspection->lot_number;
        $this->asRole('receiving')->post('/operator/receiving/'.$receipt->id.'/put-away', ['lot_code' => $this->lot, 'location_code' => 'CDU-R01'])
            ->assertSessionHasNoErrors();
        $this->transfer(1, 'SYN-ACTIONS-ISSUE');
        $this->launch(1);

        $assembly = ['serial' => 'E-PSN-1', 'number' => 1, 'station_id' => $this->stations[0]];
        $worklist = fn (string $role) => collect(app(UnitWorklist::class)
            ->forOrder($this->order->fresh(), $this->fixture['users'][$role])['tasks'])->pluck('action')->all();
        $this->assertContains('核对装配指导', $worklist('operator'));
        $this->assertNotContains('扫描安装', $worklist('operator'));
        $scan = [...$assembly, 'lot' => $this->lot, 'quantity' => 1];
        $this->act('operator', 'bind', $scan, false)->assertSessionHasErrors('execution');
        $this->act('operator', 'finish', [...$assembly, 'checks' => ['read', 'direction']], false);
        $this->assertDatabaseCount('execution_passes', 0);
        $this->act('operator', 'station-actions', [...$assembly, 'checks' => ['direction']], false);
        $manual = [...$assembly, 'checks' => ['read', 'direction']];
        $this->act('operator', 'station-actions', $manual);
        $this->assertContains('扫描安装', $worklist('operator'));
        $this->act('operator', 'station-actions', $manual);
        $this->act('operator', 'bind', $scan);
        $this->act('quality', 'ipqc', [...$assembly, 'scope' => 'unit', 'passed' => true, 'reason' => '合成巡检']);
        $this->act('operator', 'finish', [...$assembly, 'checks' => []]);

        $test = [...$assembly, 'number' => 2, 'station_id' => $this->stations[1]];
        $this->assertContains('录入夹具设定', $worklist('operator'));
        $this->assertSame([], $worklist('tester'));
        $this->act('operator', 'start', $test, false);
        $this->runTest(1, 'SYN-ACTIONS-PREMATURE', 'pass')->assertUnprocessable();
        $this->assertDatabaseCount('execution_tests', 0);
        $premature = now()->utc()->toIso8601String();
        $this->travel(2)->seconds();
        $this->act('operator', 'station-actions', [...$test, 'checks' => [], 'records' => ['setting' => 'SYN-GAUGE']]);
        $this->assertSame(['气密测试'], $worklist('tester'));
        $this->act('operator', 'station-actions', [...$test, 'checks' => [], 'records' => ['setting' => 'CHANGED']], false);
        $this->runTest(1, 'SYN-ACTIONS-BACKDATED', 'pass', $premature)->assertUnprocessable();
        $this->runTest(1, 'SYN-ACTIONS-VALID', 'pass')->assertSuccessful();
        $this->act('operator', 'start', $test);
        $this->act('operator', 'finish', [...$test, 'checks' => []], false);
        $this->act('operator', 'finish', [...$test, 'checks' => [], 'records' => ['remark' => 'SYN-VALID']]);

        $this->assertDatabaseCount('execution_tests', 1);
        $unit = SerialUnit::where('psn', 'E-PSN-1')->sole();
        $this->assertSame(4, $unit->history()->where('parameters->event', 'station_action_recorded')->count());
        $record = json_decode(DB::table('execution_passes')->where('step_no', 2)->value('production_record'), true);
        $this->assertSame(['setting' => 'SYN-GAUGE', 'remark' => 'SYN-VALID'], $record['fields']);
        $this->assertNotNull($unit->produced_at);
    }

    public function test_deviation_needs_three_distinct_people_and_posts_only_accepted_quantity(): void
    {
        $r = $this->receive(5, 10.6, '1');
        $this->act('quality', 'resolution', ['receipt_id' => $r->id, 'quantity' => 3, 'deviation' => true, 'reason' => '分拣复核确认三件可让步']);
        $data = ['lot_code' => $r->fresh()->putAwayLotNumber(), 'location_code' => 'CDU-R01'];
        $this->asRole('receiving')->post("/operator/receiving/{$r->id}/put-away", $data)->assertSessionHasErrors('lot_code');
        $this->act('engineer', 'approve-resolution', ['receipt_id' => $r->id, 'side' => 'engineering']);
        $this->asRole('receiving')->post("/operator/receiving/{$r->id}/put-away", $data)->assertSessionHasErrors('lot_code');
        $this->act('buyer', 'approve-resolution', ['receipt_id' => $r->id, 'side' => 'purchasing']);
        $this->asRole('receiving')->post("/operator/receiving/{$r->id}/put-away", $data)->assertSessionHasNoErrors();
        $this->assertEquals(3, $this->fixture['material']->fresh()->stock_quantity);
        $this->assertEquals(2, MaterialLot::where('status', 'quarantine')->sole()->quantity_received);
        $this->assertEquals(3, MaterialLot::where('status', 'released')->sole()->quantity_available);
        $this->sync(['snapshot_at' => now()->toIso8601String(), 'posted_receipts' => [['supplier_code' => 'CDU-SUP', 'delivery_no' => 'D-E2E', 'delivery_line_no' => '1', 'quantity' => 3, 'erp_reference' => 'ERP-REC-1/1']]]);
        $this->assertSame('ERP-REC-1/1', $r->fresh()->stockDocument->erp_reference);
        $this->assertSame(95.0, $r->purchaseOrderLine->remainingQuantity());
    }
}
