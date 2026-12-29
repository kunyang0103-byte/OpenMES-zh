<?php

namespace Tests\Feature\Api;

use App\Models\Batch;
use App\Models\BatchStep;
use App\Models\ExecutionMaterialVoucher;
use App\Models\LabelTemplate;
use App\Models\Line;
use App\Models\Pallet;
use App\Models\ReceivingLocation;
use App\Models\SerialUnit;
use App\Models\Shift;
use App\Models\StockDocument;
use App\Models\Tenant;
use App\Models\UnitCarton;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\Workstation;
use App\Services\Execution\Execution;
use App\Services\Execution\PreassemblyInventory as Inventory;
use App\Services\Execution\ShiftSupport;
use App\Support\InspectionPermissions;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Support\MaterialVoucherFixture;
use Tests\TestCase;

class PrelaunchWarehouseAndOrdersFixesTest extends TestCase
{
    use MaterialVoucherFixture, RefreshDatabase;

    private const WAREHOUSE = '/api/mes/v1/warehouse';

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepareVoucherFixture();
    }

    public function test_quality_can_read_open_and_sealed_packages_and_choose_a_station_only_to_unpack(): void
    {
        $stations = collect($this->fixture['stations'])->pluck('id')->all();
        $card = $this->card($this->fixture['line'], [[
            'number' => 1, 'stations' => $stations, 'critical' => false, 'traveler' => ['pack_to_stock' => true],
        ]]);
        $unit = $card['unit'];
        $carton = UnitCarton::create([
            'tenant_id' => $unit->tenant_id, 'work_order_id' => $unit->work_order_id, 'status' => UnitCarton::STATUS_OPEN,
            'qty' => 1, 'created_by_id' => $this->fixture['users']['operator']->id,
        ]);
        $unit->update(['carton_id' => $carton->id, 'packed_at' => now()]);
        $path = "/api/mes/v1/orders/units/$unit->id/packaging";
        $this->getJson($path)->assertUnauthorized();
        $this->signIn($this->actor('view work orders'));
        $this->getJson($path)->assertForbidden();

        $quality = $this->actor(Execution::QUALITY);
        $this->signIn($quality);
        $this->getJson($path)->assertOk()->assertJsonPath('data.package.state', 'open')->assertJsonPath('data.station_choices', $stations);
        $this->postJson("$path/cartons")->assertForbidden();
        $this->postJson("$path/pack")->assertForbidden();
        $carton->update(['status' => UnitCarton::STATUS_CLOSED]);
        $this->getJson($path)->assertOk()->assertJsonPath('data.package.state', 'sealed');
        $this->postJson("$path/unpack", ['station_id' => $stations[1]])->assertUnprocessable();
        $this->postJson("$path/unpack", ['reason' => '质量复检'])->assertUnprocessable();
        $this->postJson("$path/unpack", ['station_id' => $stations[1], 'reason' => '质量复检'])
            ->assertOk()->assertJsonPath('data.package.state', 'unassigned')->assertJsonPath('data.station_id', $stations[1]);
        $this->assertNull($unit->refresh()->carton_id);
        $quality->lines()->detach();
        $this->getJson($path)->assertNotFound();
        $this->signIn($this->userInOtherTenant(Execution::QUALITY));
        $this->getJson($path)->assertNotFound();
    }

    public function test_nontraditional_label_permissions_are_independent_and_bound_to_the_tenant(): void
    {
        $this->fixture['material']->update(['default_intake_mode' => 'ordinary']);
        $receipt = $this->useFixtureRole('receiving')->postJson(self::WAREHOUSE.'/receiving/intake-delivery', [
            'header' => ['supplier_code' => 'CDU-SUP', 'delivery_no' => 'DL-LABEL'],
            'rows' => [[
                'delivery_line_no' => '1', 'order_no' => 'CDU-PO', 'purchase_line_no' => '10',
                'material_code' => 'CDU-PUMP', 'material_revision' => 'A', 'expected_qty' => '1.000', 'received_qty' => '1.000',
            ]],
        ])->assertCreated()->json('data.receipts.0');
        $receiving = route('operator.receiving.label', $receipt['id']);
        $order = $this->releaseOrder(1);
        LabelTemplate::ensureDefaultsForScope($order->tenant_id);
        $pallet = Pallet::create(['tenant_id' => $order->tenant_id, 'work_order_id' => $order->id, 'qty' => 1, 'status' => 'open']);
        $packaging = route('packaging.labels.pallet.zpl', $pallet);

        $manager = $this->actor(InspectionPermissions::RECEIVE);
        $manager->assignRole(Role::findOrCreate('Warehouse Manager', 'web'));
        $this->signIn($manager);
        $this->get($receiving)->assertOk()->assertViewHas('number', $receipt['lot_code']);
        $this->get($receiving.'?batch=99')->assertNotFound();
        $this->get($packaging)->assertForbidden();
        $manager->givePermissionTo(Execution::SHIP);
        $this->get($packaging)->assertOk()->assertSee($pallet->pallet_no);
        foreach (['view work orders', Execution::OPERATE, Execution::SHIP, Execution::QUALITY] as $permission) {
            $this->signIn($this->actor($permission));
            $this->get($packaging)->assertOk()->assertSee($pallet->pallet_no);
            $this->get($receiving)->assertForbidden();
        }
        $this->signIn($this->actor());
        $this->get($packaging)->assertForbidden();
        $this->get($receiving)->assertForbidden();
        $this->signIn($this->userInOtherTenant(InspectionPermissions::RECEIVE)->givePermissionTo(Execution::SHIP));
        $this->get($receiving)->assertNotFound();
        $this->get($packaging)->assertNotFound();
    }

    public function test_batch_and_step_labels_reject_other_tenants_even_in_mixed_print_jobs(): void
    {
        $batch = Batch::factory()->for($this->releaseOrder(1))->create();
        $step = BatchStep::factory()->for($batch)->create();
        $supervisor = $this->userInOtherTenant('view work orders')->assignRole('Supervisor');
        $this->signIn($supervisor);
        LabelTemplate::ensureDefaultsForScope($supervisor->tenant_id);
        $ownBatch = Batch::factory()->for(WorkOrder::factory()->create(['tenant_id' => $supervisor->tenant_id]))->create();
        $ownStep = BatchStep::factory()->for($ownBatch)->create();
        $print = route('packaging.labels.print-multiple');
        $pallet = Pallet::create(['tenant_id' => $supervisor->tenant_id, 'work_order_id' => $ownBatch->work_order_id,
            'batch_id' => $batch->id, 'qty' => 1, 'status' => 'open']);
        $this->get(route('packaging.labels.pallet.zpl', $pallet))->assertNotFound();
        $pallet->update(['batch_id' => $ownBatch->id]);
        $this->get(route('packaging.labels.pallet.zpl', $pallet))->assertOk();

        foreach ([
            ['finished-goods', LabelTemplate::TYPE_FINISHED_GOODS, $batch, $ownBatch],
            ['workstation-step', LabelTemplate::TYPE_WORKSTATION_STEP, $step, $ownStep],
        ] as [$resource, $type, $other, $own]) {
            $this->get(route("packaging.labels.$resource.zpl", $own))->assertOk();
            $this->postJson($print, ['type' => $type, 'format' => 'zpl', 'ids' => [$own->id]])->assertOk();
            foreach (['pdf', 'zpl'] as $format) {
                $this->get(route("packaging.labels.$resource.$format", $other))->assertNotFound();
                $this->postJson($print, ['type' => $type, 'format' => $format, 'ids' => [$own->id, $other->id]])->assertNotFound();
            }
        }
    }

    public function test_workstation_disabled_and_password_change_accounts_cannot_print_even_with_grants(): void
    {
        $order = $this->releaseOrder(1);
        LabelTemplate::ensureDefaultsForScope($order->tenant_id);
        $pallet = Pallet::create(['tenant_id' => $order->tenant_id, 'work_order_id' => $order->id, 'qty' => 1, 'status' => 'open']);
        $lot = $this->stockLot('LOT-ACCOUNT');
        $print = route('packaging.labels.print-multiple');
        foreach ([
            ['account_type' => 'workstation', 'workstation_id' => $this->fixture['stations'][0]->id],
            ['workbench_login_enabled' => false],
            ['force_password_change' => true],
        ] as $attributes) {
            $actor = $this->actor(Execution::SHIP, InspectionPermissions::RECEIVE);
            $actor->update($attributes);
            foreach ([
                route('packaging.labels.pallet.zpl', $pallet),
                route('packaging.labels.pallet.packing-list', $pallet),
                route('packaging.labels.material-lot.pdf', $lot),
            ] as $path) {
                $this->signIn($actor);
                $this->get($path)->assertForbidden();
            }
            $this->signIn($actor);
            $this->postJson($print, ['type' => LabelTemplate::TYPE_PALLET, 'format' => 'zpl', 'ids' => [$pallet->id]])->assertForbidden();
        }
    }

    public function test_unassigned_orders_and_units_are_hidden_and_only_shipping_containers_cross_lines(): void
    {
        $line = $this->fixture['line'];
        LabelTemplate::ensureDefaultsForScope($line->tenant_id);
        $local = $this->card($line);
        $other = $this->card(Line::factory()->create(['tenant_id' => $line->tenant_id]));
        $batch = Batch::findOrFail($other['unit']->batch_id);
        $step = BatchStep::factory()->for($batch)->create();
        $pallet = Pallet::create(['tenant_id' => $line->tenant_id, 'work_order_id' => $other['order']->id, 'qty' => 1, 'status' => 'open']);
        $carton = UnitCarton::factory()->create(['tenant_id' => $line->tenant_id, 'work_order_id' => $other['order']->id]);
        $print = route('packaging.labels.print-multiple');
        $ids = [$local['unit']->id, $other['unit']->id];
        foreach (['view work orders', Execution::OPERATE, Execution::QUALITY, Execution::SHIP] as $permission) {
            $this->signIn($this->actor($permission));
            foreach ([
                ['work-order', LabelTemplate::TYPE_WORK_ORDER, $other['order']],
                ['serial-unit', LabelTemplate::TYPE_SERIAL_UNIT, $other['unit']],
                ['finished-goods', LabelTemplate::TYPE_FINISHED_GOODS, $batch],
                ['workstation-step', LabelTemplate::TYPE_WORKSTATION_STEP, $step],
            ] as [$resource, $type, $target]) {
                $this->get(route("packaging.labels.$resource.zpl", $target))->assertNotFound();
                $this->postJson($print, ['type' => $type, 'format' => 'zpl', 'ids' => [$target->id]])->assertNotFound();
            }
            $this->get(route('packaging.labels.serial-units.zpl', ['ids' => implode(',', $ids)]))->assertNotFound();
            $this->postJson($print, ['type' => LabelTemplate::TYPE_SERIAL_UNIT, 'format' => 'pdf', 'ids' => $ids])->assertNotFound();
            if ($permission !== Execution::SHIP) {
                $this->get(route('packaging.labels.pallet.zpl', $pallet))->assertNotFound();
                $this->get(route('packaging.labels.pallet.packing-list', $pallet))->assertNotFound();
                $this->get(route('packaging.labels.carton.pdf', $carton))->assertNotFound();
                $this->postJson($print, ['type' => LabelTemplate::TYPE_CARTON, 'format' => 'zpl', 'ids' => [$carton->id]])->assertNotFound();
            }
        }

        $this->signIn($this->actor(Execution::SHIP));
        $this->get(route('packaging.labels.pallet.zpl', $pallet))->assertOk()->assertSee($pallet->pallet_no);
        $this->get(route('packaging.labels.pallet.packing-list', $pallet))->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->postJson($print, ['type' => LabelTemplate::TYPE_CARTON, 'format' => 'zpl', 'ids' => [$carton->id]])->assertOk();
        $this->signIn($this->actor('view work orders'));
        $this->get(route('packaging.labels.work-order.zpl', $local['order']))->assertOk()->assertSee($local['order']->order_no);
        $this->get(route('packaging.labels.serial-units.zpl', ['ids' => $local['unit']->id]))->assertOk()->assertSee($local['unit']->serial_no);
        $this->postJson($print, ['type' => LabelTemplate::TYPE_SERIAL_UNIT, 'format' => 'zpl', 'ids' => []])
            ->assertUnprocessable()->assertJsonValidationErrors('ids');
    }

    public function test_orderless_units_and_cartons_stay_tenant_scoped_even_in_mixed_print_jobs(): void
    {
        $operator = $this->fixture['users']['operator'];
        $this->signIn($operator);
        LabelTemplate::ensureDefaultsForScope($operator->tenant_id);
        $other = Tenant::factory()->create();
        $print = route('packaging.labels.print-multiple');
        foreach ([
            [SerialUnit::class, LabelTemplate::TYPE_SERIAL_UNIT, 'serial-unit.zpl'],
            [UnitCarton::class, LabelTemplate::TYPE_CARTON, 'carton.pdf'],
        ] as [$model, $type, $resource]) {
            $own = $model::factory()->create(['tenant_id' => $operator->tenant_id, 'work_order_id' => null]);
            $foreign = $model::factory()->create(['tenant_id' => $other->id, 'work_order_id' => null]);
            $job = ['type' => $type, 'format' => 'zpl'];
            $this->postJson($print, $job + ['ids' => [$own->id]])->assertOk();
            $this->get(route("packaging.labels.$resource", $foreign))->assertNotFound();
            $this->postJson($print, $job + ['ids' => [$own->id, $foreign->id]])->assertNotFound();
        }
    }

    public function test_orderless_labels_cannot_expose_an_unrelated_batch_or_an_inaccessible_pallet(): void
    {
        $operator = $this->fixture['users']['operator'];
        $this->assertFalse($operator->checkPermissionTo(Execution::SHIP));
        $this->signIn($operator);
        LabelTemplate::ensureDefaultsForScope($operator->tenant_id);
        $order = WorkOrder::factory()->create(['tenant_id' => $operator->tenant_id]);
        $batch = Batch::factory()->for($order)->create();
        $pallet = Pallet::factory()->for($order)->create(['tenant_id' => $operator->tenant_id]);
        $unit = SerialUnit::factory()->create(['tenant_id' => $operator->tenant_id, 'work_order_id' => null, 'batch_id' => $batch->id]);
        $carton = UnitCarton::factory()->create(['tenant_id' => $operator->tenant_id, 'work_order_id' => null, 'pallet_id' => $pallet->id]);
        $print = route('packaging.labels.print-multiple');
        $job = ['type' => LabelTemplate::TYPE_CARTON, 'format' => 'zpl', 'ids' => [$carton->id]];
        $this->get(route('packaging.labels.serial-unit.zpl', $unit))->assertNotFound();
        $this->get(route('packaging.labels.carton.pdf', $carton))->assertNotFound();
        $this->postJson($print, $job)->assertNotFound();

        $operator->lines()->attach($order->line_id);
        $this->postJson($print, $job)->assertOk()->assertSee($carton->carton_no);
        $this->get(route('packaging.labels.serial-unit.zpl', $unit))->assertNotFound();
        $unit->update(['work_order_id' => $order->id]);
        $this->get(route('packaging.labels.serial-unit.zpl', $unit))->assertOk()->assertSee($unit->serial_no);
        $pallet->update(['tenant_id' => Tenant::factory()->create()->id]);
        $this->postJson($print, $job)->assertNotFound();
    }

    public function test_shift_support_only_opens_released_order_labels_until_the_shift_ends(): void
    {
        $order = $this->releaseOrder(1);
        $legacy = WorkOrder::factory()->create(['tenant_id' => $order->tenant_id, 'line_id' => $order->line_id]);
        LabelTemplate::ensureDefaultsForScope($order->tenant_id);
        $operator = $this->fixture['users']['operator'];
        $operator->lines()->detach($order->line_id);
        $this->signIn($operator);
        $path = route('packaging.labels.work-order.zpl', $order);
        $this->get($path)->assertNotFound();

        $this->travelTo(today()->setTime(10, 0));
        Shift::create(['line_id' => $order->line_id, 'name' => '支援班', 'start_time' => '08:00', 'end_time' => '12:00',
            'days_of_week' => [1, 2, 3, 4, 5, 6, 7], 'is_active' => true]);
        app(ShiftSupport::class)->grant($this->fixture['users']['supervisor'], $order->line_id, $operator->id, '跨线包装支援');
        $this->get($path)->assertOk()->assertSee($order->order_no);
        $this->get(route('packaging.labels.work-order.zpl', $legacy))->assertNotFound();
        $this->travel(2)->hours();
        $this->get($path)->assertNotFound();
    }

    public function test_material_lot_labels_require_incoming_warehouse_or_quality_access_on_both_paths(): void
    {
        $lot = $this->stockLot('LOT-IQC');
        $path = route('packaging.labels.material-lot.zpl', $lot);
        $print = route('packaging.labels.print-multiple');
        $job = ['type' => LabelTemplate::TYPE_MATERIAL_LOT, 'format' => 'zpl', 'ids' => [$lot->id]];
        foreach ([Execution::SHIP, 'view work orders', Execution::OPERATE] as $permission) {
            $this->signIn($this->actor($permission));
            $this->get($path.'?type=pallet')->assertForbidden();
            $this->get(route('packaging.labels.material-lot.pdf', $lot))->assertForbidden();
            $this->postJson($print, $job)->assertForbidden();
        }

        $manager = $this->actor()->assignRole(Role::findOrCreate('Warehouse Manager', 'web'));
        $this->signIn($manager);
        $this->get($path)->assertOk()->assertSee($lot->lot_number);
        $this->postJson($print, $job)->assertOk()->assertSee($lot->lot_number);
        $this->get(route('packaging.labels.serial-units.zpl', ['type' => 'material_lot', 'ids' => 1]))->assertForbidden();
        foreach ([InspectionPermissions::RECEIVE, 'warehouse.issue', 'warehouse.inventory', 'tab:warehouse',
            Execution::QUALITY, 'inspections.perform', 'inspections.disposition'] as $permission) {
            $this->signIn($this->actor($permission));
            $this->get($path)->assertOk();
        }
        $this->signIn($this->userInOtherTenant(InspectionPermissions::RECEIVE));
        $this->get($path)->assertNotFound();
        $this->postJson($print, $job)->assertNotFound();
    }

    public function test_voucher_readers_see_scoped_extra_requests_and_substitutes_without_write_access(): void
    {
        $order = $this->releaseOrder(1);
        $voucher = ExecutionMaterialVoucher::where('work_order_id', $order->id)->sole();
        $material = $this->fixture['material'];
        $extra = self::WAREHOUSE.'/extra-requests';
        $substitutes = self::WAREHOUSE.'/substitutes';
        $extraId = $this->useFixtureRole('operator')->postJson($extra, [
            'work_order_id' => $order->id, 'material_id' => $material->id, 'material_revision' => 'A',
            'quantity' => '1.000', 'reason' => '追加试装',
        ])->assertCreated()->json('data.id');
        $substituteId = $this->useFixtureRole('engineer')->postJson($substitutes, [
            'work_order_id' => $order->id, 'release_id' => $order->execution_release_id,
            'bom_line' => ['step' => 1, 'material_id' => $material->id, 'revision' => 'A'],
            'scope' => 'long', 'actual_material_code' => $material->code, 'actual_revision' => 'B',
            'primary_quantity' => '1.000', 'actual_quantity' => '1.000', 'valid_from' => today()->toDateString(),
            'engineering_reference' => 'ENG-1', 'requires_quality' => true, 'reason' => '工程变更',
        ])->assertCreated()->json('data.id');
        $query = "?work_order_id=$order->id";
        foreach (['create work orders', 'edit work orders', 'tab:warehouse', 'warehouse.issue'] as $permission) {
            $reader = $this->actor($permission);
            $this->signIn($reader);
            $this->getJson(self::WAREHOUSE."/vouchers/$voucher->id")->assertOk();
            $this->getJson($extra.$query)->assertOk()->assertJsonPath('data.0.id', $extraId);
            $this->getJson($substitutes.$query.'&include_inactive=true')->assertOk()->assertJsonPath('data.0.id', $substituteId);
            foreach ([$extra, "$extra/$extraId/approve", $substitutes, "$substitutes/$substituteId/confirm-quality", "$substitutes/$substituteId/revoke"] as $write) {
                $this->postJson($write)->assertForbidden();
            }
        }
        $this->getJson($substitutes)->assertUnprocessable();
        $reader->lines()->detach();
        $this->getJson($extra.$query)->assertOk()->assertJsonCount(0, 'data');
        $this->getJson($substitutes.$query)->assertNotFound();
        $this->signIn($this->actor());
        $this->getJson($extra.$query)->assertForbidden();
        $this->getJson($substitutes.$query)->assertForbidden();
    }

    public function test_opening_counts_expose_the_document_number_and_both_lot_keys_on_confirm_replay_and_history(): void
    {
        $path = self::WAREHOUSE.'/opening-stock';
        $pending = $this->useFixtureRole('receiving')->postJson("$path/preview", [
            'source_reference' => 'OPENING', 'source_row' => '1', 'quality_state' => 'pending',
        ])->assertOk()->json('data.token');
        $this->postJson("$path/confirm", ['token' => $pending])->assertCreated()
            ->assertJsonStructure(['data' => ['document_no']])->assertJsonPath('data.document_no', null);

        $ticket = $this->useFixtureRole('quality')->postJson("$path/preview", [
            'source_reference' => 'OPENING', 'source_row' => '2', 'quality_state' => 'cleared',
            'material_code' => 'CDU-PUMP', 'revision' => 'A', 'location_code' => 'CDU-R01',
            'original_label' => '原始泵标签', 'lot_number' => 'OPEN-PUMP', 'quantity' => '2.000', 'quality_reference' => 'QC-OPEN',
        ])->assertOk()->json('data.token');
        $count = $this->postJson("$path/confirm", ['token' => $ticket])->assertCreated()->json('data');
        $document = StockDocument::findOrFail($count['stock_document_id']);
        $this->assertNotEmpty($document->document_no);
        $this->assertSame($document->document_no, $count['document_no']);
        $this->assertNotNull($count['material_lot_id']);
        $this->assertSame($count['material_lot_id'], $count['lot_id']);
        $this->postJson("$path/confirm", ['token' => $ticket])->assertOk()->assertJsonPath('data.document_no', $document->document_no);
        $this->getJson("$path?state=cleared")->assertOk()->assertJsonPath('data.counts.0.document_no', $document->document_no)
            ->assertJsonPath('data.counts.0.material_lot_id', $count['lot_id'])->assertJsonPath('data.counts.0.lot_id', $count['lot_id']);
    }

    public function test_preassembly_binding_is_returned_only_for_a_visible_installed_host_without_trace_permission(): void
    {
        $operator = $this->actor(Execution::OPERATE);
        $hostLine = Line::factory()->create(['tenant_id' => $operator->tenant_id, 'is_active' => true]);
        $station = Workstation::factory()->for($hostLine)->create(['is_active' => true]);
        $source = $this->card($this->fixture['line']);
        $host = $this->card($hostLine);
        $batch = DB::table(Inventory::BATCHES)->insertGetId([
            'tenant_key' => $operator->tenant_id, 'request_id' => (string) Str::uuid(), 'request_hash' => hash('sha256', 'PA-1'),
            'code' => 'PA-1', 'work_order_id' => $source['order']->id, 'release_id' => $source['release'],
            'product_revision_id' => $this->fixture['revisions']['A']->id, 'workstation_id' => $this->fixture['stations'][0]->id,
            'location_id' => ReceivingLocation::where('code', 'CDU-R01')->sole()->id, 'planned_qty' => 1,
            'requires_quality' => false, 'status' => 'released', 'created_by' => $operator->id,
        ]);
        $part = DB::table(Inventory::PARTS)->insertGetId([
            'preassembly_batch_id' => $batch, 'source_card_id' => $source['card'], 'code' => 'PA-U-1',
            'recorded_by' => $operator->id, 'recorded_at' => now(),
        ]);
        $reservation = DB::table(Inventory::RESERVATIONS)->insertGetId([
            'preassembly_batch_id' => $batch, 'release_id' => $host['release'], 'step_no' => 1, 'feeder_key' => 'install', 'remaining_qty' => 0,
        ]);
        $binding = DB::table(Inventory::BINDINGS)->insertGetId([
            'preassembly_part_id' => $part, 'reservation_id' => $reservation, 'card_id' => $host['card'],
            'step_no' => 1, 'feeder_key' => 'install', 'bound_by' => $operator->id, 'workstation_id' => $station->id, 'bound_at' => now(),
        ]);
        $path = "/api/mes/v1/preassembly/batches/$batch";
        $this->signIn($operator);
        $this->assertFalse($operator->checkPermissionTo('view work orders'));
        $this->getJson($path)->assertOk()->assertJsonStructure(['data' => ['parts' => [['binding']]]])
            ->assertJsonPath('data.parts.0.binding', null)->assertJsonMissingPath('data.parts.0.binding_id')
            ->assertDontSee($host['order']->order_no)->assertDontSee($host['unit']->serial_no)
            ->assertJsonCount(0, 'data.workstations')->assertJsonCount(0, 'data.reservations');
        $operator->lines()->attach($hostLine);
        $this->getJson($path)->assertOk()->assertJsonPath('data.parts.0.serial_no', $source['unit']->serial_no)
            ->assertJsonPath('data.parts.0.binding.id', $binding)->assertJsonPath('data.parts.0.binding.step_no', 1)
            ->assertJsonPath('data.parts.0.binding.order_no', $host['order']->order_no)
            ->assertJsonPath('data.parts.0.binding.serial_no', $host['unit']->serial_no)
            ->assertJsonPath('data.parts.0.binding.workstation_id', $station->id)->assertJsonPath('data.workstations.0.id', $station->id);
        DB::table(Inventory::BINDINGS)->where('id', $binding)->update(['detached_at' => now()]);
        $this->getJson($path)->assertOk()->assertJsonPath('data.parts.0.binding', null)->assertJsonCount(0, 'data.workstations');
        $operator->lines()->detach($this->fixture['line']);
        $this->getJson($path)->assertNotFound();
    }

    private function actor(string ...$permissions): User
    {
        $actor = User::factory()->create(['tenant_id' => $this->fixture['line']->tenant_id]);
        $actor->lines()->attach($this->fixture['line']);
        foreach ($permissions as $permission) {
            $actor->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }

        return $actor;
    }

    private function signIn(User $actor): void
    {
        $this->app['session']->flush();
        $this->app['auth']->forgetGuards();
        app(TenantContext::class)->set($actor->tenant_id);
        $this->actingAs($actor->refresh(), 'web');
    }

    private function card(Line $line, array $steps = []): array
    {
        $order = WorkOrder::factory()->for($line)->create([
            'tenant_id' => $line->tenant_id, 'product_type_id' => $this->fixture['product']->id,
            'product_revision_id' => $this->fixture['revisions']['A']->id,
        ]);
        $batch = Batch::factory()->for($order)->create();
        $unit = SerialUnit::factory()->for($order)->create(['tenant_id' => $line->tenant_id, 'batch_id' => $batch->id]);
        $release = DB::table('execution_releases')->insertGetId([
            'work_order_id' => $order->id, 'product_revision_id' => $this->fixture['revisions']['A']->id,
            'version' => 1, 'plan' => json_encode(['steps' => $steps], JSON_THROW_ON_ERROR), 'created_at' => now(),
        ]);
        $card = DB::table('execution_cards')->insertGetId([
            'work_order_id' => $order->id, 'release_id' => $release, 'serial_unit_id' => $unit->id, 'batch_id' => $batch->id, 'ordinal' => 1,
        ]);

        return compact('order', 'unit', 'release', 'card');
    }
}
