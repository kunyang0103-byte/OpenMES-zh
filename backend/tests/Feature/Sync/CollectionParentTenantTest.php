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
use App\Models\User;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use App\Models\WorkOrder;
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
}
