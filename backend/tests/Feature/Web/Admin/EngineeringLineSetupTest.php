<?php

namespace Tests\Feature\Web\Admin;

use App\Http\Middleware\HandleInertiaRequests;
use App\Models\Line;
use App\Models\Material;
use App\Models\ProcessTemplate;
use App\Models\ProductRevision;
use App\Models\ProductType;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Worker;
use App\Models\WorkOrder;
use App\Models\Workstation;
use App\Models\WorkstationType;
use App\Services\Execution\Execution;
use App\Services\Execution\RouteCompiler;
use App\Services\Execution\RouteDesignService;
use App\Services\Execution\StandardActions;
use App\Services\Execution\StationAssignments;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class EngineeringLineSetupTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    public function test_engineer_logs_in_and_configures_a_native_line_with_executable_station_capabilities(): void
    {
        $tenant = Tenant::factory()->create();
        $engineer = User::factory()->create(['tenant_id' => $tenant->id]);
        $engineer->assignRole('Operator')->givePermissionTo(Execution::ENGINEER);
        $product = ProductType::factory()->create(['tenant_id' => $tenant->id, 'is_active' => true]);

        $this->post('/login', ['username' => $engineer->username, 'password' => 'password'])->assertRedirect();
        $this->assertAuthenticatedAs($engineer);
        $this->assertFalse($engineer->hasRole('Admin'));
        $this->assertFalse($engineer->can('tab:production'));
        $this->get('/admin/lines/create')->assertInertia(fn (Assert $page) => $page
            ->component('admin/lines/Create')->where('canAdministerProduction', false)->missing('warehouses'));
        $this->post('/admin/lines', [
            'code' => 'ENG-LINE', 'name' => 'Engineering line', 'warehouse_id' => 99999,
        ])->assertRedirect('/admin/lines')->assertSessionHasNoErrors();
        $line = Line::where('code', 'ENG-LINE')->sole();
        $this->assertSame($tenant->id, $line->tenant_id);
        $this->assertNull($line->warehouse_id);
        $lineUrl = "/admin/lines/{$line->id}";

        $this->put($lineUrl, ['code' => 'ENG-LINE', 'name' => 'Updated line'])
            ->assertRedirect('/admin/lines')->assertSessionHasNoErrors();
        $this->assertTrue($line->fresh()->is_active);
        $this->get('/admin/lines')->assertInertia(fn (Assert $page) => $page
            ->component('admin/lines/Index')->where('lines.0.name', 'Updated line'));
        $this->post("{$lineUrl}/product-types/sync", ['product_type_ids' => [$product->id]])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->get($lineUrl)->assertInertia(fn (Assert $page) => $page
            ->component('admin/lines/Show')->where('line.product_types.0.id', $product->id)
            ->missing('line.users')->missing('workOrders'));

        $stationUrl = "{$lineUrl}/workstations";
        $this->get("{$stationUrl}/create")->assertInertia(fn (Assert $page) => $page
            ->component('admin/workstations/Create')->has('executionCapabilities', 0)->where('canManageWorkstationTypes', true));
        $this->get("/admin/workstation-types/create?return_line_id={$line->id}")->assertInertia(fn (Assert $page) => $page
            ->component('admin/workstation-types/Create')->where('stationReturn.line', $line->id));
        $this->post('/admin/workstation-types', ['code' => 'ENG-PRIMARY', 'name' => 'Assembly', 'return_line_id' => $line->id])
            ->assertRedirect("{$stationUrl}/create")->assertSessionHasNoErrors();
        $this->from("{$stationUrl}/create")->post('/admin/workstation-types', ['code' => 'ENG-ADDITIONAL', 'name' => 'Label', 'stay' => 1])
            ->assertRedirect("{$stationUrl}/create")->assertSessionHasNoErrors();
        $primary = WorkstationType::where('code', 'ENG-PRIMARY')->sole();
        $additional = WorkstationType::where('code', 'ENG-ADDITIONAL')->sole();
        $this->assertSame($tenant->id, $primary->tenant_key);
        $this->get('/admin/workstation-types')->assertInertia(fn (Assert $page) => $page
            ->component('admin/workstation-types/Index')->has('types', 2)->where('types.0.canEdit', true));
        $this->put("/admin/workstation-types/{$primary->id}", ['code' => $primary->code, 'name' => 'Assembly revised', 'is_active' => true])
            ->assertRedirect('/admin/workstation-types')->assertSessionHasNoErrors();
        $this->get("{$stationUrl}/create")->assertInertia(fn (Assert $page) => $page
            ->component('admin/workstations/Create')->has('executionCapabilities', 2)->where('executionCapabilities.0.name', 'Assembly revised'));
        $this->post($stationUrl, [
            'code' => 'ENG-BENCH', 'name' => 'Engineering bench', 'workstation_type_id' => $primary->id,
            'execution_capability_ids' => [$additional->id], 'execution_capacity' => 3,
        ])->assertRedirect($stationUrl)->assertSessionHasNoErrors();
        $station = $line->workstations()->sole();
        $this->get($stationUrl)->assertInertia(fn (Assert $page) => $page
            ->component('admin/workstations/Index')->where('workstations.0.workstation_type_id', $primary->id)
            ->where('workstations.0.execution_capability_ids', [$additional->id])->has('workers', 0));

        $worker = Worker::factory()->create(['tenant_id' => $tenant->id, 'workstation_id' => $station->id]);
        $this->put("{$stationUrl}/{$station->id}", [
            'code' => $station->code, 'name' => 'Updated bench', 'workstation_type_id' => $additional->id,
            'execution_capability_ids' => [$primary->id], 'execution_capacity' => 4,
        ])->assertRedirect($stationUrl)->assertSessionHasNoErrors();
        $this->assertSame($station->id, $worker->fresh()->workstation_id);
        $this->assertDatabaseHas('workstations', [
            'id' => $station->id, 'line_id' => $line->id, 'name' => 'Updated bench',
            'workstation_type_id' => $additional->id, 'execution_capacity' => 4, 'is_active' => true,
        ]);

        $order = new WorkOrder(['line_id' => $line->id, 'tenant_id' => $line->tenant_id]);
        foreach ([$primary, $additional] as $type) {
            $rule = ['number' => 1, 'name' => 'Engineering validation', 'capability_id' => $type->id];
            $this->assertSame([$station->id], app(StationAssignments::class)->freeze($order, $rule)['stations']);
        }

        $template = ProcessTemplate::factory()->create(['product_type_id' => $product->id, 'tenant_id' => $tenant->id]);
        $revision = ProductRevision::factory()->released()->create(['product_type_id' => $product->id, 'process_template_id' => $template->id]);
        $templateUrl = route('admin.product-types.process-templates.show', [$product, $template]);
        $nativeUrl = route('admin.product-types.process-templates.show', [$product, $template, 'revision' => $revision->id]);
        $draftUrl = "{$templateUrl}/routing/{$revision->id}/draft";
        $this->get("/operator/product-routes/{$revision->id}")->assertRedirect($nativeUrl);
        $this->get($nativeUrl)->assertInertia(fn (Assert $page) => $page
            ->component('admin/process-templates/Show')->has('routeDesign.capabilities', 2)
            ->where('routeDesign.capabilities.0.id', $primary->id)
            ->where('routeDesign.stations.0.id', $station->id)
            ->where('routeDesign.stations.0.capability_ids', [$primary->id, $additional->id]));
        $actions = app(StandardActions::class);
        $label = $actions->add($engineer, ['code' => 'LABEL', 'name' => 'First label', 'kind' => 'unit_label_confirm']);
        $bind = $actions->add($engineer, ['code' => 'BIND', 'name' => 'Install part', 'kind' => 'material_bind']);
        $material = Material::factory()->create(['tenant_id' => $tenant->id]);
        $definition = [
            'title' => 'Route capability proof', 'source' => 'trial', 'line_id' => $line->id,
            'steps' => [[
                'id' => 'label', 'number' => 10, 'name' => 'First label', 'responsible' => 'Assembly', 'capability_id' => $additional->id,
                'actions' => [['id' => 'label_action', 'action_version_id' => $label]],
            ], [
                'id' => 'bind', 'number' => 20, 'name' => 'Install part', 'responsible' => 'Assembly', 'capability_id' => $primary->id,
                'actions' => [['id' => 'bind_action', 'action_version_id' => $bind]],
            ]],
            'bom' => [['id' => $material->id, 'qty' => 1, 'supply_mode' => 'factory_bind', 'step_id' => 'bind']],
        ];
        $frozen = app(RouteCompiler::class)->compile($revision, $definition, $engineer);
        $this->assertSame([$station->id, $station->id], array_column($frozen['steps'], 'station'));

        $this->post($draftUrl)->assertRedirect()->assertSessionHasNoErrors();
        $token = RouteDesignService::versions($revision->id)->where('version', 0)->value('edit_token');
        $this->put($draftUrl, ['token' => $token, 'design' => $definition])
            ->assertRedirect()->assertSessionHasNoErrors();
        $foreign = Tenant::factory()->create();
        $foreignCapability = WorkstationType::factory()->create(['tenant_key' => $foreign->id]);
        $definition['steps'][0]['capability_id'] = $foreignCapability->id;
        $token = RouteDesignService::versions($revision->id)->where('version', 0)->value('edit_token');
        $this->putJson($draftUrl, ['token' => $token, 'design' => $definition])
            ->assertUnprocessable()->assertJsonValidationErrors('steps.0.capability_id');
    }

    public function test_workstation_capability_ids_are_json_lists_after_filtering_an_inactive_first_entry(): void
    {
        $engineer = User::factory()->create()->givePermissionTo(Execution::ENGINEER);
        $line = Line::factory()->create();
        $station = Workstation::factory()->create(['line_id' => $line->id]);
        $inactive = WorkstationType::factory()->create(['is_active' => false]);
        $active = WorkstationType::factory()->create(['is_active' => true]);
        $station->executionCapabilities()->attach([$inactive->id, $active->id]);

        $this->actingAs($engineer);
        $url = "/admin/lines/{$line->id}/workstations";
        $index = $this->inertiaProps($url)->workstations[0];
        $edit = $this->inertiaProps("{$url}/{$station->id}/edit")->workstation;
        foreach ([$index, $edit] as $form) {
            $this->assertIsArray($form->execution_capability_ids);
            $this->assertTrue(array_is_list($form->execution_capability_ids));
            $this->assertSame([$active->id], $form->execution_capability_ids);
        }
    }

    public function test_route_design_capability_ids_are_json_lists_when_only_the_second_type_matches(): void
    {
        $engineer = User::factory()->create()->givePermissionTo(Execution::ENGINEER);
        $revision = ProductRevision::factory()->released()->create();
        WorkstationType::factory()->create(['name' => 'A-Unused']);
        $active = WorkstationType::factory()->create(['name' => 'B-Assembly']);
        Workstation::factory()->create(['line_id' => Line::factory(), 'workstation_type_id' => $active->id]);

        $this->actingAs($engineer);
        $ids = $this->inertiaProps("/operator/product-routes/{$revision->id}")->stations[0]->capability_ids;
        $this->assertIsArray($ids);
        $this->assertTrue(array_is_list($ids));
        $this->assertSame([$active->id], $ids);
    }

    private function inertiaProps(string $url): object
    {
        return $this->get($url, [
            'X-Inertia' => 'true',
            'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request()),
        ])->assertOk()->getData()->props;
    }

    public function test_engineering_grant_is_scoped_and_excludes_staff_global_dictionaries_and_deletes(): void
    {
        $foreign = Tenant::factory()->create();
        $foreignLine = Line::factory()->create(['tenant_id' => $foreign->id]);
        $foreignStation = Workstation::factory()->create(['line_id' => $foreignLine->id]);
        $foreignProduct = ProductType::factory()->create(['tenant_id' => $foreign->id]);
        $line = Line::factory()->create();
        $station = Workstation::factory()->create(['line_id' => $line->id]);
        $engineer = User::factory()->create();
        $engineer->givePermissionTo(Execution::ENGINEER);
        $operator = User::factory()->create();
        $operator->assignRole('Operator');
        $operator->lines()->attach($line);
        $worker = Worker::factory()->create();
        $lineUrl = "/admin/lines/{$line->id}";
        $stationUrl = "{$lineUrl}/workstations/{$station->id}";

        $this->actingAs($engineer)->get('/admin/lines')->assertInertia(fn (Assert $page) => $page
            ->has('lines', 1)->where('lines.0.id', $line->id));
        $this->get("/admin/lines/{$foreignLine->id}")->assertNotFound();
        $this->putJson("/admin/lines/{$foreignLine->id}/workstations/{$foreignStation->id}", [
            'code' => $foreignStation->code, 'name' => 'Cross-tenant write',
        ])->assertNotFound();
        $this->get("{$lineUrl}/workstations/{$foreignStation->id}/edit")->assertNotFound();
        $this->postJson("{$lineUrl}/product-types/sync", ['product_type_ids' => [$foreignProduct->id]])
            ->assertUnprocessable()->assertJsonValidationErrors('product_type_ids.0');
        $this->putJson($stationUrl, ['code' => $station->code, 'name' => $station->name, 'worker_ids' => [$worker->id]])
            ->assertUnprocessable()->assertJsonValidationErrors('worker_ids');
        $this->assertNull($worker->fresh()->workstation_id);

        $this->deleteJson($stationUrl)->assertForbidden();
        $this->deleteJson($lineUrl)->assertForbidden();
        $this->postJson("{$lineUrl}/assign-operator", ['user_id' => $operator->id])->assertForbidden();
        $shared = WorkstationType::factory()->create();
        $foreignType = WorkstationType::factory()->create(['tenant_key' => $foreign->id]);
        $this->post('/admin/workstation-types', ['code' => $foreignType->code, 'name' => 'Standalone type', 'tenant_key' => $foreign->id])
            ->assertRedirect('/admin/workstation-types')->assertSessionHasNoErrors();
        $this->assertDatabaseHas('workstation_types', ['code' => $foreignType->code, 'tenant_key' => 0]);
        $this->get('/admin/workstation-types')->assertInertia(fn (Assert $page) => $page
            ->has('types', 2)->where('types.0.id', $shared->id)->where('types.0.canEdit', false)->where('types.1.canEdit', true));
        $this->postJson("/admin/workstation-types/{$shared->id}/toggle-active")->assertForbidden();
        $this->postJson("/admin/workstation-types/{$foreignType->id}/toggle-active")->assertNotFound();
        $this->putJson($stationUrl, ['code' => $station->code, 'name' => $station->name, 'workstation_type_id' => $foreignType->id,
            'execution_capability_ids' => [$foreignType->id]])->assertUnprocessable()
            ->assertJsonValidationErrors(['workstation_type_id', 'execution_capability_ids.0']);
        $this->getJson('/admin/users')->assertForbidden();

        $this->actingAs($operator)->getJson('/admin/lines')->assertForbidden();
        $this->postJson("{$lineUrl}/workstations", ['code' => 'UNAUTHORIZED', 'name' => 'Blocked station'])->assertForbidden();
        $this->postJson('/admin/workstation-types', ['code' => 'UNAUTHORIZED', 'name' => 'Blocked capability'])->assertForbidden();
        $this->assertDatabaseMissing('workstations', ['code' => 'UNAUTHORIZED']);
    }
}
