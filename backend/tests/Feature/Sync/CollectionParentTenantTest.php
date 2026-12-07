<?php

namespace Tests\Feature\Sync;

use App\Events\CollectionChanged;
use App\Models\Issue;
use App\Models\IssueAction;
use App\Models\Line;
use App\Models\ProductRevision;
use App\Models\ProductType;
use App\Models\Shift;
use App\Models\Tenant;
use App\Models\Tool;
use App\Models\User;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use App\Models\WorkOrder;
use App\Models\WorkstationType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CollectionParentTenantTest extends TestCase
{
    use RefreshDatabase;

    public function test_snapshots_and_deltas_use_parent_ownership_in_every_scope(): void
    {
        Role::findOrCreate('Admin', 'web');
        $events = [];
        Event::listen(CollectionChanged::class, function (CollectionChanged $event) use (&$events) {
            if ($event->op === 'upsert') {
                $channels = $events[$event->collection][$event->row['id']] ?? [];
                $events[$event->collection][$event->row['id']] = [...$channels, ...array_column($event->broadcastOn(), 'name')];
            }
        });

        $scopes = [null, Tenant::factory()->create()->id, Tenant::factory()->create()->id];
        $fixtures = [];
        foreach ($scopes as $tenantId) {
            $line = Line::factory()->create(['tenant_id' => $tenantId]);
            $order = WorkOrder::factory()->create(['line_id' => $line->id, 'tenant_id' => $tenantId]);
            $issue = Issue::factory()->for($order)->create();
            $product = ProductType::factory()->create(['tenant_id' => $tenantId]);
            $webhook = Webhook::factory()->create(['tenant_id' => $tenantId]);
            $fixtures[] = [
                'actor' => User::factory()->admin()->create(['tenant_id' => $tenantId]),
                'rows' => [
                    'issues_open' => $issue,
                    'issues_all' => $issue,
                    'issue_actions' => IssueAction::factory()->for($issue)->create(),
                    'product_revisions' => ProductRevision::factory()->for($product)->create(),
                    'shifts' => Shift::create(['line_id' => $line->id, 'name' => 'Line shift', 'start_time' => '06:00', 'end_time' => '14:00']),
                    'webhook_deliveries' => WebhookDelivery::factory()->for($webhook)->create(),
                ],
            ];
        }
        $shared = Shift::create(['name' => 'Shared shift', 'start_time' => '14:00', 'end_time' => '22:00']);
        $this->assertContains('private-col.g.shifts', $events['shifts'][$shared->id]);

        config(['broadcasting.default' => 'reverb']);
        require base_path('routes/channels.php');
        foreach ($fixtures as ['actor' => $actor, 'rows' => $rows]) {
            $key = $actor->tenant_id ?? 0;
            $this->actingAs($actor);
            foreach ($rows as $shape => $row) {
                $channel = "col.{$key}.{$shape}";
                $snapshot = $this->getJson('/api/collections/'.$shape)->assertOk()->assertJsonPath('channel', $channel)->json('rows');
                $visible = array_column($snapshot, 'id');
                $this->assertEqualsCanonicalizing($shape === 'shifts' ? [$row->id, $shared->id] : [$row->id], $visible);
                $this->assertSame(['private-'.$channel], $events[$shape][$row->id]);
            }

            $this->postJson('/broadcasting/auth', ['channel_name' => "private-col.{$key}.issues_all", 'socket_id' => '123.456'])->assertOk();
            $this->postJson('/broadcasting/auth', ['channel_name' => 'private-col.g.issues_all', 'socket_id' => '123.456'])->assertForbidden();
        }
    }

    public function test_admin_tools_with_shared_types_sync_in_every_scope_and_private_tools_stay_scoped(): void
    {
        Role::findOrCreate('Admin', 'web');
        Tenant::factory()->count(2)->create();
        $scopes = [null, ...Tenant::pluck('id')->all()];
        $sharedType = WorkstationType::factory()->create();
        $deltas = [];
        $private = [];
        $actors = [];
        Event::listen(CollectionChanged::class, function (CollectionChanged $event) use (&$deltas) {
            if ($event->collection === 'tools') {
                $deltas[$event->op][$event->row['id']][] = $event->broadcastOn()[0]->name;
            }
        });
        foreach ($scopes as $tenantId) {
            $privateType = WorkstationType::factory()->create(['tenant_key' => $tenantId ?? 0]);
            $private[$tenantId ?? 0] = Tool::create([
                'code' => 'PRIVATE-'.($tenantId ?? 0), 'name' => 'Private tool', 'workstation_type_id' => $privateType->id,
            ])->id;
            $actors[] = User::factory()->admin()->create(['tenant_id' => $tenantId]);
        }

        $this->actingAs($actors[1])->post('/admin/tools', [
            'code' => 'SHARED', 'name' => 'Shared tool', 'workstation_type_id' => $sharedType->id,
        ])->assertRedirect(route('admin.tools.index'));
        $shared = Tool::where('code', 'SHARED')->firstOrFail();

        $channels = [];
        foreach ($actors as $actor) {
            $key = $actor->tenant_id ?? 0;
            $channel = "col.{$key}.tools";
            $channels[] = 'private-'.$channel;
            $snapshot = $this->actingAs($actor)->getJson('/api/collections/tools')->assertOk()
                ->assertJsonPath('channel', $channel)->json('rows');
            $this->assertEqualsCanonicalizing([$private[$key], $shared->id], array_column($snapshot, 'id'));
            $this->assertSame(['private-'.$channel], $deltas['upsert'][$private[$key]]);
        }

        $this->assertEqualsCanonicalizing($channels, $deltas['upsert'][$shared->id]);
        $this->actingAs($actors[1])->delete('/admin/tools/'.$shared->id)->assertRedirect(route('admin.tools.index'));
        $this->assertEqualsCanonicalizing($channels, $deltas['delete'][$shared->id]);
    }

    public function test_deleting_and_restoring_a_line_broadcasts_its_live_shifts(): void
    {
        Role::findOrCreate('Admin', 'web');
        $tenant = Tenant::factory()->create();
        $line = Line::factory()->create(['tenant_id' => $tenant->id]);
        $shift = Shift::create(['line_id' => $line->id, 'name' => 'Line shift', 'start_time' => '06:00', 'end_time' => '14:00']);
        Shift::create(['line_id' => $line->id, 'name' => 'Deleted shift', 'start_time' => '14:00', 'end_time' => '22:00'])->delete();
        $shared = Shift::create(['name' => 'Shared shift', 'start_time' => '22:00', 'end_time' => '06:00']);
        $deltas = [];
        Event::listen(CollectionChanged::class, function (CollectionChanged $event) use (&$deltas) {
            if ($event->collection === 'shifts') {
                $deltas[] = [$event->op, $event->row['id'], $event->broadcastOn()[0]->name];
            }
        });
        $channel = "private-col.{$tenant->id}.shifts";
        $this->actingAs(User::factory()->admin()->create(['tenant_id' => $tenant->id]));

        $line->delete();
        $this->assertSame([['delete', $shift->id, $channel]], $deltas);
        $this->getJson('/api/collections/shifts')->assertOk()->assertJsonPath('rows.0.id', $shared->id)->assertJsonCount(1, 'rows');

        $line->restore();
        $this->assertSame([['delete', $shift->id, $channel], ['upsert', $shift->id, $channel]], $deltas);
        $this->getJson('/api/collections/shifts')->assertOk()->assertJsonCount(2, 'rows');

        $deltas = [];
        $line->forceDelete();
        $this->assertNull($shift->fresh()->line_id);
        $this->assertEqualsCanonicalizing([
            ['upsert', $shift->id, 'private-col.g.shifts'],
            ['upsert', $shift->id, 'private-col.0.shifts'],
            ...Tenant::pluck('id')->map(fn ($id) => ['upsert', $shift->id, "private-col.{$id}.shifts"])->all(),
        ], $deltas);
    }
}
