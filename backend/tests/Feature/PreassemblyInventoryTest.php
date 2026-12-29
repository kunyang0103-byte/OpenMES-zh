<?php

namespace Tests\Feature;

use App\Enums\RevisionLifecycle;
use App\Models\ProcessTemplate;
use App\Models\ProductRevision;
use App\Models\ProductType;
use App\Models\PurchaseOrderLine;
use App\Models\PurchaseReceipt;
use App\Models\ReceivingLocation;
use App\Models\SerialUnit;
use App\Models\TemplateStep;
use App\Models\Tenant;
use App\Models\Warehouse;
use App\Models\WorkOrder;
use App\Models\Workstation;
use App\Services\Execution\Execution;
use App\Services\Execution\PreassemblyInventory as Inventory;
use App\Services\Execution\PreassemblyRequirements;
use App\Services\Execution\RouteDesignService;
use App\Services\Execution\StandardActions;
use Database\Seeders\IssueTypesSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\ProcessInspectionFixture;
use Tests\Support\SerialExecutionFixture;
use Tests\TestCase;

class PreassemblyInventoryTest extends TestCase
{
    use RefreshDatabase;

    private array $fixture;

    private ProductRevision $module;

    private Workstation $branch;

    private array $feeder;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed([RolesAndPermissionsSeeder::class, IssueTypesSeeder::class]);
        $this->fixture = SerialExecutionFixture::install(ProcessInspectionFixture::PASSWORD);
        $this->branch = Workstation::create(['line_id' => $this->fixture['line']->id, 'code' => 'PA-BENCH', 'name' => '预装独立支线', 'is_active' => true]);
        $product = ProductType::create(['code' => 'PA-MODULE', 'name' => '通用泵阀模组', 'unit_of_measure' => '套', 'is_active' => true]);
        $template = ProcessTemplate::create(['product_type_id' => $product->id, 'name' => '通用模组预装', 'version' => 1, 'is_active' => true]);
        TemplateStep::create(['process_template_id' => $template->id, 'step_number' => 1, 'name' => '泵阀预装', 'workstation_id' => $this->branch->id]);
        $this->module = ProductRevision::create(['product_type_id' => $product->id, 'revision_code' => '01', 'process_template_id' => $template->id,
            'lifecycle_status' => RevisionLifecycle::Released, 'released_at' => now()]);
        $main = $this->fixture['revisions']['A'];
        $this->feeder = ['key' => 'pump_module', 'label' => '泵阀模组', 'responsible' => '支线装配', 'station' => $this->branch->id,
            'item_code' => 'PA-MODULE', 'revision' => '01', 'quantity' => 1, 'requires_quality' => true, 'bom_mode' => 'expanded'];
        $main->processTemplate->steps()->where('step_number', 2)->sole()->update(['config' => ['traveler' => [
            'class' => 'general', 'responsible' => '整机操作', 'stock_feeders' => [$this->feeder],
        ]]]);
        TemplateStep::create(['process_template_id' => $main->processTemplate->id, 'step_number' => 3,
            'name' => '并入后测试', 'workstation_id' => $this->fixture['stations'][1]->id]);
        $snapshot = SerialExecutionFixture::snapshot();
        $snapshot['boms'][0]['materials'][0]['step'] = 2;
        $snapshot['boms'][] = ['product' => 'PA-MODULE', 'revision' => '01', 'source_ref' => 'ERP-FIXTURE-MODULE',
            'materials' => [['code' => 'CDU-PUMP', 'revision' => 'A', 'qty' => 1, 'step' => 1]]];
        config(['execution.erp_snapshot_url' => 'https://erp.example.test/snapshot']);
        Http::preventStrayRequests();
        Http::fake(['erp.example.test/*' => Http::response($snapshot)]);
        $this->artisan('execution:sync-erp')->assertSuccessful();
        $rule = ['number' => 1, 'timed' => false, 'critical' => false, 'test' => false, 'ipqc_every' => 0, 'checks' => []];
        foreach ([[$this->module, [$rule]], [$main, [$rule, [...$rule, 'number' => 2], [...$rule, 'number' => 3, 'test' => true]]]] as [$revision, $rules]) {
            $this->act('engineer', 'configure', ['revision_id' => $revision->id, 'rules' => $rules, 'fqc' => ['外观']]);
            $this->act('quality', 'approve-recipe', ['revision_id' => $revision->id]);
        }
        foreach ([...$this->fixture['stations'], $this->branch] as $station) {
            $this->act('supervisor', 'qualify', ['person_id' => $this->fixture['users']['operator']->id, 'station_id' => $station->id,
                'expiry' => today()->addYear()->toDateString()]);
        }
    }

    public function test_quarantine_location_is_hidden_and_cannot_be_submitted_through_web_or_api(): void
    {
        $location = ReceivingLocation::where('code', 'CDU-R01')->sole();
        $location->update(['is_quarantine' => true]);
        $otherWarehouse = Warehouse::factory()->create(['tenant_id' => Tenant::factory()->create()->id]);
        $foreign = ReceivingLocation::create(['warehouse_id' => $otherWarehouse->id, 'tenant_id' => $otherWarehouse->tenant_id,
            'code' => 'PA-OTHER', 'name' => '其他租户交接位', 'is_active' => true]);
        $this->as('pmc')->get('/preassembly')->assertOk()->assertInertia(fn ($page) => $page
            ->has('locations', 1)->where('locations.0.code', 'CDU-F01'));
        $option = $this->getJson('/api/mes/v1/preassembly/catalog')->assertOk()
            ->assertJsonCount(1, 'data.locations')->assertJsonPath('data.locations.0.code', 'CDU-F01')->json('data.options.0.option');
        $request = ['request_id' => (string) Str::uuid(), 'quantity' => 1, 'location' => $location->id, 'option' => $option];
        $endpoint = '/api/mes/v1/preassembly/batches';
        $error = '预装交接库位不能使用质量隔离区库位。';
        $this->post('/preassembly/batches', $request)->assertSessionHasErrors(['execution' => $error]);
        $this->postJson($endpoint, $request)->assertUnprocessable()->assertJsonPath('errors.execution.0', $error);
        $this->postJson($endpoint, [...$request, 'location' => $foreign->id])->assertNotFound();
        $location->update(['is_active' => false]);
        $this->postJson($endpoint, $request)->assertNotFound();
        $this->assertDatabaseCount(Inventory::BATCHES, 0);
        $this->assertDatabaseCount('work_orders', 0);

        $location->update(['is_active' => true, 'is_quarantine' => false]);
        $this->as('operator')->postJson($endpoint, $request)->assertForbidden();
        $id = $this->as('pmc')->postJson($endpoint, $request)->assertCreated()->assertJsonPath('data.location', $location->id)->json('data.id');
        $this->postJson($endpoint, $request)->assertCreated()->assertJsonPath('data.id', $id);
        $this->assertDatabaseCount(Inventory::BATCHES, 1);
        $this->assertDatabaseCount('work_orders', 1);
    }

    #[TestWith(['web'])]
    #[TestWith(['quarantine'])]
    #[TestWith(['recover'])]
    public function test_stock_before_main_order_release_and_explicit_reallocation_have_one_physical_destination(string $mode): void
    {
        $location = ReceivingLocation::where('code', 'CDU-R01')->sole();
        $pmc = $this->fixture['users']['pmc'];
        $this->as('pmc')->get('/preassembly')->assertOk()->assertInertia(fn ($page) => $page->component('production/Preassembly')->has('catalog', 1));
        $option = app(Inventory::class)->catalog($pmc)->sole()['option'];
        $request = ['request_id' => (string) Str::uuid(), 'quantity' => 1, 'location' => $location->id, 'option' => $option];
        $this->post('/preassembly/batches', $request)->assertRedirect()->assertSessionHasNoErrors();
        $this->post('/preassembly/batches', $request)->assertRedirect()->assertSessionHasNoErrors();
        $batch = DB::table(Inventory::BATCHES)->sole();
        $this->assertNull($batch->requested_release_id);
        $this->assertDatabaseCount('work_orders', 1);

        $mainA = $this->main('ASSEMBLY-A', 2);
        $mainB = $this->main('ASSEMBLY-B', 2);
        $plan = Execution::plan($mainA->execution_release_id);
        $original = $plan['bom'];
        $this->assertSame('CDU-PUMP', $original[0]['code']);
        $this->assertSame([], $plan['direct_bom']);
        $this->assertSame($this->module->id, $plan['steps'][1]['traveler']['stock_feeders'][0]['product_revision_id']);
        $this->as('pmc')->get('/preassembly?work_order='.$mainA->id)->assertOk()->assertInertia(fn ($page) => $page->where('demands.0.shortage', 2));
        $targetA = ['target_order' => $mainA->id, 'release' => $mainA->execution_release_id, 'step' => 2, 'feeder' => $this->feeder['key']];
        $targetB = [...$targetA, 'target_order' => $mainB->id, 'release' => $mainB->execution_release_id];
        $this->post('/preassembly/batches', [...$targetB, ...array_diff_key($request, ['option' => true]), 'request_id' => (string) Str::uuid()])
            ->assertRedirect()->assertSessionHasNoErrors();
        $targeted = DB::table(Inventory::BATCHES)->where('requested_release_id', $mainB->execution_release_id)->sole();
        $this->assertSame(1, (int) $targeted->planned_qty);

        // Only the branch work order signs for and binds the ERP internal material.
        $lot = $this->receivePump();
        $this->act('receiving', 'dispatch-material', ['order_id' => $batch->work_order_id, 'lot' => $lot, 'quantity' => 1, 'reference' => 'PA-ISSUE']);
        $transfer = DB::table('execution_transfers')->where('reference', 'PA-ISSUE')->sole();
        $this->act('operator', 'sign-material', ['order_id' => $batch->work_order_id, 'transfer_id' => $transfer->id, 'lot' => $lot, 'quantity' => 1]);
        $this->act('operator', 'launch', ['order_id' => $batch->work_order_id, 'psn' => 'MODULE-1', 'station_id' => $this->branch->id]);
        $this->as('operator')->post('/preassembly/batches/'.$batch->id.'/receive', ['serial' => 'MODULE-1'])->assertSessionHasErrors('execution');
        $this->act('operator', 'bind', ['serial' => 'MODULE-1', 'station_id' => $this->branch->id, 'lot' => $lot, 'quantity' => 1]);
        $this->act('operator', 'finish', ['serial' => 'MODULE-1', 'station_id' => $this->branch->id, 'number' => 1, 'checks' => []]);
        $location->update(['is_quarantine' => true]);
        $this->postJson('/api/mes/v1/preassembly/batches/'.$batch->id.'/receive', ['serial' => 'MODULE-1'])
            ->assertUnprocessable()->assertJsonPath('errors.execution.0', '交接位已停用或为隔离库位。');
        $this->assertDatabaseCount(Inventory::PARTS, 0);
        $this->assertDatabaseHas(Inventory::BATCHES, ['id' => $batch->id, 'status' => 'open']);
        $location->update(['is_quarantine' => false]);
        $this->post('/preassembly/batches/'.$batch->id.'/receive', ['serial' => 'MODULE-1'])->assertRedirect()->assertSessionHasNoErrors();
        $this->post('/preassembly/batches/'.$batch->id.'/receive', ['serial' => 'MODULE-1'])->assertRedirect()->assertSessionHasNoErrors();
        $part = DB::table(Inventory::PARTS)->sole();
        $this->assertDatabaseHas(Inventory::BATCHES, ['id' => $batch->id, 'status' => 'inspection']);
        $allocation = ['batch' => $batch->id, 'request_id' => (string) Str::uuid(), 'quantity' => 1, 'reason' => '计划预留'];
        $this->as('pmc')->post('/preassembly/allocations', [...$targetA, ...$allocation])->assertSessionHasErrors('execution');
        $this->as('operator')->post('/preassembly/batches/'.$batch->id.'/inspect', ['passed' => true, 'note' => '尺寸与功能合格'])->assertForbidden();
        $this->as('quality')->post('/preassembly/batches/'.$batch->id.'/inspect', ['passed' => true, 'note' => '尺寸与功能合格'])->assertSessionHasNoErrors();
        $this->as('pmc')->post('/preassembly/allocations', [...$targetA, ...$allocation])->assertSessionHasNoErrors();
        $this->post('/preassembly/allocations', [...$targetA, ...$allocation])->assertSessionHasNoErrors();
        $this->postJson('/api/mes/v1/preassembly/allocations', [...$targetA, ...$allocation])->assertOk()
            ->assertJsonPath('data.reservations.0.feeder_key', 'pump_module')
            ->assertJsonPath('data.reservations.0.feeder_label', '泵阀模组');
        $source = DB::table(Inventory::RESERVATIONS)->sole();
        $this->post('/preassembly/allocations', [...$targetB, ...$allocation, 'request_id' => (string) Str::uuid()])->assertSessionHasErrors('execution');
        $this->get('/preassembly?'.http_build_query(['work_order' => $mainB->id, ...$targetB]))->assertOk()
            ->assertInertia(fn ($page) => $page->has('demands.0.batches.0.reservations', 1));
        $move = [...$targetB, ...$allocation, 'from' => $source->id, 'reason' => '调整优先级后转给订单 B', 'request_id' => (string) Str::uuid()];
        $this->post('/preassembly/allocations', $move)->assertSessionHasNoErrors();
        $this->post('/preassembly/allocations', $move)->assertSessionHasNoErrors();
        $this->assertDatabaseCount(Inventory::EVENTS, 2);
        $this->assertDatabaseHas(Inventory::RESERVATIONS, ['id' => $source->id, 'remaining_qty' => 0]);

        foreach ([$mainA, $mainB] as $main) {
            $serial = 'MAIN-'.$main->id;
            $first = ['serial' => $serial, 'number' => 1, 'station_id' => $this->fixture['stations'][0]->id, 'checks' => ['已阅读作业指导']];
            $this->act('operator', 'launch', ['order_id' => $main->id, 'psn' => $serial, 'station_id' => $first['station_id']]);
            $this->act('operator', 'finish', $first);
            $merge = ['serial' => $serial, 'number' => 2, 'station_id' => $this->fixture['stations'][1]->id, 'checks' => []];
            $this->act('operator', 'finish', $merge, false);
            $this->act('operator', 'finish', [...$merge, 'stock_feeders' => [$this->feeder['key'] => [$part->code]]], $main->is($mainB));
        }
        $destination = SerialUnit::where('psn', 'MAIN-'.$mainB->id)->sole();
        $this->act('operator', 'finish', [...$merge, 'stock_feeders' => [$this->feeder['key'] => [$part->code]]]);
        $this->assertDatabaseCount(Inventory::BINDINGS, 1);
        $this->assertDatabaseCount('execution_transfers', 1);
        $this->assertSame(0, app(Inventory::class)->available(DB::table(Inventory::BATCHES)->find($batch->id)));
        $this->get('/preassembly?batch='.$batch->id)->assertOk()->assertInertia(fn ($page) => $page->where('batch.parts.data.0.code', $part->code)->has('batch.events.data', 2));
        $this->get('/preassembly?code='.$part->code)->assertOk()->assertInertia(fn ($page) => $page
            ->where('trace.source.psn', 'MODULE-1')->where('trace.destination.order_id', $mainB->id)->where('trace.destination.id', $destination->id));
        $this->get('/preassembly/labels/'.$part->code)->assertOk()->assertHeader('Content-Type', 'image/svg+xml');
        $this->get('/operator/work-order/'.$mainB->id.'/traveler?unit='.$destination->id)->assertOk()
            ->assertInertia(fn ($page) => $page->where('passes.1.production_record.stock_feeders.pump_module.0', $part->code));

        // Replace the original module through an existing rework order and signed recovery disposition.
        $oldBinding = DB::table(Inventory::BINDINGS)->sole();
        $mainSerial = $destination->psn;
        $this->act('quality', 'rework', ['serial' => $mainSerial, 'number' => 2, 'test_step' => 3, 'reason' => '需要更换泵阀模组']);
        $this->act('operator', 'claim', ['serial' => $mainSerial]);
        $remove = ['serial' => $mainSerial, 'station' => $this->fixture['stations'][1]->id, 'code' => $part->code, 'reason' => '原模组异常'];
        $detachUrl = '/preassembly/bindings/'.$oldBinding->id.'/detach';
        $this->post($detachUrl, [...$remove, 'code' => 'WRONG-MODULE'])->assertSessionHasErrors('execution');
        $this->post($detachUrl, $remove)->assertRedirect()->assertSessionHasNoErrors();
        $this->post($detachUrl, $remove)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('execution_component_recoveries', ['preassembly_binding_id' => $oldBinding->id, 'decision' => null]);
        $this->act('operator', 'repair', ['serial' => $mainSerial, 'reason' => '复检后更换'], false);
        $this->get('/preassembly?code='.$part->code)->assertOk()->assertInertia(fn ($page) => $page->where('trace.destination.id', $destination->id)
            ->where('trace.decision', null)->has('trace.detached_at'));

        if ($mode === 'web') {
            $signatureUrl = '/production-containment/stock-preassembly-decide/'.$oldBinding->id;
            $decision = ['reason' => '原件异常，隔离审结并批准更换'];
            $challenge = $this->as('quality')->postJson($signatureUrl.'/challenge', $decision)->assertOk()->json('challenge');
            $this->withCookie(config('session.cookie'), session()->getId());
            $this->post($signatureUrl.'/sign', [...$decision, 'quality_challenge' => $challenge, 'quality_method' => 'password',
                'quality_credential' => ProcessInspectionFixture::PASSWORD])->assertRedirect()->assertSessionHasNoErrors();
        } else {
            $url = '/api/mes/v1/preassembly/bindings/'.$oldBinding->id.'/disposition';
            $body = ['unit_id' => $destination->id, 'code' => $part->code, 'decision' => $mode, 'reason' => '独立复检确认'];
            $this->as('operator')->postJson($url.'/signature', $body)->assertForbidden();
            $this->as('quality')->postJson($url.'/signature', ['decision' => 'unknown'] + $body)->assertUnprocessable();
            $this->postJson($url.'/signature', ['code' => 'WRONG-MODULE'] + $body)->assertUnprocessable();
            $this->postJson($url.'/signature', ['unit_id' => $destination->id + 1000] + $body)->assertNotFound();
            $challenge = $this->postJson($url.'/signature', $body)->assertOk()->json('data.challenge');
            $this->withCredentials()->withCookie(config('session.cookie'), session()->getId());
            $body += ['quality_challenge' => $challenge, 'quality_method' => 'password', 'quality_credential' => ProcessInspectionFixture::PASSWORD];
            $this->postJson($url, ['decision' => $mode === 'recover' ? 'quarantine' : 'recover'] + $body)
                ->assertConflict()->assertJsonPath('code', 'STALE_SIGNATURE');
            $headers = ['Idempotency-Key' => (string) Str::uuid()];
            $this->postJson($url, $body, $headers)->assertOk()->assertJsonPath('data.decision', $mode);
            $this->postJson($url, $body, $headers)->assertOk()->assertJsonPath('data.binding_id', $oldBinding->id);
            $this->assertSame(1, DB::table('execution_signatures')->where('action', 'stock-preassembly-decide')->count());
            $this->postJson($url.'/signature', $body)->assertUnprocessable();
            if ($mode === 'recover') {
                $this->assertDatabaseHas('execution_component_recoveries', ['preassembly_binding_id' => $oldBinding->id, 'decision' => 'released']);
                $this->act('operator', 'repair', ['serial' => $mainSerial, 'reason' => '复检后复装原件']);
                $this->act('operator', 'finish', [...$merge, 'stock_feeders' => [$this->feeder['key'] => [$part->code]]]);
                $this->assertDatabaseCount(Inventory::BINDINGS, 1);
                $this->assertDatabaseHas(Inventory::BINDINGS, ['id' => $oldBinding->id, 'card_id' => $oldBinding->card_id, 'detached_at' => null]);
                $this->assertSame(0, app(Inventory::class)->available(DB::table(Inventory::BATCHES)->find($batch->id)));
                $this->assertDatabaseCount('execution_transfers', 1);

                return;
            }
        }
        $this->assertDatabaseHas('execution_component_recoveries', ['preassembly_binding_id' => $oldBinding->id,
            'decision' => 'rejected', 'decided_by' => $this->fixture['users']['quality']->id]);
        $this->act('operator', 'repair', ['serial' => $mainSerial, 'reason' => '已判隔离，扫码装入新件']);

        $this->act('receiving', 'dispatch-material', ['order_id' => $targeted->work_order_id, 'lot' => $lot, 'quantity' => 1, 'reference' => 'PA-REPLACE-ISSUE']);
        $secondTransfer = DB::table('execution_transfers')->where('reference', 'PA-REPLACE-ISSUE')->sole();
        $this->act('operator', 'sign-material', ['order_id' => $targeted->work_order_id, 'transfer_id' => $secondTransfer->id, 'lot' => $lot, 'quantity' => 1]);
        $this->act('operator', 'launch', ['order_id' => $targeted->work_order_id, 'psn' => 'MODULE-2', 'station_id' => $this->branch->id]);
        $this->act('operator', 'bind', ['serial' => 'MODULE-2', 'station_id' => $this->branch->id, 'lot' => $lot, 'quantity' => 1]);
        $this->act('operator', 'finish', ['serial' => 'MODULE-2', 'station_id' => $this->branch->id, 'number' => 1, 'checks' => []]);
        $this->post('/preassembly/batches/'.$targeted->id.'/receive', ['serial' => 'MODULE-2'])->assertSessionHasNoErrors();
        $newPart = DB::table(Inventory::PARTS)->where('preassembly_batch_id', $targeted->id)->sole();
        $this->as('quality')->post('/preassembly/batches/'.$targeted->id.'/inspect', ['passed' => true, 'note' => '更换件合格'])->assertSessionHasNoErrors();
        $this->as('pmc')->post('/preassembly/allocations', [...$targetB, ...$allocation, 'batch' => $targeted->id,
            'request_id' => (string) Str::uuid(), 'reason' => '返工预留合格新件'])->assertSessionHasNoErrors();
        $this->act('operator', 'finish', [...$merge, 'stock_feeders' => [$this->feeder['key'] => [$part->code]]], false);
        $this->act('operator', 'finish', [...$merge, 'stock_feeders' => [$this->feeder['key'] => [$newPart->code]]]);
        $this->assertDatabaseCount(Inventory::BINDINGS, 2);
        $this->assertDatabaseHas(Inventory::BINDINGS, ['preassembly_part_id' => $newPart->id, 'card_id' => $oldBinding->card_id, 'detached_at' => null]);
        $this->assertNotNull(DB::table(Inventory::BINDINGS)->where('id', $oldBinding->id)->value('detached_at'));
        $this->assertSame(0, app(Inventory::class)->available(DB::table(Inventory::BATCHES)->find($batch->id)));
        $this->assertDatabaseCount('execution_transfers', 2);
    }

    public function test_reservations_read_labels_from_the_matching_release_step_and_feeder_in_bulk(): void
    {
        $this->as('pmc');
        $base = '/api/mes/v1/preassembly';
        $option = $this->getJson($base.'/catalog')->assertOk()->json('data.options.0.option');
        $batch = $this->postJson($base.'/batches', ['request_id' => (string) Str::uuid(), 'quantity' => 1,
            'location' => ReceivingLocation::where('code', 'CDU-R01')->sole()->id, 'option' => $option,
        ])->assertCreated()->json('data.id');
        $first = $this->main('PA-FIRST', 1)->execution_release_id;
        $second = $this->main('PA-SECOND', 1)->execution_release_id;
        $plan = Execution::plan($first);
        $plan['steps'][0]['traveler']['stock_feeders'] = [['key' => 'pump_module', 'label' => '预装泵体']];
        $plan['steps'][1]['traveler']['stock_feeders'] = [
            ['key' => 'install', 'label' => '装机复核'], ['key' => 'pump_module', 'label' => '安装泵体'],
        ];
        DB::table('execution_releases')->where('id', $first)->update(['plan' => Execution::json($plan)]);
        foreach ([[$first, 1, 'pump_module'], [$first, 2, 'install'], [$first, 2, 'pump_module'],
            [$second, 2, 'pump_module'], [$second, 2, 'install']] as [$release, $step, $key]) {
            DB::table(Inventory::RESERVATIONS)->insert(['preassembly_batch_id' => $batch, 'release_id' => $release,
                'step_no' => $step, 'feeder_key' => $key, 'remaining_qty' => 0]);
        }

        $planReads = 0;
        DB::listen(function (QueryExecuted $query) use (&$planReads) {
            if (str_contains($query->sql, 'from "execution_releases"')) {
                $planReads++;
            }
        });
        $rows = $this->getJson($base.'/batches/'.$batch)->assertOk()->assertJsonCount(5, 'data.reservations')
            ->assertJsonMissingPath('data.reservations.0.plan')->json('data.reservations');
        $this->assertSame(['预装泵体', '装机复核', '安装泵体', '泵阀模组', null], array_column($rows, 'feeder_label'));
        $this->assertSame(['pump_module', 'install', 'pump_module', 'pump_module', 'install'], array_column($rows, 'feeder_key'));
        $this->assertSame(1, $planReads);
    }

    public function test_expanded_bom_must_cover_exact_branch_internal_quantities(): void
    {
        $main = $this->fixture['revisions']['A'];
        $rows = json_decode(DB::table('execution_boms')->where('product_revision_id', $main->id)->value('materials'), true);
        $steps = [['number' => 2, 'station' => $this->fixture['stations'][1]->id, 'traveler' => ['stock_feeders' => [$this->feeder]]]];
        [, $direct] = app(PreassemblyRequirements::class)->split([[...$rows[0], 'qty' => 2.5]], $steps, $main);
        $this->assertSame(1.5, $direct[0]['qty']);

        $this->expectException(ValidationException::class);
        app(PreassemblyRequirements::class)->split([[...$rows[0], 'qty' => 0.5]], $steps, $main);
    }

    public function test_catalog_includes_current_published_route_with_no_main_order_and_branch_needs_no_legacy_recipe(): void
    {
        $main = $this->fixture['revisions']['A'];
        $this->storeRoute($this->module, 1, [['station' => $this->branch->id, 'traveler' => []]]);
        DB::table('execution_recipes')->where('product_revision_id', $this->module->id)->delete();
        $oldStep = ['station' => $this->fixture['stations'][1]->id, 'traveler' => ['stock_feeders' => [[...$this->feeder, 'label' => '上一版本']]]];
        $this->storeRoute($main, 1, [$oldStep]);
        $this->storeRoute($main, 2, [[...$oldStep, 'traveler' => ['stock_feeders' => [[...$this->feeder, 'label' => '新发布版本']]]]]);
        $this->storeRoute($main, 0, [[...$oldStep, 'traveler' => ['stock_feeders' => [[...$this->feeder, 'label' => '草案']]]]]);

        $this->as('pmc')->get('/preassembly')->assertOk()->assertInertia(fn ($page) => $page->has('catalog', 1)->where('catalog.0.label', '新发布版本'));
        $this->assertDatabaseCount('work_orders', 0);
        [$branch, $workstation, $materials] = app(PreassemblyRequirements::class)->branch($this->feeder, $this->fixture['users']['pmc']->tenant_id);
        $this->assertTrue($this->module->is($branch));
        $this->assertTrue($this->branch->is($workstation));
        $this->assertSame('CDU-PUMP', $materials[0]['code']);
    }

    public function test_catalog_can_plan_stock_from_a_graph_published_without_quality_controls(): void
    {
        $main = $this->fixture['revisions']['A'];
        DB::table('execution_boms')->where('product_revision_id', $main->id)->delete();
        DB::table('execution_recipes')->where('product_revision_id', $main->id)->delete();
        $this->as('engineer');
        $engineer = $this->fixture['users']['engineer'];
        $actions = app(StandardActions::class);
        $label = $actions->add($engineer, ['code' => 'PA-LABEL', 'name' => '首次贴码', 'kind' => 'unit_label_confirm']);
        $install = $actions->add($engineer, ['code' => 'PA-INSTALL', 'name' => '模组扫码', 'kind' => 'material_bind']);
        $url = '/operator/product-routes/'.$main->id;
        $this->post($url.'/draft')->assertRedirect()->assertSessionHasNoErrors();
        $draft = RouteDesignService::versions($main->id)->where('version', 0);
        $this->put($url.'/draft', ['token' => $draft->value('edit_token'), 'design' => [
            'title' => '试制模组整机',
            'source' => 'trial',
            'line_id' => $this->fixture['line']->id,
            'graph' => ['version' => 1, 'edges' => [['from' => 'label', 'to' => 'merge']]],
            'steps' => [
                ['id' => 'label', 'number' => 1, 'name' => '贴码', 'responsible' => '上线',
                    'station_id' => $this->fixture['stations'][0]->id, 'actions' => [
                        ['id' => 'confirm_label', 'action_version_id' => $label],
                    ]],
                ['id' => 'merge', 'number' => 2, 'name' => '模组并入', 'responsible' => '装配',
                    'station_id' => $this->fixture['stations'][1]->id, 'actions' => [
                        ['id' => 'merge_module', 'action_version_id' => $install, 'parallel_preassembly' => [
                            [...array_diff_key($this->feeder, ['key' => true]), 'label' => '试制泵阀备库', 'requires_quality' => false],
                        ]],
                    ]],
            ],
            'bom' => [['id' => $this->fixture['material']->id, 'revision' => 'A', 'qty' => 1, 'supply_mode' => 'factory_bind', 'step_id' => 'merge']],
        ]])->assertRedirect()->assertSessionHasNoErrors();
        $this->post($url.'/publish', ['token' => $draft->value('edit_token')])
            ->assertRedirect($url.'?version=1')->assertSessionHasNoErrors();
        $this->assertNull(RouteDesignService::latest($main->id)->quality_by);

        $this->as('pmc')->get('/preassembly')->assertOk()->assertInertia(fn ($page) => $page
            ->has('catalog', 1)->where('catalog.0.label', '试制泵阀备库')->where('catalog.0.requires_quality', false));
        $option = app(Inventory::class)->catalog($this->fixture['users']['pmc'])->sole()['option'];
        $this->post('/preassembly/batches', ['request_id' => (string) Str::uuid(), 'quantity' => 1,
            'location' => ReceivingLocation::where('code', 'CDU-R01')->sole()->id, 'option' => $option,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNull(DB::table(Inventory::BATCHES)->sole()->requested_release_id);
    }

    private function storeRoute(ProductRevision $revision, int $version, array $steps): void
    {
        $line = $this->fixture['line']->id;
        $ref = DB::table('execution_boms')->where('product_revision_id', $revision->id)->value('source_ref');
        $engineer = $this->fixture['users']['engineer']->id;
        DB::table('execution_route_versions')->insert(['product_revision_id' => $revision->id, 'version' => $version,
            'line_id' => $line, 'source' => 'erp', 'definition' => '{}', 'edit_token' => (string) Str::ulid(),
            'frozen' => Execution::json(['steps' => $steps, 'line_id' => $line, 'source' => 'erp', 'source_ref' => $ref]),
            'edited_by' => $engineer, 'quality_by' => $this->fixture['users']['quality']->id, 'published_by' => $engineer,
            'published_at' => $version > 0 ? now() : null, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function as(string $actor): self
    {
        unset($this->defaultCookies[config('session.cookie')]);
        $this->app['session']->flush();
        $this->app['auth']->forgetGuards();

        return $this->actingAs($this->fixture['users'][$actor], 'web');
    }

    private function act(string $role, string $verb, array $data, bool $ok = true): void
    {
        $request = $this->as($role)->post('/operator/execution/'.$verb, $data);
        if ($ok) {
            $request->assertRedirect()->assertSessionHasNoErrors();
            $this->assertStringContainsString('/operator/execution', (string) $request->headers->get('Location'), $role.' '.$verb);
        } else {
            $request->assertSessionHasErrors('execution');
        }
    }

    private function main(string $number, int $quantity): WorkOrder
    {
        $this->act('pmc', 'create-order', ['order_no' => $number, 'revision_id' => $this->fixture['revisions']['A']->id,
            'line_id' => $this->fixture['line']->id, 'quantity' => $quantity]);

        return WorkOrder::where('order_no', $number)->sole();
    }

    private function receivePump(): string
    {
        $purchase = PurchaseOrderLine::where('order_no', 'CDU-PO')->sole();
        $this->as('receiving')->post('/operator/receiving', ['purchase_line_id' => $purchase->id, 'order_no' => $purchase->order_no,
            'material_code' => 'CDU-PUMP', 'supplier_code' => 'CDU-SUP', 'delivery_no' => 'PA-DELIVERY', 'delivery_line_no' => '1',
            'received_qty' => 2, 'material_revision' => 'A'])->assertSessionHasNoErrors();
        $receipt = PurchaseReceipt::where('delivery_no', 'PA-DELIVERY')->sole();
        $inspection = $receipt->inspection;
        $base = '/operator/inspections/'.$inspection->id;
        $this->patch($base.'/results/'.$inspection->results()->sole()->id, ['value_numeric' => 10])->assertSessionHasNoErrors();
        $this->post($base.'/complete')->assertSessionHasNoErrors();
        $lot = $inspection->fresh()->lot_number;
        $this->post('/operator/receiving/'.$receipt->id.'/put-away', ['lot_code' => $lot, 'location_code' => 'CDU-R01'])->assertSessionHasNoErrors();

        return $lot;
    }
}
