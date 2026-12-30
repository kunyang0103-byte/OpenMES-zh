<?php

namespace App\Services\Erp;

use App\Console\Commands\ImportPurchaseReceivingSnapshot;
use App\Http\Requests\Api\V1\Erp\ImportMaterialDispatchesRequest;
use App\Http\Requests\Api\V1\Erp\ImportMaterialLotsRequest;
use App\Http\Requests\Api\V1\Erp\ImportStockRequest;
use App\Models\ExecutionErpSyncRun;
use App\Models\Material;
use App\Models\MaterialLot;
use App\Models\ProcessTemplate;
use App\Models\ProductRevision;
use App\Models\ProductType;
use App\Models\PurchaseReceipt;
use App\Models\Tenant;
use App\Services\Execution\ErpSnapshotStatus;
use App\Services\Execution\Execution;
use App\Services\Execution\LotSerialRegistry;
use App\Services\Material\TemplateBomSyncService;
use App\Support\TenantContext;
use DomainException;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Throwable;

class ErpReadSyncService
{
    private const SNAPSHOTS = [
        'purchase' => ['lines', 'delivery_lines', 'locations', 'posted_receipts'],
        'bom' => ['boms'],
        'sales' => ['sales'],
    ];

    private const OPERATIONS = [
        'receiving' => ['inbound_receipts'],
        'inventory' => ['material_lots', 'stock_balances'],
        'material_dispatch' => ['material_dispatches'],
        'finished_outbound' => ['finished_outbounds'],
    ];

    private const COUNTS = ['imported' => 0, 'updated' => 0, 'skipped' => 0, 'errors' => 0, 'received_rows' => 0];

    private const RUN_FIELDS = ['id', 'trigger', 'source_scope', 'status', 'triggered_by', 'sha256', 'summary', 'error_message', 'duration_ms'];

    private const ADDRESS_ERROR = '请配置获准的 ERP 只读地址，或指定本地导出文件。';

    public function __construct(
        private TenantContext $context,
        private ErpSnapshotStatus $health,
        private ErpInboundReceiptSyncService $receipts,
        private MaterialLotImportService $lots,
        private StockImportService $balances,
        private ErpMaterialDispatchService $dispatches,
        private ErpFinishedOutboundSyncService $outbounds,
        private ErpDispatchBridgeService $bridge,
        private LotSerialRegistry $serials,
    ) {}

    private static function configuredFeeds(): array
    {
        $feeds = ['unified' => ErpDispatchBridgeService::allowedUrl(trim((string) config('execution.erp_snapshot_url')))];
        foreach (array_keys(self::OPERATIONS) as $domain) {
            $url = trim((string) config('execution.erp_read_feeds.'.$domain));
            $feeds[$domain] = $domain === 'material_dispatch' && $url === ''
                ? ErpDispatchBridgeService::readableFile((string) config('execution.erp_dispatch_read_file'))
                : ErpDispatchBridgeService::allowedUrl($url);
        }

        return $feeds;
    }

    public static function isConfigured(): bool
    {
        return in_array(true, self::configuredFeeds(), true);
    }

    /** A feed pinned to one organization must not expose its export through another tenant's manual trigger. */
    private function canReadFeed(?int $tenant): bool
    {
        $configured = (string) config('execution.erp_read_tenant');

        return ! ctype_digit($configured) || (int) $configured === ($tenant ?? 0);
    }

    public static function isScheduleConfigured(): bool
    {
        return (bool) config('execution.erp_sync_enabled', true) && self::isConfigured();
    }

    public static function intervalMinutes(?int $minutes = null): int
    {
        return max(1, min(60, (int) ($minutes ?? config('execution.erp_sync_interval_minutes', 5))));
    }

    public static function cronExpression(?int $minutes = null): string
    {
        $interval = self::intervalMinutes($minutes);

        return match ($interval) {
            1 => '* * * * *',
            60 => '0 * * * *',
            default => "*/{$interval} * * * *",
        };
    }

    public function sync(
        ?int $tenant = null,
        string $scope = 'all',
        string $trigger = 'cli',
        ?int $triggeredBy = null,
        ?string $file = null,
        ?string $sha256 = null,
    ): ExecutionErpSyncRun {
        Execution::require($tenant === null || Tenant::whereKey($tenant)->exists(), '组织参数无效。');
        Execution::require(in_array($scope, ExecutionErpSyncRun::SCOPES, true), '同步范围无效。');
        Execution::require(in_array($trigger, ExecutionErpSyncRun::TRIGGERS, true), '同步触发方式无效。');
        if ($trigger === 'manual') {
            abort_unless($this->canReadFeed($tenant), 403);
        }
        $scope = $scope === 'stock' ? 'inventory' : $scope;
        $feeds = $file === null ? $this->feeds($scope) : ['' => $this->keys($scope)];
        Execution::require($feeds !== [], self::ADDRESS_ERROR);
        if ($trigger === 'manual' && $file === null) {
            Execution::require($this->available($feeds), self::ADDRESS_ERROR);
        }
        Execution::require($sha256 === null || count($feeds) === 1, '仅单一来源可指定快照摘要。');

        $tenantKey = $tenant ?? 0;
        $lock = Cache::lock("erp-read-sync:{$tenantKey}", 120);
        if (! $lock->get()) {
            throw new DomainException('ERP 同步任务正在执行中，请稍后再试。', 409);
        }

        // Keep a session lock across the individual import transactions even when the cache lease expires.
        $sessionLock = false;
        $name = 'erp-read-sync:'.$tenantKey;
        try {
            if (DB::connection()->getDriverName() === 'pgsql') {
                $sessionLock = (bool) DB::selectOne('select pg_try_advisory_lock(hashtext(?)) as acquired', [$name], false)->acquired;
                if (! $sessionLock) {
                    throw new DomainException('ERP 同步任务正在执行中，请稍后再试。', 409);
                }
            }
            $start = hrtime(true);
            $run = ExecutionErpSyncRun::create([
                'tenant_key' => $tenantKey, 'tenant_id' => $tenant, 'trigger' => $trigger, 'source_scope' => $scope,
                'status' => 'running', 'triggered_by' => $triggeredBy, 'started_at' => now(),
            ]);

            return $this->context->within($tenant, fn () => $this->execute($run, $feeds, $file, $sha256, $start));
        } finally {
            try {
                if ($sessionLock) {
                    DB::selectOne('select pg_advisory_unlock(hashtext(?))', [$name], false);
                }
            } finally {
                $lock->release();
            }
        }
    }

    private function execute(ExecutionErpSyncRun $run, array $feeds, ?string $file, ?string $sha256, int $start): ExecutionErpSyncRun
    {
        $summary = $samples = $times = $lotSources = [];
        $error = null;
        try {
            $payloads = $digests = [];
            foreach ($feeds as $url => $keys) {
                $raw = $url === '' ? $this->bridge->readFile($file ?? config('execution.erp_dispatch_read_file'))
                    : $this->bridge->readUrl($url);
                $digest = hash('sha256', $raw);
                Execution::require($sha256 === null || hash_equals(strtolower($sha256), $digest), '快照摘要不符。');
                $digests[] = $digest;
                $unified = $url !== '' && $url === trim((string) config('execution.erp_snapshot_url'));
                $payloads[] = $this->decode($raw, $keys, $unified);
            }
            $run->sha256 = count($digests) === 1 ? $digests[0] : hash('sha256', implode('', $digests));
            $run->snapshot_at = max(array_column($payloads, 'snapshot_at'));

            // Purchase, BOM and sales snapshots across all feeds must commit together.
            $summary = DB::transaction(function () use ($payloads, $run) {
                $counts = [];
                foreach ($payloads as $payload) {
                    if (Arr::only($payload, self::OPERATIONS['inventory']) !== []) {
                        $latest = DB::table('execution_erp_sync_states')->where('tenant_key', $run->tenant_key)
                            ->lockForUpdate()->value('inventory_at');
                        Execution::require(! $latest || $payload['snapshot_at']->gte(ErpTimestamp::local($latest)), '拒绝较早的库存快照。');
                    }
                    $this->applySnapshot($payload, $run, $counts);
                }

                return $counts;
            }, 3);

            foreach (self::OPERATIONS as $domain => $keys) {
                foreach ($payloads as $payload) {
                    foreach ($keys as $key) {
                        if (isset($payload[$key])) {
                            $summary[$domain] ??= self::COUNTS;
                            $this->applyRows($domain, $key, $payload, $summary[$domain], $samples, $times, $lotSources);
                        }
                    }
                }
            }
            $valid = array_sum(array_map(fn ($c) => $c['imported'] + $c['updated'] + $c['skipped'], $summary));
            $error = $samples[0]['message'] ?? null;
            $run->status = $error === null ? 'succeeded' : ($valid > 0 ? 'partial' : 'failed');
        } catch (Throwable $e) {
            $run->status = 'failed';
            $error = self::errorMessage($e, '快照读取或匹配失败，请核对数据后重试。');
        }

        DB::transaction(function () use ($run, $summary, $samples, $times, $error, $start, $lotSources) {
            if ($run->status === 'failed') {
                $this->health->recordFailure($run->tenant_id, $run->id, $error);
            } else {
                $this->health->recordSuccess($run->tenant_id, $times, $run->sha256, $run->id, $error);
            }
            $run->fill([
                'summary' => $summary, 'error_samples' => $samples, 'error_message' => $error,
                'meta' => ['synced_lot_ids' => array_keys($lotSources), 'lot_sources' => $lotSources],
                'finished_at' => now(), 'duration_ms' => (int) ((hrtime(true) - $start) / 1_000_000),
            ])->save();
        }, 3);

        return $run;
    }

    private function keys(string $scope): array
    {
        $groups = self::SNAPSHOTS + self::OPERATIONS;

        return $scope === 'all' ? Arr::flatten($groups) : $groups[$scope];
    }

    /** One GET per distinct URL. A scoped sync prefers its own dedicated feed. */
    private function feeds(string $scope): array
    {
        $unified = trim((string) config('execution.erp_snapshot_url'));
        $split = config('execution.erp_read_feeds', []);
        $feeds = [];
        // An empty key denotes a local file only. Never retry a failed URL against another source.
        $dispatchFile = blank($split['material_dispatch'] ?? null) && filled(config('execution.erp_dispatch_read_file'));
        $dedicated = filled($split[$scope] ?? null) || ($scope === 'material_dispatch' && $dispatchFile);
        if ($unified !== '' && ($scope === 'all' || ! $dedicated)) {
            $feeds[$unified] = $this->keys($scope);
        }
        foreach (self::OPERATIONS as $domain => $keys) {
            $url = trim((string) ($split[$domain] ?? ''));
            if ($url === '' && ! ($domain === 'material_dispatch' && $dispatchFile)) {
                continue;
            }
            if ($scope === 'purchase' && $domain === 'receiving' && $unified === '') {
                $keys = self::SNAPSHOTS['purchase'];
            } elseif ($scope !== 'all' && $scope !== $domain) {
                continue;
            } elseif ($domain === 'receiving') {
                $keys = [...$keys, ...self::SNAPSHOTS['purchase']];
            }
            $feeds[$url] = array_unique([...($feeds[$url] ?? []), ...$keys]);
        }

        return $feeds;
    }

    private function available(array $feeds): bool
    {
        foreach (array_keys($feeds) as $url) {
            $valid = $url === '' ? ErpDispatchBridgeService::readableFile((string) config('execution.erp_dispatch_read_file'))
                : ErpDispatchBridgeService::allowedUrl($url);
            if (! $valid) {
                return false;
            }
        }

        return $feeds !== [];
    }

    private function decode(string $raw, array $keys, bool $unified): array
    {
        $dispatch = $keys === self::OPERATIONS['material_dispatch'];
        $payload = $dispatch ? $this->bridge->dispatchPayload($raw, $unified) : json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        Execution::require(is_array($payload), '快照格式无效。');
        $operational = array_intersect($keys, Arr::flatten(self::OPERATIONS));
        // A dedicated feed may return its rows directly. Unified feeds must name the business keys.
        if (! $dispatch && str_starts_with(ltrim($raw), '[') && $operational !== [] && ! in_array('sales', $keys, true)) {
            $key = reset($operational);
            if ($key === 'material_lots' && isset($payload[0]['quantity']) && ! isset($payload[0]['lot_number'])) {
                $key = 'stock_balances';
            }
            $payload = [$key => $payload];
        }
        $metadata = array_intersect($keys, self::OPERATIONS['inventory']) ? ['snapshot_at', 'warehouse_code'] : ['snapshot_at'];
        $payload = Arr::only($payload, [...$metadata, ...$keys]);
        $snapshot = Arr::only($payload, Arr::flatten(self::SNAPSHOTS));
        Validator::make($payload, [
            'snapshot_at' => $snapshot ? 'required|date' : 'sometimes|nullable|date',
            'warehouse_code' => 'nullable|string|max:100',
            ...array_fill_keys($keys, 'sometimes|array|list'),
        ])->validate();
        Execution::require(array_filter(Arr::except($snapshot, ['locations'])) !== [] || Arr::only($payload, $operational) !== [],
            '快照没有业务记录。');
        $payload['snapshot_at'] = ErpTimestamp::local($payload['snapshot_at'] ?? null)->startOfSecond();

        return $payload;
    }

    private function applySnapshot(array $p, ExecutionErpSyncRun $run, array &$counts): void
    {
        $tenant = $run->tenant_id;
        $at = $p['snapshot_at'];
        $times = [];
        foreach (self::SNAPSHOTS as $domain => $keys) {
            $rows = array_sum(array_map('count', Arr::only($p, $keys)));
            if ($rows > 0 && ($domain !== 'purchase' || ! empty($p['lines']) || ! empty($p['delivery_lines']) || ! empty($p['posted_receipts']))) {
                $times[$domain] = $at;
                $counts[$domain] ??= self::COUNTS;
                $counts[$domain]['received_rows'] += $rows;
            }
        }
        if (! $times) {
            return;
        }
        $this->health->recordSuccess($tenant, $times, $run->sha256, $run->id);
        $data = Validator::make($p, [
            'snapshot_at' => 'required|date', 'boms' => 'sometimes|array', 'sales' => 'sometimes|array', 'posted_receipts' => 'sometimes|array',
            'boms.*.product' => 'required|string|max:100', 'boms.*.revision' => 'required|string|max:80', 'boms.*.source_ref' => 'required|string|max:120',
            'boms.*.materials' => 'required|array|min:1', 'boms.*.materials.*.code' => 'required|string|max:100',
            'boms.*.materials.*.revision' => 'present|nullable|string|max:80', 'boms.*.materials.*.qty' => 'required|numeric|decimal:0,3|gt:0',
            'boms.*.materials.*.step' => 'required|integer|min:1',
            'sales.*.order_no' => 'required|string|max:80', 'sales.*.line_no' => 'required|string|max:40', 'sales.*.customer_code' => 'required|string|max:80',
            'sales.*.product' => 'required|string|max:100', 'sales.*.revision' => 'required|string|max:80', 'sales.*.quantity' => 'required|integer|min:0',
            'sales.*.active' => 'required|boolean', 'posted_receipts.*.supplier_code' => 'required|string|max:80',
            'posted_receipts.*.delivery_no' => 'required|string|max:80', 'posted_receipts.*.delivery_line_no' => 'required|string|max:40',
            'posted_receipts.*.erp_reference' => 'required|string|max:100', 'posted_receipts.*.quantity' => 'required|numeric|gt:0',
        ])->validate();
        if (! empty($p['lines']) || ! empty($p['delivery_lines'])) {
            $purchase = app(ImportPurchaseReceivingSnapshot::class)->importData($p, $tenant);
            foreach (['lines', 'delivery_lines', 'locations'] as $key) {
                $counts['purchase']['imported'] += count($purchase[$key] ?? []);
            }
        }
        $this->importBoms($tenant, $at, $data['boms'] ?? [], $counts);
        $this->importSales($tenant, $at, $data['sales'] ?? [], $counts);
        $this->acknowledgeReceipts($tenant, $at, $data['posted_receipts'] ?? [], $counts);
    }

    private function importBoms(?int $tenant, Carbon $at, array $boms, array &$counts): void
    {
        foreach ($boms as $bom) {
            $product = $this->product($tenant, $bom['product']);
            $rev = ProductRevision::where('product_type_id', $product->id)->where('revision_code', $bom['revision'])->sole();
            Execution::require($rev->isReleased(), 'ERP BOM 只能关联已发布的产品版本。');
            $materials = [];
            foreach ($bom['materials'] as $m) {
                $id = Material::where('tenant_id', $tenant)->where('code', $m['code'])->active()->sole()->id;
                $key = $id.':'.(int) $m['step'];
                Execution::require(! isset($materials[$key]) || $materials[$key]['revision'] === $m['revision'], '同一物料在同一道工序指定了冲突的版本。');
                $materials[$key] = ['id' => $id, 'code' => $m['code'], 'revision' => $m['revision'],
                    'qty' => round(($materials[$key]['qty'] ?? 0) + (float) $m['qty'], 3), 'step' => (int) $m['step']];
            }
            ksort($materials);
            $items = array_values($materials);
            $old = DB::table('execution_boms')->where('product_revision_id', $rev->id)->lockForUpdate()->first();
            if ($old) {
                Execution::require($old->source_ref === $bom['source_ref'] && json_decode($old->materials, true) == $items, '已发布 BOM 不能覆盖修改，请导入新版本。');
                $counts['bom']['skipped']++;
            } else {
                $counts['bom']['imported']++;
                // Lock the template before the insert takes a foreign-key lock on the revision.
                $template = $rev->process_template_id ? ProcessTemplate::where('tenant_id', $tenant)
                    ->where('product_type_id', $rev->product_type_id)->lockForUpdate()->find($rev->process_template_id) : null;
                DB::table('execution_boms')->insert(['product_revision_id' => $rev->id, 'source_ref' => $bom['source_ref'], 'snapshot_at' => $at, 'materials' => Execution::json($items)]);
                if ($template) {
                    app(TemplateBomSyncService::class)->syncFromErpRowsIfEmpty($template, $items);
                }
            }
        }
    }

    private function importSales(?int $tenant, Carbon $at, array $sales, array &$counts): void
    {
        $seen = [];
        foreach ($sales as $line) {
            $action = 'imported';
            $key = ['tenant_key' => $tenant ?? 0, 'order_no' => $line['order_no'], 'line_no' => $line['line_no']];
            $lineKey = Execution::json($key);
            Execution::require(! isset($seen[$lineKey]), '快照中有重复销售行。');
            $seen[$lineKey] = true;
            $product = $this->product($tenant, $line['product']);
            $values = ['customer_code' => $line['customer_code'], 'product_type_id' => $product->id, 'revision' => $line['revision'],
                'quantity' => (int) $line['quantity'], 'active' => (bool) $line['active']];
            $old = DB::table('execution_sales_lines')->where($key)->lockForUpdate()->first();
            if ($old) {
                Execution::require(ErpTimestamp::local($old->snapshot_at)->lte($at), '拒绝较早的销售快照。');
                $action = 'updated';
                if (ErpTimestamp::local($old->snapshot_at)->eq($at)) {
                    $action = 'skipped';
                    foreach ($values as $k => $v) {
                        Execution::require($v == $old->$k, '相同时间的销售快照内容冲突。');
                    }
                }
                if (DB::table('execution_dispatch_units')->where('sales_line_id', $old->id)->exists()) {
                    Execution::require($old->product_type_id === $product->id && $old->revision === $line['revision'] && $old->customer_code === $line['customer_code'], '已分配销售行的产品、版本或客户不能替换。');
                }
            }
            $counts['sales'][$action]++;
            DB::table('execution_sales_lines')->updateOrInsert($key, [...$values, 'snapshot_at' => $at]);
        }
    }

    private function acknowledgeReceipts(?int $tenant, Carbon $at, array $receipts, array &$counts): void
    {
        foreach ($receipts as $ack) {
            $receipt = PurchaseReceipt::where('tenant_id', $tenant)->where('supplier_code', $ack['supplier_code'])
                ->where('delivery_no', $ack['delivery_no'])->where('delivery_line_no', $ack['delivery_line_no'])->lockForUpdate()->sole();
            $doc = $receipt->stockDocument;
            Execution::require($doc?->isPosted() && $receipt->clearedQuantity() === (float) $ack['quantity']
                && (! $doc->erp_reference || $doc->erp_reference === $ack['erp_reference']), 'ERP 回读单据或数量与本地已上架收货行不符。');
            $identity = ['tenant_key' => $tenant ?? 0, 'source_ref' => $ack['erp_reference']];
            DB::table('execution_erp_receipt_links')->insertOrIgnore([...$identity, 'stock_document_id' => $doc->id]);
            Execution::require((int) DB::table('execution_erp_receipt_links')->where($identity)->value('stock_document_id') === $doc->id,
                '该 ERP 收货凭据行已匹配到其他收货记录。');
            $counts['purchase'][$doc->erp_synced_at ? 'skipped' : 'updated']++;
            if (! $doc->erp_synced_at) {
                $doc->update(['erp_reference' => $ack['erp_reference'], 'erp_synced_at' => $at]);
            }
        }
    }

    private function product(?int $tenant, string $code): ProductType
    {
        return ProductType::where('tenant_id', $tenant)->where('code', $code)->sole();
    }

    /** Receipt and outbound imports share row-level transaction and replay reporting. */
    public static function importRows(array $rows, string $reference, callable $apply): array
    {
        $report = ['imported' => 0, 'skipped' => 0, 'errors' => [], 'results' => []];
        foreach (array_values($rows) as $index => $row) {
            $key = ['row' => $index + 1, $reference => $row[$reference] ?? null];
            try {
                $result = DB::transaction(fn () => $apply($row), 3);
                $report[$result['status']]++;
                $report['results'][] = $key + $result;
            } catch (Throwable $e) {
                $message = self::errorMessage($e, '记录处理失败，请核对数据后重试。');
                $report['errors'][] = $key + ['message' => $message];
                $report['results'][] = $key + ['status' => 'error', 'message' => $message];
            }
        }

        return $report;
    }

    /** Keep one entry per changed lot, including the resolved order for ERP job-number imports. */
    public static function trackImportedLots(array &$lots, string $domain, array $results): void
    {
        foreach ($results as $result) {
            if (! isset($result['material_lot_id']) || ! in_array($result['status'], ['imported', 'updated'], true)) {
                continue;
            }
            $id = $result['material_lot_id'];
            $lots[$id] ??= ['sources' => [], 'work_order_nos' => []];
            if (! in_array($domain, $lots[$id]['sources'], true)) {
                $lots[$id]['sources'][] = $domain;
            }
            if (isset($result['work_order_no']) && ! in_array($result['work_order_no'], $lots[$id]['work_order_nos'], true)) {
                $lots[$id]['work_order_nos'][] = $result['work_order_no'];
            }
        }
    }

    private function applyRows(string $domain, string $key, array $payload, array &$counts, array &$samples, array &$times, array &$lotSources): void
    {
        $rows = $payload[$key];
        $counts['received_rows'] += count($rows);
        if (in_array($key, self::OPERATIONS['inventory'], true)) {
            if ($rows === [] || $this->inventory($key, $rows, $payload['warehouse_code'] ?? null, $counts, $samples, $lotSources)) {
                $times[$domain] = $payload['snapshot_at'];
            }

            return;
        }

        $accepted = $rows === [];
        foreach ($rows as $index => $row) {
            try {
                Execution::require(is_array($row), '同步记录格式无效。');
                $report = match ($key) {
                    'inbound_receipts' => $this->receipts->import([$row]),
                    'finished_outbounds' => $this->outbounds->import([$row]),
                    'material_dispatches' => $this->dispatch($row),
                };
                if ($report['errors']) {
                    throw ValidationException::withMessages(['row' => $report['errors'][0]['message']]);
                }
                foreach (['imported', 'updated', 'skipped'] as $field) {
                    $counts[$field] += $report[$field] ?? 0;
                }
                self::trackImportedLots($lotSources, $domain, $report['results']);
                $accepted = true;
            } catch (Throwable $e) {
                $ref = $row['erp_receipt_no'] ?? $row['erp_outbound_no'] ?? $row['external_reference']
                    ?? $row['lot_number'] ?? $row['material_code'] ?? $row['product_type_code'] ?? null;
                self::recordRowError($counts, $samples, $domain, $index + 1, $ref, $e);
            }
        }
        if ($accepted) {
            $times[$domain] = $payload['snapshot_at'];
        }
    }

    private function dispatch(array $row): array
    {
        $data = Validator::make(['dispatches' => [$row]], (new ImportMaterialDispatchesRequest)->rules())->validate();

        // Summarize once after all rows have committed, including any receipts for the same lot.
        return $this->dispatches->import($data['dispatches'], includeMissingSerials: false);
    }

    private function inventory(string $key, array $rows, ?string $warehouse, array &$counts, array &$samples, array &$lotSources): bool
    {
        $lot = $key === 'material_lots';
        $field = $lot ? 'lots' : 'balances';
        $rules = $lot ? (new ImportMaterialLotsRequest)->rules() : (new ImportStockRequest)->rules();
        $validRows = $rowMeta = [];
        foreach (array_values($rows) as $index => $row) {
            $ref = $row['lot_number'] ?? $row['material_code'] ?? $row['product_type_code'] ?? null;
            try {
                Execution::require(is_array($row), '同步记录格式无效。');
                if ($lot && ! isset($row['location_code']) && isset($row['bin_code'])) {
                    $row['location_code'] = $row['bin_code'];
                }
                $data = Validator::make([$field => [$row]], $rules)->validate();
                $validRows[] = $data[$field][0];
                $rowMeta[] = ['row' => $index + 1, 'ref' => $ref];
            } catch (Throwable $e) {
                self::recordRowError($counts, $samples, 'inventory', $index + 1, $ref, $e);
            }
        }
        if ($validRows === []) {
            return false;
        }

        // Importers isolate row errors with savepoints and reconcile once before the batch commits.
        $report = DB::transaction(fn () => $lot
            ? $this->importInventoryLots($validRows, $warehouse)
            : $this->balances->import($validRows, $warehouse), 3);
        self::trackImportedLots($lotSources, 'inventory', $report['results'] ?? []);
        $accepted = 0;
        foreach (['imported', 'updated', 'skipped'] as $field) {
            $counts[$field] += $report[$field] ?? 0;
            $accepted += $report[$field] ?? 0;
        }
        foreach ($report['errors'] ?? [] as $error) {
            $row = (int) ($error['row'] ?? 1);
            $meta = $rowMeta[$row - 1] ?? null;
            self::recordRowError($counts, $samples, 'inventory', $meta['row'] ?? $row, $meta['ref'] ?? null, $error['message']);
        }

        return $accepted > 0;
    }

    /** The inventory importer counts identical upserts as updates and reports only failed row numbers. */
    private function importInventoryLots(array $rows, ?string $warehouse): array
    {
        $numbers = array_map(fn ($row) => trim($row['lot_number']), $rows);
        $snapshot = fn (array $numbers) => MaterialLot::where('tenant_id', $this->context->id())
            ->whereIn('lot_number', $numbers)->orderBy('id')
            ->get(['id', 'lot_number', 'quantity_received', 'quantity_available', 'status', 'warehouse_id',
                'expiry_date', 'manufacturing_date', 'supplier_lot_no', 'supplier_reference', 'unit_of_measure', 'extra_data'])
            ->mapWithKeys(fn (MaterialLot $lot) => [$lot->id => $lot->getAttributes()]);
        $before = $snapshot($numbers);
        $report = $this->lots->import($rows, defaultWarehouseCode: $warehouse);
        foreach ($report['errors'] as $error) {
            unset($numbers[$error['row'] - 1]);
        }
        foreach ($snapshot($numbers) as $id => $attributes) {
            if ($before->get($id) !== $attributes) {
                $report['results'][] = ['material_lot_id' => $id, 'status' => $before->has($id) ? 'updated' : 'imported'];
            }
        }

        return $report;
    }

    private static function recordRowError(array &$counts, array &$samples, string $domain, int $row, mixed $ref, Throwable|string $error): void
    {
        $counts['errors']++;
        if (count($samples) >= 50) {
            return;
        }
        $samples[] = [
            'domain' => $domain, 'row' => $row,
            'ref' => is_string($ref) ? self::sanitize($ref, 120) : null,
            'message' => is_string($error) ? self::sanitize($error) : self::errorMessage($error, '同步记录处理失败，请核对数据。'),
        ];
    }

    private static function errorMessage(Throwable $e, string $fallback): string
    {
        return $e instanceof ValidationException
            ? self::sanitize(Arr::first(Arr::flatten($e->errors())) ?? $fallback)
            : $fallback;
    }

    private static function sanitize(string $text, int $length = 500): string
    {
        $text = preg_replace('~https?://\S+~iu', '[已隐藏]', $text) ?? '';
        $tenant = config('execution.erp_read_tenant');
        $private = [
            config('execution.erp_dispatch_read_file'), config('execution.erp_read_token'), is_numeric($tenant) ? null : $tenant,
            config('execution.erp_dispatch_push_api_key'), config('execution.erp_dispatch_push_token'),
            ...config('execution.erp_read_allowed_http_hosts', []),
        ];
        foreach ([config('execution.erp_snapshot_url'), config('execution.erp_dispatch_push_url'), ...config('execution.erp_read_feeds', [])] as $url) {
            if (filled($url)) {
                $private[] = parse_url($url, PHP_URL_HOST);
            }
        }
        foreach ($private as $value) {
            if (is_string($value) && filled($value)) {
                $text = str_ireplace($value, '[已隐藏]', $text);
            }
        }

        return mb_substr($text, 0, $length);
    }

    public function presentRun(ExecutionErpSyncRun $run, bool $includeSamples = false): array
    {
        $result = [
            ...$run->only(self::RUN_FIELDS),
            'snapshot_at' => $run->snapshot_at?->toIso8601String(),
            'started_at' => $run->started_at->toIso8601String(),
            'finished_at' => $run->finished_at?->toIso8601String(),
        ];
        if ($includeSamples) {
            $meta = $run->meta ?? [];
            $missing = $this->serials->missingSerialSummaryForLots(
                $run->tenant_id, $meta['synced_lot_ids'] ?? [], $meta['lot_sources'] ?? [],
            );
            $result['error_samples'] = $run->error_samples ?? [];
            $result['missing_serial_lots'] = $missing;
            $result['missing_serial_summary'] = ['lot_count' => count($missing), 'total_missing' => array_sum(array_column($missing, 'missing_count'))];
        }

        return $result;
    }

    public function overview(?int $tenant, bool $warehouse = false): array
    {
        $key = $tenant ?? 0;
        $feeds = self::configuredFeeds();
        if (! $this->canReadFeed($tenant)) {
            $feeds = array_fill_keys(array_keys($feeds), false);
        }
        $configured = in_array(true, $feeds, true);
        $scopes = $configured ? array_filter(['all', ...ErpSnapshotStatus::SOURCES], fn ($scope) => $this->available($this->feeds($scope))) : [];
        $state = DB::table('execution_erp_sync_states')->where('tenant_key', $key)->first();
        $runs = ExecutionErpSyncRun::where('tenant_key', $key)->latest('id')->limit(10)
            ->get([...self::RUN_FIELDS, 'snapshot_at', 'started_at', 'finished_at'])
            ->map(fn ($run) => $this->presentRun($run));
        $sources = [];
        foreach (ErpSnapshotStatus::SOURCES as $kind) {
            $source = $this->health->source($tenant, $kind, $state);
            $entry = [
                'condition' => $source['condition'] ?? ($warehouse ? 'current' : 'fresh'),
                'snapshot_at' => $source['snapshotAt'],
            ];
            if ($warehouse) {
                $sources[] = ['source' => $kind, ...$entry];
            } else {
                $sources[$kind] = $entry;
            }
        }

        return [
            'sources' => $sources,
            'last_success_at' => $state?->last_success_at ? ErpTimestamp::local($state->last_success_at)->toIso8601String() : null,
            'failed_at' => $state?->failed_at ? ErpTimestamp::local($state->failed_at)->toIso8601String() : null,
            'configured' => $configured,
            'configured_feeds' => $feeds,
            'available_scopes' => array_values($scopes),
            'auto_sync_enabled' => $configured && (bool) config('execution.erp_sync_enabled', true),
            'interval_minutes' => self::intervalMinutes(),
            'max_age_hours' => max(1, (int) config('execution.erp_snapshot_max_age_hours', 24)),
            'last_error' => $state?->last_error, 'latest_job' => $runs->first(), 'recent_runs' => $runs,
        ];
    }
}
