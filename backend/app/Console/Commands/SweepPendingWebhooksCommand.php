<?php

namespace App\Console\Commands;

use App\Jobs\DeliverWebhookJob;
use App\Models\WebhookDelivery;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Re-dispatches pending WebhookDelivery outbox rows that were persisted inside
 * a committed transaction but never claimed (e.g. process crash or queue
 * outage after commit), and releases stale `delivering` claims left behind by
 * crashed workers.
 */
class SweepPendingWebhooksCommand extends Command
{
    protected $signature = 'webhooks:sweep-pending
                            {--seconds=60 : Minimum age in seconds before a pending delivery is considered stale}
                            {--claim-timeout=300 : Minimum age in seconds before a stuck delivering claim is reset to pending}
                            {--limit=500 : Maximum pending deliveries to sweep in one run}';

    public function __construct()
    {
        parent::__construct();
        $this->description = __('Re-dispatch stale pending webhook deliveries from the transactional outbox');
    }

    public function handle(): int
    {
        $seconds = max(0, (int) $this->option('seconds'));
        $claimTimeout = max(60, (int) $this->option('claim-timeout'));
        $limit = max(1, (int) $this->option('limit'));

        $released = DB::table('webhook_deliveries')
            ->where('status', 'delivering')
            ->where('updated_at', '<=', now()->subSeconds($claimTimeout))
            ->update(['status' => WebhookDelivery::STATUS_PENDING]);

        $cutoff = now()->subSeconds($seconds);
        $pendingIds = WebhookDelivery::query()
            ->where('status', WebhookDelivery::STATUS_PENDING)
            ->where('updated_at', '<=', $cutoff)
            ->orderBy('id')
            ->limit($limit)
            ->pluck('id')
            ->all();

        $dispatchedIds = [];
        foreach ($pendingIds as $deliveryId) {
            try {
                DeliverWebhookJob::dispatch((int) $deliveryId);
                $dispatchedIds[] = (int) $deliveryId;
            } catch (\Throwable $e) {
                Log::warning('SweepPendingWebhooksCommand failed to dispatch delivery', [
                    'delivery_id' => $deliveryId,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        if ($dispatchedIds !== []) {
            DB::table('webhook_deliveries')
                ->whereIn('id', $dispatchedIds)
                ->where('status', WebhookDelivery::STATUS_PENDING)
                ->update(['updated_at' => now()]);
        }

        $dispatchedCount = count($dispatchedIds);
        $this->info("Released {$released} stale claims and re-dispatched {$dispatchedCount} pending webhook deliveries.");

        return self::SUCCESS;
    }
}
