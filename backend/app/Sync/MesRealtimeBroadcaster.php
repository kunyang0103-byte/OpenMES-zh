<?php

namespace App\Sync;

use App\Events\Mes\MesWorkspaceUpdated;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

class MesRealtimeBroadcaster
{
    public const TOPICS = ['wallboard', 'orders', 'quality', 'maintenance', 'terminal'];

    private static ?Dispatcher $events = null;

    /** @var array<string, int> Transaction level owning each pending tenant/topic nudge. */
    private static array $queued = [];

    public static function tenantChannelSegment(?int $tenantId): string
    {
        return $tenantId === null ? 'g' : (string) $tenantId;
    }

    public static function channelName(?int $tenantId, string $topic): string
    {
        return 'mes.tenant.'.self::tenantChannelSegment($tenantId).".{$topic}";
    }

    /** Use a fixed reason code, never user input or row contents. */
    public static function notify(?int $tenantId, string|array $topics, string $reason = 'updated', ?int $entityId = null): void
    {
        // Validate the whole batch first. Outside a transaction afterCommit runs immediately.
        $topics = (array) $topics;
        foreach ($topics as $topic) {
            if (! in_array($topic, self::TOPICS, true)) {
                throw new InvalidArgumentException('无效的 MES 实时通知主题。');
            }
        }

        self::listenForResets();
        $tenantKey = self::tenantChannelSegment($tenantId);
        foreach (array_unique($topics) as $topic) {
            $key = "{$tenantKey}:{$topic}";
            if (isset(self::$queued[$key])) {
                continue;
            }

            self::$queued[$key] = DB::transactionLevel();
            DB::afterCommit(function () use ($key, $tenantId, $topic, $reason, $entityId): void {
                unset(self::$queued[$key]);
                try {
                    event(new MesWorkspaceUpdated($tenantId, $topic, $reason, $entityId));
                } catch (Throwable $e) {
                    // Polling covers missed updates when Reverb is unavailable.
                    report($e);
                }
            });
        }
    }

    public static function reset(): void
    {
        self::$queued = [];
    }

    private static function listenForResets(): void
    {
        $events = app('events');
        if (self::$events === $events) {
            return;
        }

        self::$events = $events;
        self::reset();
        $events->listen([TransactionRolledBack::class, TransactionCommitted::class], function ($event): void {
            if (self::atCommitBoundary($event->connection)) {
                self::reset();

                return;
            }

            // A savepoint rollback discards only its own callbacks. A nested
            // commit transfers them to the parent until the outer commit.
            $level = $event->connection->transactionLevel();
            foreach (self::$queued as $key => $owner) {
                if ($owner > $level) {
                    if ($event instanceof TransactionRolledBack) {
                        unset(self::$queued[$key]);
                    } else {
                        self::$queued[$key] = $level;
                    }
                }
            }
        });
        $events->listen([JobProcessed::class, JobFailed::class, CommandFinished::class, RequestHandled::class], function (): void {
            if (self::$queued === []) {
                return;
            }
            try {
                if (self::atCommitBoundary(DB::connection())) {
                    self::reset();
                }
            } catch (\Throwable) {
                self::reset();
            }
        });
    }

    private static function atCommitBoundary($connection): bool
    {
        $level = $connection->transactionLevel();

        return $level === 0
            || (app()->bound('db.transactions') && app('db.transactions')->afterCommitCallbacksShouldBeExecuted($level));
    }
}
