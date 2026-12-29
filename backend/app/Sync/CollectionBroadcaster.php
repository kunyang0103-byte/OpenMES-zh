<?php

namespace App\Sync;

use App\Events\CollectionChanged;
use App\Extension\Contracts\ScopeProvider;
use App\Extension\FilterRegistry;
use App\Models;
use App\Sync\Shapes\DataImportsRecentShape;
use ArrayObject;
use Illuminate\Database\DatabaseTransactionRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\TransactionCommitting;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use WeakMap;

/**
 * Central write-path for Reverb sync: maps each synced collection to its model
 * and (for filtered collections) a membership test, then registers model
 * create/update/delete listeners that broadcast a CollectionChanged delta.
 *
 * One place to see "model → collection(s)", instead of a trait on every model.
 * Booted from AppServiceProvider::boot(). Mirrors the read-side definitions in
 * ShapeRegistry (table/columns/where).
 *
 * Op semantics: "upsert" (client inserts or updates by key) or "delete". For a
 * filtered collection, a row that no longer matches its filter is broadcast as a
 * delete (it left the set) — e.g. a work order going terminal leaves
 * work_orders_active.
 */
class CollectionBroadcaster
{
    /** @var WeakMap<DatabaseTransactionRecord, ArrayObject<int, CollectionChanged>> */
    private static WeakMap $pending;

    /**
     * collection name => [modelClass, membership(Model):bool|null]
     * null membership = always a member (unfiltered lookup table).
     *
     * @return array<string, array{0: class-string, 1: callable|null}>
     */
    private static function map(): array
    {
        $terminal = Models\WorkOrder::TERMINAL_STATUSES;
        $openIssue = [Models\Issue::STATUS_OPEN, Models\Issue::STATUS_ACKNOWLEDGED];

        $map = [
            // Filtered (shaped) collections — must drop rows that leave the set.
            'work_orders_active' => [Models\WorkOrder::class, fn ($m) => ! in_array($m->status, $terminal, true)],
            'work_orders_all' => [Models\WorkOrder::class, null],
            'issues_open' => [Models\Issue::class, fn ($m) => in_array($m->status, $openIssue, true)],
            'issues_all' => [Models\Issue::class, null],
            'lines_active' => [Models\Line::class, fn ($m) => (bool) $m->is_active],
            'lines_all' => [Models\Line::class, null],
            'lines_staffing' => [Models\Line::class, fn ($m) => (bool) $m->is_active],
            'issue_types' => [Models\IssueType::class, fn ($m) => (bool) $m->is_active],
            'issue_types_all' => [Models\IssueType::class, null],
            'oee_records_recent' => [Models\OeeRecord::class, fn ($m) => (string) $m->record_date >= now()->subDay()->toDateString()],
            'line_statuses_global' => [Models\LineStatus::class, fn ($m) => $m->line_id === null],

            // Unfiltered lookup / admin tables.
            'product_types' => [Models\ProductType::class, null],
            'companies' => [Models\Company::class, null],
            'cost_sources' => [Models\CostSource::class, null],
            'tools' => [Models\Tool::class, null],
            'workstation_types' => [Models\WorkstationType::class, null],
            'subassemblies' => [Models\Subassembly::class, null],
            'shifts' => [Models\Shift::class, null],
            'users' => [Models\User::class, null],
            'workers' => [Models\Worker::class, null],
            'planning_insight_acknowledgements' => [Models\PlanningInsightAcknowledgement::class, null],
            'materials' => [Models\Material::class, null],
            'serial_units' => [Models\SerialUnit::class, null],
            'data_imports' => [Models\CsvImport::class, fn ($m) => $m->created_at === null || $m->created_at->gte(now()->subDays(DataImportsRecentShape::DAYS))],
            'material_types' => [Models\MaterialType::class, null],
            'material_lots' => [Models\MaterialLot::class, null],
            'lot_sequences' => [Models\LotSequence::class, null],
            'pallets' => [Models\Pallet::class, null],
            'pallet_movements' => [Models\PalletMovement::class, null],
            // Scan-to-load verification (#400): the terminal and a second screen
            // at the dock must see every scan as it happens.
            'shipments' => [Models\Shipment::class, null],
            'shipment_items' => [Models\ShipmentItem::class, null],
            'shipment_scans' => [Models\ShipmentScan::class, null],
            'process_segments' => [Models\ProcessSegment::class, null],
            'view_templates' => [Models\ViewTemplate::class, null],
            'inspection_plans' => [Models\InspectionPlan::class, null],
            'integration_configs' => [Models\IntegrationConfig::class, null],
            'label_templates' => [Models\LabelTemplate::class, null],
            'maintenance_events' => [Models\MaintenanceEvent::class, null],
            'maintenance_schedules' => [Models\MaintenanceSchedule::class, null],
            'custom_field_definitions' => [Models\CustomFieldDefinition::class, null],
            'customers' => [Models\Customer::class, null],
            'issue_actions' => [Models\IssueAction::class, null],
            'priority_rules' => [Models\PriorityRule::class, null],
            'product_revisions' => [Models\ProductRevision::class, null],
            'quality_control_triggers' => [Models\QualityControlTrigger::class, null],
            'downtime_reasons' => [Models\DowntimeReason::class, null],
            'changeover_rules' => [Models\ChangeoverRule::class, null],
            'scrap_reasons' => [Models\ScrapReason::class, null],
            'unit_aliases' => [Models\UnitAlias::class, null],
            'webhooks' => [Models\Webhook::class, null],
            'webhook_deliveries' => [Models\WebhookDelivery::class, null],
            'workstation_devices' => [Models\WorkstationDevice::class, null],
            'quality_control_tasks_due' => [
                Models\QualityControlTask::class,
                fn ($m) => in_array($m->status, [
                    Models\QualityControlTask::STATUS_DUE,
                    Models\QualityControlTask::STATUS_IN_PROGRESS,
                ], true),
            ],

            // Change control (#182). A stop and its change request are what the
            // shop floor is waiting on, so both must reach open clients live.
            'work_order_stops' => [Models\WorkOrderStop::class, null],
            'work_order_change_requests' => [Models\WorkOrderChangeRequest::class, null],

            // Warehousing (#212). Balances change on every posted document and
            // ERP sync, so the stock overview must see them live.
            'warehouses' => [Models\Warehouse::class, null],
            'warehouse_stocks' => [Models\WarehouseStock::class, null],
            'stock_documents' => [Models\StockDocument::class, null],
        ];

        // An installed module broadcasting its own collections adds them here,
        // in the same shape. It pairs with the 'sync.shapes' filter on
        // ShapeRegistry: that one decides what a client may load, this one
        // decides what reaches it live. A module needs both.
        return app(FilterRegistry::class)->filter('sync.broadcasts', $map);
    }

    /**
     * Allocate the next monotonic sequence number for realtime collection deltas.
     *
     * Uses PostgreSQL's `collection_sync_seq` sequence in production and an
     * atomic DB sequence table fallback on SQLite/other drivers (falling back to
     * Cache only before migrations run).
     */
    public static function nextSequence(): int
    {
        if (DB::getDriverName() === 'pgsql') {
            try {
                return (int) self::postgresSequences(1)[0]->seq;
            } catch (QueryException) {
                // Sequence not yet created (e.g. pre-migration installer).
            }
        }

        try {
            if (DB::getDriverName() === 'sqlite') {
                $row = DB::selectOne(
                    "UPDATE collection_sync_sequences SET seq = seq + 1 WHERE name = 'collection_sync_seq' RETURNING seq"
                );
                if ($row !== null) {
                    return (int) $row->seq;
                }

                DB::table('collection_sync_sequences')->insertOrIgnore([
                    'name' => 'collection_sync_seq',
                    'seq' => 0,
                ]);
                $row = DB::selectOne(
                    "UPDATE collection_sync_sequences SET seq = seq + 1 WHERE name = 'collection_sync_seq' RETURNING seq"
                );

                return (int) $row->seq;
            }

            return DB::transaction(function () {
                DB::table('collection_sync_sequences')->insertOrIgnore([
                    'name' => 'collection_sync_seq',
                    'seq' => 0,
                ]);
                DB::table('collection_sync_sequences')
                    ->where('name', 'collection_sync_seq')
                    ->increment('seq');

                return (int) DB::table('collection_sync_sequences')
                    ->where('name', 'collection_sync_seq')
                    ->value('seq');
            });
        } catch (QueryException) {
            Cache::add('collection_sync_seq', 0);

            return (int) Cache::increment('collection_sync_seq');
        }
    }

    /**
     * Serialize only the last step before COMMIT, never the business writes or
     * the HTTP calls. One round trip reserves the whole batch in capture order.
     */
    private static function postgresSequences(int $count): array
    {
        return DB::select(
            "SELECT nextval('collection_sync_seq') AS seq
             FROM pg_advisory_xact_lock(hashtext('collection_sync_seq')), generate_series(1, ?::integer)",
            [$count],
            false,
        );
    }

    /**
     * Read the current monotonic sequence watermark without advancing it.
     */
    public static function currentSequence(): int
    {
        if (DB::getDriverName() === 'pgsql') {
            try {
                // nextval is visible before COMMIT. Do not let a snapshot skip
                // that writer's delta while its rows are still invisible.
                return (int) DB::selectOne(
                    "SELECT CASE WHEN is_called THEN last_value ELSE 0 END AS seq
                     FROM collection_sync_seq, pg_advisory_xact_lock_shared(hashtext('collection_sync_seq'))",
                    [],
                    false,
                )->seq;
            } catch (QueryException) {
                return 0;
            }
        }

        try {
            return (int) (DB::table('collection_sync_sequences')
                ->where('name', 'collection_sync_seq')
                ->value('seq') ?? 0);
        } catch (QueryException) {
            return (int) Cache::get('collection_sync_seq', 0);
        }
    }

    /**
     * Manually broadcast a model's collection delta. Use after writes that
     * bypass Eloquent events — increment()/decrement() and query-builder mass
     * updates — so the change still reaches clients.
     *
     * Preserves prior attributes so rows changing tenant or partition emit a
     * `delete` to every partition/channel they just left.
     */
    public static function flush($model, ?array $previousAttributes = null): void
    {
        if (self::$muted > 0) {
            return;
        }

        $class = get_class($model);
        $prior = $previousAttributes ?? $model->getRawOriginal();
        if ($prior === []) {
            $prior = $model->getAttributes();
        }

        $reloaded = method_exists($model, 'newQueryWithoutScopes')
            ? $model->newQueryWithoutScopes()->find($model->getKey())
            : $model->fresh();

        $isDeleted = $reloaded === null
            || (method_exists($reloaded, 'trashed') && $reloaded->trashed());
        $target = $reloaded ?? $model;

        foreach (self::map() as $name => [$mclass, $member]) {
            if ($mclass !== $class) {
                continue;
            }
            $op = ($isDeleted || ($member !== null && ! $member($target))) ? 'delete' : 'upsert';
            self::broadcastChange($name, $op, $target, updated: true, previousAttributes: $prior);
        }
    }

    /**
     * The partitions a row belongs to, as the installed ScopeProvider sees it.
     * Keys that could not form a valid channel name are dropped — a malformed
     * key must never turn into a channel nobody is authorised for.
     *
     * @return list<string>
     */
    private static function partitions(string $name, string $table, array $attributes): array
    {
        $keys = app(ScopeProvider::class)->rowPartitions($name, $table, $attributes);

        return array_values(array_unique(array_filter(
            array_map('strval', $keys),
            fn (string $key) => preg_match('/^[A-Za-z0-9_-]+$/', $key) === 1,
        )));
    }

    /** Depth of nested muted() calls; > 0 suppresses every delta. */
    private static int $muted = 0;

    /**
     * Run $callback with delta broadcasting suppressed.
     *
     * For writes that are going to be rolled back — the importer's dry run.
     * The rows briefly exist inside the transaction and fire the usual model
     * events, but broadcasting them would push rows to every open browser that
     * are about to stop existing, and no later delta would take them back
     * (TanStack DB keeps what it was told until something contradicts it).
     *
     * Nests safely, and restores the counter even when $callback throws —
     * which the dry run relies on, since a rollback is signalled by throwing.
     */
    public static function muted(callable $callback)
    {
        self::$muted++;

        try {
            return $callback();
        } finally {
            self::$muted--;
        }
    }

    /**
     * Dispatch a CollectionChanged delta without ever letting a broadcast
     * failure break the originating write. Live sync is best-effort: if the
     * broadcaster (e.g. Reverb) is unreachable, the write must still succeed
     * and clients fall back to polling (useSyncedShape). Failures are logged.
     *
     * Sent only once the surrounding transaction commits (immediately when there
     * is none). Model events fire mid-transaction, so a write that later rolls
     * back — e.g. a work order whose component generation fails validation —
     * would otherwise push a row that never existed into every open list, and
     * nothing would ever take it back out.
     */
    private static function safeBroadcast(string $name, string $op, array $row, string $tenant, array $partitions, bool $base = true): void
    {
        if (! $base && $partitions === []) {
            return;
        }

        try {
            $delta = new CollectionChanged($name, $op, $row, $tenant, $partitions, $base);
            $transactions = app('db.transactions')->callbackApplicableTransactions()
                ->where('connection', DB::connection()->getName());
            $root = $transactions->first();
            if (! $root) {
                $delta->seq = self::nextSequence();
                event($delta);

                return;
            }

            // Laravel runs nested afterCommit callbacks before the parent's.
            // Keep one ordered batch on the root, with a rollback checkpoint
            // for each savepoint (including parents of committed children).
            if (! isset(self::$pending[$root])) {
                $batch = self::$pending[$root] = new ArrayObject;
                $root->addCallback(static function () use ($batch) {
                    foreach ($batch as $change) {
                        try {
                            event($change);
                        } catch (\Throwable $e) {
                            report($e);
                        }
                    }
                });
            }
            $batch = self::$pending[$root];
            foreach ($transactions as $transaction) {
                if (! isset(self::$pending[$transaction])) {
                    self::$pending[$transaction] = $batch;
                    $offset = $batch->count();
                    $transaction->addCallbackForRollback(static function () use ($batch, $offset) {
                        $batch->exchangeArray(array_slice($batch->getArrayCopy(), 0, $offset));
                    });
                }
            }

            // SQLite's counter is transactional. PostgreSQL's nextval is not,
            // so reserve it only at the physical commit boundary below.
            if (DB::getDriverName() !== 'pgsql') {
                $delta->seq = self::nextSequence();
            }
            $batch[] = $delta;
        } catch (\Throwable $e) {
            report($e);
        }
    }

    public static function boot(): void
    {
        self::$pending = new WeakMap;
        Event::listen(TransactionCommitting::class, static function (TransactionCommitting $event): void {
            if ($event->connection->getDriverName() !== 'pgsql') {
                return;
            }

            $root = app('db.transactions')->callbackApplicableTransactions()->firstWhere('connection', $event->connectionName);
            $batch = $root ? (self::$pending[$root] ?? null) : null;
            if (! $batch || ! $batch->count()) {
                return;
            }

            try {
                // A savepoint isolates even pre-migration sequence errors from
                // the write being committed.
                $numbers = $event->connection->transaction(fn () => self::postgresSequences($batch->count()));
                foreach ($batch as $index => $change) {
                    $change->seq = (int) $numbers[$index]->seq;
                }
            } catch (\Throwable $e) {
                $batch->exchangeArray([]);
                report($e);
            }
        });

        // Group collections by model so each model registers its events once.
        $byModel = [];
        foreach (self::map() as $name => [$model, $member]) {
            if (class_exists($model)) {
                $byModel[$model][$name] = $member;
            }
        }

        foreach ($byModel as $model => $collections) {
            // `deleted` also fires on soft delete, broadcasting the row's removal.
            // `restored` (SoftDeletes models only) re-broadcasts it as an upsert.
            $events = ['created', 'updated', 'deleted'];
            if (method_exists($model, 'restored')) {
                $events[] = 'restored';
            }

            foreach ($events as $event) {
                $model::{$event}(function ($m) use ($collections, $event) {
                    if (self::$muted > 0) {
                        return;
                    }

                    foreach ($collections as $name => $member) {
                        $op = ($event === 'deleted' || ($member !== null && ! $member($m))) ? 'delete' : 'upsert';
                        self::broadcastChange($name, $op, $m, $event === 'updated');
                    }
                });
            }
        }

        Models\Line::softDeleted(fn (Models\Line $line) => self::broadcastLineShifts($line, 'delete'));
        Models\Line::restored(fn (Models\Line $line) => self::broadcastLineShifts($line, 'upsert'));

        // A hard delete clears shifts.line_id through the foreign key. Capture
        // the shifts beforehand so clients also see their new shared scope.
        $detachedShifts = new WeakMap;
        Models\Line::forceDeleting(function (Models\Line $line) use ($detachedShifts) {
            if (self::$muted === 0) {
                $detachedShifts[$line] = Models\Shift::where('line_id', $line->id)->pluck('id');
            }
        });
        Models\Line::forceDeleted(function (Models\Line $line) use ($detachedShifts) {
            if (isset($detachedShifts[$line])) {
                Models\Shift::whereKey($detachedShifts[$line])->whereNull('line_id')->each(
                    fn (Models\Shift $shift) => self::broadcastChange('shifts', 'upsert', $shift),
                );
                unset($detachedShifts[$line]);
            }
        });
    }

    private static function broadcastLineShifts(Models\Line $line, string $op): void
    {
        if (self::$muted === 0) {
            Models\Shift::where('line_id', $line->id)->each(
                fn (Models\Shift $shift) => self::broadcastChange('shifts', $op, $shift),
            );
        }
    }

    private static function broadcastChange(
        string $name,
        string $op,
        Model $model,
        bool $updated = false,
        ?array $previousAttributes = null,
    ): void {
        $shape = app(ShapeRegistry::class)->find($name);
        if ($shape === null) {
            return;
        }

        $table = $model->getTable();
        $attributes = $model->getAttributes();
        $channels = $shape->rowChannels($attributes, $op === 'delete');
        $partitions = self::partitions($name, $table, $attributes);
        $key = ['id' => $model->getKey()];
        $row = $op === 'delete' ? $key : array_intersect_key($model->attributesToArray(), array_flip($shape->columns()));

        foreach ($channels as $channel) {
            self::safeBroadcast($name, $op, $row, $channel, $partitions);
        }

        if ($updated) {
            // Rows leaving a tenant or partition are removed by ID alone.
            $original = $previousAttributes ?? $model->getRawOriginal();
            $previous = $shape->rowChannels($original, deleting: true);
            $previousPartitions = self::partitions($name, $table, $original);
            $leftPartitions = array_values(array_diff($previousPartitions, $partitions));

            foreach ($previous as $channel) {
                if (in_array($channel, $channels, true)) {
                    self::safeBroadcast($name, 'delete', $key, $channel, $leftPartitions, base: false);
                } else {
                    self::safeBroadcast($name, 'delete', $key, $channel, $previousPartitions);
                }
            }
        }
    }
}
