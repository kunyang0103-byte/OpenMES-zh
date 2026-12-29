<?php

namespace Tests\Feature\Api;

use App\Models\Line;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WorkOrder;
use App\Services\Auth\MesLoginDestination;
use App\Services\Execution\Execution;
use App\Services\Traceability\ShippedUnitTrace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PrelaunchAuthAndRbacFixesTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/mes/v1';

    public function test_work_order_readers_can_list_only_their_assigned_lines_in_their_own_tenant(): void
    {
        $this->getJson(self::API.'/orders')->assertUnauthorized();
        $tenant = Tenant::factory()->create()->id;
        $own = Line::factory()->create(['tenant_id' => $tenant]);
        $other = Line::factory()->create(['tenant_id' => $tenant]);
        $foreign = Line::factory()->create(['tenant_id' => Tenant::factory()->create()->id]);
        $order = WorkOrder::factory()->create(['tenant_id' => $tenant, 'line_id' => $own->id]);
        $otherOrder = WorkOrder::factory()->create(['tenant_id' => $tenant, 'line_id' => $other->id]);
        $foreignOrder = WorkOrder::factory()->create(['tenant_id' => $foreign->tenant_id, 'line_id' => $foreign->id]);
        $view = Permission::findOrCreate('view work orders', 'web');
        foreach (['Tester', 'Warehouse Manager', 'Custom Reader'] as $name) {
            $role = Role::findOrCreate($name, 'web');
            $role->givePermissionTo($view);
            $actor = User::factory()->create(['tenant_id' => $tenant, 'account_type' => 'user'])->assignRole($role);
            $actor->lines()->attach($own);
            $this->assertTrue($actor->can('viewAny', WorkOrder::class), $name);
            $this->assertTrue($actor->can('view', $order));
            $this->assertFalse($actor->can('view', $otherOrder));
            $this->actingAs($actor)->getJson(self::API.'/orders')->assertOk()
                ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $order->id);
            if ($name === 'Tester') {
                $this->getJson(self::API.'/me')->assertOk()->assertJsonPath('data.default_home', '/mes/orders');
            }
            $this->assertSame("/mes/orders/{$order->id}", $this->destination($actor, "/mes/orders/{$order->id}"));
            foreach ([$otherOrder, $foreignOrder] as $hidden) {
                $this->getJson(self::API.'/orders?line_id='.$hidden->line_id)->assertOk()->assertJsonCount(0, 'data');
                $this->getJson(self::API."/orders/{$hidden->id}/traveler")->assertNotFound();
                $this->assertNull($this->destination($actor, "/mes/orders/{$hidden->id}"));
            }
            $this->getJson(self::API.'/orders?per_page=101')->assertUnprocessable()->assertJsonValidationErrors('per_page');
            $actor->lines()->detach($own);
            $this->getJson(self::API.'/orders')->assertOk()->assertJsonCount(0, 'data');
        }
    }

    public function test_queue_only_grants_do_not_authorize_order_reads_or_permit_detail_links(): void
    {
        $actor = $this->actor();
        $line = Line::factory()->create(['tenant_id' => $actor->tenant_id]);
        $actor->lines()->attach($line);
        $order = WorkOrder::factory()->create(['tenant_id' => $actor->tenant_id, 'line_id' => $line->id]);
        $this->actingAs($actor);
        foreach (['create work orders', 'edit work orders', 'approve work order changes', Execution::SUPERVISE] as $grant) {
            $this->grantOnly($actor, $grant);
            $this->assertFalse($actor->can('viewAny', WorkOrder::class), $grant);
            $this->assertSame('/mes/orders', $this->destination($actor, '/mes/orders'));
            $this->assertNull($this->destination($actor, "/mes/orders/{$order->id}"));
            $this->getJson(self::API.'/work-orders/change-requests')->assertOk();
            $this->getJson(self::API.'/orders')->assertForbidden()->assertJsonMissingPath('data');
            $this->getJson(self::API."/orders/{$order->id}/traveler")->assertForbidden();
        }
        $this->grantOnly($actor, 'view work orders');
        $this->getJson(self::API.'/orders')->assertOk()->assertJsonPath('data.0.id', $order->id);
        $this->grantOnly($actor);
        $this->getJson(self::API.'/orders')->assertForbidden();
        $this->getJson(self::API.'/work-orders/change-requests')->assertForbidden();
        $this->assertNull($this->destination($actor, '/mes/orders'));
    }

    public function test_terminal_and_after_sales_accounts_stay_restricted_even_with_overlapping_grants(): void
    {
        $disabled = $this->actor('Custom', ['workbench_login_enabled' => false]);
        $this->grantOnly($disabled, 'view work orders');
        $this->assertFalse($disabled->can('viewAny', WorkOrder::class));
        $this->actingAs($disabled)->getJson(self::API.'/orders')->assertUnauthorized();

        $station = $this->actor('Operator', ['account_type' => 'workstation']);
        $afterSales = $this->actor(ShippedUnitTrace::ROLE);
        foreach ([$station, $afterSales] as $actor) {
            $this->grantOnly($actor, 'view work orders', 'tab:structure', Execution::SUPERVISE, ShippedUnitTrace::PERMISSION);
            $this->assertFalse($actor->can('viewAny', WorkOrder::class));
            $this->actingAs($actor)->getJson(self::API.'/me')->assertOk()
                ->assertJsonPath('data.default_home', $actor === $station ? '/mes/terminal' : '/mes/trace?view=after-sales');
            foreach (['orders', 'home', 'preassembly', 'engineering/capabilities'] as $path) {
                $this->getJson(self::API.'/'.$path)->assertForbidden()->assertJsonMissingPath('data');
            }
            $this->assertNull($this->destination($actor, '/mes/orders'));
            $this->assertNull($this->destination($actor, '/mes/engineering/lines'));
        }
    }

    public function test_preassembly_login_and_api_require_work_order_read_for_planners_only(): void
    {
        $actor = $this->actor();
        $this->actingAs($actor);
        foreach (['create work orders', 'edit work orders', Execution::SUPERVISE] as $grant) {
            $this->grantOnly($actor, $grant);
            $this->assertNull($this->destination($actor, '/mes/preassembly'));
            $this->getJson(self::API.'/preassembly')->assertForbidden();
            $this->grantOnly($actor, $grant, 'view work orders');
            $this->assertSame('/mes/preassembly', $this->destination($actor, '/mes/preassembly'));
            $this->getJson(self::API.'/preassembly')->assertOk();
        }
        foreach ([Execution::OPERATE, Execution::QUALITY] as $grant) {
            $this->grantOnly($actor, $grant);
            $this->assertSame('/mes/preassembly', $this->destination($actor, '/mes/preassembly'));
            $this->getJson(self::API.'/preassembly')->assertOk();
        }
        $this->grantOnly($actor, 'view work orders');
        $this->getJson(self::API.'/preassembly')->assertForbidden();
    }

    public function test_structure_grant_reads_and_maintains_only_its_own_capability_directory(): void
    {
        $path = self::API.'/engineering/capabilities';
        $this->getJson($path)->assertUnauthorized();
        $actor = $this->actor();
        $foreign = $this->actor();
        $this->grantOnly($foreign, 'tab:structure');
        $foreignId = $this->actingAs($foreign)->postJson($path, ['code' => 'STRUCT-OTHER', 'name' => '外部能力'])
            ->assertCreated()->json('data.id');
        $this->actingAs($actor)->getJson($path)->assertForbidden()
            ->assertJsonPath('required_permissions', [Execution::ENGINEER, Execution::QUALITY, 'tab:production', 'tab:structure']);
        $this->grantOnly($actor, 'tab:structure');
        $id = $this->postJson($path, ['code' => 'STRUCT-OWN', 'name' => '装配能力'])->assertCreated()->json('data.id');
        $this->getJson($path.'?q=STRUCT-')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $id)->assertJsonPath('data.0.scope', 'tenant');
        $this->patchJson($path.'/'.$id, ['name' => '总装能力'])->assertOk()->assertJsonPath('data.name', '总装能力');
        $this->patchJson($path.'/'.$foreignId, ['name' => '越权修改'])->assertNotFound();
        $this->getJson($path.'?per_page=0')->assertUnprocessable()->assertJsonValidationErrors('per_page');
        foreach (['lines', 'workstations', 'warehouses', 'crafts', 'products'] as $resource) {
            $this->getJson(self::API.'/engineering/'.$resource)->assertForbidden();
        }
        $this->postJson(self::API.'/engineering/lines', [])->assertForbidden();
        foreach ([Execution::QUALITY, 'tab:production'] as $grant) {
            $this->grantOnly($actor, $grant);
            $this->getJson($path.'?q=STRUCT-OWN')->assertOk()->assertJsonPath('data.0.name', '总装能力');
            $this->patchJson($path.'/'.$id, ['name' => '只读'])->assertForbidden();
        }
        $this->grantOnly($actor);
        $this->getJson($path)->assertForbidden();
    }

    public function test_collaborators_can_resume_route_revisions_and_only_valid_paths_are_consumed(): void
    {
        $password = Str::random(32);
        $actor = $this->actor('Collaborator', ['password' => Hash::make($password)]);
        $target = '/mes/engineering/routes/42?step=3#tools';
        $this->assertNull($this->destination($actor, $target));
        foreach (Execution::ROUTE_EDIT_GRANTS as $grant) {
            $this->grantOnly($actor, $grant);
            $this->postJson(self::API.'/auth/login', ['username' => $actor->username, 'password' => $password, 'intended' => $target])
                ->assertOk()->assertJsonPath('data.session.default_home', '/mes/engineering/routes')
                ->assertJsonPath('data.session.resume_path', $target)->assertSessionMissing('url.intended');
            $this->assertSame('/mes/engineering/routes', $this->destination($actor, '/mes/engineering/routes'));
            foreach (['0', '01', '12345678901234567', '42/other'] as $invalid) {
                $this->assertNull($this->destination($actor, '/mes/engineering/routes/'.$invalid));
            }
            $this->postJson(self::API.'/auth/logout')->assertOk();
        }
    }

    public function test_session_recomputes_an_accessible_home_after_each_permission_change(): void
    {
        $actor = $this->actor();
        $this->actingAs($actor);
        foreach ([
            'tab:materials' => '/mes/engineering/materials',
            'tab:structure' => '/mes/engineering/lines',
            'tab:production' => '/mes/engineering/products',
            'tab:product_engineering' => '/mes/engineering/products',
            'tab:warehouse' => '/mes/warehouse/issues',
            'warehouse.issue' => '/mes/warehouse/issues',
            'warehouse.inventory' => '/mes/warehouse/inventory',
            'receiving.close' => '/mes/warehouse/receiving',
            'tab:connectivity' => '/mes/connectivity',
            'tab:machine_counters' => '/mes/connectivity',
            'edit work orders' => '/mes/planning',
            'view work orders' => '/mes/orders',
            'approve work order changes' => '/mes/orders',
            Execution::OPERATE => '/mes/preassembly',
            Execution::DEVICE => '/mes/terminal',
            'manage system settings' => '/mes',
        ] as $grant => $home) {
            $this->grantOnly($actor, $grant);
            $this->getJson(self::API.'/me')->assertOk()->assertJsonPath('data.default_home', $home)
                ->assertJsonPath('data.default_path', $home)->assertJsonPath('data.user.default_home', $home);
            $this->assertSame($home, $this->destination($actor, $home), $grant);
        }
        $this->grantOnly($actor);
        $this->getJson(self::API.'/me')->assertOk()->assertJsonPath('data.default_home', '/mes/settings');
        $this->getJson(self::API.'/home')->assertForbidden();
        $this->getJson(self::API.'/settings/account-pin')->assertOk();
        $this->assertSame('/mes/settings', $this->destination($actor, '/mes/settings'));
    }

    private function actor(string $role = 'Custom', array $attributes = []): User
    {
        return User::factory()->create($attributes + ['tenant_id' => Tenant::factory()->create()->id, 'account_type' => 'user'])
            ->assignRole(Role::findOrCreate($role, 'web'));
    }

    private function grantOnly(User $actor, string ...$grants): void
    {
        $actor->syncPermissions(array_map(fn ($grant) => Permission::findOrCreate($grant, 'web'), $grants));
    }

    private function destination(User $actor, string $target): ?string
    {
        $request = request();
        $request->setLaravelSession(app('session.store'));
        $request->session()->put('url.intended', $target);

        return app(MesLoginDestination::class)->resolve($request, $actor);
    }
}
