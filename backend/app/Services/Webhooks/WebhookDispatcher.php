<?php

namespace App\Services\Webhooks;

use App\Jobs\DeliverWebhookJob;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use App\Scopes\TenantScope;
use App\Support\WebhookEventRegistry;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Fans a domain event out to every active webhook subscribed to it (#20):
 * builds the payload, records a pending WebhookDelivery, and queues a
 * DeliverWebhookJob per endpoint.
 *
 * Tenant isolation: webhooks are matched on the tenant that owns the entity,
 * not on the ambient TenantScope. Events are often raised with no logged-in
 * user and no TenantContext (machine counting, MQTT, queue workers, artisan),
 * where TenantScope filters nothing — so callers pass the entity's tenant and
 * only that tenant's endpoints (or, for a null tenant, only tenant-less ones)
 * receive it.
 *
 * Transactional outbox: WebhookDelivery rows (status = pending) are written
 * INSIDE the business DB transaction so they commit or roll back atomically
 * with the originating domain change. Only DeliverWebhookJob::dispatch() runs
 * inside DB::afterCommit(); if the process crashes or queue push fails after
 * commit, SweepPendingWebhooksCommand (`webhooks:sweep-pending`) picks up the
 * durable pending rows and re-dispatches them.
 *
 * Best-effort by design — webhook plumbing must never break the business
 * action that triggered it, so all work is wrapped in a guard that swallows
 * (and logs) failures, including a missing table during install.
 */
class WebhookDispatcher
{
    /**
     * @param  array<string, mixed>  $data  the entity payload for this event
     * @param  int|null  $tenantId  tenant of the entity the event is about
     * @param  Collection<int, Webhook>|null  $webhooks  subscribers already looked up
     *                                                   with subscribersFor(), to skip a second query
     */
    public function dispatch(string $event, array $data, ?int $tenantId = null, ?Collection $webhooks = null): void
    {
        if (! WebhookEventRegistry::exists($event)) {
            return;
        }

        $webhooks ??= $this->subscribersFor($event, $tenantId);
        if ($webhooks->isEmpty()) {
            return;
        }

        $payload = [
            'event' => $event,
            'data' => $data,
            'timestamp' => now()->toIso8601String(),
        ];

        $deliveryIds = [];
        foreach ($webhooks as $webhook) {
            try {
                $delivery = WebhookDelivery::create([
                    'webhook_id' => $webhook->id,
                    'event_type' => $event,
                    'payload' => $payload,
                    'status' => WebhookDelivery::STATUS_PENDING,
                ]);
                $deliveryIds[] = $delivery->id;
            } catch (\Throwable $e) {
                Log::warning('Failed to persist webhook delivery outbox row', [
                    'webhook_id' => $webhook->id,
                    'event' => $event,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        if ($deliveryIds === []) {
            return;
        }

        try {
            DB::afterCommit(fn () => $this->enqueue($deliveryIds, $event));
        } catch (\Throwable $e) {
            Log::warning('Failed to schedule webhook deliveries', ['event' => $event, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Active endpoints of the tenant subscribed to the event. Observers call this
     * first so they can skip building a payload (eager loads, throttle
     * bookkeeping) when nobody listens, then hand the result to dispatch() so
     * the lookup runs once per event.
     *
     * @return Collection<int, Webhook>
     */
    public function subscribersFor(string $event, ?int $tenantId): Collection
    {
        if (! WebhookEventRegistry::exists($event)) {
            return collect();
        }

        try {
            return Webhook::withoutGlobalScope(TenantScope::class)
                ->active()
                ->when(
                    $tenantId !== null,
                    fn (Builder $q) => $q->where('tenant_id', $tenantId),
                    fn (Builder $q) => $q->whereNull('tenant_id'),
                )
                ->get()
                ->filter(fn (Webhook $webhook) => $webhook->subscribesTo($event))
                ->values();
        } catch (\Throwable) {
            // DB/table not available (e.g. during install) — nothing to do.
            return collect();
        }
    }

    /**
     * @param  list<int>  $deliveryIds
     */
    private function enqueue(array $deliveryIds, string $event): void
    {
        foreach ($deliveryIds as $deliveryId) {
            try {
                DeliverWebhookJob::dispatch($deliveryId);
            } catch (\Throwable $e) {
                // Leave the row in STATUS_PENDING so webhooks:sweep-pending rescues it.
                Log::warning('Failed to enqueue webhook delivery', [
                    'delivery_id' => $deliveryId,
                    'event' => $event,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }
}
