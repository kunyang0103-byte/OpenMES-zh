<?php

namespace App\Services\Execution;

use App\Models\AuditLog;
use App\Models\Batch;
use App\Models\BatchStep;
use App\Models\ExecutionBadPartCase;
use App\Models\ExecutionMaterialVoucher;
use App\Models\ExecutionUnitShortage;
use App\Models\Line;
use App\Models\LotSequence;
use App\Models\Material;
use App\Models\ProductRevision;
use App\Models\SerialUnit;
use App\Models\StockDocument;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\WorkOrderErpJob;
use App\Models\Workstation;
use App\Models\WorkstationType;
use App\Services\Lot\LotPatternFormatter;
use App\Services\Lot\LotService;
use App\Services\Material\MaterialAllocationService;
use App\Services\Traceability\SerialTraceService;
use App\Services\WorkOrder\WorkOrderService;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class WorkOrderPlanService
{
    private const NUMBER_ATTEMPTS = 100;

    private const PROJECT_REQUIRED = '该工单编码规则包含项目号变量 [project]，请先填写 ERP 项目号。';

    public function queueReleaseMaterials(WorkOrder $order, ?User $actor): void
    {
        app(MaterialVoucherService::class)->ensureReleaseVoucher($order, $actor);
    }

    public static function canPlan(User $actor): bool
    {
        return Execution::can($actor, 'create work orders') && $actor->can('create', WorkOrder::class);
    }

    public function availableLines(User $actor): EloquentBuilder
    {
        return Line::where('tenant_id', $actor->tenant_id)->where('is_active', true)
            ->when(! $actor->hasAnyRole(['Admin', 'Supervisor']), fn ($query) => $query->whereIn('id', $actor->lines()->select('lines.id')));
    }

    public function revisions(User $actor): EloquentBuilder
    {
        return ProductRevision::whereHas('productType', fn ($query) => $query
            ->where('tenant_id', $actor->tenant_id)->where('is_active', true))
            ->selectable()->whereHas('processTemplate')
            ->whereIn('id', ReleaseService::managedRevisionIds());
    }

    public function options(User $actor, Collection $lines): array
    {
        return collect($this->planningOptions($actor, $lines))->filter(fn ($row) => $row['line_ids'] !== [])
            ->map(fn ($row) => ['id' => $row['id'], 'line_ids' => $row['line_ids'],
                'label' => $row['product']['code'].' · '.$row['product']['name'].' / '.$row['revision_code']])
            ->values()->all();
    }

    /** Read-only compatibility projection. The actual release still validates under the order lock. */
    public function planningOptions(User $actor, Collection $lines): array
    {
        $revisions = $this->revisions($actor)->with('productType:id,code,name,tenant_id', 'processTemplate.steps')
            ->orderBy('product_type_id')->orderBy('revision_code')->orderBy('id')->get();
        $ids = $revisions->modelKeys();
        $routes = DB::table('execution_route_versions as rv')->whereIntegerInRaw('rv.product_revision_id', $ids)
            ->where('rv.version', '>', 0)->whereNotExists(fn ($q) => $q->from('execution_route_versions as newer')
            ->whereColumn('newer.product_revision_id', 'rv.product_revision_id')->whereColumn('newer.version', '>', 'rv.version'))
            ->get(['rv.product_revision_id', 'rv.frozen'])->keyBy('product_revision_id');
        $legacy = array_diff($ids, $routes->keys()->all());
        $boms = DB::table('execution_boms')->whereIntegerInRaw('product_revision_id', $legacy)->pluck('materials', 'product_revision_id');
        $recipes = DB::table('execution_recipes')->whereIntegerInRaw('product_revision_id', $legacy)
            ->whereNotNull('quality_by')->pluck('rules', 'product_revision_id');

        $types = WorkstationType::availableTo($actor->tenant_id)->active()->pluck('id')->flip();
        $stations = Workstation::active()->onActiveLine($actor->tenant_id)->whereIntegerInRaw('line_id', $lines->modelKeys())
            ->with('executionCapabilities:id')->orderBy('id')->get(['id', 'line_id', 'workstation_type_id']);
        $byLine = [];
        foreach ($stations as $station) {
            $byLine[$station->line_id]['fixed'][$station->id] = [$station->id];
            foreach ($station->executionCapabilities->pluck('id')->push($station->workstation_type_id)->unique() as $type) {
                if ($type && $types->has($type)) {
                    $byLine[$station->line_id]['types'][$type][] = $station->id;
                }
            }
        }

        $plans = [];
        $materials = [];
        foreach ($revisions as $revision) {
            $id = $revision->id;
            if ($route = $routes->get($id)) {
                $plan = RouteDesignService::applicable($route);
            } elseif ($boms->has($id) && $recipes->has($id)) {
                $plan = $this->legacyPlanningOption($revision, $boms[$id], $recipes[$id]);
            } else {
                continue;
            }
            foreach ([...$plan['bom'], ...($plan['direct_bom'] ?? [])] as $item) {
                if (filled($item['capture_mode'] ?? null)) {
                    $materials[$item['id']] = true;
                }
            }
            $plans[$id] = $plan;
        }
        $tracking = Material::withTrashed()->where('tenant_id', $actor->tenant_id)->whereIntegerInRaw('id', array_keys($materials))
            ->pluck('tracking_type', 'id');
        $result = [];
        foreach ($revisions as $revision) {
            $plan = $plans[$revision->id] ?? null;
            $lineIds = [];
            if ($plan && $this->validPlanningOption($revision, $plan, $tracking)) {
                foreach ($lines as $line) {
                    $order = (new WorkOrder)->forceFill(['tenant_id' => $actor->tenant_id, 'line_id' => $line->id]);
                    try {
                        RouteDesignService::assign($order, $plan['steps'], $byLine[$line->id] ?? []);
                        $lineIds[] = $line->id;
                    } catch (ValidationException) {
                        // This line lacks a required station or capability.
                    }
                }
            }
            $result[] = [
                'id' => $revision->id, 'revision_code' => $revision->revision_code,
                'product' => $revision->productType->only(['id', 'code', 'name']),
                'line_ids' => $lineIds, 'label' => $revision->productType->code.' / '.$revision->revision_code,
                'bom_status' => $plan ? 'published' : 'missing', 'bom_source' => $plan['source'] ?? null,
            ];
        }

        return $result;
    }

    private function legacyPlanningOption(ProductRevision $revision, string $materials, string $rules): array
    {
        $steps = $revision->processTemplate->steps->sortBy('step_number');
        $selected = (new WorkOrder)->selectedVariantSteps($steps->toArray());
        $policies = collect(json_decode($rules, true, flags: JSON_THROW_ON_ERROR))->keyBy('number');
        $operations = [];
        foreach ($steps as $step) {
            if ($step->variant_group !== null && $selected[$step->variant_group] != $step->step_number) {
                continue;
            }
            $rule = $policies->get($step->step_number);
            $operations[] = [
                'number' => $step->step_number, 'name' => $step->name, 'station' => $rule ? $step->workstation_id : null,
                'traveler' => $rule['traveler'] ?? [], 'actions' => [], 'timed' => $rule['timed'] ?? false, 'test' => $rule['test'] ?? false,
            ];
        }

        return ['source' => 'erp', 'legacy' => true, 'steps' => $operations, 'bom' => json_decode($materials, true, flags: JSON_THROW_ON_ERROR)];
    }

    private function validPlanningOption(ProductRevision $revision, array $plan, $tracking): bool
    {
        if ($plan['steps'] === []) {
            return false;
        }
        if ($plan['legacy'] ?? false) {
            if (! $plan['bom'] || array_diff(array_column($plan['bom'], 'step'), array_column($plan['steps'], 'number'))) {
                return false;
            }
            foreach ($plan['steps'] as $index => $step) {
                if (($step['traveler']['pack_to_stock'] ?? false)
                    && (! $index || $index !== array_key_last($plan['steps']) || $step['timed'] || $step['test'])) {
                    return false;
                }
            }
        }
        foreach ([...$plan['bom'], ...($plan['direct_bom'] ?? [])] as $row) {
            if (filled($row['capture_mode'] ?? null)
                && Execution::trackingRank($row['capture_mode']) > Execution::trackingRank($tracking->get($row['id']) ?? 'none')) {
                return false;
            }
        }
        if (! isset($plan['direct_bom']) && collect($plan['steps'])->contains(fn ($step) => ! empty($step['traveler']['stock_feeders']))) {
            try {
                app(PreassemblyRequirements::class)->split($plan['bom'], $plan['steps'], $revision);
            } catch (ValidationException) {
                return false;
            }
        }

        return true;
    }

    public function orderNoPreview(User $actor, ?ProductRevision $revision, ?string $projectNo): array
    {
        abort_unless(self::canPlan($actor), 403);

        $sequence = app(LotService::class)->findSequenceForTenant($actor->tenant_id, $revision?->productType, LotSequence::PURPOSE_WORK_ORDER);
        if (! $sequence) {
            return ['configured' => false, 'preview' => null];
        }

        $requiresProject = LotPatternFormatter::usesToken((string) $sequence->pattern, 'project');
        $missingProject = $requiresProject && LotPatternFormatter::sanitizeProjectCode($projectNo) === null;
        $result = [
            'configured' => true, 'preview' => null, 'rule_id' => $sequence->id, 'rule_name' => $sequence->name,
            'scope' => $sequence->product_type_id === null ? 'global' : 'product',
            'requires_project' => $requiresProject, 'project_error' => $missingProject ? self::PROJECT_REQUIRED : null,
        ];
        if ($missingProject) {
            return $result;
        }

        $sequence->assertResetConfiguration('order_no');
        for ($offset = 0; $offset < self::NUMBER_ATTEMPTS; $offset++) {
            $candidate = $sequence->previewNext($projectNo, $offset);
            if (! $this->referenceTaken($actor->tenant_id ?? 0, $candidate) && ! $this->numbersTaken([$candidate])) {
                $result['preview'] = $candidate;

                return $result;
            }
        }

        throw $this->numbersExhausted();
    }

    public function create(array $input, ProductRevision $revision, User $actor): array
    {
        abort_unless(self::canPlan($actor), 403);

        $projectNo = $this->normalizeProject($input['erp_project_no'] ?? null);
        $splits = collect($input['splits'] ?? [$input])
            ->map(fn ($row) => [
                'line_id' => (int) $row['line_id'], 'quantity' => (int) $row['quantity'],
                'erp_job_nos' => $this->normalizeErpJobNos($row['erp_job_nos'] ?? null),
            ])
            ->sortBy('line_id')->values();
        $reference = trim(filled($input['order_no'] ?? null) ? $input['order_no'] : ($input['plan_ref'] ?? ''));
        if (array_key_exists('auto_generate_order_no', $input) && ! $input['auto_generate_order_no'] && $reference === '') {
            throw ValidationException::withMessages(['order_no' => '请填写工单号或开启自动编号。']);
        }
        if ($reference === '' || ($input['auto_generate_order_no'] ?? false)) {
            $reference = null;
        }
        $requestKey = $reference === null && filled($input['request_key'] ?? null) ? trim($input['request_key']) : null;
        $salesId = isset($input['sales_line_id']) ? (int) $input['sales_line_id'] : null;
        $legacySalesOrder = $input['sales_order'] ?? null;
        // Preserve existing plan fingerprints when no ERP binding was supplied.
        $payload = [$revision->id, $salesId, $legacySalesOrder, $splits->map(fn ($row) => [
            'line_id' => $row['line_id'], 'quantity' => $row['quantity'],
        ])->all()];
        $jobs = $splits->pluck('erp_job_nos');
        if ($projectNo !== null || $jobs->flatten()->isNotEmpty()) {
            $payload[] = [$projectNo, $jobs->all()];
        }
        // A keyed retry compares the original request even if scheduling has since moved the order.
        if ($requestKey !== null && isset($input['planned_start_at'])) {
            $payload[] = ['planned_start_at' => Carbon::parse($input['planned_start_at'])->getTimestamp()];
        }
        $fingerprint = hash('sha256', Execution::json($payload));

        return DB::transaction(function () use ($actor, $splits, $reference, $revision, $salesId, $legacySalesOrder, $requestKey, $fingerprint, $projectNo, $jobs) {
            $lineIds = $this->availableLines($actor)->whereIn('id', $splits->pluck('line_id'))->pluck('id');
            Execution::require($lineIds->count() === $splits->count(), '请选择不同的、已启用且有权限的生产线。');

            [$group, $numbers] = $this->reserveGroup($actor, $revision, $splits->count(), $reference, $requestKey, $projectNo, $fingerprint);
            if ($numbers === []) {
                if (! hash_equals($group->fingerprint, $fingerprint)) {
                    throw ValidationException::withMessages(['execution' => $requestKey === null
                        ? '计划编号已用于另一份工单计划。' : '本次请求的内容与已下达的工单计划不一致。'])->status(409);
                }
                $order = WorkOrder::where('tenant_id', $actor->tenant_id)->where('execution_order_group_id', $group->id)
                    ->forUser($actor)->orderBy('id')->firstOrFail();

                return ['order' => $order, 'warning' => $group->warning, 'replayed_by_key' => $requestKey !== null];
            }

            $allJobs = $jobs->flatten()->all();
            Execution::require(count($allJobs) === count(array_unique($allJobs)), '同一 ERP 任务号不可绑定到多个拆分工单。');
            $this->assertUniqueErpJobs($allJobs, $actor->tenant_id ?? 0);

            $sales = null;
            $warning = null;
            if ($salesId || $legacySalesOrder) {
                $matches = DB::table('execution_sales_lines')->where('tenant_key', $actor->tenant_id ?? 0)
                    ->where('active', true)->where('product_type_id', $revision->product_type_id)
                    ->where('revision', $revision->revision_code)->when($salesId, fn ($query) => $query->where('id', $salesId))
                    ->when($legacySalesOrder, fn ($query) => $query->where('order_no', $legacySalesOrder))->orderBy('id')->limit(2)->lockForUpdate()->get();
                Execution::require($matches->count() <= 1 && (! $salesId || $matches->isNotEmpty()), '请选择与产品和版本匹配的有效销售行。');
                $sales = $matches->first();
            }
            if ($sales) {
                $remaining = $this->salesRemaining($sales);
                $requested = $splits->sum('quantity');
                if ($requested > $remaining) {
                    $warning = "销售行 {$sales->order_no}/{$sales->line_no} 计划余量 {$remaining} 台，本次下达 {$requested} 台，超出 ".($requested - $remaining).' 台。工单已下达。';
                    DB::table('execution_order_groups')->where('id', $group->id)->update(['warning' => $warning]);
                }
            }

            $firstOrder = null;
            foreach ($splits as $index => $split) {
                try {
                    $order = app(WorkOrderService::class)->createWorkOrder(['order_no' => $numbers[$index],
                        'customer_order_no' => $sales?->order_no ?? $legacySalesOrder, 'product_type_id' => $revision->product_type_id,
                        'product_revision_id' => $revision->id, 'line_id' => $split['line_id'], 'planned_qty' => $split['quantity']]);
                } catch (UniqueConstraintViolationException) {
                    throw ValidationException::withMessages(['order_no' => '工单号已存在。']);
                }
                $order->forceFill(['execution_order_group_id' => $group->id, 'execution_sales_line_id' => $sales?->id,
                    'erp_project_no' => $projectNo])->save();
                $this->storeJobs($order, $split['erp_job_nos']);
                $result = WorkOrderService::applyTransition($order, 'accept');
                Execution::require($result['ok'] && $order->refresh()->execution_release_id, '接单失败，请检查版本及权限。');
                $firstOrder ??= $order;
            }

            return ['order' => $firstOrder, 'warning' => $warning, 'replayed_by_key' => false];
        });
    }

    /** Reserve the group and all line numbers in the caller's transaction. An empty list denotes a replay. */
    private function reserveGroup(
        User $actor,
        ProductRevision $revision,
        int $count,
        ?string $reference,
        ?string $requestKey,
        ?string $projectNo,
        string $fingerprint,
    ): array {
        $tenantKey = $actor->tenant_id ?? 0;
        $groups = DB::table('execution_order_groups')->where('tenant_key', $tenantKey);
        if ($requestKey !== null) {
            // The same key may arrive concurrently against different product rules, before a group exists.
            if (DB::getDriverName() === 'pgsql') {
                DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ["work-order-request:$tenantKey:$requestKey"]);
            }
            $existing = (clone $groups)->where('request_key', $requestKey)->lockForUpdate()->first();
            if ($existing) {
                return [$existing, []];
            }
        }

        $sequence = null;
        if ($reference === null) {
            $sequence = app(LotService::class)->findSequenceForTenant($actor->tenant_id, $revision->productType, LotSequence::PURPOSE_WORK_ORDER, lock: true);
            if (! $sequence) {
                throw ValidationException::withMessages(['order_no' => '未配置生产工单发号规则，请手工填写工单号或前往「系统设置 → 发号规则」配置。']);
            }
            if (LotPatternFormatter::usesToken((string) $sequence->pattern, 'project') && LotPatternFormatter::sanitizeProjectCode($projectNo) === null) {
                throw ValidationException::withMessages(['erp_project_no' => self::PROJECT_REQUIRED]);
            }
        }

        $sequence?->assertResetConfiguration('order_no');
        for ($attempt = 0; $attempt < self::NUMBER_ATTEMPTS; $attempt++) {
            $candidate = $sequence ? $sequence->generateNext($projectNo) : $reference;
            $numbers = $this->orderNumbers($candidate, $count);
            $reserved = $count === 1 ? $numbers : [$candidate, ...$numbers];
            // Actual order numbers are global. A manual single order can claim a split's child number.
            if (DB::getDriverName() === 'pgsql') {
                // Avoid holding up to 100 x 101 locks while skipping existing split groups.
                if ($sequence && $count > 1 && ($this->referenceTaken($tenantKey, $candidate) || $this->numbersTaken($reserved))) {
                    continue;
                }
                foreach ($reserved as $number) {
                    DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ['work-order-number:'.$number]);
                }
            }
            if ($sequence && $this->numbersTaken($reserved)) {
                continue;
            }

            $inserted = DB::table('execution_order_groups')->insertOrIgnore([
                'tenant_key' => $tenantKey, 'reference' => $candidate, 'request_key' => $requestKey,
                'fingerprint' => $fingerprint, 'created_by' => $actor->id, 'created_at' => now(),
            ]);
            if (! $inserted && $sequence) {
                continue;
            }
            if ($inserted && ! $sequence) {
                Execution::require(! $this->numbersTaken($numbers), '工单号已存在。');
            }
            $group = $groups->where('reference', $candidate)->lockForUpdate()->firstOrFail();

            return [$group, $inserted ? $numbers : []];
        }

        throw $this->numbersExhausted();
    }

    private function orderNumbers(string $reference, int $count): array
    {
        $width = max(2, strlen((string) $count));
        Execution::require(mb_strlen($reference) + ($count > 1 ? $width + 1 : 0) <= 100, '计划编号加分线序号后最多 100 个字符。');

        return $count === 1 ? [$reference] : array_map(
            fn ($index) => $reference.'-'.str_pad((string) $index, $width, '0', STR_PAD_LEFT),
            range(1, $count),
        );
    }

    private function referenceTaken(int $tenantKey, string $reference): bool
    {
        return DB::table('execution_order_groups')->where('tenant_key', $tenantKey)->where('reference', $reference)->exists();
    }

    private function numbersTaken(array $numbers): bool
    {
        return WorkOrder::withTrashed()->withoutGlobalScopes()->whereIn('order_no', $numbers)->exists();
    }

    private function numbersExhausted(): ValidationException
    {
        return ValidationException::withMessages(['order_no' => '连续 100 个候选工单号已被占用，请调整发号规则或手工填写工单号。']);
    }

    private function normalizeProject(?string $projectNo): ?string
    {
        $value = trim((string) $projectNo);

        return $value === '' ? null : $value;
    }

    private function normalizeErpJobNos(?array $jobs): array
    {
        return array_values(array_unique(array_filter(array_map('trim', $jobs ?? []), fn ($job) => $job !== '')));
    }

    public function assertUniqueErpJobs(array $jobNos, int $tenantKey, ?int $ignoreOrderId = null): void
    {
        if ($jobNos === []) {
            return;
        }
        // A row lock alone cannot protect an as-yet unbound job. SQLite serializes writes.
        if (DB::getDriverName() === 'pgsql') {
            DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ['work-order-erp-jobs:'.$tenantKey]);
        }
        $conflict = WorkOrderErpJob::where('work_order_erp_jobs.tenant_key', $tenantKey)->whereIn('erp_job_no', $jobNos)
            ->when($ignoreOrderId, fn ($q) => $q->where('work_order_id', '!=', $ignoreOrderId))
            ->join('work_orders as wo', 'wo.id', '=', 'work_order_erp_jobs.work_order_id')
            ->where('wo.tenant_id', $tenantKey ?: null)->whereNull('wo.deleted_at')->where('wo.status', '!=', WorkOrder::STATUS_CANCELLED)
            ->first(['erp_job_no', 'wo.order_no']);
        if ($conflict) {
            Execution::require(false, "ERP 任务号 {$conflict->erp_job_no} 已被工单 {$conflict->order_no} 绑定。");
        }
    }

    private function storeJobs(WorkOrder $order, array $jobs): void
    {
        if ($jobs === []) {
            return;
        }
        $now = now();
        WorkOrderErpJob::insert(array_map(fn ($job, $index) => [
            'tenant_id' => $order->tenant_id, 'tenant_key' => $order->tenant_id ?? 0,
            'work_order_id' => $order->id, 'erp_job_no' => $job, 'sort_order' => $index,
            'created_at' => $now, 'updated_at' => $now,
        ], $jobs, array_keys($jobs)));
    }

    public function updateErpBinding(WorkOrder $order, ?string $projectNo, array $jobNos, User $actor): WorkOrder
    {
        Execution::authorize($actor, 'edit work orders');

        return DB::transaction(function () use ($order, $projectNo, $jobNos, $actor) {
            $order = Execution::order($order->id, $actor);
            Execution::require($order->status !== WorkOrder::STATUS_CANCELLED, '已取消的工单不可修改 ERP 绑定。');
            $jobs = $this->normalizeErpJobNos($jobNos);
            $this->assertUniqueErpJobs($jobs, $actor->tenant_id ?? 0, $order->id);
            $before = ['erp_project_no' => $order->erp_project_no, 'erp_job_nos' => $order->erpJobs()->pluck('erp_job_no')->all()];
            $order->update(['erp_project_no' => $this->normalizeProject($projectNo)]);
            $order->erpJobs()->delete();
            $this->storeJobs($order, $jobs);
            AuditLog::create([
                'tenant_id' => $actor->tenant_id, 'user_id' => $actor->id, 'entity_type' => WorkOrder::class,
                'entity_id' => $order->id, 'action' => 'work_order.erp_binding_updated', 'before_state' => $before,
                'after_state' => ['erp_project_no' => $order->erp_project_no, 'erp_job_nos' => $jobs],
            ]);

            return $order->load('erpJobs');
        });
    }

    public function salesRemaining(object $sales): int
    {
        return $this->remainingBySalesLine(collect([$sales]))[$sales->id];
    }

    public function remainingBySalesLine(\Illuminate\Support\Collection $sales): array
    {
        $ids = $sales->pluck('id');
        $allocated = WorkOrder::whereIntegerInRaw('execution_sales_line_id', $ids)
            ->whereNotIn('status', [WorkOrder::STATUS_CANCELLED, WorkOrder::STATUS_REJECTED]);
        $planned = (clone $allocated)->groupBy('execution_sales_line_id')
            ->selectRaw('execution_sales_line_id, sum(planned_qty) as planned')->pluck('planned', 'execution_sales_line_id');
        $reserved = DB::table('execution_dispatch_units as d')->whereIntegerInRaw('d.sales_line_id', $ids)
            ->leftJoin('execution_cards as c', 'c.id', '=', 'd.card_id')
            ->leftJoinSub($allocated->select('id', 'execution_sales_line_id'), 'o', fn ($join) => $join
                ->on('o.id', '=', 'c.work_order_id')->on('o.execution_sales_line_id', '=', 'd.sales_line_id'))
            ->whereNull('o.id')->groupBy('d.sales_line_id')
            ->selectRaw('d.sales_line_id, count(*) as reserved')->pluck('reserved', 'sales_line_id');

        return $sales->mapWithKeys(fn ($row) => [
            $row->id => max(0, (int) $row->quantity - (int) $planned->get($row->id, 0) - (int) $reserved->get($row->id, 0)),
        ])->all();
    }

    public function adjust(WorkOrder $order, array $input, User $actor): void
    {
        abort_unless(self::canPlan($actor), 403);
        DB::transaction(function () use ($order, $input, $actor) {
            $order = Execution::order($order->id, $actor);
            $this->applyTargetReductionLocked($order, $input, $actor);
        });
    }

    /** Called with the order locked. Partially launched orders retain their material demand. */
    public function assertCancellable(WorkOrder $order, int $launched, bool $allowIssuedReturn = false): void
    {
        Execution::require(! ExecutionUnitShortage::where('tenant_id', $order->tenant_id)
            ->where('work_order_id', $order->id)
            ->whereIn('status', [ExecutionUnitShortage::STATUS_PENDING, ExecutionUnitShortage::STATUS_OPEN])->exists(),
            '工单还有未关闭的欠料单，请先处理后再取消。');
        if ($launched > 0 || $allowIssuedReturn) {
            return;
        }

        $received = DB::table('execution_transfers as t')
            ->join('stock_documents as d', 'd.id', '=', 't.stock_document_id')
            ->where('t.work_order_id', $order->id)->where('d.status', StockDocument::STATUS_POSTED)
            ->whereNotNull('t.signed_at')
            ->whereRaw('coalesce(t.received_qty, t.quantity) + t.supplemented_qty > t.returned_qty')->exists();
        $stock = DB::table('lineside_movements')->where('tenant_id', $order->tenant_id)->where('work_order_id', $order->id)
            ->select('balance_id')->groupBy('balance_id')->havingRaw('sum(quantity_delta) > 0')->limit(1)->first() !== null;
        Execution::require(! $received && ! $stock, '工单仍有已发至线边的库存，请先退料再取消。');
    }

    /**
     * The caller authorizes the operation and locks the work order in its transaction.
     *
     * @throws ValidationException
     */
    public function applyTargetReductionLocked(
        WorkOrder $order,
        array $input,
        User $actor,
        bool $allowChangeHold = false,
        bool $returnCancelledAllocations = false,
        ?int $changeRequestId = null,
    ): void {
        $cancel = (bool) ($input['cancel_remaining'] ?? false);
        $key = ['work_order_id' => $order->id, 'request_key' => $input['request_key']];
        $existing = DB::table('execution_plan_adjustments')->where($key)->first();
        if ($existing) {
            Execution::require((bool) $existing->cancel_remaining === $cancel && $existing->reason === $input['reason']
                && ($cancel || (int) $existing->new_target === (int) $input['new_target']), '请求编号已用于另一项计划变更。');

            return;
        }

        Execution::require(
            $order->execution_release_id
                && ($allowChangeHold || ! $order->isOnChangeHold())
                && ! in_array($order->status, WorkOrder::TERMINAL_STATUSES, true),
            '工单当前无法减量。',
        );
        $launched = $this->launchedSlots($order);
        $priorTarget = (int) $order->planned_qty;
        $target = $cancel ? $launched : (int) $input['new_target'];
        Execution::require($target >= $launched, "该工单已有 {$launched} 台上线，减量只能取消未上线范围。已上线设备继续逐台作业或处置。");
        Execution::require($target < $priorTarget, '新计划台数须少于当前计划。');

        if ($cancel || $target === 0) {
            $this->assertCancellable($order, $launched, allowIssuedReturn: $changeRequestId !== null);
        }

        $remaining = $priorTarget - $target;
        foreach ($order->batches()->whereNotIn('status', [Batch::STATUS_DONE, Batch::STATUS_CANCELLED])->orderByDesc('id')->lockForUpdate()->get() as $batch) {
            $issued = DB::table('execution_cards')->where('batch_id', $batch->id)->count();
            $cut = min($remaining, max(0, (int) $batch->target_qty - $issued));
            if ($cut === 0) {
                continue;
            }
            $batchTarget = (int) $batch->target_qty - $cut;
            $nextBatchStatus = match (true) {
                $batchTarget === 0 => Batch::STATUS_CANCELLED,
                $batchTarget === $issued && $this->settledBatchCards($batch) >= $batchTarget => Batch::STATUS_DONE,
                default => $batch->status,
            };
            $batch->update(['target_qty' => $batchTarget, 'status' => $nextBatchStatus]);
            if ($nextBatchStatus === Batch::STATUS_DONE) {
                $this->completeRemainingSteps($batch);
            }
            if ($returnCancelledAllocations && $nextBatchStatus === Batch::STATUS_CANCELLED) {
                app(MaterialAllocationService::class)->returnForBatch($batch);
            }
            $remaining -= $cut;
        }
        DB::table('execution_plan_adjustments')->insert([...$key, 'prior_target' => $priorTarget,
            'new_target' => $target, 'launched_slots' => $launched, 'cancel_remaining' => $cancel, 'reason' => $input['reason'],
            'changed_by' => $actor->id, 'created_at' => now()]);

        $nextStatus = match (true) {
            $target === 0 => WorkOrder::STATUS_CANCELLED,
            self::completedCards($order)->count() >= $target && ! self::completedCardsHaveOpenShortages($order) => WorkOrder::STATUS_DONE,
            default => $order->status,
        };
        if (in_array($nextStatus, [WorkOrder::STATUS_CANCELLED, WorkOrder::STATUS_DONE], true)) {
            WorkOrderService::closeOpenStopsLocked(
                $order,
                $nextStatus,
                $actor,
                $changeRequestId,
                $target === 0 ? '工单已取消' : '工单减量完工',
            );
        }

        $order->applyExecutionPlanTarget($target, $nextStatus);
        if ($nextStatus === WorkOrder::STATUS_CANCELLED) {
            $order->update(['status_before_block' => null]);
        } elseif ($nextStatus === WorkOrder::STATUS_DONE && $order->completed_at === null) {
            $order->update(['completed_at' => now()]);
        }
        if ($target === 0) {
            app(MaterialVoucherService::class)->cancelUnissuedReleaseVouchers($order, $input['reason']);
        } else {
            app(MaterialVoucherService::class)->adjustUnissuedReleaseVouchers($order, $target, $input['reason']);
        }
    }

    public function recordScrap(WorkOrder $order, SerialUnit $unit, array $input, User $actor): void
    {
        Execution::authorize($actor, Execution::QUALITY);
        Execution::require($unit->work_order_id === $order->id, '整机与所选工单不匹配。');
        $data = ['approval_reference' => $input['approval_reference'], 'approved_by_name' => $input['approved_by_name'],
            'approved_on' => $input['approved_on'], 'reason' => $input['reason']];

        DB::transaction(function () use ($order, $unit, $data, $actor) {
            $order = Execution::order($order->id, $actor);
            $unit = SerialUnit::where('tenant_id', $actor->tenant_id)->where('work_order_id', $order->id)->lockForUpdate()->findOrFail($unit->id);
            $card = Execution::card($unit);
            $existing = DB::table('execution_scrap_decisions')->where('original_card_id', $card->id)->first();
            if ($existing) {
                Execution::require(array_intersect_key((array) $existing, $data) == $data, '该整机已登记另一份批准依据。');

                return;
            }
            Execution::require($data['approved_on'] >= Carbon::parse($card->created_at)->toDateString(), '报废批准日期早于该台上线日期。');
            $activeReceipt = DB::table('execution_stock_units as s')->join('stock_documents as d', 'd.id', '=', 's.stock_document_id')
                ->where('s.card_id', $card->id)->where('d.status', '!=', StockDocument::STATUS_CANCELLED)->exists();
            Execution::require(! $unit->packed_at && $unit->status !== SerialUnit::STATUS_SHIPPED
                && ! $activeReceipt && ! SemiFinishedStockService::stored($card->id)
                && ! DB::table('execution_dispatch_units')->where('card_id', $card->id)->exists(), '整机已有包装、入库或发运记录，须先按企业流程完成撤回。');
            DB::table('execution_scrap_decisions')->insert(['original_card_id' => $card->id, ...$data,
                'recorded_by' => $actor->id, 'created_at' => now()]);
            // Interrupting the card also checks out all open StepCrew members.
            app(ProductionTimeService::class)->interrupt($unit, $card, $actor);
            app(StationAssignments::class)->interrupt($card);
            DB::table('execution_identifiers')->where('tenant_key', $unit->tenant_id ?? 0)->where('serial_unit_id', $unit->id)
                ->whereNotNull('reserved_step_no')->delete();
            DB::table('execution_reworks')->where('card_id', $card->id)->whereNull('closed_at')
                ->update(['status' => 'cancelled', 'closed_at' => now(), 'updated_at' => now()]);
            ExecutionUnitShortage::where('tenant_id', $order->tenant_id)->where('card_id', $card->id)
                ->whereIn('status', [ExecutionUnitShortage::STATUS_PENDING, ExecutionUnitShortage::STATUS_OPEN])->update([
                    'status' => ExecutionUnitShortage::STATUS_CANCELLED, 'cancelled_by' => $actor->id,
                    'cancelled_at' => now(), 'cancel_reason' => '整机已报废',
                ]);
            $cases = ExecutionBadPartCase::where('tenant_id', $actor->tenant_id)->where('work_order_id', $order->id)
                ->where('serial_unit_id', $unit->id)->whereNotIn('status', [ExecutionBadPartCase::CLOSED, ExecutionBadPartCase::CANCELLED])
                // A disposition already spent the original lot quota, including reinspection receipts.
                ->whereNull('quarantine_disposition')
                ->orderBy('id')->lockForUpdate()->get();
            foreach ($cases as $case) {
                $reason = '整机报废：'.$data['reason'];
                $voucher = $case->emergencyVoucher()->where('tenant_id', $actor->tenant_id)->where('work_order_id', $order->id)
                    ->where('bad_part_case_id', $case->id)->whereNotIn('status', [ExecutionMaterialVoucher::CANCELLED, ExecutionMaterialVoucher::CLOSED])
                    ->lockForUpdate()->first();
                if ($case->quarantine_scanned_at && ! $case->removed_component_id) {
                    // The normal cancellation path reverses the exact line-side debit. Outstanding
                    // replacements must stay quarantined until the warehouse settles them.
                    if (in_array($case->status, [ExecutionBadPartCase::QUARANTINED, ExecutionBadPartCase::REISSUE_REQUESTED], true)
                        && (! $voucher || ! app(MaterialVoucherService::class)->hasNetIssuedMaterial($voucher))) {
                        app(BadPartWorkflowService::class)->cancel($case, $reason, $actor);
                    }

                    continue;
                }
                // Already issued stock must remain available to warehouse reconciliation.
                if ($voucher && ! app(MaterialVoucherService::class)->hasIssuedMaterial($voucher)) {
                    $voucher->update(['status' => ExecutionMaterialVoucher::CANCELLED, 'cancelled_reason' => $reason]);
                }
                $case->update(['status' => ExecutionBadPartCase::CANCELLED, 'closed_by' => $actor->id, 'closed_at' => now()]);
                Execution::event($unit, $actor, 'bad_part_cancelled', ['case_id' => $case->id, 'reason' => $reason]);
            }
            app(SerialTraceService::class)->scrapUnit($unit, $actor, $data['reason']);
            Execution::event($unit, $actor, 'enterprise_scrap_decision_recorded', ['reference' => $data['approval_reference']]);

            $batch = $unit->batch;
            $produced = self::completedCards($order)->count();
            $batch->update(['produced_qty' => self::completedCards($order)->where('c.batch_id', $batch->id)->count(),
                'status' => $this->settledBatchCards($batch) >= $batch->target_qty ? Batch::STATUS_DONE : $batch->status]);
            if ($batch->status === Batch::STATUS_DONE) {
                $this->completeRemainingSteps($batch);
            }
            $order->update(['produced_qty' => $produced, 'status' => $order->status === WorkOrder::STATUS_DONE && $produced < $order->planned_qty
                ? WorkOrder::STATUS_IN_PROGRESS : $order->status]);
        });
    }

    private function completeRemainingSteps(Batch $batch): void
    {
        $batch->steps()->whereNotIn('status', [BatchStep::STATUS_DONE, BatchStep::STATUS_SKIPPED])
            ->update(['status' => BatchStep::STATUS_DONE, 'completed_at' => now()]);
    }

    public function requestReplacement(WorkOrder $order, SerialUnit $unit, User $actor): void
    {
        abort_unless(self::canPlan($actor), 403);
        DB::transaction(function () use ($order, $unit, $actor) {
            $order = Execution::order($order->id, $actor);
            Execution::require($unit->work_order_id === $order->id && $unit->fresh()->status === SerialUnit::STATUS_SCRAPPED, '仅可对本工单已报废整机补投。');
            $decision = DB::table('execution_scrap_decisions')->where('original_card_id', Execution::card($unit)->id)->first();
            Execution::require($decision !== null, '请先关联已生效的企业报废批准凭据。');
            if ($decision->replacement_requested_at) {
                return;
            }
            Execution::require(! in_array($order->status, WorkOrder::TERMINAL_STATUSES, true), '工单已结束，不能补投。');
            DB::table('execution_scrap_decisions')->where('id', $decision->id)->update(['replacement_requested_by' => $actor->id,
                'replacement_requested_at' => now()]);
            Execution::event($unit, $actor, 'replacement_authorized', ['reference' => $decision->approval_reference]);
        });
    }

    public function decisions(WorkOrder $order): Builder
    {
        return DB::table('execution_scrap_decisions as d')->join('execution_cards as c', 'c.id', '=', 'd.original_card_id')
            ->where('c.work_order_id', $order->id);
    }

    public function launchedSlots(WorkOrder $order): int
    {
        return DB::table('execution_cards')->where('work_order_id', $order->id)->count()
            - $this->decisions($order)->whereNotNull('d.replacement_card_id')->count();
    }

    public function launchCapacity(WorkOrder $order): int
    {
        return max(0, (int) $order->planned_qty - $this->launchedSlots($order))
            + $this->decisions($order)->whereNotNull('d.replacement_requested_at')->whereNull('d.replacement_card_id')->count();
    }

    public function linkReplacement(WorkOrder $order, SerialUnit $unit, int $cardId, User $actor): void
    {
        $decision = $this->decisions($order)->whereNotNull('d.replacement_requested_at')->whereNull('d.replacement_card_id')
            ->orderBy('d.id')->first(['d.id', 'd.approval_reference', 'c.serial_unit_id']);
        if ($decision) {
            DB::table('execution_scrap_decisions')->where('id', $decision->id)->update(['replacement_card_id' => $cardId]);
            Execution::event($unit, $actor, 'replacement_launched', ['original_unit_id' => $decision->serial_unit_id,
                'reference' => $decision->approval_reference]);
        }
    }

    public static function completedCards(?WorkOrder $order = null): Builder
    {
        return DB::table('execution_cards as c')->join('serial_units as u', 'u.id', '=', 'c.serial_unit_id')
            ->when($order, fn (Builder $query) => $query->where('c.work_order_id', $order->id))
            ->whereNotNull('c.completed_at')->where('u.status', '!=', SerialUnit::STATUS_SCRAPPED);
    }

    public static function completedCardsHaveOpenShortages(WorkOrder $order): bool
    {
        return ExecutionUnitShortage::where('tenant_id', $order->tenant_id)->where('work_order_id', $order->id)
            ->where('status', ExecutionUnitShortage::STATUS_OPEN)->whereIn('card_id', self::completedCards($order)->select('c.id'))->exists();
    }

    public function settledBatchCards(Batch $batch): int
    {
        return DB::table('execution_cards as c')->join('serial_units as u', 'u.id', '=', 'c.serial_unit_id')->where('c.batch_id', $batch->id)
            ->where(fn ($query) => $query->whereNotNull('c.completed_at')->orWhere('u.status', SerialUnit::STATUS_SCRAPPED))->count();
    }
}
