<?php

namespace App\Jobs;

use App\Models\WebhookDelivery;
use App\Scopes\TenantScope;
use App\Support\WebhookUrlGuard;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Delivers one webhook payload over HTTP with an HMAC-SHA256 signature (#20).
 *
 * Every attempt sends `X-OpenMES-Timestamp` (unix seconds, fresh per attempt)
 * and `X-OpenMES-Signature: sha256=HMAC(secret, "{timestamp}.{body}")`, so a
 * receiver can reject replays older than its tolerance window. Webhooks with
 * `legacy_signature` on keep the original body-only HMAC.
 *
 * Retries on transport failure / non-2xx with exponential backoff; the
 * WebhookDelivery row is updated in place each attempt, and failed() records
 * the terminal failure once retries are exhausted.
 */
class DeliverWebhookJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 5;

    public const BACKOFF = [10, 30, 60, 300, 900];

    // Keep the dispatch lock across releases. Bound it so a lost queue entry
    // can still be recovered by the outbox sweeper.
    public int $uniqueFor = 1800;

    /** Cap the response body we persist, to keep the log table lean. */
    private const MAX_RESPONSE_BODY = 2000;

    public function __construct(public int $deliveryId) {}

    public function uniqueId(): string
    {
        return (string) $this->deliveryId;
    }

    /** Exponential-ish backoff between retries (seconds). */
    public function backoff(): array
    {
        return self::BACKOFF;
    }

    public function handle(): void
    {
        $claimed = WebhookDelivery::query()
            ->whereKey($this->deliveryId)
            ->where('status', WebhookDelivery::STATUS_PENDING)
            ->update([
                'status' => 'delivering',
                'updated_at' => now(),
            ]);

        if ($claimed === 0) {
            return;
        }

        $delivery = WebhookDelivery::find($this->deliveryId);
        if (! $delivery) {
            return;
        }

        // A rescued row gets a new queue job, never a new HTTP attempt budget.
        if ($delivery->attempts >= $this->tries) {
            $this->markFailed($delivery, $delivery->error ?? '投递次数已达上限。');

            return;
        }

        $webhook = $delivery->webhook()->withTrashed()->first();
        if (! $webhook || $webhook->trashed() || ! $webhook->is_active) {
            $this->markFailed($delivery, 'Webhook is no longer active.');

            return;
        }

        // A webhook an ERP integration registered stops with its key: a key
        // that is deleted, disabled or expired must not keep receiving data
        // (covers expiry, which fires no model event to deactivate the hook).
        if ($webhook->api_key_id !== null) {
            $key = $webhook->apiKey()->withoutGlobalScope(TenantScope::class)->first();
            if (! $key || $key->trashed() || ! $key->isUsable()) {
                $this->markFailed($delivery, 'Owning API key is no longer active.');

                return;
            }
        }

        // Re-validate at delivery time AND capture the vetted IP to pin the
        // connection to (below), so DNS can't rebind to an internal address
        // between this check and the actual connect. Unsafe = terminal.
        try {
            $target = WebhookUrlGuard::safeTarget($webhook->url);
        } catch (Throwable $e) {
            $this->markFailed($delivery, $e->getMessage());
            $this->fail($e);

            return;
        }

        $body = json_encode($delivery->payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $timestamp = time();
        $signature = self::sign($body, $timestamp, $webhook->secret, (bool) $webhook->legacy_signature);

        $customHeaders = [];
        if (is_array($webhook->headers)) {
            $blocked = ['host', 'content-length', 'content-type', 'transfer-encoding', 'connection',
                'keep-alive', 'upgrade', 'te', 'trailer', 'proxy-authorization', 'proxy-authenticate', 'proxy-connection'];
            foreach ($webhook->headers as $name => $value) {
                $lower = strtolower(str_replace('_', '-', (string) $name));
                if (! is_string($name) || ! preg_match('/\A[A-Za-z0-9!#$%&\'*+.^_`|~-]+\z/', $name)
                    || in_array($lower, $blocked, true) || str_starts_with($lower, 'x-openmes-')
                    || (is_string($value) && preg_match('/[\x00-\x08\x0a-\x1f\x7f]/', $value))) {
                    continue;
                }
                $customHeaders[$name] = $value;
            }
        }

        $headers = array_merge(
            $customHeaders,
            [
                'Content-Type' => 'application/json',
                'X-OpenMES-Event' => $delivery->event_type,
                'X-OpenMES-Delivery' => (string) $delivery->id,
                'X-OpenMES-Timestamp' => (string) $timestamp,
                'X-OpenMES-Signature' => 'sha256='.$signature,
            ],
        );

        $delivery->attempts = $delivery->attempts + 1;
        $delivery->signature_timestamp = $timestamp;
        $delivery->signature_scheme = $webhook->legacy_signature
            ? WebhookDelivery::SIGNATURE_LEGACY
            : WebhookDelivery::SIGNATURE_V1;

        try {
            $response = Http::withHeaders($headers)
                // Pin the socket to the IP we just vetted (Host header + TLS SNI
                // still use the original hostname) — closes the rebinding window.
                ->withOptions(['curl' => [CURLOPT_RESOLVE => ["{$target['host']}:{$target['port']}:{$target['ip']}"]]])
                // Never follow a redirect: the Location target was not vetted
                // or pinned, so a receiver could bounce the request to an
                // internal address. A 3xx is a non-2xx like any other.
                ->withoutRedirecting()
                ->timeout(10)
                ->withBody($body, 'application/json')
                ->post($webhook->url);
        } catch (Throwable $e) {
            $this->recordFailure($delivery, $e->getMessage());
            throw $e; // retry with backoff
        }

        $delivery->response_code = $response->status();
        $delivery->response_body = mb_substr((string) $response->body(), 0, self::MAX_RESPONSE_BODY);

        if ($response->successful()) {
            $delivery->status = WebhookDelivery::STATUS_SUCCESS;
            $delivery->error = null;
            $delivery->delivered_at = now();
            $delivery->save();

            $webhook->forceFill(['last_triggered_at' => now()])->saveQuietly();

            return;
        }

        $this->recordFailure($delivery, "Endpoint returned HTTP {$response->status()}.");

        // Non-2xx → retry with backoff (or land in failed() when exhausted).
        throw new \RuntimeException($delivery->error);
    }

    private function recordFailure(WebhookDelivery $delivery, string $error): void
    {
        $delivery->status = $delivery->attempts >= $this->tries
            ? WebhookDelivery::STATUS_FAILED
            : WebhookDelivery::STATUS_PENDING;
        $delivery->error = mb_substr($error, 0, 500);
        $delivery->save();
    }

    /**
     * Hex HMAC-SHA256 of what a delivery signs: "{timestamp}.{body}", or the
     * body alone for a legacy-signature webhook.
     */
    public static function sign(string $body, int $timestamp, string $secret, bool $legacy = false): string
    {
        return hash_hmac('sha256', $legacy ? $body : "{$timestamp}.{$body}", $secret);
    }

    public function failed(?Throwable $e): void
    {
        $delivery = WebhookDelivery::find($this->deliveryId);
        if ($delivery && $delivery->status !== WebhookDelivery::STATUS_SUCCESS) {
            $this->markFailed($delivery, $e?->getMessage() ?? 'Delivery failed.');
        }
    }

    private function markFailed(WebhookDelivery $delivery, string $error): void
    {
        $delivery->status = WebhookDelivery::STATUS_FAILED;
        $delivery->error = mb_substr($error, 0, 500);
        $delivery->save();
    }
}
