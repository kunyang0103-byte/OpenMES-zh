<?php

namespace App\Console\Commands;

use App\Jobs\ProcessMqttMessageJob;
use App\Models\MachineConnection;
use App\Services\Connectivity\MqttSubscriptionRejections;
use App\Services\Connectivity\ReconnectBackoff;
use App\Services\Machine\RuntimeMonitor;
use App\Support\TimezoneRegistry;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PDOException;
use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Exceptions\MqttClientException;
use PhpMqtt\Client\MqttClient;

/**
 * Supervisor for MQTT machine connections. A single process services **all**
 * active MQTT connections at once (non-blocking `loopOnce()` per client) and
 * periodically reconciles against the database:
 *
 *   - a newly-created / newly-activated connection is connected + subscribed
 *     automatically (no restart needed — #174),
 *   - a deactivated / deleted connection is disconnected,
 *   - a connection whose broker or topics changed is reconnected with the new
 *     config on the next reconcile tick.
 *
 * Pass --connection=<id> to supervise a single connection (used by the
 * per-connection `mqtt-listener` container); omit it to supervise every active
 * MQTT connection in one process.
 */
class MqttListenCommand extends Command
{
    protected $signature = 'mqtt:listen
        {--connection= : Supervise only this machine_connection id (omit to supervise all active)}
        {--dry-run     : Connect and log received messages without dispatching jobs}';

    protected $description = 'Start the MQTT listener supervisor — subscribes to all active MQTT connections and picks up new ones live';

    /** How often (seconds) to reconcile managed clients against the database. */
    private const RECONCILE_SECONDS = 5;

    private bool $shouldStop = false;

    /**
     * Per connection: the live client, every active topic pattern, the ones
     * subscribed so far, and those the broker refused.
     *
     * @var array<int, array{client: MqttClient, sig: string, conn: MachineConnection, patterns: list<string>, subscribed: list<string>, rejected: list<string>, rejections: MqttSubscriptionRejections}>
     */
    private array $managed = [];

    private ReconnectBackoff $backoff;

    public function handle(): int
    {
        if (! class_exists(MqttClient::class)) {
            $this->error('Package php-mqtt/client is not installed.');
            $this->line('Run: composer require php-mqtt/client');

            return self::FAILURE;
        }

        $this->backoff = new ReconnectBackoff;
        $only = $this->option('connection');
        $dryRun = (bool) $this->option('dry-run');

        if (function_exists('pcntl_signal')) {
            pcntl_signal(SIGTERM, fn () => $this->shouldStop = true);
            pcntl_signal(SIGINT, fn () => $this->shouldStop = true);
        }

        $this->info($only
            ? "Starting MQTT supervisor for connection [{$only}]"
            : 'Starting MQTT supervisor for all active connections');
        $this->line('Reconciling every '.self::RECONCILE_SECONDS.'s — new connections are picked up automatically.');

        $lastReconcile = 0.0;

        while (! $this->shouldStop) {
            if (function_exists('pcntl_signal_dispatch')) {
                pcntl_signal_dispatch();
            }

            $now = microtime(true);
            if (! $this->backoff->ready('database', $now)) {
                usleep(200_000);

                continue;
            }

            $lastReconcile = $this->tick($only, $dryRun, $lastReconcile, $now);
            usleep($this->managed ? 50_000 : 200_000);
        }

        $this->shutdown();

        return self::SUCCESS;
    }

    private function tick(?string $only, bool $dryRun, float $lastReconcile, float $now): float
    {
        try {
            if ($now - $lastReconcile >= self::RECONCILE_SECONDS) {
                $this->reconcile($only, $dryRun);
                $lastReconcile = $now;
            }

            foreach ($this->managed as $id => $entry) {
                try {
                    $entry['client']->loopOnce(microtime(true), false);
                    $this->handleRejections($id);
                } catch (PDOException $e) {
                    throw $e;
                } catch (\Throwable $e) {
                    $this->error("[{$id}] loop error: {$e->getMessage()}");
                    Log::warning('MQTT client loop error', ['connection_id' => $id, 'error' => $e->getMessage()]);
                    $this->teardown($id);
                    $this->backoff->failed($id, microtime(true));
                    $entry['conn']->markError($e->getMessage());
                }
            }
            $this->backoff->succeeded('database');

            return $lastReconcile;
        } catch (PDOException $e) {
            $wait = $this->backoff->failed('database', microtime(true));
            Log::warning('MQTT 数据库访问失败，将重试。', ['delay_seconds' => $wait, 'code' => $e->getCode()]);
            DB::disconnect();

            return 0.0;
        }
    }

    /**
     * Bring the set of live clients in line with the active MQTT connections in
     * the database: connect new ones, drop removed/deactivated ones, reconnect
     * ones whose config changed.
     */
    private function reconcile(?string $only, bool $dryRun): void
    {
        $query = MachineConnection::with(['mqttConnection', 'activeTopics'])
            ->where('protocol', 'mqtt')
            ->where('is_active', true);

        if ($only) {
            $query->where('id', $only);
        }

        $active = $query->get()->keyBy('id');
        TimezoneRegistry::refresh();

        // Tell the connection pages this listener is running for each of
        // them — including ones whose broker is down, so the page shows the
        // broker error rather than "listener not running".
        $runtime = app(RuntimeMonitor::class);
        foreach ($active->keys() as $id) {
            $runtime->heartbeat(MachineConnection::PROTOCOL_MQTT, $id);
        }

        // Drop clients whose connection is no longer active/present.
        foreach (array_keys($this->managed) as $id) {
            if (! $active->has($id)) {
                $this->line("[{$id}] no longer active — disconnecting.");
                $conn = $this->managed[$id]['conn'];
                $this->teardown($id);
                $conn->markDisconnected('Connection deactivated or removed');
            }
        }

        // Connect new connections and reconnect changed ones.
        foreach ($active as $id => $conn) {
            $cfg = $conn->mqttConnection;
            if (! $cfg) {
                $conn->markError('No MQTT configuration defined');

                continue;
            }

            $sig = $this->signature($conn);

            if (isset($this->managed[$id])) {
                if ($this->managed[$id]['sig'] === $sig) {
                    continue; // unchanged — leave the live client alone
                }
                $this->line("[{$id}] config changed — reconnecting.");
                $this->teardown($id);
                $this->backoff->succeeded($id); // new settings deserve an immediate try
            }

            // A broker that just failed is not retried on every tick: connecting
            // blocks, and that would stall every healthy connection with it.
            if (! $this->backoff->ready($id, microtime(true))) {
                continue;
            }

            try {
                $conn->update(['status' => 'connecting', 'status_message' => null]);
                $this->managed[$id] = $this->connectAndSubscribe($conn, $cfg, $dryRun) + ['sig' => $sig, 'conn' => $conn];
                $conn->markConnected();
                $this->backoff->succeeded($id);
                $this->info("[{$id}] {$conn->name} connected → {$cfg->broker_host}:{$cfg->broker_port}");
            } catch (PDOException $e) {
                $this->teardown($id);
                throw $e;
            } catch (MqttClientException $e) {
                $wait = $this->backoff->failed($id, microtime(true));
                $this->error("[{$id}] connect failed: {$e->getMessage()} — next try in {$wait}s");
                Log::error('MQTT connect failed', ['connection_id' => $id, 'error' => $e->getMessage()]);
                $conn->markError($e->getMessage());
            } catch (\Throwable $e) {
                $this->backoff->failed($id, microtime(true));
                $this->error("[{$id}] unexpected error: {$e->getMessage()}");
                Log::error('MQTT listener error', ['connection_id' => $id, 'error' => $e->getMessage()]);
                $conn->markError($e->getMessage());
            }
        }
    }

    /**
     * @return array{client: MqttClient, patterns: list<string>, subscribed: list<string>, rejected: list<string>, rejections: MqttSubscriptionRejections}
     */
    private function connectAndSubscribe(MachineConnection $conn, mixed $cfg, bool $dryRun): array
    {
        $rejections = new MqttSubscriptionRejections;
        $client = $this->buildClient($cfg, $rejections);
        $this->connect($client, $cfg);

        // One handler per received message, not one callback per subscription:
        // the client calls every subscription whose pattern matches, so with
        // `hall1/#` and `hall1/press3/count` both active a count would be
        // queued — and counted — twice.
        $client->registerMessageReceivedEventHandler(
            function (MqttClient $client, string $incomingTopic, string $message, int $qos, bool $retained) use ($conn, $dryRun) {
                $receivedAt = now()->toIso8601String();
                $this->line("[{$conn->id}] {$incomingTopic}".($retained ? ' (retained)' : '').': '.substr($message, 0, 120));

                if (! $dryRun) {
                    ProcessMqttMessageJob::dispatch($conn->id, $incomingTopic, $message, $receivedAt, $retained);
                }
            },
        );

        // A pattern already covered by a broader one is not subscribed again,
        // or the broker itself may deliver the message once per subscription.
        $patterns = array_values(array_unique($conn->activeTopics->pluck('topic_pattern')->all()));
        $subscribed = self::subscriptionPatterns($patterns);
        foreach ($subscribed as $pattern) {
            $client->subscribe($pattern, null, $cfg->qos_default);
            $this->line("[{$conn->id}]   subscribed: {$pattern}");
        }

        return ['client' => $client, 'patterns' => $patterns, 'subscribed' => $subscribed, 'rejected' => [], 'rejections' => $rejections];
    }

    /**
     * A broker refused a subscription (ACL): subscribe to the narrower
     * patterns it had made redundant, so they are not lost with it.
     */
    private function handleRejections(int $id): void
    {
        $entry = &$this->managed[$id];
        $refused = $entry['rejections']->take();
        if ($refused === []) {
            unset($entry);

            return;
        }

        $entry['rejected'] = array_values(array_unique([...$entry['rejected'], ...$refused]));
        $fallback = self::fallbackPatterns($entry['patterns'], $entry['rejected'], $entry['subscribed']);
        $qos = $entry['conn']->mqttConnection->qos_default;

        foreach ($refused as $pattern) {
            $this->warn("[{$id}] broker refused subscription: {$pattern}");
            Log::warning('MQTT subscription refused by broker', ['connection_id' => $id, 'topic' => $pattern]);
        }
        foreach ($fallback as $pattern) {
            $entry['client']->subscribe($pattern, null, $qos);
            $entry['subscribed'][] = $pattern;
            $this->line("[{$id}]   subscribed instead: {$pattern}");
        }

        // Nothing left that the broker may still accept: say so on the page
        // rather than showing a connected broker that delivers nothing.
        if (array_diff($entry['subscribed'], $entry['rejected']) === []) {
            $entry['conn']->markError('The broker refused the subscription to '.implode(', ', $entry['rejected']));
        }
        unset($entry);
    }

    /**
     * The patterns to subscribe to after the broker refused some: what the
     * remaining patterns need, minus what is already subscribed.
     *
     * @param  list<string>  $patterns  every active topic pattern
     * @param  list<string>  $rejected  refused by the broker
     * @param  list<string>  $subscribed  already sent to the broker
     * @return list<string>
     */
    public static function fallbackPatterns(array $patterns, array $rejected, array $subscribed): array
    {
        $remaining = array_values(array_diff($patterns, $rejected));

        return array_values(array_diff(self::subscriptionPatterns($remaining), $subscribed));
    }

    /**
     * The topic patterns to subscribe to: duplicates and patterns another
     * pattern in the list already covers are dropped.
     *
     * @param  list<string>  $patterns
     * @return list<string>
     */
    public static function subscriptionPatterns(array $patterns): array
    {
        $patterns = array_values(array_unique($patterns));

        return array_values(array_filter($patterns, function (string $pattern) use ($patterns) {
            foreach ($patterns as $other) {
                if ($other !== $pattern && self::covers($other, $pattern)) {
                    return false;
                }
            }

            return true;
        }));
    }

    /** Whether every topic matching $narrow also matches $broad. */
    private static function covers(string $broad, string $narrow): bool
    {
        $b = explode('/', $broad);
        $n = explode('/', $narrow);

        // A leading wildcard never matches a $-topic (MQTT 3.1.1 §4.7.2), so
        // `#` does not make `$SYS/broker/#` redundant.
        if (str_starts_with($narrow, '$') && in_array($b[0], ['+', '#'], true)) {
            return false;
        }

        foreach ($b as $i => $part) {
            if ($part === '#') {
                return true;
            }
            if (! array_key_exists($i, $n) || $n[$i] === '#') {
                return false;
            }
            if ($part !== '+' && ($n[$i] === '+' || $part !== $n[$i])) {
                return false;
            }
        }

        return count($b) === count($n);
    }

    /**
     * A fingerprint of everything that requires a reconnect when it changes:
     * broker connection settings + the active topic subscriptions.
     */
    private function signature(MachineConnection $conn): string
    {
        $cfg = $conn->mqttConnection;
        $topics = $conn->activeTopics->pluck('topic_pattern')->sort()->values()->implode('|');

        return md5(implode('~', [
            $cfg->broker_host, $cfg->broker_port, $cfg->client_id, $cfg->username, $cfg->getPassword(),
            $cfg->use_tls ? '1' : '0', $cfg->qos_default, $cfg->keep_alive_seconds,
            $cfg->clean_session ? '1' : '0', $cfg->connect_timeout, $topics,
            $cfg->ca_cert, $cfg->client_cert ?? '', $cfg->client_key_encrypted ?? '', $cfg->client_key ?? '',
            ...array_map(static fn ($path) => is_file($path) ? @hash_file('sha256', $path) : '', $cfg->use_tls ? $this->clientFiles($cfg) : []),
        ]));
    }

    private function teardown(int $id): void
    {
        $entry = $this->managed[$id] ?? null;
        if ($entry) {
            try {
                $entry['client']->disconnect();
            } catch (\Throwable) {
            }
        }
        unset($this->managed[$id]);
    }

    private function shutdown(): void
    {
        foreach ($this->managed as $id => $entry) {
            $this->teardown($id);
            try {
                $entry['conn']->markDisconnected('Listener stopped');
            } catch (PDOException) {
                Log::warning('MQTT 停机时无法更新连接状态。', ['connection_id' => $id]);
            }
        }
        $this->info('MQTT supervisor stopped.');
    }

    private function buildClient(mixed $cfg, MqttSubscriptionRejections $rejections): MqttClient
    {
        return new MqttClient(
            $cfg->broker_host,
            $cfg->broker_port,
            $cfg->getEffectiveClientId(),
            MqttClient::MQTT_3_1_1,
            null,
            $rejections,
        );
    }

    private function connect(MqttClient $client, mixed $cfg): void
    {
        $files = [];
        try {
            $client->connect($this->buildSettings($cfg, $files), $cfg->clean_session);
        } finally {
            // Auto-reconnect is disabled. Only the TLS handshake needs these
            // private copies, even when settings construction or connect fails.
            foreach ($files as $file) {
                if (! @unlink($file) && file_exists($file)) {
                    Log::warning('MQTT 临时证书清理失败。', ['connection_id' => $cfg->machine_connection_id]);
                }
            }
        }
    }

    private function certificateFile(string $prefix, string $pem, array &$files): string
    {
        $file = tempnam(sys_get_temp_dir(), $prefix);
        if ($file === false) {
            throw new \RuntimeException('无法创建 MQTT 临时证书文件。');
        }
        $files[] = $file;
        if (! chmod($file, 0600) || file_put_contents($file, $pem) !== strlen($pem)) {
            throw new \RuntimeException('无法写入 MQTT 临时证书文件。');
        }

        return $file;
    }

    /** The base MQTT schema has only a CA. Allow per-connection secret mounts. */
    private function clientFiles(mixed $cfg): array
    {
        $dir = storage_path('app/private/mqtt/'.(int) $cfg->machine_connection_id);

        return [$dir.'/client.crt', $dir.'/client.key'];
    }

    private function buildSettings(mixed $cfg, array &$files = []): ConnectionSettings
    {
        $settings = (new ConnectionSettings)
            ->setKeepAliveInterval($cfg->keep_alive_seconds)
            ->setConnectTimeout($cfg->connect_timeout)
            ->setReconnectAutomatically(false);

        if ($cfg->username) {
            $settings = $settings->setUsername($cfg->username);
        }

        $password = $cfg->getPassword();
        if ($password) {
            $settings = $settings->setPassword($password);
        }

        if ($cfg->use_tls) {
            $settings = $settings->setUseTls(true);
            if ($cfg->ca_cert) {
                $caFile = $this->certificateFile('mqtt_ca_', $cfg->ca_cert, $files);
                $settings = $settings->setTlsCertificateAuthorityFile($caFile);
            }

            [$cert, $key] = $this->clientFiles($cfg);
            if (filled($cfg->client_cert ?? null) || filled($cfg->client_key_encrypted ?? null) || filled($cfg->client_key ?? null)) {
                $privateKey = filled($cfg->client_key_encrypted ?? null)
                    ? Crypt::decryptString($cfg->client_key_encrypted)
                    : ($cfg->client_key ?? null);
                if (blank($cfg->client_cert ?? null) || blank($privateKey)) {
                    throw new \RuntimeException('MQTT 双向认证需要同时配置客户端证书和私钥。');
                }
                $cert = $this->certificateFile('mqtt_cert_', $cfg->client_cert, $files);
                $key = $this->certificateFile('mqtt_key_', $privateKey, $files);
            }
            if (file_exists($cert) || file_exists($key)) {
                if (! is_file($cert) || ! is_readable($cert) || ! is_file($key) || ! is_readable($key)) {
                    throw new \RuntimeException('MQTT 客户端证书或私钥不可读。');
                }
                $settings = $settings->setTlsClientCertificateFile($cert)->setTlsClientCertificateKeyFile($key);
            }
        }

        return $settings;
    }
}
