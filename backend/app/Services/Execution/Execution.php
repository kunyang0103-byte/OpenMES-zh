<?php

namespace App\Services\Execution;

use App\Models\Batch;
use App\Models\BatchStep;
use App\Models\SerialUnit;
use App\Models\User;
use App\Models\WorkOrder;
use App\Services\Quality\MaterialLotStopService;
use App\Support\UnitSerialisation;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class Execution
{
    public const OPERATE = 'execution.operate';

    public const MATERIAL_SIGN = 'execution.material_sign';

    public const ENGINEER = 'execution.engineer';

    public const ROUTE_EDIT_QUALITY = 'execution.route.edit_quality';

    public const ROUTE_EDIT_EHS = 'execution.route.edit_ehs';

    public const ROUTE_EDIT_TOOLS = 'execution.route.edit_tools';

    public const ROUTE_EDIT_GRANTS = [self::ROUTE_EDIT_QUALITY, self::ROUTE_EDIT_EHS, self::ROUTE_EDIT_TOOLS];

    public const QUALITY = 'execution.quality';

    public const FINAL = 'execution.fqc';

    public const SUPERVISE = 'execution.supervise';

    public const SHIP = 'execution.ship';

    public const DEVICE = 'execution.device';

    public const GRANTS = [self::OPERATE, self::MATERIAL_SIGN, self::ENGINEER, ...self::ROUTE_EDIT_GRANTS, self::QUALITY, self::FINAL, self::SUPERVISE, self::SHIP, self::DEVICE];

    public const LABELS = [
        self::OPERATE => '逐台生产作业', self::MATERIAL_SIGN => '产线物料签收', self::ENGINEER => '工艺路线与工程审批',
        self::ROUTE_EDIT_QUALITY => '工艺步骤协同：质量维护（检验项/拍照/抽检频次/NG流向）',
        self::ROUTE_EDIT_EHS => '工艺步骤协同：安环维护（PPE/安全注意事项）',
        self::ROUTE_EDIT_TOOLS => '工艺步骤协同：班长维护（工装工具清单）',
        self::QUALITY => '巡检、返工与质量审批', self::FINAL => '成品逐台签放行',
        self::SUPERVISE => '工位人员授权', self::SHIP => '按销售单发运', self::DEVICE => '测试设备上报',
    ];

    public static function require(bool $condition, string $message): void
    {
        if (! $condition) {
            throw ValidationException::withMessages(['execution' => $message]);
        }
    }

    public static function can(User $user, string $permission): bool
    {
        return ! $user->isWorkstationAccount() && $user->checkPermissionTo($permission);
    }

    public static function authorize(User $user, string $permission): void
    {
        abort_unless(self::can($user, $permission), 403);
    }

    /**
     * Acquire a row update lock without blocking PostgreSQL foreign-key
     * FOR KEY SHARE checks from concurrent child inserts.
     */
    public static function lockForNoKeyUpdate(mixed $query): mixed
    {
        return DB::connection()->getDriverName() === 'pgsql'
            ? $query->lock('for no key update')
            : $query->lockForUpdate();
    }

    public static function order(int $id, User $actor, bool $lock = true, bool $shiftSupport = false): WorkOrder
    {
        $orders = WorkOrder::where('tenant_id', $actor->tenant_id);
        $orders = $shiftSupport ? app(ShiftSupport::class)->constrainOrders($orders, $actor) : $orders->forUser($actor);

        return $orders->when($lock, fn ($q) => self::lockForNoKeyUpdate($q))->findOrFail($id);
    }

    public static function plan(int $releaseId): array
    {
        $release = DB::table('execution_releases')->where('id', $releaseId)->firstOrFail();

        return json_decode($release->plan, true, 512, JSON_THROW_ON_ERROR);
    }

    public static function directBom(array $plan): array
    {
        return $plan['direct_bom'] ?? $plan['bom'] ?? [];
    }

    public static function issueStep(array $item): int
    {
        return (int) ($item['issue_step'] ?? $item['step']);
    }

    public static function trackingRank(?string $type): int
    {
        return match ($type) {
            'serial' => 2,
            'batch' => 1,
            default => 0,
        };
    }

    public static function trackingLabel(?string $type): string
    {
        return match ($type) {
            'serial' => '序列号',
            'batch' => '批次',
            default => '不采集',
        };
    }

    /** Only legacy releases without a snapshot inherit live material tracking. */
    public static function captureMode(array $line, ?string $liveFallback = null): string
    {
        return $line['capture_mode'] ?? $line['tracking_type'] ?? $liveFallback ?? 'none';
    }

    public static function lineTrackingType(array $line, ?string $liveFallback = null): string
    {
        return $line['tracking_type'] ?? $liveFallback ?? 'none';
    }

    public static function requiresMaterialBinding(array $item): bool
    {
        return ($item['supply_mode'] ?? 'factory_bind') === 'factory_bind';
    }

    public static function step(array $plan, int $number): array
    {
        $step = collect($plan['steps'])->firstWhere('number', $number);
        self::require((bool) $step, '该工序不在本台设备锁定的工艺路线中。');

        return $step;
    }

    public static function lookup(string $code, User $actor): ?SerialUnit
    {
        $code = app(UnitSerialisation::class)->normalize($code);
        if ($code === null || $code === '') {
            return null;
        }
        $units = SerialUnit::where('tenant_id', $actor->tenant_id);

        return (clone $units)->where('serial_no', $code)->first() ?? $units->where('psn', $code)->latest('id')->first();
    }

    public static function unit(string $code, User $actor, bool $shiftSupport = false, bool $lockOrder = true): SerialUnit
    {
        $unit = self::lookup($code, $actor);
        abort_unless($unit && $unit->tenant_id === $actor->tenant_id, 404);
        self::order((int) $unit->work_order_id, $actor, lock: $lockOrder, shiftSupport: $shiftSupport);
        if ($lockOrder && $unit->batch_id !== null) {
            self::lockForNoKeyUpdate(Batch::whereKey($unit->batch_id))->first();
        }

        return self::lockForNoKeyUpdate(SerialUnit::query())->findOrFail($unit->id);
    }

    public static function card(SerialUnit $unit, bool $lock = false): object
    {
        $card = DB::table('execution_cards')->where('serial_unit_id', $unit->id)
            ->when($lock, fn ($query) => self::lockForNoKeyUpdate($query))->first();
        self::require((bool) $card, '请先在逐台生产页面给这台设备登记上线。');

        return $card;
    }

    public static function openRework(object $card): ?object
    {
        return DB::table('execution_reworks')->where('card_id', $card->id)->whereNull('closed_at')->first();
    }

    public static function holds(object $card)
    {
        return DB::table('execution_holds')->where('batch_id', $card->batch_id)->whereNull('cleared_at')
            ->where(fn ($q) => $q->whereNull('card_id')->orWhere('card_id', $card->id));
    }

    /** The rework ticket only authorizes work under its own unit's failed inspection. */
    public static function hasUnrelatedReworkHold(Collection $holds, object $work, mixed $extraHold): bool
    {
        if (! empty($extraHold) && ($extraHold['source'] ?? null) !== 'test') {
            return true;
        }
        $linked = $work->inspection_hold_id ? $holds->firstWhere('id', $work->inspection_hold_id) : null;
        foreach ($holds as $hold) {
            if ($hold->card_id !== $work->card_id) {
                return true;
            }
            // Parallel DAG test failures on the same unit are resolved sequentially (one open rework per unit).
            if ($hold->kind === 'test') {
                continue;
            }
            if ($hold->step_no !== $work->test_step) {
                return true;
            }
            // Repeated process failures are cleared together after the final reinspection.
            if (($hold->kind === 'fqc' && ! $work->inspection_hold_id)
                || ($hold->kind === 'ipqc' && $hold->id === $work->inspection_hold_id)
                || ($hold->kind === ProcessInspectionService::HOLD_KIND && $linked?->kind === $hold->kind && $hold->id <= $linked->id)) {
                continue;
            }

            return true;
        }

        return false;
    }

    public static function assertReworkHolds(SerialUnit $unit, object $card, object $work): void
    {
        self::require(! MaterialLotStopService::holds($unit), MaterialLotStopService::MESSAGE);
        $holds = self::holds($card)->get(['id', 'card_id', 'step_no', 'kind']);
        self::require(! in_array($unit->status, SerialUnit::TERMINAL_STATUSES, true)
            && ! self::hasUnrelatedReworkHold($holds, $work, $unit->extra_data['hold'] ?? null), '仍有其他冻结，应先由质量确认。');
    }

    public static function eligible(SerialUnit $unit, object $card): void
    {
        self::require(! MaterialLotStopService::holds($unit), MaterialLotStopService::MESSAGE);
        self::require(! in_array($unit->status, [SerialUnit::STATUS_BLOCKED, ...SerialUnit::TERMINAL_STATUSES], true)
            && ! self::holds($card)->exists() && ! self::openRework($card), '该台存在冻结、未结束返工或终态记录。');
        $blocker = self::orderBlocker($unit->workOrder);
        self::require($blocker === null, $blocker ?? '');
    }

    public static function orderBlocker(WorkOrder $order): ?string
    {
        return $order->isOnChangeHold() || $order->isBlocked() || in_array($order->status, [
            WorkOrder::STATUS_CANCELLED, WorkOrder::STATUS_PAUSED, WorkOrder::STATUS_REJECTED,
        ], true) ? '工单当前暂停作业，请由生产管理恢复。' : $order->plannedStartBlocker();
    }

    public static function qualify(User $user, int $station, bool $critical, ?int $capabilityId = null, bool $shiftSupport = false): void
    {
        self::require(StationQualifications::qualifiedForStep($user, $station, $capabilityId, $critical, $shiftSupport),
            '操作人未分配至该工位所属产线或工位未启用。');
    }

    public static function nextStep(object $card, array $plan): ?array
    {
        return self::readySteps($card, $plan)[0] ?? null;
    }

    public static function hasGraph(array $plan): bool
    {
        return ($plan['graph']['version'] ?? null) === 1;
    }

    public static function pendingSteps(object $card, array $plan): array
    {
        return self::pendingAfter($plan, self::completedNumbers($card));
    }

    private static function completedNumbers(object $card): array
    {
        return DB::table('execution_passes')->where('card_id', $card->id)
            ->whereNotNull('finished_at')->whereNull('invalidated_at')->pluck('step_no')->all();
    }

    public static function pendingAfter(array $plan, array $done): array
    {
        return array_values(array_filter(self::unitSteps($plan), fn (array $step) => ! in_array($step['number'], $done)));
    }

    public static function readySteps(object $card, array $plan): array
    {
        return self::readyAfter($plan, self::completedNumbers($card));
    }

    public static function readyAfter(array $plan, array $done): array
    {
        $pending = self::pendingAfter($plan, $done);
        if (! self::hasGraph($plan)) {
            return array_slice($pending, 0, 1);
        }

        // A retained pass can sit between two invalidated operations. Propagate readiness
        // through it so it cannot mask an unfinished ancestor of an all/any join.
        $pendingMap = array_fill_keys(array_column($pending, 'id'), true);
        $upstreamReady = [];
        foreach (self::unitSteps($plan) as $step) {
            $parents = $step['depends_on'] ?? [];
            $readyParents = 0;
            foreach ($parents as $parent) {
                if (! isset($pendingMap[$parent]) && ($upstreamReady[$parent] ?? true)) {
                    $readyParents++;
                }
            }
            $upstreamReady[$step['id']] = $parents === [] || (($step['join_mode'] ?? 'all') === 'any'
                ? $readyParents >= 1 : $readyParents === count($parents));
        }

        return array_values(array_filter($pending, fn (array $step) => $upstreamReady[$step['id']] ?? false));
    }

    public static function readyStep(object $card, array $plan, int $number): ?array
    {
        return collect(self::readySteps($card, $plan))->firstWhere('number', $number);
    }

    public static function preparationStep(array $step): bool
    {
        return array_unique(array_column($step['actions'] ?? [], 'kind')) === [WorkOrderPreparation::KIND];
    }

    /** Include the operation itself. The frozen graph is in topological order. */
    public static function downstreamNumbers(array $plan, int $number): array
    {
        if (! self::hasGraph($plan)) {
            return array_values(array_filter(array_column(self::unitSteps($plan), 'number'), fn (int $n) => $n >= $number));
        }
        $selected = [];
        foreach (self::unitSteps($plan) as $step) {
            if ($step['number'] === $number || array_intersect($step['depends_on'], array_keys($selected))) {
                $selected[$step['id']] = $step['number'];
            }
        }

        return array_values($selected);
    }

    public static function predecessorNumbers(array $plan, int $number): array
    {
        if (! self::hasGraph($plan)) {
            return collect($plan['steps'])->takeUntil(fn (array $step) => $step['number'] === $number)->pluck('number')->all();
        }
        $ids = self::step($plan, $number)['depends_on'];
        $numbers = [];
        foreach (array_reverse(self::unitSteps($plan)) as $step) {
            if (in_array($step['id'], $ids, true)) {
                $numbers[] = $step['number'];
                array_push($ids, ...$step['depends_on']);
            }
        }

        return $numbers;
    }

    public static function routeEdges(array $plan): array
    {
        $edges = [];
        $numbers = array_column($plan['steps'], 'number', 'id');
        $previous = null;
        foreach ($plan['steps'] as $step) {
            $from = self::hasGraph($plan)
                ? array_values(array_intersect_key($numbers, array_flip($step['depends_on'] ?? [])))
                : ($previous === null ? [] : [$previous]);
            foreach ($from as $number) {
                $edges[] = ['from' => $number, 'to' => $step['number']];
            }
            $previous = $step['number'];
        }

        return $edges;
    }

    public static function reworkCandidateSteps(array $plan, int $target, int $retest): array
    {
        if ($target === $retest) {
            return [];
        }

        return array_values(array_diff(array_intersect(
            self::downstreamNumbers($plan, $target), self::predecessorNumbers($plan, $retest),
        ), [$target, $retest]));
    }

    public static function reworkSteps(object $rework): ?array
    {
        if (($rework->recheck_scope ?? null) !== UnitQualityService::RECHECK_SCOPE_TARGETED) {
            return null;
        }
        $steps = $rework->recheck_steps ?? null;
        if (is_string($steps)) {
            $steps = json_decode($steps, true);
        }
        if (! is_array($steps) || ! array_is_list($steps) || ! $steps || array_filter($steps, fn ($n) => ! is_int($n) || $n < 1)) {
            return null;
        }

        // The stored list follows the frozen route, which may have decreasing step numbers.
        return array_values(array_unique($steps));
    }

    public static function reworkTargetFinished(object $card, object $work): bool
    {
        return DB::table('execution_passes')->where(['card_id' => $card->id, 'step_no' => $work->target_step])
            ->whereNull('invalidated_at')->whereNotNull('finished_at')->exists();
    }

    public static function assertReworkTargetFinished(object $card, ?object $work, int $number): void
    {
        if ($work?->status === 'awaiting_retest' && $number !== (int) $work->target_step) {
            self::require(self::reworkTargetFinished($card, $work), '请先完成返工目标工序，再执行后续重检或复测工序。');
        }
    }

    public static function presentRework(?object $work): ?object
    {
        if ($work) {
            $work->recheck_scope ??= UnitQualityService::RECHECK_SCOPE_FULL;
            $work->recheck_steps = self::reworkSteps($work);
        }

        return $work;
    }

    public static function allowsRetestStep(array $plan, object $rework, int $number): bool
    {
        if ($steps = self::reworkSteps($rework)) {
            return in_array($number, $steps, true);
        }
        if (! self::hasGraph($plan)) {
            return $number >= $rework->target_step && $number <= $rework->test_step;
        }

        return $number === $rework->test_step || in_array($number, self::predecessorNumbers($plan, $rework->test_step), true);
    }

    public static function operationCycles(object $card): array
    {
        return json_decode($card->operation_cycles ?? '[]', true, 512, JSON_THROW_ON_ERROR);
    }

    public static function stepCycle(object $card, int $number): int
    {
        $cycles = self::operationCycles($card);

        return (int) ($cycles[$number] ?? $cycles['initial'] ?? $card->cycle);
    }

    public static function unitSteps(array $plan): array
    {
        if (self::hasGraph($plan)) {
            return array_values(array_filter($plan['steps'], fn (array $step) => ! self::preparationStep($step)));
        }
        $label = UnitLabelService::labelStep($plan);

        return $label === null ? $plan['steps'] : array_values(array_filter(
            $plan['steps'], fn (array $step) => $step['number'] >= $label['number'],
        ));
    }

    public static function unitStep(array $plan, int $number): array
    {
        $step = collect(self::unitSteps($plan))->firstWhere('number', $number);
        self::require((bool) $step, '该工序不属于本台锁定的逐台作业。');

        return $step;
    }

    /** One serial namespace per tenant, including standalone installations with no tenant row. */
    public static function claim(SerialUnit $unit, string $code): void
    {
        self::require(! PreassemblyInventory::isStockCode($code), '这是通用预装件码，请在主线并入工序扫描。');
        $key = ['tenant_key' => $unit->tenant_id ?? 0, 'identifier' => $code];
        DB::table('execution_identifiers')->insertOrIgnore([...$key, 'serial_unit_id' => $unit->id]);
        self::require((int) DB::table('execution_identifiers')->where($key)->value('serial_unit_id') === $unit->id, '该号码已用于另一台设备或另一件零件。');
        DB::table('execution_identifiers')->where($key)->where('serial_unit_id', $unit->id)->whereNotNull('reserved_step_no')
            ->update(['reserved_step_no' => null]);
    }

    public static function reserveFinalSerial(SerialUnit $unit, string $code, int $step): void
    {
        self::require(! PreassemblyInventory::isStockCode($code), 'A stock preassembly code cannot be reserved as a final serial number.');
        $reservation = ['tenant_key' => $unit->tenant_id ?? 0, 'identifier' => $code, 'serial_unit_id' => $unit->id, 'reserved_step_no' => $step];
        DB::table('execution_identifiers')->insertOrIgnore($reservation);
        self::require(DB::table('execution_identifiers')->where($reservation)->exists(), 'The final serial number is already reserved or assigned.');
    }

    public static function releaseSerialReservations(SerialUnit $unit, array $steps, ?string $code = null): void
    {
        DB::table('execution_identifiers')->where(['tenant_key' => $unit->tenant_id ?? 0, 'serial_unit_id' => $unit->id])
            ->whereIn('reserved_step_no', $steps)->when($code !== null, fn ($query) => $query->where('identifier', $code))->delete();
    }

    public static function event(SerialUnit $unit, User $actor, string $event, array $details, ?int $station = null, ?BatchStep $step = null): void
    {
        $unit->history()->create([
            'operator_id' => $actor->id, 'batch_step_id' => $step?->id,
            'workstation_id' => $station, 'processed_at' => now(),
            'parameters' => ['event' => $event, ...$details],
        ]);
    }

    public static function json(array $data): string
    {
        return json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }
}
