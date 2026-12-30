<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\AnalyticsRequest;
use App\Http\Requests\OperatorRatesRequest;
use App\Models\Batch;
use App\Models\BatchStep;
use App\Models\Issue;
use App\Models\Line;
use App\Models\WorkOrder;
use App\Models\WorkOrderOutputEntry;
use App\Services\Production\OperatorProductionRateService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AnalyticsController extends Controller
{
    /**
     * Get overview statistics for supervisor dashboard
     */
    public function overview(AnalyticsRequest $request)
    {
        $lineId = $request->lineId();

        $orders = WorkOrder::when($lineId, fn ($q) => $q->where('line_id', $lineId))
            ->selectRaw("COUNT(*) AS total_work_orders,
                COUNT(CASE WHEN status = 'PENDING' THEN 1 END) AS pending_work_orders,
                COUNT(CASE WHEN status IN ('ACCEPTED', 'IN_PROGRESS') THEN 1 END) AS in_progress_work_orders,
                COUNT(CASE WHEN status IN ('PENDING', 'ACCEPTED', 'IN_PROGRESS') THEN 1 END) AS active_work_orders,
                COUNT(CASE WHEN status = 'DONE' THEN 1 END) AS completed_work_orders,
                COUNT(CASE WHEN status = 'DONE' AND completed_at >= ? THEN 1 END) AS done_today_work_orders,
                COUNT(CASE WHEN status = 'BLOCKED' THEN 1 END) AS blocked_work_orders", [today()])
            ->toBase()->first();

        // Batches and issues inherit tenancy from their parent records.
        $batches = Batch::whereHas('workOrder', fn ($q) => $lineId ? $q->where('line_id', $lineId) : $q->withTrashed())
            ->selectRaw("COUNT(*) AS total_batches, COUNT(CASE WHEN status = 'IN_PROGRESS' THEN 1 END) AS active_batches")
            ->toBase()->first();

        $issues = $this->issues($lineId)
            ->join('issue_types', 'issues.issue_type_id', '=', 'issue_types.id')
            ->whereIn('issues.status', ['OPEN', 'ACKNOWLEDGED'])
            ->selectRaw("COUNT(CASE WHEN issues.status = 'OPEN' THEN 1 END) AS open_issues,
                COUNT(CASE WHEN issues.blocks_work_order THEN 1 END) AS blocking_issues,
                COUNT(CASE WHEN issues.status = 'OPEN' AND issue_types.severity = 'CRITICAL'
                    AND issue_types.deleted_at IS NULL THEN 1 END) AS critical_issues")
            ->toBase()->first();

        $stats = [
            ...array_map('intval', (array) $orders),
            ...array_map('intval', (array) $batches),
            ...array_map('intval', (array) $issues),
            // Lines with at least one active (PENDING/ACCEPTED/IN_PROGRESS/BLOCKED) work order
            'active_lines' => Line::where('is_active', true)
                ->whereHas('workOrders', fn ($q) => $q->whereIn('status', ['PENDING', 'ACCEPTED', 'IN_PROGRESS', 'BLOCKED']))
                ->when($lineId, fn ($q) => $q->where('id', $lineId))
                ->count(),
        ];

        return response()->json(['data' => $stats]);
    }

    /**
     * Get production metrics by line
     */
    public function productionByLine(AnalyticsRequest $request)
    {
        $start = Carbon::parse($request->query('start_date', Carbon::now()->subDays(7)->toDateString()))->startOfDay();
        // Both dates are inclusive. A bare `end_date` compared against a
        // timestamp means its 00:00, which left out every order created on
        // the end day — the whole window, when it was a single day.
        $endExclusive = Carbon::parse($request->query('end_date', Carbon::now()->toDateString()))->addDay()->startOfDay();

        $totals = WorkOrder::where('created_at', '>=', $start)->where('created_at', '<', $endExclusive)
            ->groupBy('line_id')
            ->selectRaw("line_id, COUNT(*) as total,
                COUNT(CASE WHEN status = 'DONE' THEN 1 END) as completed,
                COUNT(CASE WHEN status = 'IN_PROGRESS' THEN 1 END) as in_progress,
                COUNT(CASE WHEN status = 'PENDING' THEN 1 END) as pending,
                COUNT(CASE WHEN status = 'BLOCKED' THEN 1 END) as blocked,
                SUM(planned_qty) as planned, SUM(produced_qty) as produced")
            ->toBase()->get()->keyBy('line_id');

        $metrics = Line::get(['id', 'name', 'code'])->map(function ($line) use ($totals) {
            $row = $totals->get($line->id);

            return [
                'line_id' => $line->id,
                'line_name' => $line->name,
                'line_code' => $line->code,
                'total_work_orders' => (int) $row?->total,
                'completed' => (int) $row?->completed,
                'in_progress' => (int) $row?->in_progress,
                'pending' => (int) $row?->pending,
                'blocked' => (int) $row?->blocked,
                'total_planned_qty' => (float) $row?->planned,
                'total_produced_qty' => (float) $row?->produced,
            ];
        });

        return response()->json(['data' => $metrics]);
    }

    /**
     * Get cycle time statistics
     */
    public function cycleTime(AnalyticsRequest $request)
    {
        $lineId = $request->lineId();
        $days = $request->days();

        $completedBatches = Batch::where('status', 'DONE')
            ->whereNotNull('started_at')
            ->whereNotNull('completed_at')
            ->when($lineId, function ($q) use ($lineId) {
                $q->whereHas('workOrder', fn ($wo) => $wo->where('line_id', $lineId));
            })
            ->whereHas('workOrder', fn ($q) => $q->withTrashed())
            ->where('completed_at', '>=', Carbon::now()->subDays($days));
        $minutes = DB::getDriverName() === 'pgsql'
            ? 'EXTRACT(EPOCH FROM (completed_at - started_at)) / 60.0'
            : "(strftime('%s', completed_at) - strftime('%s', started_at)) / 60.0";
        $totals = (clone $completedBatches)->selectRaw("COUNT(*) as total, AVG($minutes) as average")->toBase()->first();

        $batches = $completedBatches->with(['workOrder:id,order_no,product_type_id', 'workOrder.productType:id,name'])
            ->orderByDesc('completed_at')->orderByDesc('id')->limit(2000)
            ->get(['id', 'work_order_id', 'target_qty', 'produced_qty', 'started_at', 'completed_at']);
        $cycleTimeData = $batches->map(function ($batch) {
            $startedAt = Carbon::parse($batch->started_at);
            $completedAt = Carbon::parse($batch->completed_at);
            $cycleTimeMinutes = $startedAt->diffInMinutes($completedAt);

            return [
                'batch_id' => $batch->id,
                'work_order_no' => $batch->workOrder?->order_no,
                'product_type' => $batch->workOrder?->productType?->name,
                'target_qty' => $batch->target_qty,
                'produced_qty' => $batch->produced_qty,
                'cycle_time_minutes' => $cycleTimeMinutes,
                'cycle_time_hours' => round($cycleTimeMinutes / 60, 2),
                'completed_at' => $batch->completed_at,
            ];
        });

        $avgCycleTime = (float) $totals->average;

        return response()->json([
            'data' => [
                'batches' => $cycleTimeData->values(),
                'average_cycle_time_minutes' => round($avgCycleTime, 2),
                'average_cycle_time_hours' => round($avgCycleTime / 60, 2),
                'total_batches' => (int) $totals->total,
                'truncated' => $totals->total > $batches->count(),
            ],
        ]);
    }

    /**
     * Get throughput metrics (units per day)
     */
    public function throughput(AnalyticsRequest $request)
    {
        $lineId = $request->lineId();
        $days = $request->days();

        // The last `days` plant days, today included: days=7 is seven rows at
        // most, not the eight that `now - 7 days` reaches back to.
        $startDate = Carbon::now()->subDays($days - 1)->startOfDay();
        $endDate = Carbon::now()->endOfDay();

        // Units produced per day, from the output ledger: every change to an
        // order's produced_qty, stamped when it happened (plant time). Summing
        // each order's whole produced_qty on DATE(updated_at) put all of its
        // output on the last day anything about it changed, so editing a note
        // moved weeks of production onto today.
        $dailyProduction = WorkOrderOutputEntry::selectRaw('DATE(recorded_at) as date, SUM(delta) as total_produced')
            ->when($lineId, fn ($q) => $q->where('line_id', $lineId))
            ->whereBetween('recorded_at', [$startDate, $endDate])
            ->groupBy(DB::raw('DATE(recorded_at)'))
            ->orderBy('date')
            ->get();

        $avgThroughput = $dailyProduction->avg('total_produced') ?? 0;

        return response()->json([
            'data' => [
                'daily_production' => $dailyProduction,
                'average_daily_throughput' => round($avgThroughput, 2),
                'period_start' => $startDate->toDateString(),
                'period_end' => $endDate->toDateString(),
            ],
        ]);
    }

    private function issues(?int $lineId): Builder
    {
        return Issue::whereHas('issueType', fn ($q) => $q->withTrashed())
            ->when($lineId, fn ($q) => $q->whereHas('workOrder', fn ($wo) => $wo->where('line_id', $lineId)),
                fn ($q) => $q->where(fn ($parent) => $parent->whereNull('work_order_id')
                    ->orWhereHas('workOrder', fn ($order) => $order->withTrashed())));
    }

    /**
     * Get issue statistics and trends
     */
    public function issueStats(AnalyticsRequest $request)
    {
        $lineId = $request->lineId();
        $days = $request->days();

        $startDate = Carbon::now()->subDays($days);

        $query = $this->issues($lineId)->where('issues.reported_at', '>=', $startDate);

        $issuesByType = (clone $query)->selectRaw('issue_types.name as type_name, COUNT(*) as count')
            ->join('issue_types', 'issues.issue_type_id', '=', 'issue_types.id')
            ->groupBy('issue_types.name')
            ->orderByDesc('count')->orderBy('issue_types.name')->limit(2000)->get();

        $issuesByStatus = (clone $query)->selectRaw('status, COUNT(*) as count')
            ->groupBy('status')->get();

        // Average resolution time
        $minutes = DB::getDriverName() === 'pgsql'
            ? 'EXTRACT(EPOCH FROM (resolved_at - reported_at)) / 60.0'
            : "(strftime('%s', resolved_at) - strftime('%s', reported_at)) / 60.0";
        $avgResolutionTime = $query->whereNotNull('resolved_at')->toBase()->avg(DB::raw($minutes));

        return response()->json([
            'data' => [
                'by_type' => $issuesByType,
                'by_status' => $issuesByStatus,
                'average_resolution_time_minutes' => round($avgResolutionTime ?? 0, 2),
                'average_resolution_time_hours' => round(($avgResolutionTime ?? 0) / 60, 2),
            ],
        ]);
    }

    /**
     * Get step performance metrics
     */
    public function stepPerformance(AnalyticsRequest $request)
    {
        $lineId = $request->lineId();
        $days = $request->days();

        $startDate = Carbon::now()->subDays($days);

        $stepStats = BatchStep::where('status', 'DONE')
            ->whereNotNull('duration_minutes')
            ->whereHas('batch', fn ($batch) => $batch->when(! $lineId, fn ($q) => $q->withTrashed())
                ->whereHas('workOrder', fn ($order) => $lineId ? $order->where('line_id', $lineId) : $order->withTrashed()))
            ->where(function ($q) use ($startDate) {
                $q->whereNull('completed_at')
                    ->orWhere('completed_at', '>=', $startDate);
            })
            ->selectRaw('name, AVG(duration_minutes) as avg_duration, COUNT(*) as count')
            ->groupBy('name')
            ->orderBy('avg_duration', 'desc')->limit(2000)
            ->get();

        return response()->json([
            'data' => $stepStats->map(function ($stat) {
                return [
                    'step_name' => $stat->name,
                    'average_duration_minutes' => round($stat->avg_duration, 2),
                    'total_completions' => $stat->count,
                ];
            }),
        ]);
    }

    /**
     * Operator production rate per machine (units/hour for each worker ×
     * workstation pair), derived from completed step events.
     *
     * List mode (default): every pair with history, fastest first, optionally
     * narrowed by line_id and a time window (days, or date_from / date_to;
     * omitted = all history). Single-pair mode (operator_id + workstation_id):
     * the one rate, or an explicit no-data state for a machine the worker has
     * never run.
     */
    public function operatorRates(OperatorRatesRequest $request, OperatorProductionRateService $service)
    {
        $operatorId = $request->filled('operator_id') ? (int) $request->query('operator_id') : null;
        $workstationId = $request->filled('workstation_id') ? (int) $request->query('workstation_id') : null;
        $lineId = $request->filled('line_id') ? (int) $request->query('line_id') : null;

        [$from, $to] = $this->resolveRateWindow($request);

        // Both ids given → resolve the single pair and report the no-data state
        // (a machine the worker has never run) explicitly.
        if ($operatorId && $workstationId) {
            $rate = $service->rateFor($operatorId, $workstationId, $from, $to);

            return response()->json([
                'data' => [
                    'operator_id' => $operatorId,
                    'workstation_id' => $workstationId,
                    'has_history' => $rate !== null,
                    'rate' => $rate,
                ],
            ]);
        }

        $rates = $service->rates($lineId, $from, $to, $operatorId, $workstationId);

        return response()->json([
            'data' => [
                'rates' => $rates->values(),
                'count' => $rates->count(),
            ],
        ]);
    }

    /**
     * Resolve the optional time window for rate queries: explicit
     * date_from/date_to, or a rolling `days` window, or all history.
     *
     * @return array{0: ?Carbon, 1: ?Carbon}
     */
    private function resolveRateWindow(Request $request): array
    {
        if ($request->filled('date_from') || $request->filled('date_to')) {
            return [
                $request->filled('date_from') ? Carbon::parse($request->query('date_from'))->startOfDay() : null,
                $request->filled('date_to') ? Carbon::parse($request->query('date_to'))->endOfDay() : null,
            ];
        }

        if ($request->filled('days')) {
            return [Carbon::now()->subDays((int) $request->query('days'))->startOfDay(), null];
        }

        return [null, null]; // all history
    }
}
