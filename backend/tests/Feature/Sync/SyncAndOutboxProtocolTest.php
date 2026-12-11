<?php

namespace Tests\Feature\Sync;

use App\Events\CollectionChanged;
use App\Events\Machine\ShiftMonitorChanged;
use App\Events\OperatorLineChanged;
use App\Extension\Contracts\ScopeProvider;
use App\Jobs\DeliverWebhookJob;
use App\Models\Line;
use App\Models\MachineConnection;
use App\Models\MachineEvent;
use App\Models\MachineTag;
use App\Models\MachineTopic;
use App\Models\TopicMapping;
use App\Models\User;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use App\Models\WorkOrder;
use App\Models\Workstation;
use App\Services\Connectivity\ActionExecutor;
use App\Services\Connectivity\ReconnectBackoff;
use App\Services\Webhooks\WebhookDispatcher;
use App\Support\WebhookEventRegistry;
use App\Support\WebhookNetworkAllowlist;
use App\Sync\CollectionBroadcaster;
use App\Sync\OperatorLineBroadcaster;
use App\Sync\ShiftMonitorBroadcaster;
use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class SyncAndOutboxProtocolTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Role::findOrCreate('Admin', 'web');
    }

    private function admin(): User
    {
        return User::factory()->admin()->create(['force_password_change' => false]);
    }

    public function test_snapshot_watermark_and_broadcast_seq_are_strictly_monotonic(): void
    {
        $admin = $this->admin();

        $captured = [];
        $allCaptured = [];
        Event::listen(CollectionChanged::class, function (CollectionChanged $e) use (&$captured, &$allCaptured) {
            $payload = $e->broadcastWith();
            $allCaptured[] = $payload;
            if ($e->collection === 'lines_all') {
                $captured[] = $payload;
            }
        });

        $snap0 = $this->actingAs($admin)->getJson('/api/collections/lines_all')
            ->assertOk()
            ->assertJsonStructure(['rows', 'channel', 'at', 'watermarkSeq']);
        $wm0 = $snap0->json('watermarkSeq');
        $this->assertIsInt($wm0);

        Line::factory()->create(['code' => 'WM-1']);
        Line::factory()->create(['code' => 'WM-2']);

        $this->assertCount(2, $captured);
        $this->assertGreaterThan($wm0, $captured[0]['seq']);
        $this->assertGreaterThan($captured[0]['seq'], $captured[1]['seq']);

        $snap1 = $this->actingAs($admin)->getJson('/api/collections/lines_all')->assertOk();
        $latestSeq = end($allCaptured)['seq'];
        $this->assertSame($latestSeq, $snap1->json('watermarkSeq'));
        $this->assertGreaterThanOrEqual($captured[1]['seq'], $snap1->json('watermarkSeq'));

        // A rolled-back transaction must never advance sequence or emit a delta.
        $countBeforeRollback = count($allCaptured);
        try {
            DB::transaction(function () {
                Line::factory()->create(['code' => 'WM-ROLLBACK']);
                throw new \RuntimeException('abort');
            });
        } catch (\RuntimeException) {
        }

        $this->assertCount($countBeforeRollback, $allCaptured);
        $this->assertSame($latestSeq, CollectionBroadcaster::currentSequence());
    }

    public function test_flush_preserves_prior_partition_routing_and_emits_delete_to_old_partition(): void
    {
        $scopes = new class implements ScopeProvider
        {
            public function switcher(User $user): ?array
            {
                return null;
            }

            public function constrainSnapshot(string $collection, string $table, Builder $query, User $user): void {}

            public function subscriptionPartition(string $collection, string $table, User $user): ?string
            {
                return null;
            }

            public function rowPartitions(string $collection, string $table, array $attributes): array
            {
                if ($table !== 'lines' || ! isset($attributes['area_id'])) {
                    return [];
                }

                return ['p'.$attributes['area_id']];
            }

            public function allowsPartition(User $user, string $collection, ?string $partition): bool
            {
                return true;
            }
        };
        $this->app->instance(ScopeProvider::class, $scopes);

        $line = Line::factory()->create(['area_id' => 1]);

        $captured = [];
        Event::listen(CollectionChanged::class, function (CollectionChanged $e) use (&$captured) {
            if ($e->collection === 'lines_all') {
                $captured[] = $e;
            }
        });

        // Simulate a mass query-builder update bypassing Eloquent events, then flush($line).
        DB::table('lines')->where('id', $line->id)->update(['area_id' => 2]);
        CollectionBroadcaster::flush($line);

        $this->assertCount(2, $captured);
        [$upsert, $removal] = $captured;
        $this->assertSame('upsert', $upsert->op);
        $this->assertSame(['private-col.g.lines_all', 'private-col.g@p2.lines_all'], array_map(fn ($c) => $c->name, $upsert->broadcastOn()));
        $this->assertSame('delete', $removal->op);
        $this->assertSame(['private-col.g@p1.lines_all'], array_map(fn ($c) => $c->name, $removal->broadcastOn()));
        $this->assertSame($line->id, $removal->row['id']);
    }

    public function test_reset_packaging_shift_command_flushes_collection_broadcasts(): void
    {
        $order = WorkOrder::factory()->create([
            'status' => WorkOrder::STATUS_IN_PROGRESS,
            'packed_qty' => 15,
        ]);

        $captured = [];
        Event::listen(CollectionChanged::class, function (CollectionChanged $e) use (&$captured) {
            if (in_array($e->collection, ['work_orders_active', 'work_orders_all'], true)) {
                $captured[$e->collection][] = $e;
            }
        });

        $this->artisan('packaging:reset-shift')->assertSuccessful();

        $this->assertSame(0, (int) $order->fresh()->packed_qty);
        $this->assertNotEmpty($captured['work_orders_active'] ?? []);
        $this->assertNotEmpty($captured['work_orders_all'] ?? []);
        $this->assertSame(0, (int) $captured['work_orders_all'][0]->row['packed_qty']);
    }

    public function test_broadcasters_reset_in_flight_arrays_cleanly_on_rollback_and_commit(): void
    {
        $line = Line::factory()->create();
        $ws = Workstation::factory()->create(['line_id' => $line->id]);
        $order = WorkOrder::factory()->create(['line_id' => $line->id, 'produced_qty' => 0]);

        $lineEvents = [];
        $monitorEvents = [];
        Event::listen(OperatorLineChanged::class, function (OperatorLineChanged $e) use (&$lineEvents) {
            $lineEvents[] = $e->lineId;
        });
        Event::listen(ShiftMonitorChanged::class, function (ShiftMonitorChanged $e) use (&$monitorEvents) {
            $monitorEvents[] = $e->workstationId;
        });

        // Failed transaction triggers TransactionRolledBack reset.
        try {
            DB::transaction(function () use ($order, $ws) {
                $order->update(['produced_qty' => 5]);
                MachineEvent::create([
                    'workstation_id' => $ws->id,
                    'event_type' => MachineEvent::TYPE_COUNTER,
                    'event_timestamp' => now(),
                    'payload' => ['delta' => 1, 'kind' => 'good'],
                ]);
                throw new \RuntimeException('rollback');
            });
        } catch (\RuntimeException) {
        }

        $this->assertSame([], $lineEvents);
        $this->assertSame([], $monitorEvents);

        // Next committed transaction still broadcasts cleanly (no stuck static flags).
        DB::transaction(function () use ($order, $ws) {
            $order->fresh()->update(['produced_qty' => 10]);
            MachineEvent::create([
                'workstation_id' => $ws->id,
                'event_type' => MachineEvent::TYPE_COUNTER,
                'event_timestamp' => now(),
                'payload' => ['delta' => 2, 'kind' => 'good'],
            ]);
        });

        $this->assertSame([$line->id], $lineEvents);
        $this->assertSame([$ws->id], $monitorEvents);

        $queuedLine = (new \ReflectionProperty(OperatorLineBroadcaster::class, 'queued'))->getValue();
        $routedLine = (new \ReflectionProperty(OperatorLineBroadcaster::class, 'routed'))->getValue();
        $queuedMonitor = (new \ReflectionProperty(ShiftMonitorBroadcaster::class, 'queued'))->getValue();
        $this->assertSame([], $queuedLine);
        $this->assertSame([], $routedLine);
        $this->assertSame([], $queuedMonitor);
    }

    public function test_webhook_outbox_persists_inside_transaction_and_rolls_back_atomically(): void
    {
        Bus::fake();
        $webhook = Webhook::factory()->subscribedTo([WebhookEventRegistry::WORK_ORDER_STATUS_CHANGED])->create();
        $dispatcher = app(WebhookDispatcher::class);

        $seenInsideTx = false;
        DB::transaction(function () use ($dispatcher, $webhook, &$seenInsideTx) {
            $dispatcher->dispatch(WebhookEventRegistry::WORK_ORDER_STATUS_CHANGED, ['id' => 101]);

            // Row MUST exist in DB before commit, while job MUST NOT be dispatched yet.
            $seenInsideTx = WebhookDelivery::where('webhook_id', $webhook->id)
                ->where('status', WebhookDelivery::STATUS_PENDING)
                ->exists();
            Bus::assertNotDispatched(DeliverWebhookJob::class);
        });

        $this->assertTrue($seenInsideTx);
        Bus::assertDispatchedTimes(DeliverWebhookJob::class, 1);

        // Rolled-back transaction removes the outbox row and never dispatches the job.
        Bus::fake();
        $beforeCount = WebhookDelivery::count();
        try {
            DB::transaction(function () use ($dispatcher) {
                $dispatcher->dispatch(WebhookEventRegistry::WORK_ORDER_STATUS_CHANGED, ['id' => 102]);
                throw new \RuntimeException('abort');
            });
        } catch (\RuntimeException) {
        }

        $this->assertSame($beforeCount, WebhookDelivery::count());
        Bus::assertNotDispatched(DeliverWebhookJob::class);
    }

    public function test_deliver_webhook_job_claims_atomically_and_retries_cleanly(): void
    {
        Http::fakeSequence()
            ->push('temporary error', 500)
            ->push('ok', 200);

        $webhook = Webhook::factory()->create(['url' => 'https://8.8.8.8/hook']);
        $delivery = WebhookDelivery::factory()->create(['webhook_id' => $webhook->id]);

        // Attempt 1 fails with 500 -> returns row to STATUS_PENDING and throws to retry.
        try {
            (new DeliverWebhookJob($delivery->id))->handle();
            $this->fail('Expected non-2xx to throw.');
        } catch (\RuntimeException) {
        }
        $this->assertSame(WebhookDelivery::STATUS_PENDING, $delivery->fresh()->status);

        // Attempt 2 claims and delivers -> STATUS_SUCCESS.
        (new DeliverWebhookJob($delivery->id))->handle();
        $this->assertSame(WebhookDelivery::STATUS_SUCCESS, $delivery->fresh()->status);

        // Duplicate job execution against an already-claimed/completed row sends nothing.
        (new DeliverWebhookJob($delivery->id))->handle();
        Http::assertSentCount(2);

        // Already-claimed 'delivering' row cannot be double-delivered by a racing worker.
        Http::fake();
        $inFlight = WebhookDelivery::factory()->create([
            'webhook_id' => $webhook->id,
            'status' => 'delivering',
        ]);
        (new DeliverWebhookJob($inFlight->id))->handle();
        Http::assertNothingSent();
    }

    public function test_sweep_pending_webhooks_command_redispatches_stale_and_stuck_deliveries(): void
    {
        Bus::fake();
        $webhook = Webhook::factory()->create(['url' => 'https://8.8.8.8/hook']);

        $freshPending = WebhookDelivery::factory()->create(['webhook_id' => $webhook->id]);
        $stalePending = WebhookDelivery::factory()->create(['webhook_id' => $webhook->id]);
        $stuckClaim = WebhookDelivery::factory()->create(['webhook_id' => $webhook->id, 'status' => 'delivering']);

        DB::table('webhook_deliveries')->where('id', $stalePending->id)->update(['updated_at' => now()->subMinutes(5)]);
        DB::table('webhook_deliveries')->where('id', $stuckClaim->id)->update(['updated_at' => now()->subMinutes(10)]);

        $this->artisan('webhooks:sweep-pending', ['--seconds' => 60, '--claim-timeout' => 300])
            ->assertSuccessful();

        $this->assertSame(WebhookDelivery::STATUS_PENDING, $stuckClaim->fresh()->status);
        Bus::assertDispatched(DeliverWebhookJob::class, fn (DeliverWebhookJob $job) => $job->deliveryId === $stalePending->id);
        Bus::assertDispatched(DeliverWebhookJob::class, fn (DeliverWebhookJob $job) => $job->deliveryId === $stuckClaim->id);
        Bus::assertNotDispatched(DeliverWebhookJob::class, fn (DeliverWebhookJob $job) => $job->deliveryId === $freshPending->id);
    }

    public function test_action_executor_webhook_forward_blocks_ssrf_redirects_and_disallowed_methods(): void
    {
        Http::fake([
            'https://8.8.8.8/*' => Http::response('', 302, ['Location' => 'http://169.254.169.254/latest/meta-data']),
            'http://192.168.1.50:8069/*' => Http::response('ok', 200),
            '*' => Http::response('should-not-hit', 200),
        ]);

        $conn = MachineConnection::create(['name' => 'MQTT 1', 'protocol' => 'mqtt', 'is_active' => true]);
        $topic = MachineTopic::create(['machine_connection_id' => $conn->id, 'topic_pattern' => 't', 'is_active' => true]);
        $executor = app(ActionExecutor::class);

        foreach ([
            ['url' => 'http://127.0.0.1/hook', 'method' => 'post'],
            ['url' => 'http://169.254.169.254/latest/meta-data', 'method' => 'get'],
            ['url' => 'http://2130706433/hook', 'method' => 'post'],
            ['url' => 'http://[::ffff:127.0.0.1]/hook', 'method' => 'post'],
            ['url' => 'http://10.0.0.5/hook', 'method' => 'post'],
            ['url' => 'https://8.8.8.8/hook', 'method' => 'withBody'],
        ] as $params) {
            $mapping = TopicMapping::create([
                'machine_topic_id' => $topic->id,
                'action_type' => TopicMapping::ACTION_WEBHOOK_FORWARD,
                'action_params' => $params,
                'is_active' => true,
            ]);
            $res = $executor->executeSingle($mapping, ['value' => 1]);
            $this->assertSame('error', $res['status'], json_encode($params));
        }
        Http::assertNothingSent();

        // Redirects must not be followed to internal endpoints.
        $redirectMapping = TopicMapping::create([
            'machine_topic_id' => $topic->id,
            'action_type' => TopicMapping::ACTION_WEBHOOK_FORWARD,
            'action_params' => ['url' => 'https://8.8.8.8/hook', 'method' => 'post'],
            'is_active' => true,
        ]);
        $redirectRes = $executor->executeSingle($redirectMapping, ['value' => 1]);
        $this->assertSame('ok', $redirectRes['status']);
        $this->assertStringContainsString('"status_code":302', (string) $redirectRes['message']);
        Http::assertNotSent(fn ($req) => str_contains($req->url(), '169.254.169.254'));

        // Allowlisted private LAN address succeeds.
        WebhookNetworkAllowlist::save(['192.168.1.0/24']);
        $lanMapping = TopicMapping::create([
            'machine_topic_id' => $topic->id,
            'action_type' => TopicMapping::ACTION_WEBHOOK_FORWARD,
            'action_params' => ['url' => 'http://192.168.1.50:8069/hook', 'method' => 'put'],
            'is_active' => true,
        ]);
        $lanRes = $executor->executeSingle($lanMapping, ['value' => 42]);
        $this->assertSame('ok', $lanRes['status']);
        $this->assertStringContainsString('"ok":true', (string) $lanRes['message']);
    }

    public function test_topic_mapping_validation_blocks_unsafe_webhook_forward_urls_in_web_and_api(): void
    {
        $admin = $this->admin();
        $conn = MachineConnection::create(['name' => 'MQTT 1', 'protocol' => 'mqtt', 'is_active' => true]);
        $topic = MachineTopic::create(['machine_connection_id' => $conn->id, 'topic_pattern' => 't', 'is_active' => true]);

        // Web TopicMappingRequest rejects SSRF URL, missing URL, and invalid method.
        $this->actingAs($admin)->post(
            route('admin.connectivity.mqtt.topics.mappings.store', [$conn, $topic]),
            [
                'action_type' => TopicMapping::ACTION_WEBHOOK_FORWARD,
                'priority' => 10,
                'action_params' => json_encode(['url' => 'http://127.0.0.1/internal']),
            ]
        )->assertSessionHasErrors('action_params');

        $this->actingAs($admin)->post(
            route('admin.connectivity.mqtt.topics.mappings.store', [$conn, $topic]),
            [
                'action_type' => TopicMapping::ACTION_WEBHOOK_FORWARD,
                'priority' => 10,
                'action_params' => json_encode(['url' => 'https://8.8.8.8/hook', 'method' => 'withBody']),
            ]
        )->assertSessionHasErrors('action_params');

        $this->actingAs($admin)->post(
            route('admin.connectivity.mqtt.topics.mappings.store', [$conn, $topic]),
            [
                'action_type' => TopicMapping::ACTION_WEBHOOK_FORWARD,
                'priority' => 10,
                'action_params' => json_encode(['url' => 'https://8.8.8.8/hook', 'method' => 'post']),
            ]
        )->assertSessionHasNoErrors();

        // API V1 ConnectivityController rejects SSRF URL and invalid method with 422.
        $token = $admin->createToken('api')->plainTextToken;
        $this->withToken($token)->postJson('/api/v1/connectivity/mappings', [
            'machine_topic_id' => $topic->id,
            'action_type' => TopicMapping::ACTION_WEBHOOK_FORWARD,
            'priority' => 10,
            'action_params' => ['url' => 'http://169.254.169.254/latest/meta-data'],
        ])->assertUnprocessable()->assertJsonValidationErrors('action_params');

        $this->withToken($token)->postJson('/api/v1/connectivity/mappings', [
            'machine_topic_id' => $topic->id,
            'action_type' => TopicMapping::ACTION_WEBHOOK_FORWARD,
            'priority' => 10,
            'action_params' => ['url' => 'https://8.8.8.8/hook', 'method' => 'patch'],
        ])->assertCreated();
    }

    public function test_reconnect_backoff_applies_equal_jitter(): void
    {
        $minBackoff = new ReconnectBackoff(5.0, 60.0, fn () => 0.0);
        $midBackoff = new ReconnectBackoff(5.0, 60.0, fn () => 0.5);
        $maxBackoff = new ReconnectBackoff(5.0, 60.0, fn () => 1.0);
        $fullJitter = new ReconnectBackoff(5.0, 60.0, fn () => 0.0, minRatio: 0.0);

        $this->assertSame(0.0, $fullJitter->failed(1, 0.0));
        $this->assertSame([2.5, 5.0, 10.0, 20.0, 30.0, 30.0], array_map(fn () => $minBackoff->failed(1, 0.0), range(1, 6)));
        $this->assertSame([3.75, 7.5, 15.0, 30.0, 45.0, 45.0], array_map(fn () => $midBackoff->failed(1, 0.0), range(1, 6)));
        $this->assertSame([5.0, 10.0, 20.0, 40.0, 60.0, 60.0], array_map(fn () => $maxBackoff->failed(1, 0.0), range(1, 6)));

        $randomBackoff = new ReconnectBackoff(5.0, 60.0);
        $samples = array_map(function () use ($randomBackoff) {
            $randomBackoff->succeeded(1);

            return $randomBackoff->failed(1, 100.0);
        }, range(1, 20));

        foreach ($samples as $sample) {
            $this->assertGreaterThanOrEqual(2.5, $sample);
            $this->assertLessThanOrEqual(5.0, $sample);
        }
        $this->assertGreaterThan(1, count(array_unique(array_map(fn ($v) => (string) $v, $samples))));
    }

    public function test_machine_gateway_ingest_enforces_durable_db_idempotency_even_after_cache_flush(): void
    {
        $admin = $this->admin();
        $ws1 = Workstation::factory()->create(['line_id' => Line::factory()]);
        $ws2 = Workstation::factory()->create(['line_id' => Line::factory()]);

        $conn1 = MachineConnection::create(['name' => 'PLC-1', 'protocol' => 'opcua', 'is_active' => true, 'status' => 'disconnected']);
        $conn2 = MachineConnection::create(['name' => 'PLC-2', 'protocol' => 'opcua', 'is_active' => true, 'status' => 'disconnected']);

        $tag1 = MachineTag::create([
            'machine_connection_id' => $conn1->id,
            'workstation_id' => $ws1->id,
            'name' => 'State',
            'address' => 'ns=2;s=State',
            'signal_type' => 'state',
            'data_type' => 'int16',
            'transform' => ['value_map' => ['1' => 'RUNNING', '3' => 'FAULT']],
        ]);
        $tag2 = MachineTag::create([
            'machine_connection_id' => $conn2->id,
            'workstation_id' => $ws2->id,
            'name' => 'State',
            'address' => 'ns=2;s=State',
            'signal_type' => 'state',
            'data_type' => 'int16',
            'transform' => ['value_map' => ['1' => 'RUNNING']],
        ]);

        // Rejected reading (invalid state '7') must NOT burn the event_id receipt.
        $this->actingAs($admin)->postJson("/api/v1/machine-connections/{$conn1->id}/signals", [
            'readings' => [['tag_id' => $tag1->id, 'value' => 7, 'event_id' => 'evt-retryable']],
        ])->assertOk()->assertJsonPath('accepted', 0)->assertJsonCount(1, 'rejected');

        $this->assertDatabaseMissing('machine_signal_receipts', [
            'machine_connection_id' => $conn1->id,
            'event_id' => 'evt-retryable',
        ]);

        // Valid state reading inserts durable receipt.
        $this->actingAs($admin)->postJson("/api/v1/machine-connections/{$conn1->id}/signals", [
            'readings' => [['tag_id' => $tag1->id, 'value' => 3, 'event_id' => 'evt-1']],
        ])->assertOk()->assertJsonPath('accepted', 1);

        $this->assertDatabaseHas('machine_signal_receipts', [
            'machine_connection_id' => $conn1->id,
            'event_id' => 'evt-1',
        ]);

        // Even after Cache::flush(), replaying the same event_id on conn1 is deduplicated by DB.
        Cache::flush();
        $this->actingAs($admin)->postJson("/api/v1/machine-connections/{$conn1->id}/signals", [
            'readings' => [['tag_id' => $tag1->id, 'value' => 1, 'event_id' => 'evt-1']],
        ])->assertOk()->assertJsonPath('accepted', 0)->assertJsonPath('duplicates', 1);

        // Same event_id on a different machine_connection_id is accepted independently.
        $this->actingAs($admin)->postJson("/api/v1/machine-connections/{$conn2->id}/signals", [
            'readings' => [['tag_id' => $tag2->id, 'value' => 1, 'event_id' => 'evt-1']],
        ])->assertOk()->assertJsonPath('accepted', 1)->assertJsonPath('duplicates', 0);

        $this->assertSame(1, MachineEvent::where('workstation_id', $ws1->id)->count());
        $this->assertSame(1, MachineEvent::where('workstation_id', $ws2->id)->count());
    }
}
