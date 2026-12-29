<?php

namespace Tests\Feature\Webhooks;

use App\Jobs\DeliverWebhookJob;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WebhookRetryRecoveryTest extends TestCase
{
    use RefreshDatabase;

    private function delivery(int $attempts = 0): WebhookDelivery
    {
        return WebhookDelivery::factory()
            ->for(Webhook::factory()->state(['url' => 'https://8.8.8.8/hook']))
            ->create(['attempts' => $attempts]);
    }

    public function test_failed_http_attempt_is_not_redispatched_at_any_backoff_boundary(): void
    {
        $this->freezeSecond();
        Bus::fake();
        Http::fake(fn () => Http::response('offline', 503));
        $row = $this->delivery(2);
        try {
            (new DeliverWebhookJob($row->id))->handle();
            $this->fail('Expected HTTP failure.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('503', $e->getMessage());
        }
        $this->assertSame(3, $row->refresh()->attempts);
        $failedAt = $row->updated_at->toImmutable();
        foreach ([60, 300, 900] as $seconds) {
            $this->travelTo($failedAt->addSeconds($seconds));
            $this->artisan('webhooks:sweep-pending', ['--seconds' => 0])->assertSuccessful();
            $this->assertTrue($row->refresh()->updated_at->equalTo($failedAt));
            Bus::assertNotDispatched(DeliverWebhookJob::class);
        }
        $this->travelTo($failedAt->addSeconds(901));
        $this->artisan('webhooks:sweep-pending')->assertSuccessful();
        $this->artisan('webhooks:sweep-pending')->assertSuccessful();
        Bus::assertDispatchedTimes(DeliverWebhookJob::class, 1);
        Http::assertSentCount(1);
    }

    public function test_transport_failure_does_not_starve_unattempted_work_in_a_limited_sweep(): void
    {
        $this->freezeSecond();
        Bus::fake();
        $retry = $this->delivery();
        $new = $this->delivery();
        Http::fake(fn () => throw new ConnectionException('offline'));
        try {
            (new DeliverWebhookJob($retry->id))->handle();
            $this->fail('Expected a transport error.');
        } catch (ConnectionException) {
            $this->assertSame(WebhookDelivery::STATUS_PENDING, $retry->refresh()->status);
        }
        $this->travel(2)->minutes();
        $this->artisan('webhooks:sweep-pending', ['--limit' => 1])->assertSuccessful();
        Bus::assertDispatchedTimes(DeliverWebhookJob::class, 1);
        Bus::assertDispatched(DeliverWebhookJob::class, fn ($job) => $job->deliveryId === $new->id);
    }

    public function test_a_delayed_chain_holds_a_unique_lock_only_for_its_own_delivery(): void
    {
        Bus::fake();
        $queued = $this->delivery(3);
        $lost = $this->delivery(3);
        DeliverWebhookJob::dispatch($queued->id);
        DB::table('webhook_deliveries')->whereIn('id', [$queued->id, $lost->id])
            ->update(['updated_at' => now()->subMinutes(20)]);

        $this->artisan('webhooks:sweep-pending')->assertSuccessful();
        $this->assertSame([$queued->id, $lost->id], Bus::dispatched(DeliverWebhookJob::class)->pluck('deliveryId')->all());
    }

    public function test_last_attempt_of_a_rescued_delivery_is_terminal_across_job_replays(): void
    {
        Http::fake(fn () => Http::response('offline', 500));
        $row = $this->delivery(4);
        try {
            (new DeliverWebhookJob($row->id))->handle();
            $this->fail('Expected HTTP failure.');
        } catch (\RuntimeException) {
            $this->assertSame(WebhookDelivery::STATUS_FAILED, $row->refresh()->status);
        }
        (new DeliverWebhookJob($row->id))->handle();
        (new DeliverWebhookJob($this->delivery(5)->id))->handle();
        Http::assertSentCount(1);
        $this->assertSame(5, $row->refresh()->attempts);
    }
}
