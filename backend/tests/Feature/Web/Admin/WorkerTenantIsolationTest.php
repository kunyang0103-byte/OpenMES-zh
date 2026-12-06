<?php

namespace Tests\Feature\Web\Admin;

use App\Models\EmployeeActivity;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Worker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Workers belong to a tenant: a user sees, opens and changes only their own
 * tenant's workers, and a worker someone creates lands in that person's tenant.
 */
class WorkerTenantIsolationTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenantA;

    private Tenant $tenantB;

    private User $adminA;

    private Worker $workerA;

    private Worker $workerB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\RolesAndPermissionsSeeder::class);

        $this->tenantA = Tenant::create(['name' => 'Tenant A']);
        $this->tenantB = Tenant::create(['name' => 'Tenant B']);

        $this->adminA = User::factory()->create(['tenant_id' => $this->tenantA->id]);
        $this->adminA->assignRole('Admin');

        $this->workerA = Worker::factory()->create(['code' => 'W-A', 'tenant_id' => $this->tenantA->id]);
        $this->workerB = Worker::factory()->create(['code' => 'W-B', 'tenant_id' => $this->tenantB->id]);
    }

    public function test_the_worker_list_carries_only_the_own_tenants_workers(): void
    {
        $this->actingAs($this->adminA)
            ->getJson('/api/collections/workers')
            ->assertOk()
            ->assertJsonPath('channel', "col.{$this->tenantA->id}.workers")
            ->assertJsonCount(1, 'rows')
            ->assertJsonPath('rows.0.code', 'W-A');
    }

    public function test_another_tenants_worker_cannot_be_opened_or_changed(): void
    {
        $this->actingAs($this->adminA);

        $this->get(route('admin.workers.show', $this->workerB))->assertNotFound();
        $this->get(route('admin.workers.edit', $this->workerB))->assertNotFound();
        $this->post(route('admin.workers.toggle-active', $this->workerB))->assertNotFound();
        // A DELETE that misses its record goes back with a notice instead of a
        // 404 page (bootstrap/app.php) — the same as for an already deleted one.
        $this->delete(route('admin.workers.destroy', $this->workerB))->assertSessionHas('info');

        $workerB = Worker::withoutGlobalScopes()->find($this->workerB->id);
        $this->assertNull($workerB->deleted_at);
        $this->assertTrue($workerB->is_active);
    }

    public function test_a_new_worker_lands_in_the_creators_tenant(): void
    {
        $this->actingAs($this->adminA)
            ->post(route('admin.workers.store'), ['code' => 'W-NEW', 'name' => 'New Worker'])
            ->assertRedirect();

        $this->assertSame($this->tenantA->id, Worker::withoutGlobalScopes()->where('code', 'W-NEW')->value('tenant_id'));
    }

    public function test_standalone_and_tenant_workers_are_isolated_in_snapshots_and_live_channels(): void
    {
        $standalone = User::factory()->admin()->create(['tenant_id' => null]);
        $worker = Worker::factory()->create(['code' => 'W-S', 'tenant_id' => null]);
        $snapshot = '/api/collections/workers';
        $this->actingAs($standalone)->getJson($snapshot)->assertOk()
            ->assertJsonCount(1, 'rows')->assertJsonPath('rows.0.code', $worker->code)->assertJsonPath('channel', 'col.g.workers');
        $this->assertSame([$worker->code], Worker::query()->pluck('code')->all());
        $this->get(route('admin.workers.show', $this->workerA))->assertNotFound();
        $this->actingAs($this->adminA)->getJson($snapshot)->assertOk()
            ->assertJsonCount(1, 'rows')->assertJsonPath('rows.0.code', $this->workerA->code);
        $this->get(route('admin.workers.show', $worker))->assertNotFound();

        config(['broadcasting.default' => 'reverb']);
        require base_path('routes/channels.php');
        $subscribe = fn (string $tenant) => $this->postJson('/broadcasting/auth', [
            'channel_name' => "private-col.{$tenant}.workers",
            'socket_id' => '1234.5678',
        ]);
        $subscribe('g')->assertForbidden();
        $subscribe((string) $this->adminA->tenant_id)->assertOk();
        $this->actingAs($standalone);
        $subscribe('g')->assertOk();
        $subscribe((string) $this->adminA->tenant_id)->assertForbidden();
    }

    public function test_the_migration_gives_existing_workers_a_tenant(): void
    {
        $migration = require database_path('migrations/2026_10_11_120000_add_tenant_id_to_workers_table.php');
        $migration->down();

        $worker = fn (string $code) => DB::table('workers')->insertGetId(['code' => $code, 'name' => $code, 'created_at' => now(), 'updated_at' => now()]);
        $activity = fn (int $workerId, Tenant $tenant) => EmployeeActivity::factory()->create(['worker_id' => $workerId, 'tenant_id' => $tenant->id]);

        // An account in B outweighs a schedule entry in A.
        $withAccount = $worker('W-ACC');
        $account = User::factory()->create(['tenant_id' => $this->tenantB->id, 'worker_id' => $withAccount]);
        $scheduled = $activity($withAccount, $this->tenantA);

        // No account: the schedule decides…
        $onlySchedule = $worker('W-SCHED');
        $activity($onlySchedule, $this->tenantB);

        // …unless it points at two tenants.
        $split = $worker('W-SPLIT');
        $activity($split, $this->tenantA);
        $activity($split, $this->tenantB);

        // Nothing at all: the oldest tenant.
        $untied = $worker('W-NONE');

        $migration->up();

        $tenantOf = fn (int $id) => DB::table('workers')->where('id', $id)->value('tenant_id');
        $oldest = DB::table('tenants')->orderBy('id')->value('id');

        $this->assertSame($this->tenantB->id, $tenantOf($withAccount));
        $this->assertSame($this->tenantB->id, $tenantOf($onlySchedule));
        $this->assertNull($tenantOf($split));
        $this->assertSame($oldest, $tenantOf($untied));
        $this->assertSame([$split], DB::table('workers')->whereNull('tenant_id')->pluck('id')->all());

        // Adding the column must not set off anything that points at workers.
        $this->assertSame($withAccount, DB::table('users')->where('id', $account->id)->value('worker_id'));
        $this->assertTrue(DB::table('employee_activities')->where('id', $scheduled->id)->exists());
    }
}
