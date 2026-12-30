<?php

namespace App\Http\Controllers\Api\Mes\Execution;

use App\Http\Controllers\Api\Mes\Concerns\RespondsWithMesJson;
use App\Http\Requests\Api\Mes\Execution\QualityAnalyticsRequest;
use App\Models\ExecutionBadPartCase;
use App\Models\Inspection;
use App\Models\Issue;
use App\Models\IssueAction;
use App\Models\Line;
use App\Models\ReworkOperation;
use App\Models\ScrapEntry;
use App\Models\ScrapReason;
use App\Models\SerialUnit;
use App\Models\WorkOrder;
use App\Services\Execution\ProcessInspectionService;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\LazyCollection;

class QualityAnalyticsController
{
    use RespondsWithMesJson;

    private const REASON_FIELDS = ['id', 'code', 'name', 'category', 'description', 'sort_order', 'is_active'];

    public function overview(QualityAnalyticsRequest $request): JsonResponse
    {
        $actor = $request->user();
        $tenantId = $actor->tenant_id;
        $lineId = $request->validated('line_id');
        $zone = config('app.timezone');
        $from = CarbonImmutable::parse($request->validated('from'), $zone);
        $until = CarbonImmutable::parse($request->validated('to'), $zone)->addDay();
        $orders = fn ($query) => $query->forUser($actor)->where('tenant_id', $tenantId)
            ->when($lineId, fn ($q) => $q->where('line_id', $lineId));

        $daily = [];
        $fpy = $this->yieldSummary($tenantId, $orders, $from, $until, $daily);
        $scrap = $this->scrap($tenantId, $orders, $from, $until, $daily);
        ksort($daily);
        foreach ($daily as $date => $row) {
            $daily[$date]['fpy_rate'] = $this->rate($row['first_pass_units'], $row['total_units']);
        }

        return $this->ok([
            'from' => $from->toDateString(), 'to' => $until->subDay()->toDateString(),
            'lines' => Line::where('tenant_id', $tenantId)->active()
                ->unless($actor->hasAnyRole(['Admin', 'Supervisor']), fn ($q) => $q->whereIn('id', $actor->lines()->select('lines.id')))
                ->orderBy('code')->get(['id', 'code', 'name']),
            'can_manage_reasons' => $request->canManageReasons(),
            'fpy' => [...$fpy, 'daily_trend' => array_values($daily)],
            'ncr' => $this->nonConformances($tenantId, $orders, $lineId !== null, $from, $until),
            'scrap' => $scrap,
        ]);
    }

    private function rate(int $passed, int $total): ?float
    {
        return $total ? round($passed / $total * 100, 1) : null;
    }

    private function emptyDay(string $date): array
    {
        return ['date' => $date, 'total_units' => 0, 'first_pass_units' => 0, 'reworked_units' => 0,
            'scrapped_units' => 0, 'defective_units' => 0, 'scrap_qty' => 0];
    }

    private function yieldSummary(?int $tenantId, Closure $orders, CarbonImmutable $from, CarbonImmutable $until, array &$daily): array
    {
        // Narrow by individual wall-clock columns before resolving the effective date.
        $orderIds = $orders(WorkOrder::query())->select('id');
        $window = fn ($q, $column) => $q->where($column, '>=', $from)->where($column, '<', $until);
        $candidates = DB::table('serial_units')->where('tenant_id', $tenantId)->whereIn('work_order_id', $orderIds)
            ->where(fn ($q) => $q->where(fn ($q) => $window($q, 'produced_at'))
                ->orWhere(fn ($q) => $window($q->whereNull('produced_at'), 'shipped_at'))
                ->orWhere(fn ($q) => $window($q->whereNull('produced_at')->whereNull('shipped_at'), 'updated_at')))
            ->select('id')
            ->unionAll(DB::table('execution_cards')->select('serial_unit_id')->whereIn('work_order_id', $orderIds)
                ->where(fn ($q) => $q->where(fn ($q) => $window($q, 'fqc_at'))
                    ->orWhere(fn ($q) => $window($q->whereNull('fqc_at'), 'completed_at'))))
            ->unionAll($window(DB::table('execution_scrap_decisions as d')->join('execution_cards as c', 'c.id', '=', 'd.original_card_id'),
                'd.created_at')->whereIn('c.work_order_id', $orderIds)->select('c.serial_unit_id'));
        $units = SerialUnit::where('serial_units.tenant_id', $tenantId)->whereIn('serial_units.work_order_id', $orderIds)
            ->whereIn('serial_units.id', $candidates)
            ->leftJoin('execution_cards as c', fn ($join) => $join->on('c.serial_unit_id', '=', 'serial_units.id')
                ->on('c.work_order_id', '=', 'serial_units.work_order_id'))
            ->leftJoin('execution_scrap_decisions as d', 'd.original_card_id', '=', 'c.id')
            ->where(fn ($q) => $q->whereIn('serial_units.status', [SerialUnit::STATUS_COMPLETED, ...SerialUnit::TERMINAL_STATUSES])
                ->orWhereNotNull('c.fqc_at')->orWhereNotNull('c.completed_at')->orWhereNotNull('d.id'))
            ->select(['serial_units.id', 'serial_units.status', 'serial_units.work_order_id', 'c.id as card_id', 'c.batch_id', 'd.id as decision_id'])
            ->selectRaw('COALESCE(d.created_at, c.fqc_at, c.completed_at, serial_units.produced_at, serial_units.shipped_at, serial_units.updated_at) as finished_at');

        // The IN subquery deduplicates all three sources once. Only evidence reads repeat per block.
        DB::query()->fromSub($units, 'u')->where('finished_at', '>=', $from)->where('finished_at', '<', $until)
            ->orderBy('u.id')->cursor()->chunk(500)->each(function (LazyCollection $chunk) use ($tenantId, &$daily) {
                $rows = $chunk->collect();
                $ids = $rows->pluck('id');
                $cards = $rows->pluck('card_id')->filter();
                $reworks = DB::table('execution_reworks')->whereIn('card_id', $cards)->distinct()->pluck('card_id')->flip();
                $holds = DB::table('execution_holds')->whereIn('batch_id', $rows->pluck('batch_id')->filter()->unique())
                    ->where(fn ($q) => $q->whereNull('card_id')->orWhereIn('card_id', $cards))
                    ->whereIn('kind', ['test', 'ipqc', ProcessInspectionService::HOLD_KIND])->distinct()->get(['card_id', 'batch_id']);
                $heldBatches = $holds->whereNull('card_id')->pluck('batch_id')->flip();
                $heldCards = $holds->whereNotNull('card_id')->pluck('card_id')->flip();
                $failed = DB::table('unit_step_history')->whereIn('serial_unit_id', $ids)
                    ->where(fn ($q) => $q->where('result', 'fail')->orWhere('parameters->event', 'blocked'))
                    ->distinct()->pluck('serial_unit_id')->flip();
                $badParts = ExecutionBadPartCase::where('tenant_id', $tenantId)->whereIn('serial_unit_id', $ids)
                    ->where('status', '!=', ExecutionBadPartCase::CANCELLED)->distinct()->get(['serial_unit_id', 'work_order_id'])
                    ->keyBy(fn ($row) => $row->serial_unit_id.':'.$row->work_order_id);

                // Order-level rework and scrap count only when explicitly routed to this serial on the same order.
                $routed = Issue::query()->join('execution_issue_routing as r', 'r.issue_id', '=', 'issues.id')
                    ->whereIn('r.serial_unit_id', $ids)->select(['issues.id', 'issues.work_order_id', 'r.serial_unit_id']);
                $affected = fn ($query, $table) => $query->joinSub($routed, 'r', fn ($join) => $join->on('r.id', '=', $table.'.issue_id')
                    ->on('r.work_order_id', '=', $table.'.work_order_id'))->distinct()->get(['r.serial_unit_id', 'r.work_order_id'])
                    ->keyBy(fn ($row) => $row->serial_unit_id.':'.$row->work_order_id);
                $issueReworks = $affected(ReworkOperation::query(), 'rework_operations');
                $issueScrap = $affected(ScrapEntry::query(), 'scrap_entries');

                foreach ($rows as $unit) {
                    $date = substr($unit->finished_at, 0, 10);
                    $daily[$date] ??= $this->emptyDay($date);
                    $key = $unit->id.':'.$unit->work_order_id;
                    $reworked = $reworks->has($unit->card_id) || $issueReworks->has($key);
                    $scrapped = $unit->status === SerialUnit::STATUS_SCRAPPED || $unit->decision_id || $issueScrap->has($key);
                    $defective = $reworked || $scrapped || $heldCards->has($unit->card_id) || $heldBatches->has($unit->batch_id)
                        || $failed->has($unit->id) || $badParts->has($key);
                    $daily[$date]['total_units']++;
                    $daily[$date]['first_pass_units'] += (int) ! $defective;
                    $daily[$date]['reworked_units'] += (int) $reworked;
                    $daily[$date]['scrapped_units'] += (int) $scrapped;
                    $daily[$date]['defective_units'] += (int) $defective;
                }
            });

        $summary = [];
        foreach (['total_units', 'first_pass_units', 'reworked_units', 'scrapped_units', 'defective_units'] as $key) {
            $summary[$key] = array_sum(array_column($daily, $key));
        }

        return [...$summary, 'fpy_rate' => $this->rate($summary['first_pass_units'], $summary['total_units'])];
    }

    private function nonConformances(?int $tenantId, Closure $orders, bool $lineFiltered, CarbonImmutable $from, CarbonImmutable $until): array
    {
        // Incoming lots have no production line. Pending lots count in the distribution only.
        $inspections = Inspection::where('tenant_id', $tenantId)->where('started_at', '>=', $from)->where('started_at', '<', $until)
            ->selectRaw('status, disposition, COUNT(*) as qty')->groupBy('status', 'disposition')->get();
        $dispositions = array_fill_keys(Inspection::DISPOSITIONS, 0);
        foreach ($inspections as $row) {
            $dispositions[$row->disposition ?? Inspection::DISPOSITION_PENDING] += $row->qty;
        }
        $checked = $inspections->where('status', '!=', Inspection::STATUS_PENDING)->sum('qty');
        $passed = $inspections->where('status', Inspection::STATUS_PASS)->sum('qty');

        $cases = ExecutionBadPartCase::where('tenant_id', $tenantId)->whereIn('work_order_id', $orders(WorkOrder::query())->select('id'))
            ->where('reported_at', '>=', $from)->where('reported_at', '<', $until);
        $statuses = (clone $cases)->selectRaw('status, COUNT(*) as qty')->groupBy('status')->pluck('qty', 'status');
        $closed = (int) $statuses->get(ExecutionBadPartCase::CLOSED, 0);
        $cancelled = (int) $statuses->get(ExecutionBadPartCase::CANCELLED, 0);
        $activeCases = (clone $cases)->where('status', '!=', ExecutionBadPartCase::CANCELLED);
        $top = fn ($field) => (clone $activeCases)->select($field.' as name')->selectRaw('COUNT(*) as count')
            ->whereNotNull($field)->where($field, '!=', '')->groupBy($field)->orderByDesc('count')->orderByRaw('MIN(id)')
            ->limit(5)->get()->map(fn ($row) => ['name' => $row->name, 'count' => (int) $row->count]);

        // Issues and CAPA have no tenant column. A material can establish ownership
        // for incoming issues only when there is no order to take precedence.
        $issues = Issue::where(function ($q) use ($orders, $tenantId, $lineFiltered) {
            $q->whereHas('workOrder', $orders);
            if (! $lineFiltered) {
                $q->orWhere(fn ($incoming) => $incoming->whereNull('work_order_id')
                    ->whereHas('material', fn ($m) => $m->where('tenant_id', $tenantId)));
            }
        });
        $overdue = IssueAction::overdue()->whereIn('issue_id', (clone $issues)->select('id'))->count();
        $types = $issues->where('reported_at', '>=', $from)->where('reported_at', '<', $until)
            ->with(['issueType' => fn ($q) => $q->where('tenant_id', $tenantId)->select('id', 'name')])
            ->selectRaw('issue_type_id, COUNT(*) as qty')->groupBy('issue_type_id')->orderBy('issue_type_id')->get()
            ->map(fn ($row) => ['issue_type_id' => $row->issueType?->id, 'name' => $row->issueType?->name ?? '未分类', 'count' => (int) $row->qty]);

        return [
            'iqc' => ['total' => $inspections->sum('qty'), 'inspected' => $checked, 'passed' => $passed,
                'pass_rate' => $this->rate($passed, $checked), 'dispositions' => $dispositions],
            'bad_parts' => ['total' => $statuses->sum(), 'in_progress' => $statuses->sum() - $closed - $cancelled,
                'closed' => $closed, 'cancelled' => $cancelled, 'top_reasons' => $top('defect_reason'), 'top_materials' => $top('material_code')],
            'issues_pareto' => $this->pareto($types, 'count'),
            'overdue_actions_count' => $overdue,
        ];
    }

    private function pareto(Collection $rows, string $key): Collection
    {
        $total = $rows->sum($key);
        $running = 0;

        return $rows->sortByDesc($key)->values()->map(function ($row) use ($key, $total, &$running) {
            $running += $row[$key];

            return [...$row, 'pct' => $total > 0 ? round(100 * $row[$key] / $total, 2) : 0,
                'cumulative_pct' => $total > 0 ? round(100 * $running / $total, 2) : 0];
        });
    }

    private function scrap(?int $tenantId, Closure $orders, CarbonImmutable $from, CarbonImmutable $until, array &$daily): array
    {
        $entries = ScrapEntry::whereHas('workOrder', $orders)
            ->where('reported_at', '>=', $from)->where('reported_at', '<', $until)
            ->with(['scrapReason:id,code,name,category', 'workOrder:id,line_id',
                'workOrder.line' => fn ($q) => $q->where('tenant_id', $tenantId)->select('id', 'name')])
            ->select(['id', 'reported_at', 'quantity', 'scrap_reason_id', 'work_order_id']);

        $reasons = $categories = $lines = [];
        $count = $total = 0;
        foreach ($entries->lazyById() as $entry) {
            $date = $entry->reported_at->toDateString();
            $daily[$date] ??= $this->emptyDay($date);
            $qty = (float) $entry->quantity;
            $daily[$date]['scrap_qty'] = round($daily[$date]['scrap_qty'] + $qty, 2);
            $count++;
            $total += $qty;
            $reason = $entry->scrapReason;
            $category = $reason?->category ?? 'unknown';
            $line = $entry->workOrder?->line;
            $this->addScrap($reasons, $entry->scrap_reason_id, $qty, [
                'scrap_reason_id' => $entry->scrap_reason_id, 'code' => $reason?->code,
                'name' => $reason?->name ?? '未分类', 'category' => $category,
            ]);
            $this->addScrap($categories, $category, $qty, ['category' => $category]);
            $this->addScrap($lines, $line?->id ?? 0, $qty, ['line_id' => $line?->id, 'line_name' => $line?->name ?? '未指定产线']);
        }

        $decisions = DB::table('execution_scrap_decisions as d')
            ->join('execution_cards as c', 'c.id', '=', 'd.original_card_id')
            ->join('work_orders as w', 'w.id', '=', 'c.work_order_id')
            ->leftJoin('lines as l', fn ($join) => $join->on('l.id', '=', 'w.line_id')->where('l.tenant_id', $tenantId))
            ->whereIn('c.work_order_id', $orders(WorkOrder::query())->select('id'))
            ->where('d.created_at', '>=', $from)->where('d.created_at', '<', $until)
            ->select(['d.id', 'd.created_at', 'd.reason', 'l.id as line_id', 'l.name as line_name']);
        foreach ($decisions->lazyById(500, 'd.id', 'id') as $decision) {
            $date = substr($decision->created_at, 0, 10);
            $daily[$date] ??= $this->emptyDay($date);
            $daily[$date]['scrap_qty']++;
            $count++;
            $total++;
            $this->addScrap($reasons, 'execution:'.$decision->reason, 1, [
                'scrap_reason_id' => null, 'code' => 'EXECUTION_SCRAP', 'name' => $decision->reason, 'category' => 'execution',
            ]);
            $this->addScrap($categories, 'execution', 1, ['category' => 'execution']);
            $this->addScrap($lines, $decision->line_id ?? 0, 1, [
                'line_id' => $decision->line_id, 'line_name' => $decision->line_name ?? '未指定产线',
            ]);
        }

        return [
            'total_qty' => round($total, 2), 'total_entries' => $count,
            'by_reason' => $this->pareto(collect($reasons), 'qty'),
            'by_category' => $this->pareto(collect($categories), 'qty'),
            'by_line' => $this->pareto(collect($lines), 'qty'),
        ];
    }

    private function addScrap(array &$groups, int|string $key, float $qty, array $labels): void
    {
        $groups[$key] ??= [...$labels, 'qty' => 0, 'entries' => 0];
        $groups[$key]['qty'] = round($groups[$key]['qty'] + $qty, 2);
        $groups[$key]['entries']++;
    }

    public function scrapReasons(QualityAnalyticsRequest $request): JsonResponse
    {
        $filters = $request->validated();
        $query = ScrapReason::ordered()->orderBy('id');
        if (filled($filters['q'] ?? null)) {
            $needle = '%'.$filters['q'].'%';
            $query->where(fn ($q) => $q->whereLike('code', $needle)->orWhereLike('name', $needle));
        }
        if (isset($filters['category'])) {
            $query->where('category', $filters['category']);
        }
        if (isset($filters['is_active'])) {
            $query->where('is_active', $request->boolean('is_active'));
        }
        $page = $query->paginate($filters['per_page'] ?? 20, self::REASON_FIELDS);

        return $this->ok($page->items(), meta: [
            'page' => $page->currentPage(), 'per_page' => $page->perPage(),
            'total' => $page->total(), 'last_page' => $page->lastPage(),
            'read_only' => ! $request->canManageReasons(), 'can_manage_reasons' => $request->canManageReasons(),
        ]);
    }

    public function storeScrapReason(QualityAnalyticsRequest $request): JsonResponse
    {
        return $this->saveReason($request);
    }

    public function updateScrapReason(QualityAnalyticsRequest $request, int $scrapReason): JsonResponse
    {
        return $this->saveReason($request, $scrapReason);
    }

    public function toggleScrapReason(QualityAnalyticsRequest $request, int $scrapReason): JsonResponse
    {
        return $this->saveReason($request, $scrapReason, toggle: true);
    }

    private function saveReason(QualityAnalyticsRequest $request, ?int $id = null, bool $toggle = false): JsonResponse
    {
        try {
            return DB::transaction(function () use ($request, $id, $toggle) {
                $reason = $id === null ? new ScrapReason : ScrapReason::lockForUpdate()->findOrFail($id);
                $reason->fill($toggle ? ['is_active' => ! $reason->is_active] : $request->validated())->save();

                return $this->ok($reason->refresh()->only(self::REASON_FIELDS), status: $id === null ? 201 : 200);
            }, 3);
        } catch (UniqueConstraintViolationException) {
            return $this->fail('', QualityAnalyticsRequest::DUPLICATE_CODE, errors: ['code' => [QualityAnalyticsRequest::DUPLICATE_CODE]]);
        }
    }

    public function destroyScrapReason(QualityAnalyticsRequest $request, int $scrapReason): JsonResponse
    {
        return DB::transaction(function () use ($scrapReason) {
            $reason = ScrapReason::lockForUpdate()->findOrFail($scrapReason);
            if ($reason->scrapEntries()->withTrashed()->exists()) {
                return $this->fail('', '该报废原因已被报废记录引用，无法删除，请改为停用。');
            }
            $reason->delete();

            return $this->ok(['id' => $scrapReason, 'deleted' => true]);
        }, 3);
    }
}
