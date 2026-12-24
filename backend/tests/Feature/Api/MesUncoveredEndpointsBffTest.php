<?php

namespace Tests\Feature\Api;

use App\Enums\RevisionLifecycle;
use App\Models\Batch;
use App\Models\ExecutionBadPartCase;
use App\Models\ExecutionMaterialVoucher as Voucher;
use App\Models\Line;
use App\Models\MaterialLot;
use App\Models\ProcessTemplate;
use App\Models\ProductRevision;
use App\Models\ProductType;
use App\Models\ReceivingLocation;
use App\Models\SerialUnit;
use App\Models\TemplateStep;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\Workstation;
use App\Models\WorkstationType;
use App\Services\Execution\Execution;
use App\Services\Execution\MaterialHandoffService;
use App\Services\Execution\MaterialVoucherService;
use App\Services\Execution\PreassemblyInventory as Inventory;
use App\Services\Execution\ProcessInspectionService;
use App\Services\Execution\StandardActions;
use App\Services\Execution\UnitProductionService;
use App\Support\TenantContext;
use Database\Seeders\IssueTypesSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\MaterialVoucherFixture;
use Tests\Support\ProcessInspectionFixture;
use Tests\Support\SerialExecutionFixture;
use Tests\TestCase;

class MesUncoveredEndpointsBffTest extends TestCase
{
    use MaterialVoucherFixture, RefreshDatabase;

    private const API = '/api/mes/v1';

    public function test_preassembly_api_endpoints_cover_catalog_batches_receive_inspect_allocations_detach_and_labels(): void
    {
        $this->withoutVite();
        $this->seed([RolesAndPermissionsSeeder::class, IssueTypesSeeder::class]);
        $tenant = Tenant::factory()->create();
        app(TenantContext::class)->set($tenant->id);
        $this->fixture = SerialExecutionFixture::install(ProcessInspectionFixture::PASSWORD);
        ReceivingLocation::create([
            'tenant_id' => $tenant->id,
            'warehouse_id' => $this->fixture['line']->warehouse_id,
            'code' => 'PA-LOC-01',
            'name' => '预装交接位 01',
            'is_active' => true,
        ]);

        $branch = Workstation::create([
            'line_id' => $this->fixture['line']->id,
            'code' => 'PA-BENCH',
            'name' => '预装独立支线',
            'is_active' => true,
        ]);
        $moduleProduct = ProductType::create([
            'tenant_id' => $tenant->id,
            'code' => 'PA-MODULE',
            'name' => '通用泵阀模组',
            'unit_of_measure' => '套',
            'is_active' => true,
        ]);
        $moduleTemplate = ProcessTemplate::create([
            'tenant_id' => $tenant->id,
            'product_type_id' => $moduleProduct->id,
            'name' => '通用模组预装',
            'version' => 1,
            'is_active' => true,
        ]);
        TemplateStep::create([
            'process_template_id' => $moduleTemplate->id,
            'step_number' => 1,
            'name' => '泵阀预装',
            'workstation_id' => $branch->id,
        ]);
        $moduleRevision = ProductRevision::create([
            'product_type_id' => $moduleProduct->id,
            'revision_code' => '01',
            'process_template_id' => $moduleTemplate->id,
            'lifecycle_status' => RevisionLifecycle::Released,
            'released_at' => now(),
        ]);

        $mainRevision = $this->fixture['revisions']['A'];
        $mainRevision->processTemplate->steps()->where('step_number', 1)->update(['requires_confirmation' => false]);
        $feeder = [
            'key' => 'pump_module',
            'label' => '泵阀模组',
            'responsible' => '支线装配',
            'station' => $branch->id,
            'item_code' => 'PA-MODULE',
            'revision' => '01',
            'quantity' => 1,
            'requires_quality' => true,
            'bom_mode' => 'expanded',
        ];
        $mainRevision->processTemplate->steps()->where('step_number', 2)->sole()->update([
            'config' => ['traveler' => ['class' => 'general', 'responsible' => '整机操作', 'stock_feeders' => [$feeder]]],
        ]);
        TemplateStep::create([
            'process_template_id' => $mainRevision->processTemplate->id,
            'step_number' => 3,
            'name' => '并入后测试',
            'workstation_id' => $this->fixture['stations'][1]->id,
        ]);

        $snapshot = SerialExecutionFixture::snapshot();
        $snapshot['boms'][0]['materials'][0]['step'] = 2;
        $snapshot['boms'][] = [
            'product' => 'PA-MODULE',
            'revision' => '01',
            'source_ref' => 'ERP-PA-MODULE',
            'materials' => [['code' => 'CDU-PUMP', 'revision' => 'A', 'qty' => 1, 'step' => 1]],
        ];
        config(['execution.erp_snapshot_url' => 'https://erp.example.test/snapshot']);
        Http::fake(['erp.example.test/*' => Http::response($snapshot)]);
        $this->artisan('execution:sync-erp', ['--tenant' => (string) $tenant->id])->assertSuccessful();

        $rule = ['number' => 1, 'timed' => false, 'critical' => false, 'test' => false, 'ipqc_every' => 0, 'checks' => []];
        $this->useFixtureRole('engineer')->post('/operator/execution/configure', [
            'revision_id' => $moduleRevision->id,
            'rules' => [$rule],
            'fqc' => ['外观'],
        ])->assertSessionHasNoErrors();
        $this->post('/operator/execution/configure', [
            'revision_id' => $mainRevision->id,
            'rules' => [$rule, [...$rule, 'number' => 2], [...$rule, 'number' => 3, 'test' => true]],
            'fqc' => ['外观'],
        ])->assertSessionHasNoErrors();
        $this->useFixtureRole('quality')->post('/operator/execution/approve-recipe', ['revision_id' => $moduleRevision->id])->assertSessionHasNoErrors();
        $this->post('/operator/execution/approve-recipe', ['revision_id' => $mainRevision->id])->assertSessionHasNoErrors();

        foreach ([...$this->fixture['stations'], $branch] as $station) {
            DB::table('execution_qualifications')->insert([
                'user_id' => $this->fixture['users']['operator']->id,
                'workstation_id' => $station->id,
                'assigned_by' => $this->fixture['users']['supervisor']->id,
                'approved_by' => $this->fixture['users']['engineer']->id,
                'valid_until' => today()->addMonth(),
            ]);
        }

        $location = ReceivingLocation::where('tenant_id', $tenant->id)->where('code', 'PA-LOC-01')->firstOrFail();

        // 1. Guest (401)
        $this->app['session']->flush();
        $this->app['auth']->forgetGuards();
        $this->actingAsGuest('web');
        $this->getJson(self::API.'/preassembly/catalog')->assertUnauthorized()->assertJsonPath('code', 'UNAUTHENTICATED');
        $this->postJson(self::API.'/preassembly/batches', [])->assertUnauthorized();
        $this->postJson(self::API.'/preassembly/allocations', [])->assertUnauthorized();

        // 2. Wrong-role (403)
        $this->useFixtureRole('tester')->getJson(self::API.'/preassembly')->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');
        $this->getJson(self::API.'/preassembly/catalog')->assertForbidden();
        $this->useFixtureRole('operator')->getJson(self::API.'/preassembly/catalog')->assertForbidden();
        $this->postJson(self::API.'/preassembly/batches', [
            'request_id' => (string) Str::uuid(),
            'quantity' => 1,
            'location' => $location->id,
            'option' => str_repeat('a', 64),
        ])->assertForbidden();

        // 3. 422 Validation on preassembly endpoints
        $this->useFixtureRole('pmc')->postJson(self::API.'/preassembly/batches', [])
            ->assertUnprocessable()->assertJsonValidationErrors(['request_id', 'quantity', 'location', 'option']);
        $this->postJson(self::API.'/preassembly/allocations', [])
            ->assertUnprocessable()->assertJsonValidationErrors(['batch', 'request_id', 'quantity', 'reason', 'from']);

        // 4. Happy path: catalog + create stock batch + idempotency + conflict
        $catalog = $this->getJson(self::API.'/preassembly/catalog')->assertOk()
            ->assertJsonCount(1, 'data.options')->json('data');
        $option = $catalog['options'][0]['option'];

        $batchKey = (string) Str::uuid();
        $batchPayload = ['request_id' => $batchKey, 'quantity' => 1, 'location' => $location->id, 'option' => $option];
        $batch = $this->postJson(self::API.'/preassembly/batches', $batchPayload)->assertCreated()
            ->assertJsonPath('data.status', 'open')->assertJsonPath('data.quantity', 1)->json('data');
        $this->postJson(self::API.'/preassembly/batches', $batchPayload)->assertCreated()->assertJsonPath('data.id', $batch['id']);
        $this->postJson(self::API.'/preassembly/batches', [...$batchPayload, 'quantity' => 2])
            ->assertUnprocessable()->assertJsonValidationErrors('execution');

        $this->getJson(self::API.'/preassembly/batches?status=open&q=PA-B')->assertOk()->assertJsonPath('data.0.id', $batch['id']);
        $this->getJson(self::API.'/preassembly/batches/'.$batch['id'])->assertOk()->assertJsonPath('data.id', $batch['id']);

        // Create main order to allocate into
        $mainOrder = $this->useFixtureRole('pmc')->postJson(self::API.'/planning/orders', [
            'plan_ref' => 'PA-MAIN-API',
            'revision_id' => $mainRevision->id,
            'line_id' => $this->fixture['line']->id,
            'quantity' => 1,
        ])->assertCreated()->json('data.orders.0');

        $this->getJson(self::API.'/preassembly/catalog?target_order='.$mainOrder['id'])->assertOk()
            ->assertJsonPath('data.demands.0.key', 'pump_module');

        // Prepare branch unit & test receive + inspect + labels
        $lot = $this->stockLot('PA-PUMP-LOT');
        $handoff = app(MaterialHandoffService::class);
        $branchOrder = WorkOrder::findOrFail($batch['work_order_id']);
        $handoff->dispatch($branchOrder, $lot->lot_number, 1, 'PA-BRANCH-ISSUE', $this->fixture['users']['receiving']);
        $transfer = DB::table('execution_transfers')->where('work_order_id', $branchOrder->id)->sole();
        $handoff->sign($branchOrder, $transfer->id, $lot->lot_number, 1, $this->fixture['users']['operator']);

        $this->useFixtureRole('operator')->postJson(self::API."/orders/{$branchOrder->id}/units/launch", [
            'psn' => 'PA-MOD-01',
            'station_id' => $branch->id,
        ])->assertCreated();

        // Domain edge: cannot receive unfinished unit
        $this->postJson(self::API."/preassembly/batches/{$batch['id']}/receive", [])
            ->assertUnprocessable()->assertJsonValidationErrors('serial');
        $this->postJson(self::API."/preassembly/batches/{$batch['id']}/receive", ['serial' => 'PA-MOD-01'])
            ->assertUnprocessable()->assertJsonValidationErrors('execution');

        // Wrong role for receive (pmc)
        $this->useFixtureRole('pmc')->postJson(self::API."/preassembly/batches/{$batch['id']}/receive", ['serial' => 'PA-MOD-01'])
            ->assertForbidden();

        // Complete branch unit
        $this->useFixtureRole('operator')->postJson(self::API.'/orders/execution/bind', [
            'serial' => 'PA-MOD-01',
            'station_id' => $branch->id,
            'step' => 1,
            'lot' => $lot->lot_number,
            'quantity' => '1',
        ])->assertOk();
        $this->postJson(self::API.'/orders/execution/finish', [
            'serial' => 'PA-MOD-01',
            'station_id' => $branch->id,
            'step' => 1,
            'checks' => [],
        ])->assertOk();

        // Receive succeeds & moves batch to inspection
        $received = $this->postJson(self::API."/preassembly/batches/{$batch['id']}/receive", ['serial' => 'PA-MOD-01'])
            ->assertOk()
            ->assertJsonPath('data.batch.status', 'inspection')
            ->json('data');
        $partCode = $received['part']['code'];

        // Label endpoint
        $this->get(self::API.'/preassembly/labels/'.$partCode)->assertOk()->assertHeader('Content-Type', 'image/svg+xml');
        $this->get(self::API.'/preassembly/labels/INVALID-CODE')->assertNotFound();

        // Inspect: 422 validation, 403 for operator, separation of duties when operator has quality, happy path by quality
        $this->postJson(self::API."/preassembly/batches/{$batch['id']}/inspect", ['passed' => true, 'note' => 'Check'])->assertForbidden();
        $this->useFixtureRole('quality')->postJson(self::API."/preassembly/batches/{$batch['id']}/inspect", ['passed' => 'bad'])
            ->assertUnprocessable()->assertJsonValidationErrors(['passed', 'note']);

        // Cannot allocate before inspection release
        $allocKey = (string) Str::uuid();
        $allocPayload = [
            'batch' => $batch['id'],
            'request_id' => $allocKey,
            'quantity' => 1,
            'reason' => '满足主工单需求',
            'target_order' => $mainOrder['id'],
            'release' => $mainOrder['release_id'],
            'step' => 2,
            'feeder' => 'pump_module',
        ];
        $this->useFixtureRole('pmc')->postJson(self::API.'/preassembly/allocations', $allocPayload)
            ->assertUnprocessable()->assertJsonValidationErrors('execution');

        // Same recorder cannot inspect
        $this->fixture['users']['operator']->givePermissionTo(Execution::QUALITY);
        $this->useFixtureRole('operator')->postJson(self::API."/preassembly/batches/{$batch['id']}/inspect", ['passed' => true, 'note' => 'Self inspect'])
            ->assertUnprocessable()->assertJsonValidationErrors('execution');
        $this->fixture['users']['operator']->revokePermissionTo(Execution::QUALITY);

        // Distinct quality user releases batch
        $this->useFixtureRole('quality')->postJson(self::API."/preassembly/batches/{$batch['id']}/inspect", ['passed' => true, 'note' => '合格放行'])
            ->assertOk()->assertJsonPath('data.status', 'released');

        // Wrong-role (quality) cannot allocate
        $this->postJson(self::API.'/preassembly/allocations', $allocPayload)->assertForbidden();

        // Allocate succeeds & idempotent replay & over-allocation edge
        $this->useFixtureRole('pmc')->postJson(self::API.'/preassembly/allocations', $allocPayload)
            ->assertOk()->assertJsonCount(1, 'data.reservations');
        $this->postJson(self::API.'/preassembly/allocations', $allocPayload)->assertOk();
        $this->postJson(self::API.'/preassembly/allocations', [...$allocPayload, 'quantity' => 2, 'request_id' => (string) Str::uuid()])
            ->assertUnprocessable()->assertJsonValidationErrors('execution');

        // Bind part into main unit, open rework, and detach via API
        $mainId = $mainOrder['id'];
        $this->useFixtureRole('operator')->postJson(self::API."/orders/{$mainId}/units/launch", [
            'psn' => 'MAIN-PA-01',
            'station_id' => $this->fixture['stations'][0]->id,
        ])->assertCreated();
        $this->postJson(self::API.'/orders/execution/finish', [
            'serial' => 'MAIN-PA-01',
            'station_id' => $this->fixture['stations'][0]->id,
            'step' => 1,
            'checks' => [],
        ])->assertOk();
        $this->postJson(self::API.'/orders/execution/finish', [
            'serial' => 'MAIN-PA-01',
            'station_id' => $this->fixture['stations'][1]->id,
            'step' => 2,
            'checks' => [],
            'stock_feeders' => ['pump_module' => [$partCode]],
        ])->assertOk();

        $bindingId = DB::table(Inventory::BINDINGS)->sole()->id;

        // 422 validation & 403 wrong role on detach
        $this->useFixtureRole('pmc')->postJson(self::API."/preassembly/bindings/{$bindingId}/detach", [
            'serial' => 'MAIN-PA-01',
            'code' => $partCode,
            'station' => $this->fixture['stations'][1]->id,
            'reason' => 'No permission',
        ])->assertForbidden();
        $this->useFixtureRole('operator')->postJson(self::API."/preassembly/bindings/{$bindingId}/detach", [])
            ->assertUnprocessable()->assertJsonValidationErrors(['serial', 'code', 'station', 'reason']);

        // Rework + claim required before detach
        $this->useFixtureRole('quality')->postJson(self::API.'/quality/rework', [
            'serial' => 'MAIN-PA-01',
            'step' => 2,
            'test_step' => 3,
            'reason' => '更换预装模组',
        ])->assertCreated();
        $this->useFixtureRole('operator')->postJson(self::API.'/quality/rework/claim', [
            'serial' => 'MAIN-PA-01',
            'scanned_unit' => 'MAIN-PA-01',
        ])->assertOk();

        // Wrong code edge
        $this->postJson(self::API."/preassembly/bindings/{$bindingId}/detach", [
            'serial' => 'MAIN-PA-01',
            'code' => 'WRONG-PART',
            'station' => $this->fixture['stations'][1]->id,
            'reason' => '模组拆解',
        ])->assertUnprocessable()->assertJsonValidationErrors('execution');

        // Happy path detach
        $this->postJson(self::API."/preassembly/bindings/{$bindingId}/detach", [
            'serial' => 'MAIN-PA-01',
            'code' => $partCode,
            'station' => $this->fixture['stations'][1]->id,
            'reason' => '模组拆解',
        ])->assertOk()->assertJsonPath('data.binding_id', $bindingId);
        $this->assertNotNull(DB::table(Inventory::BINDINGS)->where('id', $bindingId)->value('detached_at'));

        // Cross-tenant (404) isolation across preassembly endpoints
        $foreignPmc = $this->userInOtherTenant('create work orders');
        $foreignPmc->assignRole('Operator');
        $foreignQuality = $this->userInOtherTenant(Execution::QUALITY);
        $foreignOperator = $this->userInOtherTenant(Execution::OPERATE);
        $this->app['session']->flush();
        $this->app['auth']->forgetGuards();
        $this->actingAs($foreignPmc, 'web');
        $this->getJson(self::API."/preassembly/batches/{$batch['id']}")->assertNotFound();
        $this->postJson(self::API.'/preassembly/allocations', $allocPayload)->assertNotFound();
        $this->actingAs($foreignQuality, 'web')->postJson(self::API."/preassembly/batches/{$batch['id']}/inspect", ['passed' => true, 'note' => 'Foreign'])->assertNotFound();
        $this->actingAs($foreignOperator, 'web')->postJson(self::API."/preassembly/batches/{$batch['id']}/receive", ['serial' => 'PA-MOD-01'])->assertNotFound();
        $this->postJson(self::API."/preassembly/bindings/{$bindingId}/detach", [
            'serial' => 'MAIN-PA-01',
            'code' => $partCode,
            'station' => $this->fixture['stations'][1]->id,
            'reason' => 'Foreign detach',
        ])->assertNotFound();
        $this->get(self::API.'/preassembly/labels/'.$partCode)->assertNotFound();
    }

    public function test_quality_holds_follow_signed_process_reinspection_and_scope_recovery_bins(): void
    {
        $this->withoutVite();
        Storage::fake('local');
        $this->seed(RolesAndPermissionsSeeder::class);
        $tenant = Tenant::factory()->create();
        app(TenantContext::class)->set($tenant->id);
        $this->fixture = SerialExecutionFixture::install(ProcessInspectionFixture::PASSWORD);
        ProcessInspectionFixture::qualify($this->fixture);
        $warehouse = $this->fixture['line']->warehouse;
        $bin = ReceivingLocation::create(['warehouse_id' => $warehouse->id, 'code' => 'REC-01', 'name' => '回收库位',
            'is_active' => true, 'is_quarantine' => false]);
        ReceivingLocation::create(['warehouse_id' => $warehouse->id, 'code' => 'QUAR-01', 'name' => '隔离区',
            'is_active' => true, 'is_quarantine' => true]);
        ReceivingLocation::create(['warehouse_id' => $warehouse->id, 'code' => 'INACTIVE-01', 'name' => '停用库位',
            'is_active' => false, 'is_quarantine' => false]);
        $sheet = ['title' => '安装检查', 'sign_policy' => 'self', 'items' => [
            ['id' => 'seated', 'label' => '安装到位', 'type' => 'boolean', 'required' => true, 'photo_policy' => 'required'],
        ]];
        $design = ProcessInspectionFixture::design($this->fixture, [
            ['station' => 0, 'actions' => [['label', 'unit_label_confirm', []], ['install', 'material_bind', []]]],
            ['station' => 1, 'actions' => [['visual', 'inspection_sheet', $sheet], ['finish', 'finish_step', []]]],
        ]);
        $design['steps'][1]['failure_routing'] = ['mode' => 'quality_review', 'allow_concession' => true];
        ProcessInspectionFixture::publish($this->fixture, $design);
        [$order, $lot] = ProcessInspectionFixture::order($this->fixture, 'HOLD-WORKFLOW');
        [$first, $station] = $this->fixture['stations'];
        $serial = 'HOLD-SN-01';
        $holds = self::API.'/quality/holds';
        $this->getJson($holds)->assertUnauthorized();
        $unit = $this->useFixtureRole('operator')->postJson(self::API."/orders/$order->id/units/launch", [
            'station_id' => $first->id, 'sn' => $serial, 'request_key' => (string) Str::uuid(),
        ])->assertCreated()->json('data.id');
        $this->postJson(self::API."/orders/units/$unit/label-confirm", ['station_id' => $first->id, 'scan' => $serial])->assertOk();
        $assembly = ['unit_id' => $unit, 'station_id' => $first->id, 'step' => 1];
        $this->postJson(self::API.'/orders/execution/bind', [...$assembly, 'lot' => $lot->lot_number, 'quantity' => '1'])->assertOk();
        $this->postJson(self::API.'/orders/execution/finish', [...$assembly, 'checks' => []])->assertOk();

        $inspection = self::API."/orders/units/$unit/inspection";
        $focus = ['station_id' => $station->id, 'step' => 2, 'cycle' => 1, 'release' => $order->execution_release_id, 'action_id' => 'visual'];
        $this->postJson($inspection.'/record', [...$focus, 'values' => ['seated' => false]])->assertOk();
        $this->post($inspection.'/evidence', [...$focus, 'item_id' => 'seated', 'photo' => UploadedFile::fake()->image('before.png')],
            ['Accept' => 'application/json'])->assertCreated();
        $this->postJson($inspection.'/ng-hold', [...$focus, 'reason' => '安装不到位'])->assertForbidden();
        $this->getJson($holds)->assertForbidden();
        $this->fixture['users']['supervisor']->givePermissionTo(Execution::QUALITY);
        $hold = $this->useFixtureRole('supervisor')->postJson($inspection.'/ng-hold', [...$focus, 'reason' => '安装不到位'])->assertOk()->json('data.hold_id');
        $this->useFixtureRole('quality');
        $this->getJson($holds.'?per_page=0')->assertUnprocessable()->assertJsonValidationErrors('per_page');
        $active = $holds."?unit_id=$unit&active=1&per_page=5";
        $this->getJson($active)->assertOk()->assertJsonCount(1, 'data')->assertJson([
            'data' => [[
                'id' => $hold, 'kind' => 'process_inspection', 'reason' => '安装不到位', 'inspection_cycle' => 1,
                'serial' => $serial, 'unit_id' => $unit, 'order_id' => $order->id, 'order_no' => $order->order_no,
                'step_name' => 'Operation 2', 'station_choices' => [$station->only('id', 'code', 'name')],
                'claimed_station_id' => $station->id, 'rework' => null, 'failed_report' => null,
                'allow_concession' => true, 'can_standard_clear' => false, 'reinspection_ready' => false, 'guidance_stage' => 'open_rework',
            ]],
            'meta' => ['page' => 1, 'per_page' => 5, 'total' => 1, 'last_page' => 1, 'recovery_bins' => [[
                'id' => $bin->id, 'code' => $bin->code, 'name' => $bin->name,
                'warehouse_code' => $warehouse->code, 'warehouse_name' => $warehouse->name,
            ]]],
        ])->assertJsonCount(1, 'meta.recovery_bins')->assertJsonCount(2, 'data.0.route_steps')
            ->assertJsonPath('data.0.route_edges', [['from' => 1, 'to' => 2]])
            ->assertJsonPath('data.0.route_steps.1', ['number' => 2, 'name' => 'Operation 2', 'test' => false,
                'is_packing' => false,
                'failure_routing' => ['mode' => 'quality_review', 'target_step_id' => 'operation_2', 'target_step' => 2, 'allow_concession' => true],
                'quality_disposition' => null, 'stations' => [$station->only('id', 'code', 'name')], 'completed' => false]);

        $rework = self::API.'/quality/rework';
        $ticket = $this->postJson($rework, ['unit_id' => $unit, 'step' => 2, 'test_step' => 2, 'reason' => '重新安装'])
            ->assertCreated()->json('data.id');
        $this->getJson($active)->assertOk()->assertJsonPath('data.0.guidance_stage', 'claim_rework')
            ->assertJsonPath('data.0.allow_concession', false)->assertJsonPath('data.0.rework.id', $ticket)
            ->assertJsonPath('data.0.rework.recheck_scope', 'full_downstream')->assertJsonPath('data.0.rework.recheck_steps', null)
            ->assertJsonPath('data.0.rework.target_step_name', 'Operation 2')->assertJsonPath('data.0.rework.test_step_name', 'Operation 2')
            ->assertJsonPath('data.0.rework.status', 'open')->assertJsonPath('data.0.rework.reason', '重新安装');
        $bench = ['unit_id' => $unit, 'station_id' => $station->id];
        $this->useFixtureRole('operator')->postJson($rework.'/claim', [...$bench, 'scanned_unit' => $serial])->assertOk();
        $this->useFixtureRole('quality')->getJson($active)->assertOk()->assertJsonPath('data.0.guidance_stage', 'repair_rework')
            ->assertJsonPath('data.0.rework.claimed_by', $this->fixture['users']['operator']->id)
            ->assertJsonPath('data.0.rework.claimed_by_name', $this->fixture['users']['operator']->name);
        $this->useFixtureRole('operator')->postJson($rework.'/repair', [...$bench, 'reason' => '已重新安装'])->assertOk();
        $text = $this->useFixtureRole('quality')->getJson($active)->assertOk()->assertJsonPath('data.0.guidance_stage', 'awaiting_reinspection')
            ->assertJsonPath('data.0.reinspection_ready', false)->assertJsonPath('data.0.can_standard_clear', false)->json('data.0.guidance_text');
        $this->assertStringContainsString($station->code, $text);
        $this->assertStringContainsString($station->name, $text);
        $this->assertStringContainsString('无需点击授权复测', $text);

        $focus['cycle'] = 2;
        $this->useFixtureRole('operator')->postJson($inspection.'/record', [...$focus, 'values' => ['seated' => true]])->assertOk();
        $photo = $this->post($inspection.'/evidence', [...$focus, 'item_id' => 'seated', 'photo' => UploadedFile::fake()->image('after.png')],
            ['Accept' => 'application/json'])->assertCreated()->json('data.evidence.id');
        $this->useFixtureRole('quality')->getJson($active)->assertOk()->assertJsonPath('data.0.can_standard_clear', false);
        $this->useFixtureRole('operator')->postJson($inspection.'/sign', [...$focus, 'role' => 'self'])->assertOk();
        $path = DB::table(ProcessInspectionService::EVIDENCE)->where('id', $photo)->value('path');
        $original = Storage::disk('local')->get($path);
        Storage::disk('local')->put($path, 'damaged');
        $clear = ['unit_id' => $unit, 'hold_id' => $hold, 'reason' => '复检合格'];
        $this->useFixtureRole('quality')->getJson($active)->assertOk()->assertJsonPath('data.0.reinspection_ready', false);
        $this->postJson($holds.'/clear/signature', $clear)->assertUnprocessable();
        Storage::disk('local')->put($path, $original);
        $this->getJson($active)->assertOk()->assertJsonPath('data.0.guidance_stage', 'ready_to_clear')
            ->assertJsonPath('data.0.reinspection_ready', true)->assertJsonPath('data.0.can_standard_clear', true);
        $challenge = $this->postJson($holds.'/clear/signature', $clear)->assertOk()->json('data.challenge');
        $this->withCredentials()->withCookie(config('session.cookie'), session()->getId());
        $this->postJson($holds.'/clear', [...$clear, 'quality_method' => 'password', 'quality_challenge' => $challenge,
            'quality_credential' => ProcessInspectionFixture::PASSWORD])->assertOk();
        $this->getJson($active)->assertOk()->assertJsonCount(0, 'data');
        $this->getJson($holds.'?active=0')->assertOk()->assertJsonPath('data.0.guidance_stage', 'cleared')
            ->assertJsonPath('data.0.can_standard_clear', false)->assertJsonPath('data.0.allow_concession', false)
            ->assertJsonPath('data.0.reinspection_ready', false)->assertJsonPath('data.0.rework', null);

        $this->withCredentials = false;
        unset($this->defaultCookies[config('session.cookie')]);
        $this->app['session']->flush();
        $this->app['auth']->forgetGuards();
        $foreignQuality = $this->userInOtherTenant(Execution::QUALITY);
        $foreignQuality->assignRole('Supervisor');
        $this->actingAs($foreignQuality, 'web')->getJson($holds)
            ->assertOk()->assertJsonCount(0, 'data')->assertJsonCount(0, 'meta.recovery_bins');
        $this->getJson($active)->assertNotFound();
    }

    public function test_hold_guidance_distinguishes_batch_cycles_unit_rechecks_and_unreviewed_test_reports(): void
    {
        $this->prepareVoucherFixture();
        $order = $this->releaseOrder(2);
        $batch = $order->batches()->first() ?? Batch::factory()->inProgress()->create(['work_order_id' => $order->id, 'target_qty' => 2]);
        $quality = $this->fixture['users']['quality'];
        $station = $this->fixture['stations'][1];
        $cards = [];
        foreach ([1, 2] as $ordinal) {
            $unit = SerialUnit::factory()->create(['tenant_id' => $order->tenant_id, 'work_order_id' => $order->id,
                'batch_id' => $batch->id, 'status' => SerialUnit::STATUS_BLOCKED]);
            $cards[] = DB::table('execution_cards')->insertGetId(['batch_id' => $batch->id, 'work_order_id' => $order->id,
                'serial_unit_id' => $unit->id, 'release_id' => $order->execution_release_id, 'ordinal' => $ordinal,
                'created_at' => now(), 'updated_at' => now()]);
        }
        $base = ['batch_id' => $batch->id, 'step_no' => 1, 'inspection_cycle' => 1, 'kind' => 'ipqc',
            'reason' => '巡检不合格', 'raised_by' => $quality->id, 'created_at' => now()];
        DB::table('execution_holds')->insert($base);
        $ipqc = DB::table('execution_holds')->insertGetId([...$base, 'card_id' => $cards[0]]);
        $holds = self::API.'/quality/holds?batch_id='.$batch->id;
        $this->useFixtureRole('quality')->getJson($holds)->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.can_standard_clear', true)->assertJsonPath('data.0.reinspection_ready', false)
            ->assertJsonPath('data.1.card_id', null)->assertJsonPath('data.1.unit_id', null)
            ->assertJsonPath('data.1.order_id', $order->id)->assertJsonPath('data.1.can_standard_clear', true);

        DB::table('execution_cards')->where('id', $cards[0])->update(['cycle' => 2]);
        DB::table('execution_reworks')->insert(['card_id' => $cards[0], 'inspection_hold_id' => $ipqc,
            'target_step' => 1, 'test_step' => 1, 'reason' => '返工复检', 'status' => 'awaiting_retest',
            'opened_by' => $quality->id, 'repaired_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $check = ['card_id' => $cards[0], 'step_no' => 1, 'passed' => true, 'inspector_id' => $quality->id,
            'observations' => '复检', 'created_at' => now()];
        DB::table('execution_ipqc')->insert([...$check, 'cycle' => 1]);
        $this->getJson($holds)->assertOk()->assertJsonPath('data.0.guidance_stage', 'awaiting_reinspection')
            ->assertJsonPath('data.0.can_standard_clear', false)->assertJsonPath('data.1.can_standard_clear', false)
            ->assertJsonPath('data.1.guidance_stage', 'other')->assertJsonPath('data.1.rework', null);
        DB::table('execution_ipqc')->insert([...$check, 'cycle' => 2]);
        $this->getJson($holds)->assertOk()->assertJsonPath('data.0.reinspection_ready', true)
            ->assertJsonPath('data.0.guidance_stage', 'ready_to_clear');
        DB::table('execution_ipqc')->insert([...$check, 'cycle' => 2, 'passed' => false]);
        $this->getJson($holds)->assertOk()->assertJsonPath('data.0.reinspection_ready', false);
        DB::table('execution_reworks')->where('card_id', $cards[0])->update(['status' => 'closed', 'closed_at' => now()]);
        $this->getJson($holds)->assertOk()->assertJsonPath('data.1.can_standard_clear', false);

        $test = DB::table('execution_holds')->insertGetId([...$base, 'card_id' => $cards[1], 'step_no' => 2, 'kind' => 'test']);
        $task = (string) Str::uuid();
        DB::table('execution_test_tasks')->insert(['id' => $task, 'card_id' => $cards[1], 'step_no' => 2, 'cycle' => 1,
            'workstation_id' => $station->id, 'tester_id' => $this->fixture['users']['tester']->id, 'opened_at' => now()]);
        $report = DB::table('execution_test_reports')->insertGetId(['tenant_key' => $order->tenant_id, 'task_id' => $task,
            'failure_hold_id' => $test, 'workstation_id' => $station->id, 'source' => 'device', 'intake' => 'upload',
            'filename' => 'failed.txt', 'sha256' => hash('sha256', 'fail'), 'original_base64' => base64_encode('fail'),
            'status' => 'recorded', 'received_by' => $quality->id, 'received_at' => now()]);
        $this->getJson($holds)->assertOk()->assertJsonPath('data.0.guidance_stage', 'authorize_retest')
            ->assertJsonPath('data.0.can_standard_clear', false)->assertJsonPath('data.0.failed_report.id', $report)
            ->assertJsonPath('data.0.failed_report.step', 2)->assertJsonPath('data.0.failed_report.step_name', $station->name)
            ->assertJsonMissingPath('data.0.failed_report.original_base64');
        DB::table('execution_test_reports')->where('id', $report)->update(['reviewed_at' => now()]);
        $this->getJson($holds)->assertOk()->assertJsonPath('data.0.failed_report', null)->assertJsonPath('data.0.guidance_stage', 'open_rework');

        $queries = 0;
        DB::listen(function ($query) use (&$queries) {
            if (str_contains($query->sql, 'execution_')) {
                $queries++;
            }
        });
        $this->getJson($holds.'&per_page=1')->assertOk()->assertJsonCount(1, 'data');
        $single = $queries;
        $queries = 0;
        $this->getJson($holds.'&per_page=3')->assertOk()->assertJsonCount(3, 'data');
        $this->assertSame($single, $queries);
    }

    public function test_quality_lot_stop_scrap_replacement_and_salvage_disposition_endpoints(): void
    {
        $this->prepareVoucherFixture();
        $bom = DB::table('execution_boms')->where('product_revision_id', $this->fixture['revisions']['A']->id);
        $bomLines = json_decode($bom->value('materials'), true, flags: JSON_THROW_ON_ERROR);
        $bomLines[0]['qty'] = 2;
        $bom->update(['materials' => Execution::json($bomLines)]);

        $order = $this->releaseOrder(2);
        $lotA = $this->stockLot('LOT-STOP-A', stockQuantity: 5);
        $lotA->update(['supplier_lot_no' => 'Vendor_A%17']);
        $lotB = $this->stockLot('LOT-SALVAGE-B', stockQuantity: 5);
        $vouchers = app(MaterialVoucherService::class);
        $voucher = Voucher::where('work_order_id', $order->id)->sole();
        $vLine = $voucher->lines()->sole();
        $issuedA = $vouchers->issueLine($voucher, $vLine, ['lot' => $lotA->lot_number, 'quantity' => 2, 'reference' => 'ISS-A'], $this->fixture['users']['receiving']);
        $transferA = DB::table('execution_transfers')->where('voucher_line_id', $issuedA->id)->where('material_lot_id', $lotA->id)->value('id');
        $vouchers->receiveLine($voucher, $issuedA, ['lot' => $lotA->lot_number, 'quantity' => 2, 'transfer_id' => $transferA], $this->fixture['users']['operator']);
        $issuedB = $vouchers->issueLine($voucher, $vLine, ['lot' => $lotB->lot_number, 'quantity' => 2, 'reference' => 'ISS-B'], $this->fixture['users']['receiving']);
        $transferB = DB::table('execution_transfers')->where('voucher_line_id', $issuedB->id)->where('material_lot_id', $lotB->id)->value('id');
        $vouchers->receiveLine($voucher, $issuedB, ['lot' => $lotB->lot_number, 'quantity' => 2, 'transfer_id' => $transferB], $this->fixture['users']['operator']);
        ProcessInspectionFixture::qualify($this->fixture);

        $station = $this->fixture['stations'][0]->id;
        $unitA = $this->useFixtureRole('operator')->postJson(self::API."/orders/{$order->id}/units/launch", [
            'psn' => 'QUAL-UNIT-A',
            'station_id' => $station,
        ])->assertCreated()->json('data.id');
        $this->postJson(self::API.'/orders/execution/bind', [
            'unit_id' => $unitA,
            'step' => 1,
            'station_id' => $station,
            'lot' => $lotA->lot_number,
            'quantity' => '1',
        ])->assertOk();
        $this->postJson(self::API.'/orders/execution/bind', [
            'unit_id' => $unitA,
            'step' => 1,
            'station_id' => $station,
            'lot' => $lotB->lot_number,
            'quantity' => '1',
        ])->assertOk();

        $bindings = SerialUnit::findOrFail($unitA)->components()->installed()->orderBy('id')->get();
        $bindingA = $bindings[0];
        $bindingB = $bindings[1];

        // 1. Guest & Wrong-role
        $this->app['session']->flush();
        $this->app['auth']->forgetGuards();
        $this->actingAsGuest('web');
        $this->postJson(self::API.'/quality/holds/lot-stop', ['lot_id' => $lotA->id, 'reason' => 'Defect'])->assertUnauthorized();
        $this->getJson(self::API.'/quality/holds/impact?lot_id='.$lotA->id)->assertUnauthorized();
        $this->postJson(self::API.'/quality/scrap', [])->assertUnauthorized();
        $this->postJson(self::API.'/quality/salvage', [])->assertUnauthorized();

        $this->useFixtureRole('operator')->postJson(self::API.'/quality/holds/lot-stop', ['lot_id' => $lotA->id, 'reason' => 'Defect'])->assertForbidden();
        $this->getJson(self::API.'/quality/holds/impact?lot_id='.$lotA->id)->assertForbidden();
        $this->postJson(self::API.'/quality/holds/clear/signature', ['stop_id' => 1, 'reason' => 'Clear'])->assertForbidden();
        $this->postJson(self::API.'/quality/scrap', [
            'unit_id' => $unitA,
            'order_id' => $order->id,
            'approval_reference' => 'SCR-1',
            'approved_by_name' => 'Lead',
            'approved_on' => today()->toDateString(),
            'reason' => 'Scrap',
        ])->assertForbidden();
        $this->postJson(self::API.'/quality/salvage', ['binding_id' => $bindingA->id, 'reason' => 'Salvage'])->assertForbidden();
        $this->postJson(self::API."/quality/salvage/{$bindingA->id}/release/signature", ['location' => 'CDU-R01', 'reason' => 'Release'])->assertForbidden();

        // 2. 422 Validation
        $this->useFixtureRole('quality')->postJson(self::API.'/quality/holds/lot-stop', [])->assertUnprocessable()->assertJsonValidationErrors(['lot_id', 'reason']);
        $this->getJson(self::API.'/quality/holds/impact')->assertUnprocessable()->assertJsonValidationErrors('lot_id');
        $impact = self::API.'/quality/holds/impact';
        $this->getJson($impact.'?q='.str_repeat('a', 129))->assertUnprocessable()->assertJsonValidationErrors('q');
        $this->getJson($impact.'?lot_number='.str_repeat('a', 129))->assertUnprocessable()->assertJsonValidationErrors('lot_number');
        $this->getJson($impact.'?lot_number=UNKNOWN-LOT')->assertNotFound();
        $this->postJson(self::API.'/quality/scrap', ['unit_id' => $unitA, 'order_id' => $order->id, 'approved_on' => today()->addDay()->toDateString()])
            ->assertUnprocessable()->assertJsonValidationErrors(['approval_reference', 'approved_by_name', 'approved_on', 'reason']);
        $this->postJson(self::API.'/quality/salvage', [])->assertUnprocessable()->assertJsonValidationErrors(['binding_id', 'reason']);
        $this->postJson(self::API."/quality/salvage/{$bindingA->id}/release/signature", ['reason' => 'Missing location'])
            ->assertUnprocessable()->assertJsonValidationErrors('location');

        // 3. Lot-stop, hold-impact, and clear-hold (with stop_id)
        $stop = $this->postJson(self::API.'/quality/holds/lot-stop', ['lot_id' => $lotA->id, 'reason' => 'Supplier batch defect'])
            ->assertCreated()->assertJsonPath('data.material_lot_id', $lotA->id)->json('data');
        $this->assertSame(MaterialLot::STATUS_QUARANTINE, $lotA->fresh()->status);

        $byId = $this->getJson($impact.'?lot_id='.$lotA->id)->assertOk()
            ->assertJsonPath('data.affected_units.0.id', $unitA)
            ->assertJsonPath('data.active_stop.id', $stop['id'])->json();
        $this->getJson($impact.'?lot_number=LOT-STOP-A')->assertOk()->assertExactJson($byId);
        $this->getJson($impact.'?lot_number=%20lot-stop-a%20')->assertOk()->assertExactJson($byId);
        $this->getJson($impact.'?q=%20lot-stop%20')->assertOk()->assertJsonCount(1, 'data.lots')->assertJsonPath('data.lots.0', [
            'id' => $lotA->id, 'lot_number' => $lotA->lot_number, 'supplier_lot_no' => $lotA->supplier_lot_no,
            'status' => MaterialLot::STATUS_QUARANTINE, 'material' => $this->fixture['material']->only('id', 'code', 'name'), 'is_stopped' => true,
        ]);
        $this->getJson($impact.'?q=vendor_a%25')->assertOk()->assertJsonPath('data.lots.0.id', $lotA->id);
        $this->getJson($impact.'?q=%25')->assertOk()->assertJsonCount(1, 'data.lots');
        $this->getJson($impact.'?q=cdu-pump')->assertOk()->assertJsonCount(2, 'data.lots');
        $this->getJson($impact.'?q='.rawurlencode('冷却水泵'))->assertOk()->assertJsonCount(2, 'data.lots');

        $stopChallenge = $this->postJson(self::API.'/quality/holds/clear/signature', [
            'stop_id' => $stop['id'],
            'reason' => 'Re-screened good',
        ])->assertOk()->json('data.challenge');

        $this->withCredentials()->withCookie(config('session.cookie'), $this->app['session']->getId());
        $this->postJson(self::API.'/quality/holds/clear', [
            'stop_id' => $stop['id'],
            'reason' => 'Re-screened good',
            'quality_method' => 'password',
            'quality_challenge' => $stopChallenge,
            'quality_credential' => 'wrong-pass',
        ])->assertUnauthorized();

        $this->postJson(self::API.'/quality/holds/clear', [
            'stop_id' => $stop['id'],
            'reason' => 'Re-screened good',
            'quality_method' => 'password',
            'quality_challenge' => $stopChallenge,
            'quality_credential' => 'synthetic-test-password',
        ])->assertOk()->assertJsonPath('data.release_reason', 'Re-screened good');
        $this->assertSame(MaterialLot::STATUS_RELEASED, $lotA->fresh()->status);
        $this->getJson($impact.'?q=lot-stop')->assertOk()->assertJsonPath('data.lots.0.is_stopped', false);
        $this->getJson($impact.'?lot_number=lot-stop-a')->assertOk()->assertJsonPath('data.active_stop', null)
            ->assertJsonPath('data.history.0.id', $stop['id']);

        // Domain edge: preparing signature on already released stop returns 409
        $this->postJson(self::API.'/quality/holds/clear/signature', ['stop_id' => $stop['id'], 'reason' => 'Again'])->assertConflict();
        $this->withCredentials = false;
        unset($this->defaultCookies[config('session.cookie')]);

        // 4. Scrap & Replacement
        // Domain edge: replacement before scrap fails (422)
        $this->useFixtureRole('pmc')->postJson(self::API.'/quality/scrap/replacement', ['unit_id' => $unitA, 'order_id' => $order->id])
            ->assertUnprocessable()->assertJsonValidationErrors('execution');

        // Domain edge: salvage approve before unit is scrapped fails (422)
        $this->useFixtureRole('quality')->postJson(self::API.'/quality/salvage', ['binding_id' => $bindingA->id, 'reason' => 'Early salvage'])
            ->assertUnprocessable()->assertJsonValidationErrors('execution');

        // Domain edge: scrap approval date before unit launch date fails (422)
        $scrapPayload = [
            'unit_id' => $unitA,
            'approval_reference' => 'ECN-SCRAP-01',
            'approved_by_name' => 'Quality Manager',
            'approved_on' => today()->subDay()->toDateString(),
            'reason' => 'Frame cracked',
        ];
        $this->postJson(self::API.'/quality/scrap', $scrapPayload)->assertUnprocessable()->assertJsonValidationErrors('execution');

        // Happy path scrap
        $scrapPayload['approved_on'] = today()->toDateString();
        $otherOrder = WorkOrder::factory()->create(['tenant_id' => $order->tenant_id, 'line_id' => $order->line_id]);
        $this->postJson(self::API.'/quality/scrap', [...$scrapPayload, 'order_id' => $otherOrder->id])->assertNotFound();
        $this->postJson(self::API.'/quality/scrap', $scrapPayload)->assertCreated()
            ->assertJsonPath('data.unit.status', SerialUnit::STATUS_SCRAPPED)->assertJsonPath('data.order_id', $order->id);
        $this->postJson(self::API.'/quality/scrap', [...$scrapPayload, 'order_id' => $order->id])->assertCreated();

        // Conflicting second scrap reference fails (422)
        $this->postJson(self::API.'/quality/scrap', [...$scrapPayload, 'approval_reference' => 'ECN-OTHER'])
            ->assertUnprocessable()->assertJsonValidationErrors('execution');

        // Replacement requires pmc (quality gets 403)
        $this->postJson(self::API.'/quality/scrap/replacement', ['unit_id' => $unitA, 'order_id' => $order->id])->assertForbidden();
        $this->useFixtureRole('pmc')->postJson(self::API.'/quality/scrap/replacement', ['serial' => 'QUAL-UNIT-A', 'order_id' => $otherOrder->id])
            ->assertNotFound();
        $this->postJson(self::API.'/quality/scrap/replacement', ['serial' => 'QUAL-UNIT-A'])
            ->assertCreated()->assertJsonPath('data.order_id', $order->id);
        $this->postJson(self::API.'/quality/scrap/replacement', ['unit_id' => $unitA])
            ->assertCreated()->assertJsonPath('data.order_id', $order->id);

        // 5. Salvage: approve (quality) -> remove (operator) -> release/reject (quality signature)
        $traveler = self::API."/orders/$order->id/traveler?unit_id=$unitA&tab=materials";
        $this->useFixtureRole('quality')->getJson($traveler)->assertOk()->assertJsonStructure(['data' => ['materials' => ['*' => ['recovery']]]])
            ->assertJsonPath('data.materials.0.recovery', null)->assertJsonPath('data.materials.1.recovery', null);
        $this->postJson(self::API.'/quality/salvage', ['binding_id' => $bindingA->id, 'reason' => 'Pump reusable'])
            ->assertOk()->assertJsonPath('data.binding_id', $bindingA->id);
        $this->postJson(self::API.'/quality/salvage', ['binding_id' => $bindingB->id, 'reason' => 'Check pump B'])
            ->assertOk()->assertJsonPath('data.binding_id', $bindingB->id);
        $this->getJson($traveler)->assertOk()->assertJsonPath('data.materials.0.recovery.binding_id', $bindingA->id)
            ->assertJsonPath('data.materials.0.recovery.approval_reason', 'Pump reusable')->assertJsonPath('data.materials.0.recovery.removed_at', null)
            ->assertJsonPath('data.materials.1.recovery.binding_id', $bindingB->id);

        // Quality cannot physically remove with `part` (403)
        $this->postJson(self::API.'/quality/salvage', [
            'binding_id' => $bindingA->id,
            'part' => $lotA->lot_number,
            'reason' => 'Remove',
        ])->assertForbidden();

        // Operator physical removal: wrong part scan -> 409, matching part -> 200
        $this->useFixtureRole('operator')->postJson(self::API.'/quality/salvage', [
            'binding_id' => $bindingA->id,
            'part' => 'WRONG-SCAN',
            'reason' => 'Physical removal',
        ])->assertConflict();
        $this->postJson(self::API.'/quality/salvage', [
            'binding_id' => $bindingA->id,
            'part' => $lotA->lot_number,
            'reason' => 'Physical removal',
        ])->assertOk();
        $this->postJson(self::API.'/quality/salvage', [
            'binding_id' => $bindingB->id,
            'part' => $lotB->lot_number,
            'reason' => 'Physical removal B',
        ])->assertOk();
        $this->getJson($traveler)->assertOk()->assertJsonPath('data.materials.0.recovery.removed_by', $this->fixture['users']['operator']->id)
            ->assertJsonPath('data.materials.0.recovery.decision', null)->assertJsonPath('data.materials.1.recovery.decision', null);

        // Salvage release signature -> creates recovered lot REC-{id}
        $relPayload = ['location' => 'CDU-R01', 'reason' => 'Passed salvage inspection'];
        $relChallenge = $this->useFixtureRole('quality')->postJson(self::API."/quality/salvage/{$bindingA->id}/release/signature", $relPayload)
            ->assertOk()->json('data.challenge');
        $this->withCredentials()->withCookie(config('session.cookie'), $this->app['session']->getId());
        $released = $this->postJson(self::API."/quality/salvage/{$bindingA->id}/release", [
            ...$relPayload,
            'quality_method' => 'password',
            'quality_challenge' => $relChallenge,
            'quality_credential' => 'synthetic-test-password',
        ])->assertOk()->assertJsonPath('data.decision', 'released')->json('data');
        $this->assertNotNull($released['recovered_lot_id']);
        $this->assertDatabaseHas('material_lots', ['id' => $released['recovered_lot_id'], 'lot_number' => 'REC-'.$released['id']]);

        // Salvage reject signature on bindingB
        $rejPayload = ['reason' => 'Housing seal damaged'];
        $rejChallenge = $this->postJson(self::API."/quality/salvage/{$bindingB->id}/reject/signature", $rejPayload)
            ->assertOk()->json('data.challenge');
        $this->withCredentials()->withCookie(config('session.cookie'), $this->app['session']->getId());
        $this->postJson(self::API."/quality/salvage/{$bindingB->id}/reject", [
            ...$rejPayload,
            'quality_method' => 'password',
            'quality_challenge' => $rejChallenge,
            'quality_credential' => 'synthetic-test-password',
        ])->assertOk()->assertJsonPath('data.decision', 'rejected')->assertJsonPath('data.recovered_lot_id', null);
        $this->getJson($traveler)->assertOk()->assertJsonPath('data.materials.0.recovery.decision', 'released')
            ->assertJsonPath('data.materials.0.recovery.recovered_lot_id', $released['recovered_lot_id'])
            ->assertJsonPath('data.materials.1.recovery.decision', 'rejected')->assertJsonPath('data.materials.1.recovery.recovered_lot_id', null);

        // Domain edge: re-deciding an already-decided salvage record fails (422)
        $againChallenge = $this->postJson(self::API."/quality/salvage/{$bindingB->id}/reject/signature", $rejPayload)->assertOk()->json('data.challenge');
        $this->withCredentials()->withCookie(config('session.cookie'), $this->app['session']->getId());
        $this->postJson(self::API."/quality/salvage/{$bindingB->id}/reject", [
            ...$rejPayload,
            'quality_method' => 'password',
            'quality_challenge' => $againChallenge,
            'quality_credential' => 'synthetic-test-password',
        ])->assertUnprocessable()->assertJsonValidationErrors('execution');

        // 6. Cross-tenant (404) isolation
        $this->withCredentials = false;
        unset($this->defaultCookies[config('session.cookie')]);
        $foreignQuality = $this->userInOtherTenant(Execution::QUALITY);
        $this->app['session']->flush();
        $this->app['auth']->forgetGuards();
        $this->actingAs($foreignQuality, 'web');
        $this->postJson(self::API.'/quality/holds/lot-stop', ['lot_id' => $lotA->id, 'reason' => 'Foreign'])->assertNotFound();
        $this->getJson(self::API.'/quality/holds/impact?lot_id='.$lotA->id)->assertNotFound();
        $this->getJson($impact.'?lot_number=lot-stop-a')->assertNotFound();
        $this->getJson($impact.'?q=lot-stop')->assertOk()->assertJsonCount(0, 'data.lots');
        $this->getJson($impact.'?q=cdu-pump')->assertOk()->assertJsonCount(0, 'data.lots');
        $this->postJson(self::API.'/quality/scrap', $scrapPayload)->assertNotFound();
        $this->postJson(self::API.'/quality/scrap/replacement', ['serial' => 'QUAL-UNIT-A'])->assertNotFound();
        $this->getJson($traveler)->assertNotFound();
        $this->postJson(self::API.'/quality/salvage', ['binding_id' => $bindingA->id, 'reason' => 'Foreign'])->assertNotFound();
        $this->postJson(self::API."/quality/salvage/{$bindingA->id}/release/signature", $relPayload)->assertNotFound();
    }

    public function test_execution_label_reprint_bind_final_sn_and_return_station_commands(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->fixture = SerialExecutionFixture::install(ProcessInspectionFixture::PASSWORD);
        ProcessInspectionFixture::qualify($this->fixture);

        $tenantId = $this->fixture['users']['operator']->tenant_id;
        $line = $this->fixture['line'];
        $cap = WorkstationType::factory()->create(['tenant_key' => $tenantId, 'code' => 'CAP-MULTI']);
        $stationA = $this->fixture['stations'][0];
        $stationB = $this->fixture['stations'][1];
        $stationA->executionCapabilities()->attach($cap);
        $stationB->executionCapabilities()->attach($cap);

        $engineer = $this->fixture['users']['engineer'];
        $catalog = app(StandardActions::class);
        $labelVer = $catalog->add($engineer, ['code' => 'LBL', 'name' => 'LBL', 'kind' => 'unit_label_confirm', 'parameters' => []]);
        $bindSnVer = $catalog->add($engineer, ['code' => 'BSN', 'name' => 'BSN', 'kind' => UnitProductionService::BIND_FINAL_SN, 'parameters' => ['rescan' => true]]);
        $finishVer = $catalog->add($engineer, ['code' => 'FIN', 'name' => 'FIN', 'kind' => 'finish_step', 'parameters' => []]);

        // Route 1: label-reprint (starts with unit_label_confirm)
        $rev1 = $this->fixture['revisions']['A'];
        $design1 = [
            'title' => 'Label Reprint Route',
            'source' => 'trial',
            'line_id' => $line->id,
            'steps' => [
                ['id' => 'step_label', 'number' => 1, 'name' => 'Labeling', 'responsible' => 'Op', 'station_id' => $stationA->id, 'actions' => [
                    ['id' => 'act_label', 'action_version_id' => $labelVer],
                    ['id' => 'act_fin1', 'action_version_id' => $finishVer],
                ]],
            ],
            'bom' => [['id' => $this->fixture['material']->id, 'step_id' => 'step_label', 'qty' => 1, 'supply_mode' => 'factory_consumable']],
        ];
        ProcessInspectionFixture::publish($this->fixture, $design1);
        $order1 = app(\App\Services\Execution\WorkOrderPlanService::class)->create([
            'order_no' => 'EXEC-REPRINT-WO',
            'line_id' => $line->id,
            'quantity' => 1,
        ], $rev1, $this->fixture['users']['pmc'])['order'];

        // Guest 401
        $this->app['session']->flush();
        $this->app['auth']->forgetGuards();
        $this->actingAsGuest('web');
        $this->postJson(self::API.'/orders/units/1/label-reprint', [])->assertUnauthorized();
        $this->postJson(self::API.'/orders/units/1/bind-final-sn', [])->assertUnauthorized();
        $this->postJson(self::API.'/orders/execution/return-station', [])->assertUnauthorized();

        $sn1 = 'REPRINT-SN-001';
        $unit1 = $this->useFixtureRole('operator')->postJson(self::API."/orders/{$order1->id}/units/launch", [
            'station_id' => $stationA->id,
            'sn' => $sn1,
            'request_key' => (string) Str::uuid(),
        ])->assertCreated()->json('data.id');

        // 422 validation on label-reprint
        $this->postJson(self::API."/orders/units/{$unit1}/label-reprint", [])
            ->assertUnprocessable()->assertJsonValidationErrors(['station_id', 'mode', 'reason', 'request_key']);

        // Domain edge: readable mode with wrong scan -> 422
        $reqKey = (string) Str::uuid();
        $this->postJson(self::API."/orders/units/{$unit1}/label-reprint", [
            'station_id' => $stationA->id,
            'mode' => 'readable',
            'scan' => 'WRONG-SN',
            'reason' => 'Damaged label',
            'request_key' => $reqKey,
        ])->assertUnprocessable()->assertJsonValidationErrors('execution');

        // Happy path readable reprint + replay idempotency + conflict
        $reprint = $this->postJson(self::API."/orders/units/{$unit1}/label-reprint", [
            'station_id' => $stationA->id,
            'mode' => 'readable',
            'scan' => $sn1,
            'reason' => 'Corner peeled',
            'request_key' => $reqKey,
        ])->assertOk()->assertJsonStructure(['data' => ['receipt_id', 'pdf', 'zpl']])->json('data');

        $this->postJson(self::API."/orders/units/{$unit1}/label-reprint", [
            'station_id' => $stationA->id,
            'mode' => 'readable',
            'scan' => $sn1,
            'reason' => 'Corner peeled',
            'request_key' => $reqKey,
        ])->assertOk()->assertJsonPath('data.receipt_id', $reprint['receipt_id']);

        $this->postJson(self::API."/orders/units/{$unit1}/label-reprint", [
            'station_id' => $stationA->id,
            'mode' => 'readable',
            'scan' => $sn1,
            'reason' => 'Changed reason',
            'request_key' => $reqKey,
        ])->assertUnprocessable()->assertJsonValidationErrors('execution');

        // Unreadable mode: operator -> 403, supervisor -> 200
        $unreadablePayload = [
            'station_id' => $stationA->id,
            'mode' => 'unreadable',
            'reason' => 'Barcode burned',
            'evidence' => 'Traveler log #12',
            'request_key' => (string) Str::uuid(),
        ];
        $this->postJson(self::API."/orders/units/{$unit1}/label-reprint", $unreadablePayload)->assertForbidden();
        $this->useFixtureRole('supervisor')->postJson(self::API."/orders/units/{$unit1}/label-reprint", $unreadablePayload)
            ->assertOk()->assertJsonStructure(['data' => ['receipt_id']]);

        // Terminal unit cannot reprint -> 422
        SerialUnit::whereKey($unit1)->update(['status' => SerialUnit::STATUS_SCRAPPED]);
        $this->useFixtureRole('operator')->postJson(self::API."/orders/units/{$unit1}/label-reprint", [
            'station_id' => $stationA->id,
            'mode' => 'readable',
            'scan' => $sn1,
            'reason' => 'Late reprint',
            'request_key' => (string) Str::uuid(),
        ])->assertUnprocessable()->assertJsonValidationErrors('execution');

        // Route 2: capability-based step (return-station) + bind-final-sn (rescan: true)
        $rev2 = $this->fixture['revisions']['B'];
        $design2 = [
            'title' => 'PSN + Capability + Bind Final SN',
            'source' => 'trial',
            'line_id' => $line->id,
            'steps' => [
                ['id' => 'step_cap', 'number' => 1, 'name' => 'Cap Step', 'responsible' => 'Op', 'capability_id' => $cap->id, 'actions' => [
                    ['id' => 'act_bind_sn', 'action_version_id' => $bindSnVer],
                    ['id' => 'act_fin2', 'action_version_id' => $finishVer],
                ]],
            ],
            'bom' => [['id' => $this->fixture['material']->id, 'step_id' => 'step_cap', 'qty' => 1, 'supply_mode' => 'factory_consumable']],
        ];
        $routes = app(\App\Services\Execution\RouteDesignService::class);
        $routes->start($rev2, $engineer, null);
        $draft2 = \App\Services\Execution\RouteDesignService::versions($rev2->id)->where('version', 0)->firstOrFail();
        $tok2 = $routes->save($rev2, $design2, $draft2->edit_token, $engineer);
        $insp2 = $routes->inspection($rev2, \App\Services\Execution\RouteDesignService::versions($rev2->id)->where('version', 0)->firstOrFail(), $engineer);
        if ($insp2['requires_quality'] ?? false) {
            $routes->approve($rev2, $tok2, $insp2['fingerprint'], $this->fixture['users']['quality']);
        }
        $routes->publish($rev2, $tok2, $engineer);

        $order2 = app(\App\Services\Execution\WorkOrderPlanService::class)->create([
            'order_no' => 'EXEC-CAP-WO',
            'line_id' => $line->id,
            'quantity' => 1,
        ], $rev2, $this->fixture['users']['pmc'])['order'];

        $unit2 = $this->useFixtureRole('operator')->postJson(self::API."/orders/{$order2->id}/units/launch", [
            'psn' => 'PSN-CAP-001',
            'station_id' => $stationA->id,
        ])->assertCreated()->json('data.id');

        // Start on stationA to claim the capability station
        $this->postJson(self::API.'/orders/execution/start', [
            'unit_id' => $unit2,
            'step' => 1,
            'station_id' => $stationA->id,
            'time_mode' => 'scan',
            'serial' => 'PSN-CAP-001',
        ])->assertOk();
        $card2 = Execution::card(SerialUnit::findOrFail($unit2));
        $this->assertDatabaseHas('execution_station_claims', ['card_id' => $card2->id, 'workstation_id' => $stationA->id]);

        // return-station: 403 wrong role (tester), 422 validation, 422 wrong station, 200 happy path
        $this->useFixtureRole('tester')->postJson(self::API.'/orders/execution/return-station', [
            'unit_id' => $unit2,
            'step' => 1,
            'station_id' => $stationA->id,
            'reason' => 'Wrong role',
        ])->assertForbidden();

        $this->useFixtureRole('operator')->postJson(self::API.'/orders/execution/return-station', ['unit_id' => $unit2])
            ->assertUnprocessable()->assertJsonValidationErrors(['station_id', 'step', 'reason']);

        $this->postJson(self::API.'/orders/execution/return-station', [
            'unit_id' => $unit2,
            'step' => 1,
            'station_id' => $stationB->id,
            'reason' => 'Wrong bench',
        ])->assertUnprocessable()->assertJsonValidationErrors('execution');

        $this->postJson(self::API.'/orders/execution/return-station', [
            'unit_id' => $unit2,
            'step' => 1,
            'station_id' => $stationA->id,
            'reason' => 'Move unit to station B',
        ])->assertOk();
        $this->assertDatabaseMissing('execution_station_claims', ['card_id' => $card2->id]);

        // Claim stationB via start, then bind-final-sn
        $this->postJson(self::API.'/orders/execution/start', [
            'unit_id' => $unit2,
            'step' => 1,
            'station_id' => $stationB->id,
            'time_mode' => 'scan',
            'serial' => 'PSN-CAP-001',
        ])->assertOk();

        // bind-final-sn: 403 wrong role (quality), 422 validation, 404 wrong action_id, 409 psn mismatch
        $this->useFixtureRole('quality')->postJson(self::API."/orders/units/{$unit2}/bind-final-sn", [
            'station_id' => $stationB->id,
            'step' => 1,
            'code' => 'FINAL-SN-999',
        ])->assertForbidden();

        $this->useFixtureRole('operator')->postJson(self::API."/orders/units/{$unit2}/bind-final-sn", ['station_id' => $stationB->id])
            ->assertUnprocessable()->assertJsonValidationErrors(['step', 'code']);

        $this->postJson(self::API."/orders/units/{$unit2}/bind-final-sn", [
            'station_id' => $stationB->id,
            'step' => 1,
            'code' => 'FINAL-SN-999',
            'action_id' => 'non_existent',
        ])->assertNotFound();

        $this->postJson(self::API."/orders/units/{$unit2}/bind-final-sn", [
            'station_id' => $stationB->id,
            'step' => 1,
            'code' => 'FINAL-SN-999',
            'psn' => 'WRONG-PSN',
        ])->assertConflict();

        // First bind prepares pending_rescan = true
        $this->postJson(self::API."/orders/units/{$unit2}/bind-final-sn", [
            'station_id' => $stationB->id,
            'step' => 1,
            'code' => 'FINAL-SN-999',
            'psn' => 'PSN-CAP-001',
        ])->assertOk()->assertJsonPath('data.pending_rescan', true)->assertJsonPath('data.serial_no', 'FINAL-SN-999');

        // Domain edge: return-station now blocked? Wait: bind-final-sn sets action_records? No, it sets pending_final_sn; let's test wrong rescan -> 422
        $this->postJson(self::API."/orders/units/{$unit2}/bind-final-sn", [
            'station_id' => $stationB->id,
            'step' => 1,
            'code' => 'FINAL-SN-999',
            'rescan' => 'FINAL-SN-WRONG',
        ])->assertUnprocessable()->assertJsonValidationErrors('execution');

        // Matching rescan completes binding
        $this->postJson(self::API."/orders/units/{$unit2}/bind-final-sn", [
            'station_id' => $stationB->id,
            'step' => 1,
            'code' => 'FINAL-SN-999',
            'rescan' => 'FINAL-SN-999',
        ])->assertOk()->assertJsonPath('data.pending_rescan', false)->assertJsonPath('data.unit.sn', 'FINAL-SN-999');

        // Cross-tenant 404
        $foreignOp = $this->userInOtherTenant(Execution::OPERATE);
        $this->app['session']->flush();
        $this->app['auth']->forgetGuards();
        $this->actingAs($foreignOp, 'web');
        $this->postJson(self::API."/orders/units/{$unit2}/label-reprint", [
            'station_id' => $stationB->id,
            'mode' => 'readable',
            'scan' => 'FINAL-SN-999',
            'reason' => 'Foreign',
            'request_key' => (string) Str::uuid(),
        ])->assertNotFound();
        $this->postJson(self::API."/orders/units/{$unit2}/bind-final-sn", [
            'station_id' => $stationB->id,
            'step' => 1,
            'code' => 'FINAL-SN-888',
        ])->assertNotFound();
        $this->postJson(self::API.'/orders/execution/return-station', [
            'unit_id' => $unit2,
            'step' => 1,
            'station_id' => $stationB->id,
            'reason' => 'Foreign',
        ])->assertNotFound();
    }

    public function test_warehouse_returns_supplement_write_off_and_close_voucher_endpoints(): void
    {
        $this->prepareVoucherFixture();
        $order = $this->releaseOrder(4);
        $lot = $this->stockLot('WH-EDGE-LOT', stockQuantity: 10);
        $voucher = Voucher::where('work_order_id', $order->id)->sole();
        $line = $voucher->lines()->sole();
        $warehouse = $this->useFixtureRole('receiving');
        $voucherUrl = self::API."/warehouse/vouchers/{$voucher->id}";

        // Guest 401
        $this->app['session']->flush();
        $this->app['auth']->forgetGuards();
        $this->actingAsGuest('web');
        $this->postJson(self::API.'/warehouse/returns', [])->assertUnauthorized();
        $this->postJson(self::API.'/warehouse/transfers/1/supplement', [])->assertUnauthorized();
        $this->postJson($voucherUrl.'/close')->assertUnauthorized();

        // Issue 4 units via warehouse, short-receive 3 via operator -> discrepancy status
        $issued = $this->useFixtureRole('receiving')->postJson("{$voucherUrl}/lines/{$line->id}/issue", [
            'lot' => $lot->lot_number,
            'quantity' => '4.000',
            'reference' => 'WH-ISS-1',
        ])->assertOk()->json('data');
        $transferId = $issued['execution_transfers'][0]['id'];

        $this->useFixtureRole('operator')->postJson("{$voucherUrl}/lines/{$line->id}/receive", [
            'lot' => $lot->lot_number,
            'quantity' => '3.000',
            'transfer_id' => $transferId,
            'discrepancy_reason' => '1 short at bench',
        ])->assertOk()->assertJsonPath('data.status', 'discrepancy');

        // Wrong-role checks
        $this->useFixtureRole('receiving')->postJson(self::API."/warehouse/transfers/{$transferId}/supplement", [
            'lot' => $lot->lot_number,
            'quantity' => '1.000',
            'reference' => 'SUP-FORBID',
            'reason' => 'Warehouse cannot supplement',
        ])->assertForbidden();
        $this->useFixtureRole('operator')->postJson(self::API."/warehouse/transfers/{$transferId}/write-off", [
            'lot' => $lot->lot_number,
            'quantity' => '1.000',
            'reference' => 'WO-FORBID',
            'reason' => 'Operator cannot write off',
        ])->assertForbidden();
        $this->postJson(self::API.'/warehouse/returns', [
            'transfer_id' => $transferId,
            'lot' => $lot->lot_number,
            'quantity' => '1.000',
            'reference' => 'RET-FORBID',
            'reason' => 'Operator cannot post return',
        ])->assertForbidden();
        $this->postJson($voucherUrl.'/close')->assertForbidden();

        // 422 validation checks
        $this->postJson(self::API."/warehouse/transfers/{$transferId}/supplement", [])
            ->assertUnprocessable()->assertJsonValidationErrors(['lot', 'quantity', 'reference', 'reason']);
        $this->useFixtureRole('receiving')->postJson(self::API.'/warehouse/returns', [])
            ->assertUnprocessable()->assertJsonValidationErrors(['transfer_id', 'lot', 'quantity', 'reference', 'reason']);

        // Domain edge: cannot close voucher while discrepancy pending
        $this->postJson($voucherUrl.'/close')->assertUnprocessable()->assertJsonValidationErrors('execution');

        // Domain edge: supplement exceeding pending discrepancy (1.0) fails
        $this->useFixtureRole('operator')->postJson(self::API."/warehouse/transfers/{$transferId}/supplement", [
            'lot' => $lot->lot_number,
            'quantity' => '2.000',
            'reference' => 'SUP-OVER',
            'reason' => 'Too much',
        ])->assertUnprocessable()->assertJsonValidationErrors('execution');

        // Happy path: supplement 1.0 -> settles discrepancy -> voucher becomes received
        $supplemented = $this->postJson(self::API."/warehouse/transfers/{$transferId}/supplement", [
            'lot' => $lot->lot_number,
            'quantity' => '1.000',
            'reference' => 'SUP-OK',
            'reason' => 'Found remaining piece',
        ])->assertOk();
        $this->assertEquals(1.0, (float) $supplemented->json('data.supplemented_qty'));
        // Idempotent replay of supplement
        $this->postJson(self::API."/warehouse/transfers/{$transferId}/supplement", [
            'lot' => $lot->lot_number,
            'quantity' => '1.000',
            'reference' => 'SUP-OK',
            'reason' => 'Found remaining piece',
        ])->assertOk();
        $this->assertSame('received', $voucher->fresh()->status);

        // Return 1.0 back to warehouse: happy path (201), replay (200), reason mismatch (409), over-return (422)
        $returnPayload = [
            'transfer_id' => $transferId,
            'voucher_id' => $voucher->id,
            'lot' => $lot->lot_number,
            'quantity' => '1.000',
            'reference' => 'RET-OK-1',
            'reason' => 'Unused material return',
        ];
        $this->useFixtureRole('receiving')->postJson(self::API.'/warehouse/returns', $returnPayload)
            ->assertCreated()->assertJsonPath('data.reference', 'RET-OK-1');
        $this->postJson(self::API.'/warehouse/returns', $returnPayload)->assertOk();
        $this->postJson(self::API.'/warehouse/returns', [...$returnPayload, 'reason' => 'Different reason'])
            ->assertConflict()->assertJsonPath('code', 'IDEMPOTENCY_MISMATCH');
        $this->postJson(self::API.'/warehouse/returns', [
            ...$returnPayload,
            'quantity' => '5.000',
            'reference' => 'RET-OVER',
        ])->assertUnprocessable()->assertJsonValidationErrors('execution');

        // Close voucher
        $this->postJson($voucherUrl.'/close')->assertOk()->assertJsonPath('data.status', 'closed');

        // Emergency reissue write-off + exception_reason close
        $lotEmergency = $this->stockLot('WH-EMERG-LOT', stockQuantity: 4);
        $unit = SerialUnit::create([
            'tenant_id' => $order->tenant_id,
            'work_order_id' => $order->id,
            'batch_id' => Batch::factory()->create(['work_order_id' => $order->id])->id,
            'psn' => 'WH-EMERG-UNIT',
            'status' => SerialUnit::STATUS_IN_PRODUCTION,
        ]);
        $cardId = DB::table('execution_cards')->insertGetId([
            'serial_unit_id' => $unit->id,
            'batch_id' => $unit->batch_id,
            'work_order_id' => $order->id,
            'release_id' => $order->execution_release_id,
            'ordinal' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $case = ExecutionBadPartCase::create([
            'tenant_id' => $order->tenant_id,
            'case_no' => 'BP-EMERG-1',
            'work_order_id' => $order->id,
            'serial_unit_id' => $unit->id,
            'card_id' => $cardId,
            'material_id' => $lotEmergency->material_id,
            'material_code' => $this->fixture['material']->code,
            'material_revision' => 'A',
            'step_no' => 1,
            'quantity' => 1,
            'status' => ExecutionBadPartCase::QUARANTINED,
            'quarantine_scanned_at' => now(),
            'defect_reason' => 'Bad pump',
            'reported_by' => $this->fixture['users']['operator']->id,
            'reported_at' => now(),
        ]);
        $emergVoucher = app(MaterialVoucherService::class)->createEmergencyReissue($case, $this->fixture['users']['operator'], 1);
        $emergLine = $emergVoucher->lines()->sole();
        $emergIssued = $this->useFixtureRole('receiving')->postJson(self::API."/warehouse/vouchers/{$emergVoucher->id}/lines/{$emergLine->id}/issue", [
            'lot' => $lotEmergency->lot_number,
            'quantity' => '1.000',
            'reference' => 'EMERG-ISS',
        ])->assertOk()->json('data.execution_transfers.0.id');
        $this->useFixtureRole('operator')->postJson(self::API."/warehouse/vouchers/{$emergVoucher->id}/lines/{$emergLine->id}/receive", [
            'lot' => $lotEmergency->lot_number,
            'quantity' => '0.000',
            'transfer_id' => $emergIssued,
            'discrepancy_reason' => 'Lost in transit',
        ])->assertOk();
        $writtenOff = $this->useFixtureRole('receiving')->postJson(self::API."/warehouse/transfers/{$emergIssued}/write-off", [
            'lot' => $lotEmergency->lot_number,
            'quantity' => '1.000',
            'reference' => 'EMERG-WO',
            'reason' => 'Confirmed lost',
        ])->assertOk();
        $this->assertEquals(1.0, (float) $writtenOff->json('data.written_off_qty'));

        // Closing emergency write-off requires exception_reason
        $this->postJson(self::API."/warehouse/vouchers/{$emergVoucher->id}/close")
            ->assertUnprocessable()->assertJsonValidationErrors('execution');
        $this->postJson(self::API."/warehouse/vouchers/{$emergVoucher->id}/close", [
            'exception_reason' => 'Replacement abandoned after loss',
        ])->assertOk()->assertJsonPath('data.status', 'closed');
        $this->assertSame(ExecutionBadPartCase::CANCELLED, $case->fresh()->status);

        // Cross-tenant 404
        $foreignWarehouse = $this->userInOtherTenant(\App\Support\InspectionPermissions::RECEIVE);
        $foreignOp = $this->userInOtherTenant(Execution::MATERIAL_SIGN);
        $this->app['session']->flush();
        $this->app['auth']->forgetGuards();
        $this->actingAs($foreignWarehouse, 'web')->postJson(self::API.'/warehouse/returns', $returnPayload)->assertNotFound();
        $this->postJson($voucherUrl.'/close')->assertNotFound();
        $this->actingAs($foreignOp, 'web')->postJson(self::API."/warehouse/transfers/{$transferId}/supplement", [
            'lot' => $lot->lot_number,
            'quantity' => '1.000',
            'reference' => 'FOREIGN-SUP',
            'reason' => 'Foreign',
        ])->assertNotFound();
    }

    public function test_settings_certifications_crud_and_extracted_form_request_guards(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $tenantA = Tenant::factory()->create();
        $tenantB = Tenant::factory()->create();

        $adminA = User::factory()->admin()->create(['tenant_id' => $tenantA->id, 'account_type' => 'user', 'force_password_change' => false]);
        $supervisorA = User::factory()->create(['tenant_id' => $tenantA->id, 'account_type' => 'user', 'force_password_change' => false]);
        $supervisorA->assignRole('Supervisor');
        $supervisorA->givePermissionTo(Execution::SUPERVISE);
        $operatorA = User::factory()->create(['tenant_id' => $tenantA->id, 'account_type' => 'user', 'force_password_change' => false]);
        $operatorA->assignRole('Operator');
        $workstationA = User::factory()->create(['tenant_id' => $tenantA->id, 'account_type' => 'workstation', 'force_password_change' => false]);
        $forcedA = User::factory()->admin()->create(['tenant_id' => $tenantA->id, 'account_type' => 'user', 'force_password_change' => true]);
        $adminB = User::factory()->admin()->create(['tenant_id' => $tenantB->id, 'account_type' => 'user', 'force_password_change' => false]);

        $base = self::API.'/settings/certifications';

        // 1. Guest (401)
        $this->getJson($base)->assertUnauthorized();
        $this->postJson($base, [])->assertUnauthorized();
        $this->deleteJson($base.'/1')->assertUnauthorized();

        // 2. Wrong-role / forced password change / workstation (403)
        foreach ([$operatorA, $workstationA, $forcedA] as $denied) {
            $this->actingAs($denied, 'web')->getJson($base)->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');
            $this->postJson($base, [
                'user_id' => $operatorA->id,
                'cert_code' => 'ELEC',
                'cert_name' => '电工证',
                'valid_until' => '2027-12-31',
            ])->assertForbidden();
            $this->deleteJson($base.'/1')->assertForbidden();
        }

        // 3. 422 Validation + CoreRequest unknown field guard
        $this->actingAs($supervisorA, 'web')->getJson($base.'?user_id=0')->assertUnprocessable()->assertJsonValidationErrors('user_id');
        $this->postJson($base, [])->assertUnprocessable()->assertJsonValidationErrors(['user_id', 'cert_code', 'cert_name', 'valid_until']);
        $this->postJson($base, [
            'user_id' => $operatorA->id,
            'cert_code' => 'ELEC',
            'cert_name' => '电工证',
            'valid_until' => '2027/12/31',
            'tenant_id' => $tenantB->id,
        ])->assertUnprocessable()->assertJsonValidationErrors(['valid_until', 'tenant_id']);

        // Domain edge: workstation user within same tenant cannot receive personal certification (404)
        $this->postJson($base, [
            'user_id' => $workstationA->id,
            'cert_code' => 'ELEC',
            'cert_name' => '电工证',
            'valid_until' => '2027-12-31',
        ])->assertNotFound();

        // 4. Happy path create, upsert, list, filter, delete
        $created = $this->postJson($base, [
            'user_id' => $operatorA->id,
            'cert_code' => 'ELEC',
            'cert_name' => '高压电工证',
            'cert_no' => 'CERT-001',
            'valid_until' => '2027-06-30',
        ])->assertOk()->assertJsonPath('data.cert_name', '高压电工证')->json('data');

        // Upsert updates existing (user_id, cert_code) without creating duplicate
        $this->actingAs($adminA, 'web')->postJson($base, [
            'user_id' => $operatorA->id,
            'cert_code' => 'ELEC',
            'cert_name' => '特种电工证',
            'cert_no' => null,
            'valid_until' => '2028-01-01',
        ])->assertOk()->assertJsonPath('data.id', $created['id'])->assertJsonPath('data.cert_name', '特种电工证');

        $this->getJson($base.'?user_id='.$operatorA->id)->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.valid_until', '2028-01-01');

        // 5. Cross-tenant (404 & list isolation)
        $this->actingAs($adminB, 'web')->getJson($base)->assertOk()->assertJsonCount(0, 'data');
        $this->getJson($base.'?user_id='.$operatorA->id)->assertNotFound();
        $this->postJson($base, [
            'user_id' => $operatorA->id,
            'cert_code' => 'ELEC',
            'cert_name' => 'Cross tenant',
            'valid_until' => '2028-01-01',
        ])->assertNotFound();
        $this->deleteJson($base.'/'.$created['id'])->assertNotFound();
        $this->assertDatabaseHas('execution_user_certifications', ['id' => $created['id']]);

        // Delete & 404 on repeat
        $this->actingAs($supervisorA, 'web')->deleteJson($base.'/'.$created['id'])->assertOk()->assertJsonPath('data.id', $created['id']);
        $this->deleteJson($base.'/'.$created['id'])->assertNotFound();
        $this->assertDatabaseMissing('execution_user_certifications', ['id' => $created['id']]);

        // Verify extracted engineering & execution FormRequests reject unexpected fields & enforce auth-before-validation
        Storage::fake('local');
        $engineerA = User::factory()->create(['tenant_id' => $tenantA->id])->givePermissionTo(Execution::ENGINEER);
        $product = ProductType::factory()->create(['tenant_id' => $tenantA->id]);
        $template = ProcessTemplate::factory()->create(['tenant_id' => $tenantA->id, 'product_type_id' => $product->id]);
        $revision = ProductRevision::factory()->released()->create(['product_type_id' => $product->id, 'process_template_id' => $template->id]);

        $this->actingAs($engineerA, 'web')->postJson(self::API."/engineering/routes/{$revision->id}/apply-blueprint", [
            'blueprint' => 'cdu_125_full',
            'unexpected_field' => 'nope',
        ])->assertUnprocessable()->assertJsonValidationErrors('unexpected_field');

        $this->post(self::API."/engineering/routes/{$revision->id}/sop-media", [
            'step_id' => 'step_one',
            'photo' => UploadedFile::fake()->image('sop.png'),
            'unexpected_field' => 'nope',
        ], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('unexpected_field');

        $qualityA = User::factory()->create(['tenant_id' => $tenantA->id])->givePermissionTo(Execution::QUALITY);
        $this->actingAs($qualityA, 'web')->postJson(self::API."/engineering/routes/{$revision->id}/apply-blueprint", [
            'blueprint' => 'invalid_blueprint_id',
        ])->assertForbidden();

        // SopMediaRequest: 403 when user lacks 'view work orders' even on operator line, 422 on invalid unit_id
        $lineA = Line::factory()->create(['tenant_id' => $tenantA->id]);
        $orderA = WorkOrder::factory()->create(['tenant_id' => $tenantA->id, 'line_id' => $lineA->id, 'product_type_id' => $product->id]);
        $noViewUser = User::factory()->create(['tenant_id' => $tenantA->id])->givePermissionTo(Execution::OPERATE);
        $noViewUser->lines()->attach($lineA->id);
        $this->actingAs($noViewUser, 'web')->getJson(self::API."/orders/{$orderA->id}/sop-media/1?unit_id=bad")->assertForbidden();
        $operatorA->lines()->attach($lineA->id);
        $this->actingAs($operatorA, 'web')->getJson(self::API."/orders/{$orderA->id}/sop-media/1?unit_id=0")
            ->assertUnprocessable()->assertJsonValidationErrors('unit_id');
    }
}
