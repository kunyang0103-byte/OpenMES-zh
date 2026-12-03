<?php

namespace Tests\Feature;

use App\Models\Batch;
use App\Models\Issue;
use App\Models\IssueType;
use App\Models\Material;
use App\Models\MaterialLot;
use App\Models\ProductRevision;
use App\Models\ReceivingLocation;
use App\Models\SerialUnit;
use App\Models\SerialUnitComponent;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WorkOrder;
use App\Services\Execution\Execution;
use App\Services\Quality\ComponentRecoveryService;
use App\Services\Quality\MaterialLotStopService;
use App\Services\Traceability\SerialTraceService;
use App\Services\Traceability\ShippedUnitTrace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Inertia\Testing\AssertableInertia;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ProductionContainmentTest extends TestCase
{
    use RefreshDatabase;

    private function user(?Tenant $tenant = null): User
    {
        $actor = User::factory()->create(['tenant_id' => $tenant?->id, 'account_type' => 'user', 'force_password_change' => false, 'password' => Hash::make('local-test-password')]);
        $actor->assignRole(Role::findOrCreate('Admin', 'web'));
        foreach ([Execution::QUALITY, Execution::OPERATE] as $permission) {
            $actor->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }

        return $actor;
    }

    public function test_containment_uses_exact_assembly_and_preserves_shipped_status_and_independent_holds(): void
    {
        $actor = $this->user();
        $this->actingAs($actor)->withoutVite();
        $lot = MaterialLot::factory()->create(['status' => MaterialLot::STATUS_RELEASED, 'quantity_available' => 3]);
        $unit = SerialUnit::factory()->create(['status' => SerialUnit::STATUS_BLOCKED]);
        $shipped = SerialUnit::factory()->create(['status' => SerialUnit::STATUS_SHIPPED, 'shipped_at' => now()]);
        $unknown = SerialUnit::factory()->create();
        SerialUnitComponent::create([
            'serial_unit_id' => $unit->id, 'material_lot_id' => $lot->id, 'identifier' => $lot->lot_number, 'bound_at' => now(),
        ]);
        SerialUnitComponent::create([
            'serial_unit_id' => $shipped->id, 'component_serial_unit_id' => $unit->id, 'identifier' => $unit->serial_no, 'bound_at' => now(),
        ]);
        SerialUnitComponent::create(['serial_unit_id' => $unknown->id, 'identifier' => $lot->lot_number, 'bound_at' => now()]);

        $this->post('/production-containment/lots/'.$lot->id.'/stop', ['reason' => 'suspected defect'])->assertSessionHasNoErrors();
        $stop = MaterialLotStopService::open($lot->id)->value('id');
        $this->assertDatabaseHas('execution_lot_stop_units', ['stop_id' => $stop, 'serial_unit_id' => $shipped->id, 'held' => false]);
        $this->assertDatabaseMissing('execution_lot_stop_units', ['stop_id' => $stop, 'serial_unit_id' => $unknown->id]);
        $this->assertTrue(MaterialLotStopService::holds($unit));
        $this->assertSame(SerialUnit::STATUS_SHIPPED, $shipped->fresh()->status);
        $this->assertFalse($lot->fresh()->isAvailable());

        $url = '/production-containment/lot-release/'.$stop;
        $data = ['reason' => 'inspected'];
        $this->postJson($url.'/sign', $data)->assertUnprocessable();
        $challenge = $this->postJson($url.'/challenge', $data)->assertOk()->json('challenge');
        $this->withCookie(config('session.cookie'), session()->getId());
        $signed = [...$data, 'quality_challenge' => $challenge, 'quality_method' => 'password', 'quality_credential' => 'local-test-password'];
        $this->from('/production-containment')->post($url.'/sign', $signed)->assertSessionHasNoErrors();
        $this->from('/production-containment')->post($url.'/sign', $signed)->assertSessionHasNoErrors();
        $this->assertDatabaseCount('execution_signatures', 1);
        $this->assertTrue($lot->fresh()->isAvailable());
        $this->assertFalse(MaterialLotStopService::holds($unit));
        $this->assertSame(SerialUnit::STATUS_BLOCKED, $unit->fresh()->status);
    }

    public function test_after_sales_requires_matching_tenant_shipped_status_and_final_serial(): void
    {
        $tenant = Tenant::factory()->create();
        $actor = User::factory()->create(['tenant_id' => $tenant->id, 'force_password_change' => false]);
        $actor->assignRole(ShippedUnitTrace::ROLE);
        $otherTenant = Tenant::factory()->create();
        $shipped = SerialUnit::factory()->create(['tenant_id' => $tenant->id, 'serial_no' => 'SHIPPED',
            'psn' => 'PROCESS-SN', 'status' => SerialUnit::STATUS_SHIPPED, 'shipped_at' => now()]);
        $open = SerialUnit::factory()->create(['tenant_id' => $tenant->id, 'status' => SerialUnit::STATUS_IN_PRODUCTION]);
        $other = SerialUnit::factory()->create(['tenant_id' => $otherTenant->id, 'status' => SerialUnit::STATUS_SHIPPED, 'shipped_at' => now()]);
        $this->actingAs($actor)->withoutVite();

        $this->get('/after-sales?serial='.$shipped->serial_no)->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('trace/AfterSales')->where('trace.serial', $shipped->serial_no));
        foreach ([$shipped->psn, $open->serial_no, $other->serial_no] as $denied) {
            $this->get('/after-sales?serial='.$denied)->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->where('trace', null));
        }
        $this->get('/production-containment')->assertForbidden();
        $this->post('/production-containment/lots/1/stop', ['reason' => 'denied'])->assertForbidden();
        $this->post('/operator/execution/finish', [])->assertForbidden();
        $this->getJson('/api/v1/serial-units')->assertForbidden();
    }

    public function test_scrapped_parent_requires_prior_approval_and_removal_keeps_part_unavailable(): void
    {
        $actor = $this->user();
        $this->actingAs($actor)->withoutVite();
        $order = WorkOrder::factory()->create();
        $parent = SerialUnit::factory()->create(['work_order_id' => $order->id, 'status' => SerialUnit::STATUS_SCRAPPED]);
        $material = Material::factory()->create();
        $source = MaterialLot::factory()->consumed()->create(['material_id' => $material->id]);
        $part = SerialUnit::factory()->create(['status' => SerialUnit::STATUS_COMPLETED, 'material_id' => $material->id]);
        $binding = SerialUnitComponent::create([
            'serial_unit_id' => $parent->id, 'component_serial_unit_id' => $part->id, 'material_id' => $material->id, 'material_lot_id' => $source->id,
            'identifier' => $part->serial_no, 'bound_at' => now(),
        ]);
        $url = '/production-containment/bindings/'.$binding->id;
        $scan = ['part' => $part->serial_no, 'reason' => 'salvage'];
        $this->post($url.'/remove', $scan)->assertSessionHasErrors();
        $this->post($url.'/approve', ['reason' => 'quality authorization'])->assertSessionHasNoErrors();
        $this->post($url.'/remove', $scan)->assertSessionHasNoErrors();
        $this->assertNotNull($binding->fresh()->unbound_at);
        $this->assertTrue(ComponentRecoveryService::unavailable($part));
        $this->assertSame(SerialUnit::STATUS_SCRAPPED, $parent->fresh()->status);
        $tracer = app(SerialTraceService::class);
        $next = SerialUnit::factory()->create();
        try {
            $tracer->bindComponent($next, $part->serial_no, $actor);
            $this->fail('A removed part waiting for a quality decision must not be installable.');
        } catch (\App\Services\Traceability\BindingException) {
            $this->assertFalse($next->components()->exists());
        }

        $warehouse = Warehouse::factory()->rawMaterial()->create();
        $location = ReceivingLocation::create(['warehouse_id' => $warehouse->id, 'code' => 'RECOVERY-BIN', 'name' => 'Recovery', 'is_active' => true]);
        $data = ['passed' => true, 'location' => $location->code, 'reason' => 'part rechecked'];
        $url = '/production-containment/recovery-decide/'.$binding->id;
        $challenge = $this->postJson($url.'/challenge', $data)->assertOk()->json('challenge');
        $this->withCookie(config('session.cookie'), session()->getId());
        $this->post($url.'/sign', [...$data, 'quality_challenge' => $challenge, 'quality_method' => 'password',
            'quality_credential' => 'local-test-password'])->assertSessionHasNoErrors();
        $this->assertFalse(ComponentRecoveryService::unavailable($part));
        $lot = MaterialLot::findOrFail($part->fresh()->extra_data['received_lot_id']);
        $this->assertSame(1.0, (float) $lot->quantity_available);
        $this->assertSame(0.0, (float) $source->fresh()->quantity_available);
        $this->assertDatabaseHas('execution_component_recoveries', ['binding_id' => $binding->id, 'decision' => 'released', 'location_id' => $location->id]);

        $newBinding = $tracer->bindComponent($next, $part->serial_no, $actor);
        $this->assertSame($lot->id, $newBinding->material_lot_id);
        app(MaterialLotStopService::class)->stop($source, 'new supplier finding', $actor);
        $this->assertTrue(MaterialLotStopService::holds($next));
        $this->assertFalse($lot->fresh()->isAvailable());
    }

    public function test_signed_production_value_correction_keeps_the_original_and_rejects_stale_values(): void
    {
        $actor = $this->user();
        $this->actingAs($actor)->withoutVite();
        $order = WorkOrder::factory()->create();
        $unit = SerialUnit::factory()->create(['work_order_id' => $order->id, 'status' => SerialUnit::STATUS_COMPLETED]);
        $batch = Batch::factory()->create(['work_order_id' => $order->id]);
        $revision = ProductRevision::factory()->create(['product_type_id' => $order->product_type_id]);
        $release = DB::table('execution_releases')->insertGetId([
            'work_order_id' => $order->id, 'product_revision_id' => $revision->id, 'version' => 1, 'plan' => '{}', 'created_at' => now(),
        ]);
        $card = DB::table('execution_cards')->insertGetId([
            'work_order_id' => $order->id, 'serial_unit_id' => $unit->id, 'batch_id' => $batch->id, 'release_id' => $release, 'ordinal' => 1,
        ]);
        $record = DB::table('execution_passes')->insertGetId([
            'card_id' => $card, 'step_no' => 3, 'cycle' => 1, 'finished_at' => now(), 'finished_by' => $actor->id,
            'production_record' => Execution::json(['fields' => ['pressure' => '10']]),
        ]);
        $data = ['field' => 'pressure', 'previous' => '10', 'value' => '11', 'reason' => 'transcription check'];
        $url = '/production-containment/record-correct/'.$record;
        $challenge = $this->postJson($url.'/challenge', $data)->assertOk()->json('challenge');
        $this->withCookie(config('session.cookie'), session()->getId());
        $signed = [...$data, 'quality_challenge' => $challenge, 'quality_method' => 'password', 'quality_credential' => 'local-test-password'];
        $this->post($url.'/sign', $signed)->assertSessionHasNoErrors();
        $this->assertDatabaseHas('execution_record_corrections', ['pass_id' => $record,
            'original_value' => '10', 'corrected_value' => '11', 'corrected_by' => $actor->id]);
        $this->assertSame('10', json_decode(DB::table('execution_passes')->where('id', $record)->value('production_record'), true)['fields']['pressure']);
        $this->assertSame('completed_record_corrected', $unit->history()->sole()->parameters['event']);

        $second = [...$data, 'value' => '12'];
        $challenge = $this->postJson($url.'/challenge', $second)->assertOk()->json('challenge');
        $this->withCookie(config('session.cookie'), session()->getId());
        $this->post($url.'/sign', [...$signed, ...$second, 'quality_challenge' => $challenge])->assertSessionHasErrors('execution');
        $this->assertDatabaseCount('execution_record_corrections', 1);
        $this->assertDatabaseCount('execution_signatures', 1);
    }

    public function test_owned_issue_is_reused_and_only_line_or_delivery_escalates_to_planning(): void
    {
        $actor = $this->user();
        $this->actingAs($actor)->withoutVite();
        $order = WorkOrder::factory()->create();
        $unit = SerialUnit::factory()->create(['work_order_id' => $order->id, 'status' => SerialUnit::STATUS_IN_PRODUCTION]);
        $type = IssueType::factory()->create(['is_active' => true]);
        $data = ['owner_area' => 'warehouse', 'impact' => 'unit', 'issue_type_id' => $type->id,
            'title' => 'Missing component', 'description' => 'Bin was empty.'];
        $url = '/production-containment/units/'.$unit->id.'/issue';
        $this->post($url, $data)->assertSessionHasNoErrors();
        $this->post($url, $data)->assertSessionHasNoErrors();
        $issue = Issue::sole();
        $this->assertFalse($issue->blocks_work_order);
        $planner = $this->user();
        $planner->givePermissionTo(Permission::findOrCreate('create work orders', 'web'));
        $routing = app(\App\Services\Quality\ExecutionIssueRouting::class);
        $this->assertSame(0, $routing->queue($planner)->total());

        $this->travel(15)->hours();
        $this->post($url, [...$data, 'impact' => 'delivery'])->assertSessionHasNoErrors();
        $this->assertDatabaseCount('issues', 1);
        $this->assertDatabaseHas('execution_issue_routing', ['issue_id' => $issue->id, 'owner_area' => 'warehouse', 'impact' => 'delivery']);
        $this->assertSame(1, $routing->queue($planner)->total());
    }
}
