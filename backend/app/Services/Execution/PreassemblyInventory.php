<?php

namespace App\Services\Execution;

use App\Models\ExecutionUnitShortage;
use App\Models\ProductRevision;
use App\Models\ReceivingLocation;
use App\Models\SerialUnit;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\Workstation;
use App\Services\Quality\ComponentRecoveryService;
use App\Services\Quality\MaterialLotStopService;
use App\Services\WorkOrder\WorkOrderService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class PreassemblyInventory
{
    public const BATCHES = 'execution_preassembly_batches';

    public const PARTS = 'execution_preassembly_parts';

    public const RESERVATIONS = 'execution_preassembly_reservations';

    public const BINDINGS = 'execution_preassembly_bindings';

    public const EVENTS = 'execution_preassembly_allocation_events';

    public function __construct(private PreassemblyRequirements $requirements) {}

    public static function isStockCode(string $code): bool
    {
        return preg_match('/^PA-U-[0-9A-HJKMNP-TV-Z]{26}$/i', $code) === 1;
    }

    public static function isBranchOrder(int $order): bool
    {
        return DB::table(self::BATCHES)->where('work_order_id', $order)->exists();
    }

    public static function normalizeScans(array $scanned): array
    {
        ksort($scanned);
        foreach ($scanned as &$codes) {
            $codes = array_map(fn ($code) => strtoupper(trim($code)), $codes);
            sort($codes);
        }

        return $scanned;
    }

    public static function canPlan(User $actor): bool
    {
        return Execution::can($actor, 'view work orders') && (Execution::can($actor, 'create work orders')
            || Execution::can($actor, 'edit work orders') || Execution::can($actor, Execution::SUPERVISE));
    }

    public function batches(User $actor)
    {
        return DB::table(self::BATCHES)->where('tenant_key', $actor->tenant_id ?? 0)
            ->whereIn('work_order_id', WorkOrder::where('tenant_id', $actor->tenant_id)->forUser($actor)->select('id'));
    }

    public function catalog(User $actor): Collection
    {
        $lines = $actor->lines()->pluck('lines.id');
        $stations = Workstation::where('is_active', true)->whereHas('line', fn ($q) => $q->where('tenant_id', $actor->tenant_id)->where('is_active', true))
            ->when(! $actor->hasAnyRole(['Admin', 'Supervisor']), fn ($q) => $q->whereIn('line_id', $lines))->get()->keyBy('id');
        $revisions = ProductRevision::selectable()->whereHas('productType', fn ($q) => $q->where('tenant_id', $actor->tenant_id)->where('is_active', true))
            ->select('id');
        $routes = DB::table('execution_route_versions as route')->whereIn('route.product_revision_id', $revisions)->where('route.version', '>', 0)
            ->whereNotExists(fn ($q) => $q->from('execution_route_versions as later')->whereColumn('later.product_revision_id', 'route.product_revision_id')
                ->whereColumn('later.version', '>', 'route.version'));
        // Publication has already applied the main route's quality policy.
        $published = $routes->get(['route.frozen'])->map(fn ($route) => RouteDesignService::applicable($route)['steps']);
        $legacy = DB::table('execution_recipes')->whereIn('product_revision_id', $revisions)->whereNotNull('quality_by')
            ->whereNotIn('product_revision_id', (clone $routes)->select('route.product_revision_id'))->pluck('rules')
            ->map(fn ($rules) => json_decode($rules, true, 512, JSON_THROW_ON_ERROR));

        return $published->concat($legacy)->flatMap(fn ($steps) => collect($steps)->flatMap(fn ($step) => $step['traveler']['stock_feeders'] ?? []))
            ->filter(fn ($feeder) => $stations->has($feeder['station']))
            ->groupBy(fn ($feeder) => hash('sha256', Execution::json([$feeder['item_code'], $feeder['revision'], (int) $feeder['station']])))
            ->map(function ($matches, $key) use ($stations) {
                $feeder = $matches->first();

                return [...$feeder, 'option' => $key, 'station_name' => $stations->get($feeder['station'])->name,
                    'requires_quality' => $matches->contains(fn ($match) => (bool) $match['requires_quality'])];
            })->values();
    }

    public function create(array $data, User $actor): object
    {
        abort_unless(self::canPlan($actor) && $actor->can('create', WorkOrder::class), 403);
        $data['request_id'] = strtolower($data['request_id']);
        $requestHash = hash('sha256', Execution::json([(int) $data['location'], (int) $data['quantity'], (int) ($data['target_order'] ?? 0),
            (int) ($data['release'] ?? 0), (int) ($data['step'] ?? 0), $data['feeder'] ?? null, $data['option'] ?? null]));
        try {
            return DB::transaction(fn () => $this->createLocked($data, $requestHash, $actor), 3);
        } catch (UniqueConstraintViolationException $exception) {
            return $this->existingRequest($data['request_id'], $requestHash, $actor) ?? throw $exception;
        }
    }

    private function existingRequest(string $request, string $hash, User $actor): ?object
    {
        $existing = $this->batches($actor)->where('request_id', $request)->first();
        Execution::require(! $existing || hash_equals($existing->request_hash, $hash), '同一下达请求的支线、交接位或数量不一致。');

        return $existing;
    }

    private function createLocked(array $data, string $requestHash, User $actor): object
    {
        $tenant = $actor->tenant_id ?? 0;
        if ($existing = $this->existingRequest($data['request_id'], $requestHash, $actor)) {
            return $existing;
        }
        $target = isset($data['target_order']) ? Execution::order($data['target_order'], $actor) : null;
        if ($target) {
            if ($existing = $this->existingRequest($data['request_id'], $requestHash, $actor)) {
                return $existing;
            }
            $slot = $this->target($target, $data['release'], $data['step'], $data['feeder']);
            $feeder = $slot['feeder'];
            Execution::require($data['quantity'] <= $slot['shortage'] - $slot['scheduled'], '新排产量超过此需求的未预留、未排产数量。');
        } else {
            $feeder = $this->catalog($actor)->firstWhere('option', $data['option'] ?? '');
            Execution::require((bool) $feeder, '请选择质量确认过的通用预装工艺。');
        }
        [$revision, $station] = $this->requirements->branch($feeder, $actor->tenant_id);
        abort_unless($actor->hasAnyRole(['Admin', 'Supervisor']) || $actor->lines()->whereKey($station->line_id)->exists(), 403);
        ProductRevision::whereKey($revision->id)->lockForUpdate()->firstOrFail();
        if ($existing = $this->existingRequest($data['request_id'], $requestHash, $actor)) {
            return $existing;
        }
        Execution::require(! $target || $revision->id === (int) $feeder['product_revision_id'], '预装件版本与工单锁定版本不一致。');
        $location = ReceivingLocation::where('tenant_id', $actor->tenant_id)->where('is_active', true)
            ->whereHas('warehouse', fn ($q) => $q->where('is_active', true))->sharedLock()->findOrFail($data['location']);
        Execution::require(! $location->is_quarantine, '预装交接库位不能使用质量隔离区库位。');
        // Deriving the order number from the request identity prevents duplicate physical jobs.
        $code = 'PA-B-'.strtoupper(substr(hash('sha256', $tenant.':'.$data['request_id']), 0, 32));
        $order = app(WorkOrderService::class)->createWorkOrder([
            'order_no' => $code, 'line_id' => $station->line_id, 'product_type_id' => $revision->product_type_id,
            'product_revision_id' => $revision->id, 'planned_qty' => $data['quantity'],
            'description' => $target ? '通用预装 · 需求来源 '.$target->order_no : '通用预装 · 备库',
        ]);
        $transition = WorkOrderService::applyTransition($order, 'accept');
        $order->refresh();
        Execution::require($transition['ok'] && (bool) $order->execution_release_id, '预装工单下达失败，请检查工艺及版本。');
        $id = DB::table(self::BATCHES)->insertGetId([
            'tenant_key' => $tenant, 'request_id' => $data['request_id'], 'request_hash' => $requestHash, 'code' => $code, 'work_order_id' => $order->id,
            'release_id' => $order->execution_release_id, 'product_revision_id' => $revision->id, 'workstation_id' => $station->id,
            'location_id' => $location->id, 'planned_qty' => $data['quantity'], 'requires_quality' => (bool) $feeder['requires_quality'],
            'requested_release_id' => $target ? $data['release'] : null, 'requested_step' => $target ? $data['step'] : null,
            'requested_feeder' => $target ? $data['feeder'] : null,
            'created_by' => $actor->id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return DB::table(self::BATCHES)->where('id', $id)->firstOrFail();
    }

    public function receive(int $batchId, string $serial, User $actor): void
    {
        Execution::authorize($actor, Execution::OPERATE);
        DB::transaction(function () use ($batchId, $serial, $actor) {
            $batch = $this->batches($actor)->where('id', $batchId)->firstOrFail();
            $unit = Execution::unit($serial, $actor);
            $batch = $this->batches($actor)->where('id', $batch->id)->lockForUpdate()->firstOrFail();
            $card = Execution::card($unit);
            $plan = Execution::plan($card->release_id);
            $first = $plan['steps'][0];
            $last = collect($plan['steps'])->last();
            $origin = isset($first['stations']) ? app(StationAssignments::class)->actual($card, $first) : (int) $first['station'];
            $handoff = isset($last['stations']) ? app(StationAssignments::class)->actual($card, $last) : (int) $last['station'];
            Execution::require((int) $card->release_id === (int) $batch->release_id && (int) $card->work_order_id === (int) $batch->work_order_id,
                '过程码不属于这个预装批次的下达版本。');
            Execution::require($origin === (int) $batch->workstation_id && $handoff !== null, '本件未完成指定预装支线的工位作业。');
            Execution::qualify($actor, $handoff, $last['critical'], $last['capability_id'] ?? null);
            // Final assembly checks open shortages first, including on a repeated handoff.
            app(UnitProductionService::class)->verifyFinalAssembly($unit, $plan);
            if (DB::table(self::PARTS)->where('source_card_id', $card->id)->exists()) {
                return;
            }
            Execution::require($batch->status === 'open' && $this->sourceIsGood($card, $unit) && Execution::pendingSteps($card, $plan) === [],
                '预装件须在支线工单完成受控生产且无冻结后才能交接。');
            Execution::require(ReceivingLocation::whereKey($batch->location_id)->where('tenant_id', $actor->tenant_id)
                ->where('is_active', true)->where('is_quarantine', false)
                ->whereHas('warehouse', fn ($q) => $q->where('is_active', true))->sharedLock()->exists(), '交接位已停用或为隔离库位。');
            $code = 'PA-U-'.(string) Str::ulid();
            DB::table(self::PARTS)->insert(['preassembly_batch_id' => $batch->id, 'source_card_id' => $card->id,
                'code' => $code, 'recorded_by' => $actor->id, 'recorded_at' => now()]);
            Execution::event($unit, $actor, 'stock_preassembly_received', ['reference' => $code, 'batch' => $batch->code], $handoff);
            if ($this->physical($batch->id) === (int) $batch->planned_qty) {
                DB::table(self::BATCHES)->where('id', $batch->id)->update(['status' => $batch->requires_quality ? 'inspection' : 'released', 'updated_at' => now()]);
            }
        }, 3);
    }

    public function inspect(int $batchId, bool $passed, string $note, User $actor): void
    {
        Execution::authorize($actor, Execution::QUALITY);
        DB::transaction(function () use ($batchId, $passed, $note, $actor) {
            $batch = $this->batches($actor)->where('id', $batchId)->lockForUpdate()->firstOrFail();
            $status = $passed ? 'released' : 'rejected';
            if ($batch->status === $status && (int) $batch->inspected_by === $actor->id && $batch->inspection_note === $note) {
                return;
            }
            Execution::require($batch->status === 'inspection' && $this->physical($batch->id) === (int) $batch->planned_qty,
                '预装批次还未交接齐套或已经检验。');
            Execution::require(! $passed || $this->usablePieces($batch->id) === (int) $batch->planned_qty,
                '批次内仍有未完工或冻结件，请先核对支线状态。');
            Execution::require(! DB::table(self::PARTS)->where('preassembly_batch_id', $batch->id)->where('recorded_by', $actor->id)->exists(),
                '交接记录人员与检验签放人员须分别登记。');
            DB::table(self::BATCHES)->where('id', $batch->id)->update(['status' => $status, 'inspected_by' => $actor->id,
                'inspection_note' => $note, 'inspected_at' => now(), 'updated_at' => now()]);
        }, 3);
    }

    /** Reserve from stock, return a reservation, or explicitly move the unconsumed quantity between demands. */
    public function allocate(int $batchId, array $data, User $actor): void
    {
        abort_unless(self::canPlan($actor), 403);
        DB::transaction(function () use ($batchId, $data, $actor) {
            $batch = $this->batches($actor)->where('id', $batchId)->firstOrFail();
            $from = isset($data['from']) ? $this->reservations($batch->id)->where('id', $data['from'])->firstOrFail() : null;
            $targetOrder = $data['target_order'] ?? null;
            $sourceOrder = $from ? DB::table('execution_releases')->where('id', $from->release_id)->value('work_order_id') : null;
            $orderIds = collect([$sourceOrder, $targetOrder])->filter()->map(fn ($id) => (int) $id)->unique()->sort()->values();
            $orders = $orderIds->mapWithKeys(fn ($id) => [$id => Execution::order($id, $actor)]);
            $batch = $this->batches($actor)->where('id', $batch->id)->lockForUpdate()->firstOrFail();
            $from = $from ? $this->reservations($batch->id)->where('id', $from->id)->firstOrFail() : null;
            $key = $targetOrder ? ['release_id' => $data['release'], 'step_no' => $data['step'], 'feeder_key' => $data['feeder']] : null;
            $to = $key ? $this->reservations($batch->id)->where($key)->first() : null;
            $quantity = (int) $data['quantity'];
            $request = strtolower($data['request_id']);
            $event = DB::table(self::EVENTS)->where('preassembly_batch_id', $batch->id)->where('request_id', $request)->first();
            if ($event) {
                Execution::require($event->from_reservation_id === $from?->id && $event->to_reservation_id === $to?->id
                    && (int) $event->quantity === $quantity && $event->reason === $data['reason'], '同一调配单请求内容不一致。');

                return;
            }
            Execution::require(($from || $key) && (! $to || $from?->id !== $to->id), '请选择不同的调出和调入需求。');
            Execution::require($quantity <= ($from ? $from->remaining_qty : $this->available($batch)), '可调配库存不足。');
            if ($targetOrder) {
                $slot = $this->target($orders->get($targetOrder), $data['release'], $data['step'], $data['feeder']);
                $this->assertCompatible($batch, $slot['feeder']);
                Execution::require(! $from || $this->usablePieces($batch->id) >= $this->reservations($batch->id)->sum('remaining_qty'),
                    '有预留件已被冻结或失效，请先核对数量并办理预留归还。');
                Execution::require($quantity <= $slot['shortage'], '预留数量超过工单剩余未预留需求。');
                if ($to) {
                    $this->reservations($batch->id)->where('id', $to->id)->increment('remaining_qty', $quantity, ['updated_at' => now()]);
                    $toId = $to->id;
                } else {
                    $toId = DB::table(self::RESERVATIONS)->insertGetId([...$key, 'preassembly_batch_id' => $batch->id,
                        'remaining_qty' => $quantity, 'created_at' => now(), 'updated_at' => now()]);
                }
            }
            if ($from) {
                $this->reservations($batch->id)->where('id', $from->id)->decrement('remaining_qty', $quantity, ['updated_at' => now()]);
            }
            DB::table(self::EVENTS)->insert(['preassembly_batch_id' => $batch->id, 'request_id' => $request,
                'from_reservation_id' => $from?->id, 'to_reservation_id' => $toId ?? null, 'quantity' => $quantity,
                'reason' => $data['reason'], 'actor_id' => $actor->id, 'created_at' => now()]);
        }, 3);
    }

    private function assertCompatible(object $batch, array $feeder): void
    {
        Execution::require((int) $batch->product_revision_id === (int) $feeder['product_revision_id']
            && (int) $batch->workstation_id === (int) $feeder['station'], '实际预装件的编码、版本或支线与需求不符。');
        Execution::require($batch->status === 'released' && (! $feeder['requires_quality'] || $batch->inspected_by), '预装批次尚未合格放行。');
    }

    public function detach(SerialUnit $unit, int $bindingId, string $code, int $station, string $reason, User $actor): void
    {
        Execution::authorize($actor, Execution::OPERATE);
        $card = Execution::card($unit);
        $row = DB::table(self::BINDINGS.' as b')->join(self::PARTS.' as p', 'p.id', '=', 'b.preassembly_part_id')
            ->where('b.id', $bindingId)->where('b.card_id', $card->id)->firstOrFail(['b.*', 'p.code']);
        Execution::require(strtoupper(trim($code)) === $row->code, '扫描的实际预装件码与拆下记录不匹配。');
        if ($row->detached_at) {
            Execution::require((int) $row->detached_by === $actor->id && $row->detach_reason === $reason, '这件预装件已有拆下记录。');

            return;
        }
        $rework = Execution::openRework($card);
        Execution::require($rework && $rework->status === 'claimed' && (int) $rework->claimed_by === $actor->id
            && (int) $rework->target_step === (int) $row->step_no, '请由签收返工单的人员在预装原并入工序拆件。');
        app(UnitProductionService::class)->station($unit, $row->step_no, $station, $actor, true);
        DB::table(self::BINDINGS)->where('id', $row->id)->update(['rework_id' => $rework->id,
            'detached_by' => $actor->id, 'detached_at' => now(), 'detach_reason' => $reason]);
        $step = Execution::unitStep(Execution::plan($card->release_id), $row->step_no);
        $sequence = app(StationActionSequence::class);
        $record = $sequence->record($card, $step);
        $codes = $record['stock_feeders'][$row->feeder_key] ?? [];
        if (in_array($row->code, $codes, true)) {
            $remaining = array_values(array_diff($codes, [$row->code]));
            if ($remaining === []) {
                unset($record['stock_feeders'][$row->feeder_key]);
            } else {
                $record['stock_feeders'][$row->feeder_key] = $remaining;
            }
            $sequence->write($card, $step, $record);
        }
        // The unique association points to the current removal. Previous signed decisions
        // remain linked by recovery ID in the unit's disposition and reinstallation events.
        DB::table('execution_component_recoveries')->where('preassembly_binding_id', $row->id)
            ->where('decision', 'released')->whereNotNull('decided_at')->update(['preassembly_binding_id' => null]);
        app(ComponentRecoveryService::class)->recordStockRemoval($row->id, $actor);
        Execution::event($unit, $actor, 'stock_preassembly_removed', ['reference' => $row->code, 'step' => $row->step_no,
            'feeder' => $row->feeder_key, 'ticket' => $rework->id, 'reason' => $reason], $station);
    }

    public function decideRemoval(Request $request, int $bindingId, array $data, User $actor, bool $prepare): array
    {
        Execution::authorize($actor, Execution::QUALITY);

        return DB::transaction(function () use ($request, $bindingId, $data, $actor, $prepare) {
            $unit = app(ProcessInspectionService::class)->lockUnit($data['unit_id'], $actor, lockOrder: true);
            $card = Execution::card($unit);
            $binding = DB::table(self::BINDINGS.' as b')->join(self::PARTS.' as p', 'p.id', '=', 'b.preassembly_part_id')
                ->join(self::BATCHES.' as source', 'source.id', '=', 'p.preassembly_batch_id')
                ->where('source.tenant_key', $actor->tenant_id ?? 0)->where('b.card_id', $card->id)
                ->where('b.id', $bindingId)->whereNotNull('b.detached_at')->lockForUpdate()->firstOrFail(['b.*', 'p.code']);
            $row = DB::table('execution_component_recoveries')->where('preassembly_binding_id', $bindingId)->lockForUpdate()->firstOrFail();
            Execution::require($row->removed_at && $row->removed_by !== $actor->id && $binding->detached_by !== $actor->id,
                '须由拆件人以外的质量人员签核。');
            Execution::require($binding->code === strtoupper(trim($data['code'])), '扫描的预装件与拆下记录不符。');
            $work = Execution::openRework($card);
            Execution::require($work && $work->id === $binding->rework_id && $work->target_step === $binding->step_no,
                '拆件记录与当前返工单不符。');
            $subject = ['action' => 'stock-preassembly-decide', 'subject_type' => 'preassembly_binding', 'subject_id' => $bindingId,
                'serial_unit_id' => $unit->id, 'card_id' => $card->id, 'cycle' => $card->cycle];
            $payload = ['recovery_id' => $row->id, 'ticket' => $work->id, 'code' => $binding->code,
                'decision' => $data['decision'], 'reason' => $data['reason']];
            $signatures = app(UnitQualitySignature::class);
            $pending = $row->decision === null && $row->decided_at === null;
            if ($prepare) {
                Execution::require($pending, '该预装件已完成签核。');

                return $signatures->prepare($request, $actor, $subject, $payload);
            }
            $signature = $signatures->record($request, $actor, $subject, $payload, allowNew: $pending);
            if ($signature !== null) {
                if ($data['decision'] === 'quarantine') {
                    app(ComponentRecoveryService::class)->rejectStockRemoval($bindingId, $data['reason'], $actor);
                } else {
                    DB::table('execution_component_recoveries')->where('id', $row->id)->update([
                        'decision' => 'released', 'decided_by' => $actor->id, 'decided_at' => now(), 'decision_reason' => $data['reason'],
                    ]);
                }
                Execution::event($unit, $actor, 'stock_preassembly_decided', [...$payload, 'binding_id' => $bindingId,
                    'signature_id' => $signature, 'detached_at' => $binding->detached_at, 'detached_by' => $binding->detached_by,
                    'detach_reason' => $binding->detach_reason]);
            }

            return ['binding_id' => $bindingId, 'recovery_id' => $row->id, 'decision' => $data['decision'],
                'decided_at' => DB::table('execution_component_recoveries')->where('id', $row->id)->value('decided_at')];
        }, 3);
    }

    public function unitBindings(int $card): Collection
    {
        $bindings = DB::table(self::BINDINGS.' as b')->join(self::PARTS.' as p', 'p.id', '=', 'b.preassembly_part_id')
            ->where('b.card_id', $card)->orderBy('b.id')->get(['b.*', 'p.code']);
        $detached = $bindings->filter(fn ($row) => $row->detached_at)->pluck('id');
        $decisions = $detached->isEmpty() ? collect() : DB::table('execution_component_recoveries')->whereIn('preassembly_binding_id', $detached)
            ->get(['id', 'preassembly_binding_id', 'decision', 'decision_reason', 'decided_at'])->keyBy('preassembly_binding_id');

        return $bindings->map(fn ($row) => (object) [...(array) $row, 'recovery' => $decisions->get($row->id)]);
    }

    public function assertNoPendingReplacement(Collection $bindings): void
    {
        Execution::require(! $bindings->contains(fn ($row) => $row->detached_at
            && (empty($row->recovery->decided_at) || ! in_array($row->recovery->decision, ['released', 'rejected'], true))),
            '拆下的预装件须经质量本人签署判定后，才可扫码更换。');
    }

    /** Called in the locked main-line completion transaction, after all other pass checks. */
    public function bind(SerialUnit $unit, object $card, array $step, int $station, array $scanned, User $actor, bool $shiftSupport = false): array
    {
        $feeders = collect($step['traveler']['stock_feeders'] ?? [])->keyBy('key');
        app(StationAssignments::class)->at($unit, $card, $step, $actor, $station, shiftSupport: $shiftSupport);
        Execution::require(array_diff(array_keys($scanned), $feeders->keys()->all()) === [], '扫描项与本台锁定的通用预装需求不符。');
        if ($feeders->isEmpty()) {
            return [];
        }
        $codes = self::normalizeScans($scanned);
        foreach ($feeders as $key => $feeder) {
            $list = $codes[$key] ?? [];
            Execution::require(count($list) === (int) $feeder['quantity'], '请逐件扫描预装件 '.$feeder['label'].'，应扫 '.$feeder['quantity'].' 件。');
        }
        $all = array_merge(...array_values($codes));
        Execution::require(count($all) === count(array_unique($all)) && collect($all)->every(self::isStockCode(...)), '请扫描不同的通用预装唯一件码。');
        $parts = DB::table(self::PARTS.' as p')->join(self::BATCHES.' as b', 'b.id', '=', 'p.preassembly_batch_id')
            ->where('b.tenant_key', $unit->tenant_id ?? 0)->whereIn('p.code', $all)->get(['p.*'])->keyBy('code');
        Execution::require($parts->count() === count($all), '存在未登记的通用预装码。');
        $batches = DB::table(self::BATCHES)->whereIn('id', $parts->pluck('preassembly_batch_id')->unique())->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $bindings = $this->unitBindings($card->id)->where('step_no', $step['number']);
        $this->assertNoPendingReplacement($bindings);
        foreach ($codes as $key => $list) {
            $prior = $bindings->where('feeder_key', $key)->whereNull('detached_at')->pluck('code')->all();
            Execution::require(! array_diff($prior, $list), '仍在装的预装件须复扫原件码。需要换件时先扫码拆下。');
            foreach ($list as $code) {
                $piece = $parts->get($code);
                $batch = $batches->get($piece->preassembly_batch_id);
                $this->assertCompatible($batch, $feeders->get($key));
                $sourceId = DB::table('execution_cards')->where('id', $piece->source_card_id)->value('serial_unit_id');
                $sourceUnit = SerialUnit::where('tenant_id', $unit->tenant_id)->lockForUpdate()->findOrFail($sourceId);
                $source = Execution::card($sourceUnit);
                // Recheck the source unit against its own frozen BOM and shortages at installation.
                app(UnitProductionService::class)->verifyFinalAssembly($sourceUnit, Execution::plan($source->release_id));
                Execution::require($this->sourceIsGood($source, $sourceUnit) && ! MaterialLotStopService::holds($sourceUnit), '预装件来源当前未完工或已冻结。');
                if (in_array($code, $prior, true)) {
                    continue;
                }
                $removed = $bindings->firstWhere('preassembly_part_id', $piece->id);
                if ($removed && $removed->detached_at && $removed->recovery->decision === 'released') {
                    $work = Execution::openRework($card);
                    Execution::require($work && $work->id === $removed->rework_id && $removed->feeder_key === $key,
                        '已判定回收的预装件仅可在原返工单、原整机和原安装位置复用。');
                    // Restore the unique original binding without consuming or replenishing a reservation.
                    DB::table(self::BINDINGS)->where('id', $removed->id)->update([
                        'detached_at' => null, 'detached_by' => null, 'detach_reason' => null, 'rework_id' => null,
                    ]);
                    Execution::event($unit, $actor, 'stock_preassembly_reinstalled', ['binding_id' => $removed->id,
                        'recovery_id' => $removed->recovery->id, 'ticket' => $work->id, 'reference' => $code,
                        'step' => $step['number'], 'feeder' => $key], $station);

                    continue;
                }
                Execution::require(! DB::table(self::BINDINGS)->where('preassembly_part_id', $piece->id)->exists(), '预装件已绑定到设备。');
                $reservation = $this->reservations($batch->id)->where(['release_id' => $card->release_id, 'step_no' => $step['number'], 'feeder_key' => $key])->first();
                Execution::require($reservation && $reservation->remaining_qty > 0, '此预装批次没有给本工单及工序预留足量库存，请由计划人员调配。');
                DB::table(self::BINDINGS)->insert(['preassembly_part_id' => $piece->id, 'reservation_id' => $reservation->id,
                    'card_id' => $card->id, 'step_no' => $step['number'], 'feeder_key' => $key, 'bound_by' => $actor->id,
                    'workstation_id' => $station, 'bound_at' => now()]);
                $this->reservations($batch->id)->where('id', $reservation->id)->decrement('remaining_qty', 1, ['updated_at' => now()]);
                Execution::event($unit, $actor, 'stock_preassembly_bound', ['reference' => $code, 'batch' => $batch->code,
                    'step' => $step['number'], 'feeder' => $key], $station);
            }
        }

        return $codes;
    }

    public function target(WorkOrder $order, int $release, int $step, string $key): array
    {
        $matches = DB::table('execution_releases')->where('id', $release)->where('work_order_id', $order->id)->exists();
        Execution::require($matches, '工单与锁定版本不匹配。');
        $feeder = $this->requirements->slot($release, $step, $key);
        $cards = DB::table('execution_cards as c')->join('serial_units as u', 'u.id', '=', 'c.serial_unit_id')
            ->where('c.release_id', $release)->whereNull('c.completed_at')->whereNotIn('u.status', SerialUnit::TERMINAL_STATUSES)->select('c.id');
        $unissued = (int) $order->execution_release_id === $release
            ? max(0, (int) $order->planned_qty - DB::table('execution_cards')->where('work_order_id', $order->id)->count()) : 0;
        $demand = $feeder['quantity'] * ($unissued + (clone $cards)->count())
            - DB::table(self::BINDINGS)->where('step_no', $step)->where('feeder_key', $key)->whereIn('card_id', $cards)->whereNull('detached_at')->count();
        if (in_array($order->status, [WorkOrder::STATUS_DONE, WorkOrder::STATUS_CANCELLED, WorkOrder::STATUS_REJECTED], true)) {
            $demand = 0;
        }
        $reserved = (int) $this->reservations()->where('release_id', $release)->where('step_no', $step)->where('feeder_key', $key)->sum('remaining_qty');
        $scheduled = (int) DB::table(self::BATCHES.' as b')->join('work_orders as w', 'w.id', '=', 'b.work_order_id')
            ->where('b.requested_release_id', $release)->where('b.requested_step', $step)->where('b.requested_feeder', $key)
            ->whereIn('b.status', ['open', 'inspection'])->whereNotIn('w.status', [WorkOrder::STATUS_CANCELLED, WorkOrder::STATUS_REJECTED])->sum('b.planned_qty');

        return ['feeder' => $feeder, 'demand' => max(0, $demand), 'reserved' => $reserved, 'shortage' => max(0, $demand - $reserved), 'scheduled' => $scheduled];
    }

    public function physical(int $batch): int
    {
        return DB::table(self::PARTS)->where('preassembly_batch_id', $batch)->count();
    }

    public function reservations(?int $batch = null)
    {
        return DB::table(self::RESERVATIONS)->when($batch, fn ($q) => $q->where('preassembly_batch_id', $batch));
    }

    public function available(object $batch): int
    {
        return $batch->status === 'released'
            ? max(0, $this->usablePieces($batch->id) - $this->reservations($batch->id)->sum('remaining_qty'))
            : 0;
    }

    private function usablePieces(int $batch): int
    {
        return DB::table(self::PARTS.' as p')->join('execution_cards as c', 'c.id', '=', 'p.source_card_id')
            ->join('serial_units as u', 'u.id', '=', 'c.serial_unit_id')->where('p.preassembly_batch_id', $batch)
            ->whereNotNull('c.completed_at')->whereNotNull('u.produced_at')
            ->whereNotIn('u.status', [SerialUnit::STATUS_BLOCKED, ...SerialUnit::TERMINAL_STATUSES])
            ->whereNotExists(fn ($q) => $q->from('execution_unit_shortages as s')->whereColumn('s.card_id', 'c.id')
                ->where('s.status', ExecutionUnitShortage::STATUS_OPEN))
            ->whereNotExists(fn ($q) => $q->from(self::BINDINGS.' as b')->whereColumn('b.preassembly_part_id', 'p.id'))->count();
    }

    private function sourceIsGood(object $card, SerialUnit $unit): bool
    {
        return $card->completed_at && $unit->produced_at && $unit->status !== SerialUnit::STATUS_BLOCKED
            && ! in_array($unit->status, SerialUnit::TERMINAL_STATUSES, true)
            && ! ExecutionUnitShortage::where('card_id', $card->id)->where('status', ExecutionUnitShortage::STATUS_OPEN)->exists()
            && empty($unit->extra_data['hold']) && ! Execution::holds($card)->exists() && ! Execution::openRework($card);
    }
}
