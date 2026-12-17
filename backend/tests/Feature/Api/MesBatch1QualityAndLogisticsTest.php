<?php

namespace Tests\Feature\Api;

use App\Enums\ShipmentStatus;
use App\Models\Batch;
use App\Models\BatchStep;
use App\Models\Pallet;
use App\Models\ReceivingLocation;
use App\Models\SerialUnit;
use App\Models\Shipment;
use App\Models\ShipmentItem;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WorkOrder;
use App\Services\Execution\Execution;
use App\Services\Execution\FinishedGoodsService;
use App\Services\Execution\InspectionDefinition;
use App\Services\Execution\ProcessInspectionService;
use App\Services\Traceability\ShippedUnitTrace;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\ProcessInspectionFixture;
use Tests\Support\SerialExecutionFixture;
use Tests\TestCase;

class MesBatch1QualityAndLogisticsTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/mes/v1';

    private const SPOT = self::API.'/quality/ipqc-spot-units';

    private const LOOKUP = self::API.'/quality/ipqc-lookup';

    private const UNITS = self::API.'/quality/ipqc-units';

    private const RECORD = self::API.'/quality/ipqc';

    private const SHIPMENTS = self::API.'/shipping/shipments';

    private const LOGISTICS = [
        'transport_mode' => 'dedicated', 'carrier' => '测试运输公司', 'vehicle_no' => '鲁Y 12345',
        'driver_name' => '测试司机', 'driver_phone' => '+86 (000) 0000-0000',
        'erp_outbound_no' => 'OUT-01/A.2', 'notes' => '整托交接',
    ];

    private array $fixture;

    private array $users;

    private int $station;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('local');
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->fixture = SerialExecutionFixture::install(ProcessInspectionFixture::PASSWORD);
        $this->users = $this->fixture['users'];
        $this->station = $this->fixture['stations'][0]->id;
    }

    public function test_fqc_traveler_includes_both_recorders_spot_checks_and_inline_evidence(): void
    {
        [$unit, $evidence, $bytes] = $this->inspectedUnit();
        $quality = $this->users['quality'];
        $this->loginAsUser($quality);
        $this->postJson(self::RECORD, ['unit_id' => $unit->id, 'step' => 1, 'passed' => true, 'notes' => '复核合格'])->assertCreated();
        $fqc = $this->users['fqc'];
        $fqc->syncRoles([]);
        $fqc->syncPermissions([Execution::FINAL, 'view work orders']);
        $this->loginAsUser($fqc);
        $this->assertFalse(Execution::can($fqc, Execution::QUALITY));
        $this->assertFalse(Execution::can($fqc, Execution::OPERATE));
        $traveler = self::API."/orders/$unit->work_order_id/traveler";
        $inspection = self::API."/orders/units/$unit->id/inspection";
        $url = "$inspection/evidence/$evidence";
        $this->getJson($traveler)->assertOk()->assertJsonCount(0, 'data.ipqc_records');
        $this->getJson("$traveler?unit_id=$unit->id")->assertOk()
            ->assertJsonPath('data.inspections.0.items.0.recorded_by_name', $this->users['operator']->name)
            ->assertJsonPath('data.inspections.0.ipqc_items.0.recorded_by_name', $quality->name)
            ->assertJsonPath('data.inspections.0.evidences.0.url', $url)
            ->assertJsonPath('data.ipqc_records.0.inspector_id', $quality->id)
            ->assertJsonPath('data.ipqc_records.0.inspector_name', $quality->name)
            ->assertJsonPath('data.ipqc_records.0.observations', '复核合格')
            ->assertJsonPath('data.ipqc_records.0.passed', true);
        $this->getJson("$inspection?step=1")->assertOk()->assertJsonPath('data.evidences.0.id', $evidence);
        $this->get($url)->assertOk()->assertHeader('Content-Disposition', 'inline')->assertStreamedContent($bytes);
        $fqc->revokePermissionTo('view work orders');
        $this->loginAsUser($fqc);
        $this->get($url)->assertForbidden();
        $this->getJson("$inspection?step=1")->assertForbidden();
    }

    public function test_sheetless_spot_check_is_optional_and_completed_steps_remain_inspectable(): void
    {
        [$unit] = $this->units('FLOW', [[], []]);
        $this->loginAsUser($this->users['quality']);
        $detail = self::UNITS.'/'.$unit->id;
        $this->getJson($detail)->assertUnprocessable()->assertJsonPath('errors.execution.0', '该整机没有过程检验工序。');
        $this->getJson("$detail?all_steps=0")->assertUnprocessable();
        $this->getJson("$detail?all_steps=2")->assertUnprocessable()->assertJsonValidationErrors('all_steps');
        $this->getJson(self::LOOKUP.'?q='.$unit->serial_no)->assertUnprocessable();
        $this->getJson(self::LOOKUP.'?q='.$unit->psn.'&all_steps=1')->assertOk()
            ->assertJsonPath('data.unit_id', $unit->id)->assertJsonPath('data.step', 1)
            ->assertJsonPath('data.active_step.has_sheets', false)->assertJsonPath('data.active_step.reached', true)
            ->assertJsonPath('data.active_step.can_spot_check', true)->assertJsonPath('data.active_step.spot_check_blocker', null)
            ->assertJsonPath('data.active_step.inspection.gate.ready', true)->assertJsonCount(0, 'data.active_step.inspection.sheets')
            ->assertJsonPath('data.steps.1.can_spot_check', false)->assertJsonPath('data.steps.1.spot_check_blocker', '整机还未到达该工序。');
        $this->getJson(self::SPOT)->assertOk()->assertJsonPath('data.0.spot_check_count', 0)
            ->assertJsonPath('data.0.has_open_hold', false)->assertJsonPath('meta.per_page', 20);
        $input = ['unit_id' => $unit->id, 'step' => 1, 'passed' => true, 'notes' => '外观抽检合格'];
        $this->postJson(self::RECORD, ['step' => 2] + $input)->assertUnprocessable();
        $headers = ['Idempotency-Key' => (string) Str::uuid()];
        $result = $this->postJson(self::RECORD, $input, $headers)->assertCreated()->json();
        $this->postJson(self::RECORD, $input, $headers)->assertCreated()->assertExactJson($result);
        $this->getJson("$detail?all_steps=1")->assertOk()->assertJsonPath('data.active_step.spot_check_count', 1)
            ->assertJsonPath('data.steps.0.spot_check_count', 1)->assertJsonPath('data.steps.1.spot_check_count', 0)
            ->assertJsonPath('data.active_step.spot_checks.0.passed', true)
            ->assertJsonPath('data.active_step.spot_checks.0.inspector_name', $this->users['quality']->name)
            ->assertJsonPath('data.unit_spot_checks.0.id', $result['data']['id'])
            ->assertJsonPath('data.unit_spot_checks.0.step_name', '工序1');
        $this->assertDatabaseCount('execution_holds', 0);
        foreach ([1, 2] as $step) {
            $this->loginAsUser($this->users['operator']);
            $this->postJson(self::API.'/orders/execution/finish', [
                'unit_id' => $unit->id, 'step' => $step, 'station_id' => $this->station, 'checks' => [],
            ])->assertOk();
            $this->loginAsUser($this->users['quality']);
            $this->getJson("$detail?all_steps=1")->assertOk()->assertJsonPath('data.step', 2)
                ->assertJsonPath('data.steps.0.queue_state', 'completed')->assertJsonPath('data.steps.0.can_spot_check', true);
        }
        $this->getJson("$detail?all_steps=1&step=1&cycle=2")->assertConflict();
        $this->getJson("$detail?all_steps=1&step=2")->assertOk()->assertJsonPath('data.active_step.queue_state', 'completed')
            ->assertJsonCount(0, 'data.active_step.spot_checks')->assertJsonCount(1, 'data.unit_spot_checks');
    }

    public function test_unit_and_batch_failures_are_visible_and_held_units_can_be_checked_again(): void
    {
        [$first, $second] = $this->units('HOLD', quantity: 2);
        $this->loginAsUser($this->users['quality']);
        $input = ['unit_id' => $first->id, 'step' => 1, 'passed' => false, 'notes' => '外观异常'];
        $this->postJson(self::RECORD, $input)->assertCreated();
        $this->assertSame(SerialUnit::STATUS_BLOCKED, $first->fresh()->status);
        $this->assertSame(SerialUnit::STATUS_IN_PRODUCTION, $second->fresh()->status);
        $this->getJson(self::SPOT.'?q='.$first->serial_no)->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.has_open_hold', true)->assertJsonPath('data.0.spot_check_count', 1);
        $this->getJson(self::SPOT.'?q='.$second->psn)->assertOk()->assertJsonPath('data.0.has_open_hold', false);
        $this->getJson(self::UNITS.'/'.$first->id.'?all_steps=1')->assertOk()
            ->assertJsonPath('data.active_step.can_spot_check', true)->assertJsonPath('data.active_step.spot_checks.0.passed', false);
        $this->postJson(self::RECORD, ['batch_scope' => true, 'notes' => '整批复核'] + $input)->assertCreated();
        $this->assertSame(SerialUnit::STATUS_BLOCKED, $second->fresh()->status);
        $this->assertDatabaseHas('execution_holds', ['card_id' => null, 'batch_id' => $first->batch_id, 'cleared_at' => null]);
        $this->getJson(self::SPOT.'?q=WO-HOLD&line_id='.$this->fixture['line']->id.'&per_page=1')
            ->assertOk()->assertJsonPath('meta.total', 2)->assertJsonPath('meta.last_page', 2)
            ->assertJsonPath('lines.0.id', $this->fixture['line']->id)->assertJsonPath('data.0.unit_id', $second->id)
            ->assertJsonPath('data.0.has_open_hold', true)->assertJsonPath('data.0.spot_check_count', 0);
        $this->getJson(self::SPOT.'?page=2&per_page=1')->assertOk()->assertJsonPath('data.0.unit_id', $first->id)
            ->assertJsonPath('data.0.spot_check_count', 2);
        $this->getJson(self::UNITS.'/'.$first->id.'?all_steps=1')->assertOk()
            ->assertJsonPath('data.active_step.spot_checks.0.observations', '整批复核')
            ->assertJsonPath('data.unit_spot_checks.1.observations', '外观异常');
    }

    public function test_spot_detail_explains_label_and_station_blockers_and_list_excludes_paused_or_terminal_units(): void
    {
        [$label] = $this->units('LABEL', [['actions' => [
            ['id' => 'label', 'name' => '确认标签', 'kind' => 'unit_label_confirm', 'parameters' => []],
        ]]]);
        [$unclaimed] = $this->units('STATION', [['stations' => [$this->station]]]);
        $this->loginAsUser($this->users['quality']);
        $this->getJson(self::UNITS.'/'.$label->id.'?all_steps=1')->assertOk()
            ->assertJsonPath('data.active_step.can_spot_check', false)
            ->assertJsonPath('data.active_step.spot_check_blocker', '整机标签尚未确认，暂不可登记现场抽检。');
        $this->getJson(self::UNITS.'/'.$unclaimed->id.'?all_steps=1')->assertOk()
            ->assertJsonPath('data.active_step.can_spot_check', false)
            ->assertJsonPath('data.active_step.spot_check_blocker', '本工序尚未被操作工认领工位，暂不可登记现场抽检。');
        $this->getJson(self::SPOT.'?page=0&per_page=101&line_id=-1')->assertUnprocessable()
            ->assertJsonValidationErrors(['page', 'per_page', 'line_id']);
        $this->getJson(self::SPOT)->assertOk()->assertJsonCount(2, 'data');
        DB::table('work_orders')->where('id', $label->work_order_id)->update(['status' => WorkOrder::STATUS_PAUSED]);
        DB::table('serial_units')->where('id', $unclaimed->id)->update(['status' => SerialUnit::STATUS_SCRAPPED]);
        $this->getJson(self::SPOT)->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('meta.last_page', 1);
    }

    public function test_unit_history_is_capped_but_step_history_and_counts_cover_all_cycles(): void
    {
        [$unit] = $this->units('HISTORY');
        $card = Execution::card($unit);
        $inspector = User::factory()->create();
        $records = [];
        foreach (range(1, 51) as $index) {
            $records[] = ['card_id' => $card->id, 'step_no' => 1, 'cycle' => $index === 1 ? 1 : 2,
                'passed' => true, 'observations' => "记录$index", 'inspector_id' => $inspector->id, 'created_at' => now()];
        }
        DB::table('execution_ipqc')->insert($records);
        DB::table('execution_cards')->where('id', $card->id)->update(['cycle' => 2]);
        $inspector->delete();
        $this->loginAsUser($this->users['quality']);
        $this->getJson(self::UNITS.'/'.$unit->id.'?all_steps=1')->assertOk()
            ->assertJsonCount(50, 'data.unit_spot_checks')->assertJsonPath('data.unit_spot_checks.0.observations', '记录51')
            ->assertJsonPath('data.unit_spot_checks.49.observations', '记录2')
            ->assertJsonPath('data.unit_spot_checks.0.inspector_name', $inspector->name)
            ->assertJsonPath('data.active_step.spot_check_count', 51)->assertJsonCount(51, 'data.active_step.spot_checks')
            ->assertJsonPath('data.active_step.spot_checks.50.cycle', 1);
    }

    public function test_quality_and_evidence_reads_require_permission_tenant_and_line_visibility(): void
    {
        [$unit, $evidence] = $this->inspectedUnit();
        $photo = self::API."/orders/units/$unit->id/inspection/evidence/$evidence";
        $paths = [
            self::SPOT.'?line_id='.$this->fixture['line']->id,
            self::LOOKUP.'?q='.$unit->serial_no.'&all_steps=1',
            self::UNITS.'/'.$unit->id.'?all_steps=1',
            $photo,
        ];
        foreach ($paths as $path) {
            $this->get($path)->assertUnauthorized();
        }
        $operator = User::factory()->create()->assignRole('Operator');
        $operator->lines()->attach($this->fixture['line']);
        $this->loginAsUser($operator);
        foreach ($paths as $path) {
            $this->get($path)->assertForbidden();
        }
        foreach ([null, Tenant::factory()->create()->id] as $tenantId) {
            $hidden = User::factory()->create(['tenant_id' => $tenantId])
                ->givePermissionTo([Execution::QUALITY, Execution::FINAL, 'view work orders']);
            $this->loginAsUser($hidden);
            $this->getJson(self::SPOT)->assertOk()->assertJsonCount(0, 'data')->assertJsonCount(0, 'lines');
            foreach ($paths as $path) {
                $this->get($path)->assertNotFound();
            }
        }
    }

    public function test_shipment_logistics_are_searchable_and_traceable_before_and_after_confirmation(): void
    {
        [$unit, $payload] = $this->storedDispatch();
        $this->loginAsUser($this->users['shipping']);
        $input = array_map(fn ($value) => "  $value  ", self::LOGISTICS);
        $shipment = $this->postJson(self::SHIPMENTS, $payload + $input)->assertCreated()
            ->assertJson(['data' => self::LOGISTICS])->assertJsonPath('data.status', 'planned')->json('data.id');
        $this->postJson(self::SHIPMENTS, $payload + self::LOGISTICS)->assertCreated()
            ->assertJsonPath('data.id', $shipment)->assertJson(['data' => self::LOGISTICS]);
        $this->postJson(self::SHIPMENTS, $payload + ['driver_name' => '替班司机'] + self::LOGISTICS)->assertUnprocessable()
            ->assertJsonPath('errors.execution.0', '发运单号已被其他清单占用。');
        $base = self::SHIPMENTS.'/'.$shipment;
        $this->assertDatabaseHas('shipments', ['id' => $shipment, ...self::LOGISTICS]);
        Shipment::factory()->create(['transport_mode' => 'express', 'carrier' => '其他承运人']);
        foreach (['vehicle_no', 'driver_name', 'erp_outbound_no', 'carrier', 'transport_mode'] as $field) {
            $query = [$field === 'transport_mode' ? 'transport_mode' : 'q' => self::LOGISTICS[$field]];
            $this->getJson(self::SHIPMENTS.'?'.http_build_query($query))->assertOk()
                ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $shipment);
        }
        $trace = self::API.'/trace/search?type=serial&q='.$unit->serial_no;
        $this->getJson($trace)->assertOk()->assertJson(['data' => ['shipment' => self::LOGISTICS]])
            ->assertJsonPath('data.shipment.status', 'planned')->assertJsonPath('data.shipment.confirmed_at', null);
        $this->patchJson("$base/logistics", ['driver_name' => '  替班司机  '])->assertOk()
            ->assertJsonPath('data.driver_name', '替班司机')->assertJsonPath('data.vehicle_no', '鲁Y 12345');
        $this->postJson("$base/scan", ['code' => $unit->pallet->pallet_no])->assertOk()->assertJsonPath('data.scan.result', 'loaded');
        $this->patchJson("$base/logistics", ['vehicle_no' => '鲁Y·67890'])->assertOk()->assertJsonPath('data.status', 'loading');
        $this->getJson($trace)->assertOk()->assertJsonPath('data.shipment.status', 'loading');
        $documents = $this->postJson("$base/confirm")->assertOk()->assertJsonPath('data.shipment.status', 'confirmed')
            ->assertJsonCount(1, 'data.issue_documents')->json('data.issue_documents');
        $expected = ['driver_name' => '替班司机', 'vehicle_no' => '鲁Y·67890', 'erp_outbound_no' => 'OUT-02'] + self::LOGISTICS;
        $this->patchJson("$base/logistics", ['erp_outbound_no' => ' OUT-02 '])->assertOk()
            ->assertJson(['data' => $expected])->assertJsonPath('data.issue_documents', $documents);
        $expected += ['status' => 'confirmed', 'erp_reference' => $payload['sales_order'], 'shipment_no' => $payload['shipment_no'],
            'issue_document_no' => $documents[0]['document_no'], 'sales_order_line' => '10', 'packing_list_available' => true];
        $this->getJson($trace)->assertOk()->assertJson(['data' => ['shipment' => $expected]]);
        $this->loginAsUser(User::factory()->create()->assignRole(ShippedUnitTrace::ROLE));
        $this->getJson(self::API.'/after-sales/unit?serial='.$unit->serial_no)->assertOk()
            ->assertJson(['data' => ['shipment' => $expected]]);
        $this->loginAsUser($this->users['shipping']);
        Shipment::findOrFail($shipment)->delete();
        $this->getJson($trace)->assertOk()->assertJsonPath('data.shipment', null);
    }

    public function test_logistics_validation_clearing_and_cancelled_boundary(): void
    {
        $row = Shipment::factory()->create(self::LOGISTICS);
        $url = self::SHIPMENTS."/$row->id/logistics";
        $this->loginAsUser($this->users['shipping']);
        foreach ([[], ['status' => 'confirmed'], ['operation' => (string) Str::uuid()]] as $input) {
            $this->patchJson($url, $input)->assertUnprocessable()->assertJsonPath('errors.transport_mode.0', '请至少填写一项发运物流信息。');
        }
        $invalid = [
            'transport_mode' => 'rail', 'vehicle_no' => '鲁Y@123', 'driver_phone' => '电话123', 'erp_outbound_no' => '出库 123',
            'driver_name' => str_repeat('名', 101), 'carrier' => str_repeat('运', 256), 'notes' => str_repeat('注', 2001),
        ];
        $this->postJson(self::SHIPMENTS, $invalid)->assertUnprocessable()->assertJsonValidationErrors(array_keys($invalid));
        $this->getJson(self::SHIPMENTS.'?transport_mode=rail')->assertUnprocessable()->assertJsonValidationErrors('transport_mode');
        foreach ($invalid as $field => $value) {
            $this->patchJson($url, [$field => $value])->assertUnprocessable()->assertJsonValidationErrors($field);
        }
        $this->patchJson($url, ['vehicle_no' => '', 'driver_phone' => null, 'notes' => '  ', 'status' => 'confirmed', 'erp_reference' => 'X'])
            ->assertOk()->assertJsonPath('data.vehicle_no', null)->assertJsonPath('data.driver_phone', null)
            ->assertJsonPath('data.notes', null)->assertJsonPath('data.driver_name', self::LOGISTICS['driver_name'])
            ->assertJsonPath('data.status', 'planned')->assertJsonPath('data.erp_reference', $row->erp_reference);
        $row->update(['status' => ShipmentStatus::Cancelled]);
        $this->patchJson($url, ['carrier' => '变更承运人'])->assertUnprocessable()
            ->assertJsonPath('errors.execution.0', '已取消的装车单不能修改物流信息。');
        $this->assertSame(self::LOGISTICS['carrier'], $row->fresh()->carrier);
    }

    public function test_logistics_access_precedes_validation_and_replay_rechecks_permission_and_order_line(): void
    {
        [, $payload] = $this->storedDispatch();
        $shipper = $this->users['shipping'];
        $this->loginAsUser($shipper);
        $id = $this->postJson(self::SHIPMENTS, $payload)->assertCreated()->json('data.id');
        $url = self::SHIPMENTS."/$id/logistics";
        $input = ['driver_name' => '初始司机'];
        $headers = ['Idempotency-Key' => (string) Str::uuid()];
        $result = $this->patchJson($url, $input, $headers)->assertOk()->json();
        $this->patchJson($url, ['driver_name' => '接班司机'])->assertOk();
        $this->patchJson($url, $input, $headers)->assertOk()->assertExactJson($result);
        $this->patchJson($url, ['driver_name' => '不同司机'], $headers)->assertConflict()->assertJsonPath('code', 'IDEMPOTENCY_MISMATCH');
        $this->assertDatabaseHas('shipments', ['id' => $id, 'driver_name' => '接班司机']);
        $this->assertDatabaseCount('station_operations', 1);

        $malformed = ['Idempotency-Key' => 'invalid'];
        $nonDock = User::factory()->create(['account_type' => 'workstation'])->givePermissionTo(Execution::SHIP);
        $nonDock->lines()->attach($this->fixture['line']);
        $unroled = User::factory()->create();
        $unroled->lines()->attach($this->fixture['line']);
        foreach ([$this->users['operator'], $nonDock, $unroled] as $denied) {
            $this->loginAsUser($denied);
            $this->patchJson($url, [], $malformed)->assertForbidden();
            $this->patchJson($url, $input, $headers)->assertForbidden();
        }
        $foreign = User::factory()->create(['tenant_id' => Tenant::factory()->create()->id])
            ->assignRole('Operator')->givePermissionTo(Execution::SHIP);
        $this->loginAsUser($foreign);
        $this->patchJson($url, [], $malformed)->assertNotFound();
        $this->patchJson($url, $input, $headers)->assertNotFound();

        $shipper->revokePermissionTo(Execution::SHIP);
        $this->loginAsUser($shipper);
        $this->patchJson($url, $input, $headers)->assertForbidden();
        $shipper->givePermissionTo(Execution::SHIP);
        $shipper->lines()->detach();
        $this->loginAsUser($shipper);
        $this->patchJson($url, [], $malformed)->assertNotFound();
        $this->patchJson($url, $input, $headers)->assertNotFound();
        $this->getJson(self::SHIPMENTS.'/'.$id)->assertNotFound();
        $this->getJson(self::SHIPMENTS.'?q=LOAD-01')->assertOk()->assertJsonCount(0, 'data');
        $this->assertDatabaseHas('shipments', ['id' => $id, 'driver_name' => '接班司机']);
    }

    public function test_legacy_loaded_pallet_trace_excludes_cancelled_and_deleted_shipments(): void
    {
        [$unit] = $this->units('LEGACY');
        $pallet = Pallet::factory()->closed()->for($unit->workOrder)->create(['qty' => 1, 'quality_status' => Pallet::QUALITY_PASS]);
        $unit->update(['pallet_id' => $pallet->id, 'packed_at' => now(), 'shipped_at' => now(), 'status' => SerialUnit::STATUS_SHIPPED]);
        $shipment = Shipment::factory()->loading()->create(self::LOGISTICS);
        ShipmentItem::factory()->for($shipment)->forPallet($pallet)->create(['loaded_at' => now()]);
        $trace = self::API.'/trace/search?type=serial&q='.$unit->serial_no;
        $this->loginAsUser($this->users['shipping']);
        $this->getJson($trace)->assertOk()->assertJsonPath('data.shipment.status', 'loading')
            ->assertJson(['data' => ['shipment' => self::LOGISTICS]]);
        $afterSales = User::factory()->create()->assignRole(ShippedUnitTrace::ROLE);
        $lookup = self::API.'/after-sales/unit?serial='.$unit->serial_no;
        $this->loginAsUser($afterSales);
        $this->getJson($lookup)->assertOk()->assertJsonPath('data.shipment', null);
        $this->loginAsUser($this->users['shipping']);
        $shipment->update(['status' => ShipmentStatus::Cancelled]);
        $this->getJson($trace)->assertOk()->assertJsonPath('data.shipment', null);
        $confirmed = Shipment::factory()->confirmed()->create(self::LOGISTICS);
        ShipmentItem::factory()->for($confirmed)->forPallet($pallet)->create(['loaded_at' => now()]);
        $this->getJson($trace)->assertOk()->assertJsonPath('data.shipment.status', 'confirmed');
        $this->loginAsUser($afterSales);
        $this->getJson($lookup)->assertOk()->assertJson(['data' => ['shipment' => self::LOGISTICS]]);
        $this->loginAsUser($this->users['shipping']);
        $confirmed->delete();
        $this->getJson($trace)->assertOk()->assertJsonPath('data.shipment', null);
    }

    private function loginAsUser(User $user): void
    {
        $this->app['session']->flush();
        $this->app['auth']->forgetGuards();
        $this->actingAs($user->refresh(), 'web');
    }

    private function inspectedUnit(): array
    {
        $sheet = InspectionDefinition::freeze([
            'title' => '电压检查', 'sign_policy' => 'mutual',
            'items' => [['id' => 'voltage', 'label' => '电压', 'type' => 'numeric', 'min' => '210', 'max' => '230',
                'required' => true, 'ipqc_verify' => true, 'photo_policy' => 'optional']],
        ]);
        [$unit] = $this->units('FQC', [['actions' => [
            ['id' => 'check', 'name' => '电压检查', 'kind' => InspectionDefinition::KIND, 'parameters' => $sheet],
        ]]]);
        $service = app(ProcessInspectionService::class);
        $items = [['item_id' => 'voltage', 'value' => '220']];
        $service->recordItems($unit, 1, 1, 'check', $items, $this->station, $this->users['operator']);
        $photo = $service->preparePhoto(UploadedFile::fake()->image('evidence.png'));
        $row = $service->uploadEvidence($unit, 1, 1, 'check', 'voltage', $photo, $this->station, $this->users['operator']);
        $service->recordItems($unit, 1, 1, 'check', $items, $this->station, $this->users['quality'], inspectorRole: 'ipqc');

        return [$unit, $row->id, $photo->bytes];
    }

    private function storedDispatch(): array
    {
        [$unit] = $this->units('DISPATCH');
        $order = $unit->workOrder;
        $pallet = Pallet::factory()->closed()->for($order)->create(['qty' => 1, 'quality_status' => Pallet::QUALITY_PASS]);
        $unit->update(['pallet_id' => $pallet->id, 'packed_at' => now(), 'status' => SerialUnit::STATUS_COMPLETED]);
        DB::table('execution_cards')->where('serial_unit_id', $unit->id)->update([
            'completed_at' => now(), 'fqc_at' => now(), 'fqc_by' => $this->users['fqc']->id,
        ]);
        $bin = ReceivingLocation::create(['warehouse_id' => Warehouse::where('code', 'CDU-FG')->sole()->id,
            'name' => '成品库位', 'code' => 'FG-01', 'is_active' => true, 'is_quarantine' => false]);
        DB::transaction(fn () => app(FinishedGoodsService::class)->store($unit, $bin->code, $this->users['receiving']));
        DB::table('execution_sales_lines')->insert([
            'tenant_key' => $unit->tenant_id ?? 0, 'order_no' => 'SO-01', 'line_no' => '10', 'customer_code' => 'CUSTOMER-01',
            'product_type_id' => $order->product_type_id, 'revision' => 'A', 'quantity' => 1, 'active' => true, 'snapshot_at' => now(),
        ]);

        return [$unit, ['shipment_no' => 'LOAD-01', 'sales_order' => 'SO-01', 'rows' => [['line' => '10', 'serial' => $unit->serial_no]]]];
    }

    private function units(string $code, array $steps = [[]], int $quantity = 1): array
    {
        $revision = $this->fixture['revisions']['A'];
        foreach ($steps as $index => $overrides) {
            $number = $index + 1;
            $steps[$index] = $overrides + [
                'id' => 'step_'.$number, 'number' => $number, 'name' => '工序'.$number, 'station' => $this->station,
                'critical' => false, 'timed' => false, 'test' => false, 'sop' => false, 'checks' => [], 'ipqc_every' => 0, 'actions' => [],
            ];
        }
        $order = WorkOrder::factory()->inProgress()->create([
            'order_no' => 'WO-'.$code, 'line_id' => $this->fixture['line']->id, 'product_type_id' => $revision->product_type_id,
            'product_revision_id' => $revision->id, 'planned_qty' => $quantity, 'planned_start_at' => null,
            'process_snapshot' => ['steps' => array_map(fn ($step) => [
                'step_number' => $step['number'], 'name' => $step['name'], 'workstation_id' => $this->station,
            ], $steps)],
        ]);
        $release = DB::table('execution_releases')->insertGetId([
            'work_order_id' => $order->id, 'product_revision_id' => $revision->id, 'version' => 1, 'created_at' => now(),
            'plan' => Execution::json(['version' => 1, 'revision' => 'A', 'steps' => $steps, 'bom' => [], 'fqc' => ['外观']]),
        ]);
        $order->forceFill(['execution_release_id' => $release, 'status' => WorkOrder::STATUS_IN_PROGRESS])->saveQuietly();
        $batch = Batch::factory()->inProgress()->create(['work_order_id' => $order->id, 'target_qty' => $quantity]);
        foreach ($steps as $step) {
            BatchStep::factory()->create(['batch_id' => $batch->id, 'step_number' => $step['number'], 'workstation_id' => $this->station]);
        }
        $units = [];
        foreach (range(1, $quantity) as $ordinal) {
            $unit = SerialUnit::create(['work_order_id' => $order->id, 'batch_id' => $batch->id, 'psn' => "PSN-$code-$ordinal",
                'serial_no' => "SN-$code-$ordinal", 'status' => SerialUnit::STATUS_IN_PRODUCTION]);
            DB::table('execution_cards')->insert([
                'work_order_id' => $order->id, 'release_id' => $release, 'batch_id' => $batch->id, 'serial_unit_id' => $unit->id,
                'ordinal' => $ordinal, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $units[] = $unit;
        }

        return $units;
    }
}
