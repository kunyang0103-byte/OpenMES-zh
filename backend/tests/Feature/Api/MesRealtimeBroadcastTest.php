<?php

namespace Tests\Feature\Api;

use App\Events\Mes\MesWorkspaceUpdated;
use App\Http\Middleware\EnsureAfterSalesScope;
use App\Http\Middleware\EnsurePasswordChanged;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Execution\Execution;
use App\Services\Traceability\ShippedUnitTrace;
use App\Support\InspectionPermissions;
use App\Sync\MesRealtimeBroadcaster;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Testing\TestResponse;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class MesRealtimeBroadcastTest extends TestCase
{
    use RefreshDatabase;

    private function registerChannels(): void
    {
        // PHPUnit's null broadcaster skips authorization. Register on the real driver.
        config(['broadcasting.default' => 'reverb']);
        require base_path('routes/channels.php');
    }

    private function subscribe(string $tenant, string $topic): TestResponse
    {
        return $this->postJson('/broadcasting/auth', [
            'channel_name' => "private-mes.tenant.{$tenant}.{$topic}",
            'socket_id' => '1234.5678',
        ]);
    }

    public function test_tenant_and_standalone_subscriptions_are_mutually_exclusive(): void
    {
        $tenant = Tenant::factory()->create();
        $other = Tenant::factory()->create();
        $admin = Role::findOrCreate('Admin', 'web');
        $member = User::factory()->create(['tenant_id' => $tenant->id])->assignRole($admin);
        $standalone = User::factory()->create(['tenant_id' => null])->assignRole($admin);
        $this->registerChannels();

        $this->actingAs($member);
        $this->subscribe((string) $tenant->id, 'wallboard')->assertOk()->assertJsonStructure(['auth']);
        $this->subscribe((string) $other->id, 'wallboard')->assertForbidden();
        $this->subscribe('0'.$tenant->id, 'wallboard')->assertForbidden();
        $this->subscribe('g', 'wallboard')->assertForbidden();

        $this->actingAs($standalone);
        $this->subscribe('g', 'wallboard')->assertOk()->assertJsonStructure(['auth']);
        $this->subscribe((string) $tenant->id, 'wallboard')->assertForbidden();
        $this->subscribe('g', 'unknown')->assertForbidden();
    }

    public static function grants(): iterable
    {
        $supervised = ['wallboard', 'orders', 'quality', 'andon', 'maintenance', 'terminal'];
        yield 'admin' => ['Admin', null, $supervised];
        yield 'supervisor' => ['Supervisor', null, $supervised];
        yield 'operator' => ['Operator', null, ['terminal']];
        yield 'operator with execution access' => ['Operator', Execution::OPERATE, ['andon', 'terminal']];
        yield 'operate without a role' => [null, Execution::OPERATE, ['andon', 'terminal']];
        yield 'no grants' => [null, null, []];
        yield 'supervise' => [null, Execution::SUPERVISE, $supervised];
        yield 'quality' => [null, Execution::QUALITY, ['quality', 'andon', 'maintenance']];
        yield 'engineer' => [null, Execution::ENGINEER, ['maintenance']];
        yield 'settings' => [null, 'manage system settings', ['andon', 'maintenance']];
        foreach (['view work orders', 'create work orders', 'edit work orders', 'approve work order changes'] as $permission) {
            yield $permission => [null, $permission, ['orders']];
        }
        foreach ([Execution::FINAL, InspectionPermissions::PERFORM, InspectionPermissions::DISPOSITION] as $permission) {
            yield $permission => [null, $permission, ['quality']];
        }
        foreach ([Execution::MATERIAL_SIGN, Execution::DEVICE] as $permission) {
            yield $permission => [null, $permission, ['terminal']];
        }
    }

    #[DataProvider('grants')]
    public function test_subscriptions_require_the_grant_for_each_topic(?string $role, ?string $permission, array $allowed): void
    {
        $user = User::factory()->create();
        if ($role) {
            $user->assignRole(Role::findOrCreate($role, 'web'));
        }
        if ($permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }

        $this->registerChannels();
        $this->actingAs($user);
        foreach (MesRealtimeBroadcaster::TOPICS as $topic) {
            $this->subscribe('g', $topic)->assertStatus(in_array($topic, $allowed, true) ? 200 : 403);
        }
    }

    public function test_channel_itself_denies_guests_and_restricted_accounts_even_with_admin_role(): void
    {
        $admin = Role::findOrCreate('Admin', 'web');
        $afterSales = User::factory()->create()->assignRole($admin, Role::findOrCreate(ShippedUnitTrace::ROLE, 'web'));
        $station = User::factory()->create(['account_type' => 'workstation', 'workbench_login_enabled' => true])->assignRole($admin);
        $restricted = User::factory()->forcePasswordChange()->create()->assignRole($admin);
        $this->registerChannels();

        $this->subscribe('g', 'wallboard')->assertForbidden();
        foreach ([$afterSales, $station, $restricted] as $user) {
            $this->actingAs($user);
            $this->subscribe('g', 'wallboard')->assertForbidden();
        }

        // Exercise the channel callback even where the web middleware would already deny access.
        $this->withoutMiddleware([EnsureAfterSalesScope::class, EnsurePasswordChanged::class]);
        foreach ([$afterSales, $station, $restricted] as $user) {
            $this->actingAs($user);
            foreach (MesRealtimeBroadcaster::TOPICS as $topic) {
                $this->subscribe('g', $topic)->assertForbidden();
            }
        }
    }

    public function test_event_contains_only_the_invalidation_hint_on_a_private_channel(): void
    {
        $this->freezeTime();
        $event = new MesWorkspaceUpdated(7, 'orders', 'released', 21);
        $this->assertSame('mes.updated', $event->broadcastAs());
        $this->assertEquals([new PrivateChannel('mes.tenant.7.orders')], $event->broadcastOn());
        $this->assertSame([
            'topic' => 'orders', 'reason' => 'released', 'entity_id' => 21, 'at' => now()->toIso8601String(),
        ], $event->broadcastWith());
        $global = new MesWorkspaceUpdated(null, 'quality');
        $this->assertSame('private-mes.tenant.g.quality', $global->broadcastOn()[0]->name);
        $this->assertSame('updated', $global->broadcastWith()['reason']);
        $this->assertNull($global->broadcastWith()['entity_id']);
    }

    public function test_rollback_discards_notifications_and_releases_the_key_for_the_next_commit(): void
    {
        Event::fake([MesWorkspaceUpdated::class]);
        DB::beginTransaction();
        MesRealtimeBroadcaster::notify(7, 'orders', 'discarded');
        DB::rollBack();
        Event::assertNotDispatched(MesWorkspaceUpdated::class);

        DB::transaction(function (): void {
            MesRealtimeBroadcaster::notify(7, 'orders', 'released', 21);
            Event::assertNotDispatched(MesWorkspaceUpdated::class);
        });
        Event::assertDispatchedTimes(MesWorkspaceUpdated::class, 1);
        Event::assertDispatched(MesWorkspaceUpdated::class, fn ($event) => $event->reason === 'released' && $event->entityId === 21);
    }

    public function test_each_commit_coalesces_by_tenant_and_topic_and_keeps_the_first_hint(): void
    {
        Event::fake([MesWorkspaceUpdated::class]);
        DB::transaction(function (): void {
            MesRealtimeBroadcaster::notify(7, ['orders', 'wallboard', 'orders'], 'released');
            MesRealtimeBroadcaster::notify(7, 'orders', 'changed');
            MesRealtimeBroadcaster::notify(null, 'orders');
            MesRealtimeBroadcaster::notify(8, 'orders');
            Event::assertNotDispatched(MesWorkspaceUpdated::class);
        });
        Event::assertDispatchedTimes(MesWorkspaceUpdated::class, 4);
        foreach ([[7, 'orders', 'released'], [7, 'wallboard', 'released'], [null, 'orders', 'updated'], [8, 'orders', 'updated']] as $hint) {
            Event::assertDispatched(MesWorkspaceUpdated::class, fn ($e) => [$e->tenantId, $e->topic, $e->reason] === $hint);
        }

        MesRealtimeBroadcaster::notify(7, ['orders', 'orders']);
        Event::assertDispatchedTimes(MesWorkspaceUpdated::class, 5);
    }

    public function test_savepoint_rollback_preserves_outer_keys_and_frees_discarded_keys(): void
    {
        Event::fake([MesWorkspaceUpdated::class]);
        DB::transaction(function (): void {
            DB::transaction(fn () => MesRealtimeBroadcaster::notify(7, 'orders'));
            DB::beginTransaction();
            MesRealtimeBroadcaster::notify(7, 'andon', 'discarded');
            DB::rollBack();
            MesRealtimeBroadcaster::notify(7, ['orders', 'andon'], 'saved');
            Event::assertNotDispatched(MesWorkspaceUpdated::class);
        });
        Event::assertDispatchedTimes(MesWorkspaceUpdated::class, 2);
        Event::assertDispatched(MesWorkspaceUpdated::class, fn ($e) => $e->topic === 'orders' && $e->reason === 'updated');
        Event::assertDispatched(MesWorkspaceUpdated::class, fn ($e) => $e->topic === 'andon' && $e->reason === 'saved');
    }

    public function test_invalid_topic_rejects_the_whole_batch_before_any_dispatch(): void
    {
        Event::fake([MesWorkspaceUpdated::class]);
        $this->expectException(InvalidArgumentException::class);
        try {
            MesRealtimeBroadcaster::notify(7, ['orders', 'unknown']);
        } finally {
            Event::assertNotDispatched(MesWorkspaceUpdated::class);
        }
    }

    public function test_failed_delivery_is_reported_without_failing_the_commit_or_blocking_other_topics(): void
    {
        config(['broadcasting.default' => 'null']);
        Exceptions::fake();
        $failure = new RuntimeException('Reverb unavailable');
        $delivered = [];
        Event::listen(MesWorkspaceUpdated::class, function (MesWorkspaceUpdated $event) use ($failure, &$delivered): void {
            if ($event->topic === 'orders') {
                throw $failure;
            }
            $delivered[] = $event->topic;
        });

        DB::transaction(fn () => MesRealtimeBroadcaster::notify(7, ['orders', 'wallboard']));

        Exceptions::assertReported(fn (RuntimeException $e) => $e === $failure);
        $this->assertSame(['wallboard'], $delivered);
    }
}
