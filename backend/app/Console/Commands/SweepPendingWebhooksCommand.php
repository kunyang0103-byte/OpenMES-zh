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
        // The queue owns retries, including the entire longest backoff. Only
        // recover an orphan after that window, with the same unique job key.
        $retryCutoff = now()->subSeconds(max(DeliverWebhookJob::BACKOFF));
        $pending = WebhookDelivery::query()
            ->where('status', WebhookDelivery::STATUS_PENDING)
            ->where('updated_at', '<=', $cutoff)
            ->where(fn ($query) => $query->where('attempts', 0)->orWhere('updated_at', '<', $retryCutoff))
            ->orderBy('id')
            ->limit($limit)
            ->get(['id', 'attempts', 'updated_at']);

        $dispatchedCount = 0;
        foreach ($pending as $delivery) {
            // Recheck the snapshot before dispatch. A live job may have
            // claimed, completed or failed again while we scanned the batch.
            $reserved = DB::table('webhook_deliveries')
                ->where('id', $delivery->id)
                ->where('status', WebhookDelivery::STATUS_PENDING)
                ->where('attempts', $delivery->attempts)
                ->where('updated_at', $delivery->getRawOriginal('updated_at'))
                ->update(['updated_at' => now()]);
            if (! $reserved) {
                continue;
            }

            try {
                DeliverWebhookJob::dispatch($delivery->id);
                $dispatchedCount++;
            } catch (\Throwable $e) {
                Log::warning('SweepPendingWebhooksCommand failed to dispatch delivery', [
                    'delivery_id' => $delivery->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $this->info("释放过期占用 {$released} 条，尝试补派待投递记录 {$dispatchedCount} 条。");

        return self::SUCCESS;
    }
}
