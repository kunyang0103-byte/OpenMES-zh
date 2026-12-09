<?php

namespace Tests\Feature\Api;

use App\Events\CollectionChanged;
use App\Models\Line;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Workstation;
use App\Models\WorkstationType;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class WorkstationTypeApiTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected User $operator;

    protected string $adminToken;

    protected string $operatorToken;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\RolesAndPermissionsSeeder::class);
        $this->admin = User::factory()->create();
        $this->admin->assignRole('Admin');
        $this->adminToken = $this->admin->createToken('test')->plainTextToken;
        $this->operator = User::factory()->create();
        $this->operator->assignRole('Operator');
        $this->operatorToken = $this->operator->createToken('test')->plainTextToken;
    }

    private function authAdmin()
    {
        return $this->withHeader('Authorization', "Bearer {$this->adminToken}");
    }

    private function authOperator()
    {
        return $this->withHeader('Authorization', "Bearer {$this->operatorToken}");
    }

    public function test_anyone_can_list(): void
    {
        WorkstationType::create(['code' => 'WT-A', 'name' => 'Welding', 'is_active' => true]);
        WorkstationType::create(['code' => 'WT-B', 'name' => 'Inactive', 'is_active' => false]);

        $r = $this->authOperator()->getJson('/api/v1/workstation-types');
        $r->assertStatus(200);
        $this->assertCount(1, $r->json('data')); // active only by default
    }

    public function test_scoped_references_and_reverb_namespaces_keep_standalone_and_named_tenants_apart(): void
    {
        $tenant = Tenant::factory()->create();
        $shared = WorkstationType::factory()->create(['is_active' => true]);
        $named = WorkstationType::factory()->create(['tenant_key' => $tenant->id, 'is_active' => true]);
        $changes = [];
        Event::listen(CollectionChanged::class, function (CollectionChanged $event) use (&$changes) {
            if ($event->collection === 'workstation_types') {
                $changes[] = $event->broadcastOn()[0]->name;
            }
        });
        $standalone = WorkstationType::factory()->create(['tenant_key' => 0, 'is_active' => true]);
        $this->assertSame(['private-col.0.workstation_types'], $changes);

        $this->actingAs($this->admin)->getJson('/api/collections/workstation_types')
            ->assertOk()->assertJsonPath('channel', 'col.0.workstation_types')->assertJsonCount(2, 'rows')
            ->assertJsonFragment(['id' => $shared->id])->assertJsonFragment(['id' => $standalone->id])
            ->assertJsonMissing(['id' => $named->id]);

        $admin = User::factory()->create(['tenant_id' => $tenant->id]);
        $admin->assignRole('Admin');
        $this->actingAs($admin)->getJson('/api/collections/workstation_types')
            ->assertOk()->assertJsonPath('channel', "col.{$tenant->id}.workstation_types")->assertJsonCount(2, 'rows')
            ->assertJsonFragment(['id' => $shared->id])->assertJsonFragment(['id' => $named->id])
            ->assertJsonMissing(['id' => $standalone->id]);
        $this->getJson("/api/v1/workstation-types/{$standalone->id}")->assertNotFound();

        $line = Line::factory()->create(['tenant_id' => $tenant->id]);
        $payload = ['code' => 'API-BENCH', 'name' => 'API bench'];
        $this->postJson("/api/v1/lines/{$line->id}/workstations", $payload + ['workstation_type_id' => $standalone->id])
            ->assertUnprocessable()->assertJsonValidationErrors('workstation_type_id');
        $this->postJson("/api/v1/lines/{$line->id}/workstations", $payload + ['workstation_type_id' => $named->id])
            ->assertCreated()->assertJsonPath('data.workstation_type_id', $named->id);
    }

    public function test_admin_can_create(): void
    {
        $r = $this->authAdmin()->postJson('/api/v1/workstation-types', [
            'code' => 'WT-1', 'name' => 'Welding station',
        ]);
        $r->assertStatus(201)->assertJsonPath('data.code', 'WT-1');
    }

    public function test_tenant_writes_are_owned_and_shared_types_are_read_only(): void
    {
        [$tenant, $other] = Tenant::factory()->count(2)->create();
        $admin = User::factory()->admin()->create(['tenant_id' => $tenant->id]);
        $shared = WorkstationType::factory()->create(['code' => 'BENCH', 'is_active' => true]);
        $foreign = WorkstationType::factory()->create(['code' => 'BENCH', 'tenant_key' => $other->id]);
        $api = '/api/v1/workstation-types';
        $payload = ['code' => 'BENCH', 'name' => 'Tenant bench'];
        $this->actingAs($admin)->getJson("$api/$shared->id")->assertOk();
        $this->getJson("$api/$foreign->id")->assertNotFound();
        $ownId = $this->postJson($api, $payload)->assertCreated()->assertJsonPath('data.tenant_key', $tenant->id)->json('data.id');
        $this->postJson($api, $payload)->assertUnprocessable()->assertJsonValidationErrors('code');
        $otherOwn = WorkstationType::factory()->create(['code' => 'OTHER', 'tenant_key' => $tenant->id]);
        $this->patchJson("$api/$ownId", ['code' => $otherOwn->code])->assertUnprocessable()->assertJsonValidationErrors('code');
        $this->patchJson("$api/$ownId", $payload)->assertOk();
        $this->postJson("$api/$ownId/toggle-active")->assertOk()->assertJsonPath('data.is_active', false);
        $this->deleteJson("$api/$ownId")->assertOk();

        $this->patchJson("$api/$shared->id", $payload)->assertForbidden();
        $this->postJson("$api/$shared->id/toggle-active")->assertForbidden();
        $this->deleteJson("$api/$shared->id")->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->actingAs($admin, 'web');
        $this->putJson("/admin/workstation-types/$shared->id", $payload)->assertForbidden();
        $this->postJson("/admin/workstation-types/$shared->id/toggle-active")->assertForbidden();
        $this->deleteJson("/admin/workstation-types/$shared->id")->assertForbidden();
        $this->assertDatabaseHas('workstation_types', ['id' => $shared->id, 'name' => $shared->name, 'is_active' => true]);

        $shared->delete();
        $restore = "/api/v1/trash/workstation_types/$shared->id/restore";
        $this->postJson($restore)->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->actingAs($this->admin, 'web')->postJson($restore)->assertOk();
        $this->patchJson("$api/$shared->id", ['name' => 'Updated standalone bench'])->assertOk();
        $this->postJson("$api/$shared->id/toggle-active")->assertOk();
        $this->deleteJson("$api/$shared->id")->assertOk();
    }

    public function test_headless_standalone_sees_shared_and_standalone_types_only(): void
    {
        $tenant = Tenant::factory()->create();
        $shared = WorkstationType::factory()->create();
        $standalone = WorkstationType::factory()->create(['tenant_key' => 0]);
        $named = WorkstationType::factory()->create(['tenant_key' => $tenant->id]);

        $context = app(TenantContext::class);
        $this->assertSame([$shared->id, $standalone->id], $context->within(null, fn () => WorkstationType::orderBy('id')->pluck('id')->all()));
        $this->assertSame([$shared->id, $named->id], $context->within($tenant->id, fn () => WorkstationType::orderBy('id')->pluck('id')->all()));
    }

    public function test_create_requires_unique_code(): void
    {
        WorkstationType::create(['code' => 'DUP', 'name' => 'X']);
        $this->authAdmin()->postJson('/api/v1/workstation-types', [
            'code' => 'DUP', 'name' => 'Y',
        ])->assertStatus(422)->assertJsonValidationErrors(['code']);
    }

    public function test_operator_cannot_create(): void
    {
        $this->authOperator()->postJson('/api/v1/workstation-types', [
            'code' => 'X', 'name' => 'X',
        ])->assertStatus(403);
    }

    public function test_admin_can_update(): void
    {
        $wt = WorkstationType::create(['code' => 'X', 'name' => 'Old']);
        $this->authAdmin()->patchJson("/api/v1/workstation-types/{$wt->id}", [
            'name' => 'New',
        ])->assertStatus(200);
        $this->assertDatabaseHas('workstation_types', ['id' => $wt->id, 'name' => 'New']);
    }

    public function test_admin_can_delete_unused(): void
    {
        $wt = WorkstationType::create(['code' => 'X', 'name' => 'Y']);
        $this->authAdmin()->deleteJson("/api/v1/workstation-types/{$wt->id}")
            ->assertStatus(200);
        $this->assertSoftDeleted('workstation_types', ['id' => $wt->id]);
    }

    public function test_cannot_delete_when_referenced(): void
    {
        $wt = WorkstationType::create(['code' => 'X', 'name' => 'Y']);
        $line = Line::factory()->create();
        Workstation::factory()->create([
            'line_id' => $line->id,
            'workstation_type_id' => $wt->id,
        ]);

        $this->authAdmin()->deleteJson("/api/v1/workstation-types/{$wt->id}")
            ->assertStatus(422);
    }

    public function test_admin_can_toggle_active(): void
    {
        $wt = WorkstationType::create(['code' => 'X', 'name' => 'Y', 'is_active' => true]);
        $this->authAdmin()->postJson("/api/v1/workstation-types/{$wt->id}/toggle-active")
            ->assertStatus(200);
        $this->assertFalse($wt->fresh()->is_active);
    }
}
