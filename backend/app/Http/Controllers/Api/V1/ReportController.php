<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\NetRequirementsRequest;
use App\Http\Requests\NonConformanceParetoRequest;
use App\Models\Batch;
use App\Models\Issue;
use App\Models\Line;
use App\Models\WorkOrder;
use App\Rules\VisibleToCaller;
use App\Services\Material\NetRequirementsService;
use App\Services\Quality\NonConformanceReportService;
use App\Services\Scrap\ScrapReportService;
use App\Support\Csv;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ReportController extends Controller
{
    private const DETAIL_LIMIT = 2000;

    /** Resolve the same validated selection for JSON and CSV before sending any headers. */
    private function selection(Request $request, string $type): array
    {
        $request->validate([
            'start_date' => 'required|date',
            'end_date' => 'required|date|after_or_equal:start_date',
            'line_id' => ['bail', 'nullable', 'integer', VisibleToCaller::line()],
        ]);

        $startDate = Carbon::parse($request->start_date)->startOfDay();
        $endDate = Carbon::parse($request->end_date)->endOfDay();
        $lineId = $request->line_id;
        $user = $request->user();
        $query = match ($type) {
            'production_summary' => WorkOrder::where('tenant_id', $user->tenant_id)->forUser($user)
                ->whereBetween('created_at', [$startDate, $endDate]),
            'batch_completion' => Batch::whereBetween('completed_at', [$startDate, $endDate])->where('status', 'DONE')
                ->whereHas('workOrder', fn ($q) => $q->withTrashed()->where('tenant_id', $user->tenant_id)->forUser($user)),
            'downtime' => app(NonConformanceReportService::class)->visibleIssues()
                ->whereBetween('reported_at', [$startDate, $endDate])
                ->with(['issueType' => fn ($q) => $q->withTrashed(), 'workOrder' => fn ($q) => $q->withTrashed()]),
        };
        if ($lineId) {
            if ($type === 'production_summary') {
                $query->where('line_id', $lineId);
            } else {
                $query->whereHas('workOrder', fn ($q) => $q->where('line_id', $lineId));
            }
        }

        return [$query, ['start' => $startDate->toDateString(), 'end' => $endDate->toDateString()]];
    }

    private function productionTotals(Builder $query): array
    {
        $totals = (clone $query)->selectRaw('COUNT(*) as total, SUM(planned_qty) as planned, SUM(produced_qty) as produced')
            ->selectRaw("COUNT(CASE WHEN status = 'DONE' THEN 1 END) as completed,
                COUNT(CASE WHEN status = 'IN_PROGRESS' THEN 1 END) as in_progress,
                COUNT(CASE WHEN status = 'PENDING' THEN 1 END) as pending,
                COUNT(CASE WHEN status = 'BLOCKED' THEN 1 END) as blocked,
                COUNT(CASE WHEN status = 'CANCELLED' THEN 1 END) as cancelled")
            ->toBase()->first();

        return [
            'work_orders' => [
                'total' => (int) $totals->total,
                'completed' => (int) $totals->completed,
                'in_progress' => (int) $totals->in_progress,
                'pending' => (int) $totals->pending,
                'blocked' => (int) $totals->blocked,
                'cancelled' => (int) $totals->cancelled,
            ],
            'production' => [
                'total_planned' => (float) $totals->planned,
                'total_produced' => (float) $totals->produced,
                'completion_rate' => $totals->planned > 0 ? round($totals->produced / $totals->planned * 100, 2) : 0,
            ],
        ];
    }

    private function products(Builder $query): Builder
    {
        return (clone $query)->with('productType:id,name')
            ->selectRaw('product_type_id, COUNT(*) as total_orders, SUM(planned_qty) as planned, SUM(produced_qty) as produced')
            ->groupBy('product_type_id')->orderByRaw('MIN(id)');
    }

    public function productionSummary(Request $request)
    {
        [$query, $period] = $this->selection($request, 'production_summary');
        $products = $this->products($query)->limit(self::DETAIL_LIMIT + 1)->get();

        return response()->json(['data' => [
            'period' => $period,
            'line' => $request->line_id ? Line::findOrFail($request->line_id)->name : 'All Lines',
            ...$this->productionTotals($query),
            'by_product_type' => $products->take(self::DETAIL_LIMIT)->map(fn ($product) => [
                'product_type' => $product->productType?->name,
                'total_orders' => (int) $product->total_orders,
                'planned_qty' => (float) $product->planned,
                'produced_qty' => (float) $product->produced,
            ]),
            'truncated' => $products->count() > self::DETAIL_LIMIT,
            'generated_at' => now()->toIso8601String(),
        ]]);
    }

    private function batchRows(Builder $query): Builder
    {
        return $query->select('id', 'batch_number', 'work_order_id', 'target_qty', 'produced_qty', 'started_at', 'completed_at')
            ->with(['workOrder:id,order_no,product_type_id,line_id', 'workOrder.productType:id,name', 'workOrder.line:id,name']);
    }

    private function batchRow(Batch $batch): array
    {
        $cycle = $batch->started_at?->diffInMinutes($batch->completed_at);

        return [
            'batch_id' => $batch->id,
            'batch_number' => $batch->batch_number,
            'work_order_no' => $batch->workOrder?->order_no,
            'product_type' => $batch->workOrder?->productType?->name,
            'line' => $batch->workOrder?->line?->name,
            'target_qty' => $batch->target_qty,
            'produced_qty' => $batch->produced_qty,
            'started_at' => $batch->started_at?->toJSON(),
            'completed_at' => $batch->completed_at?->toJSON(),
            'cycle_time_minutes' => $cycle,
            'cycle_time_hours' => $cycle ? round($cycle / 60, 2) : null,
        ];
    }

    public function batchCompletion(Request $request)
    {
        [$query, $period] = $this->selection($request, 'batch_completion');
        $totals = (clone $query)->selectRaw('COUNT(*) as total, SUM(produced_qty) as produced, AVG(target_qty) as average')
            ->toBase()->first();

        return response()->json(['data' => [
            'period' => $period,
            'summary' => [
                'total_batches' => (int) $totals->total,
                'total_produced' => (float) $totals->produced,
                'average_batch_size' => $totals->average === null ? null : (float) $totals->average,
            ],
            'batches' => $this->batchRows($query)->orderBy('id')->limit(self::DETAIL_LIMIT)->get()->map($this->batchRow(...)),
            'truncated' => $totals->total > self::DETAIL_LIMIT,
            'generated_at' => now()->toIso8601String(),
        ]]);
    }

    private function issueRows(Builder $query): Builder
    {
        return $query->select('id', 'title', 'issue_type_id', 'work_order_id', 'status', 'reported_at', 'resolved_at')
            ->with(['issueType:id,name', 'workOrder:id,order_no']);
    }

    private function issueRow(Issue $issue): array
    {
        return [
            'id' => $issue->id,
            'title' => $issue->title,
            'type' => $issue->issueType?->name,
            'status' => $issue->status,
            'work_order_no' => $issue->workOrder?->order_no,
            'reported_at' => $issue->reported_at?->toJSON(),
            'resolved_at' => $issue->resolved_at?->toJSON(),
            'downtime_minutes' => $issue->resolved_at ? $issue->reported_at->diffInMinutes($issue->resolved_at) : null,
        ];
    }

    public function downtimeReport(Request $request)
    {
        [$query, $period] = $this->selection($request, 'downtime');
        $minutes = DB::getDriverName() === 'pgsql'
            ? 'EXTRACT(EPOCH FROM (resolved_at - reported_at)) / 60.0'
            : "(strftime('%s', resolved_at) - strftime('%s', reported_at)) / 60.0";
        $totals = (clone $query)->selectRaw("COUNT(*) as total, SUM($minutes) as minutes,
            COUNT(CASE WHEN status = 'OPEN' THEN 1 END) as open_count,
            COUNT(CASE WHEN status = 'RESOLVED' THEN 1 END) as resolved_count,
            COUNT(CASE WHEN status = 'CLOSED' THEN 1 END) as closed_count")->toBase()->first();
        $byType = (clone $query)->with('issueType:id,name')
            ->selectRaw("issue_type_id, COUNT(*) as issue_count, SUM($minutes) as minutes")
            ->groupBy('issue_type_id')->orderByRaw('MIN(id)')->limit(self::DETAIL_LIMIT)->get();

        return response()->json(['data' => [
            'period' => $period,
            'summary' => [
                'total_issues' => (int) $totals->total,
                'open_issues' => (int) $totals->open_count,
                'resolved_issues' => (int) $totals->resolved_count,
                'closed_issues' => (int) $totals->closed_count,
                'total_downtime_minutes' => (float) $totals->minutes,
                'total_downtime_hours' => round((float) $totals->minutes / 60, 2),
                'average_resolution_time_minutes' => $totals->total ? round((float) $totals->minutes / $totals->total, 2) : 0,
            ],
            'by_type' => $byType->map(fn ($type) => [
                'type' => $type->issueType?->name,
                'count' => (int) $type->issue_count,
                'downtime_minutes' => (float) $type->minutes,
                'downtime_hours' => round((float) $type->minutes / 60, 2),
            ]),
            'issues' => $this->issueRows($query)->orderBy('id')->limit(self::DETAIL_LIMIT)->get()->map($this->issueRow(...)),
            'truncated' => $totals->total > self::DETAIL_LIMIT,
            'generated_at' => now()->toIso8601String(),
        ]]);
    }

    /**
     * Pareto data by scrap reason (descending scrap quantity, cumulative share).
     */
    public function scrapPareto(Request $request, ScrapReportService $service): JsonResponse
    {
        [$from, $to, $lineId] = $this->scrapReportRange($request);

        return response()->json(['data' => [
            'period' => ['start' => $from->toDateString(), 'end' => $to->toDateString()],
            'line_id' => $lineId,
            'pareto' => $service->pareto($from, $to, $lineId),
            'by_category' => $service->byCategory($from, $to, $lineId),
            'generated_at' => now()->toIso8601String(),
        ]]);
    }

    /**
     * Non-conformance Pareto by issue type (#11), plus disposition summary.
     */
    public function nonConformancePareto(NonConformanceParetoRequest $request, NonConformanceReportService $service): JsonResponse
    {
        $validated = $request->validated();

        $from = isset($validated['start_date'])
            ? Carbon::parse($validated['start_date'])->startOfDay()
            : today()->subDays(29)->startOfDay();
        $to = isset($validated['end_date'])
            ? Carbon::parse($validated['end_date'])->endOfDay()
            : today()->endOfDay();

        return response()->json(['data' => [
            'period' => ['start' => $from->toDateString(), 'end' => $to->toDateString()],
            'pareto' => $service->pareto($from, $to),
            'disposition_summary' => $service->dispositionSummary($from, $to),
            'overdue_actions' => $service->overdueActionsCount(),
            'generated_at' => now()->toIso8601String(),
        ]]);
    }

    /**
     * Scrap rate per line over time (scrap qty / total produced) plus daily trend.
     */
    public function scrapRate(Request $request, ScrapReportService $service): JsonResponse
    {
        [$from, $to, $lineId] = $this->scrapReportRange($request);

        return response()->json(['data' => [
            'period' => ['start' => $from->toDateString(), 'end' => $to->toDateString()],
            'per_line' => $service->ratePerLine($from, $to),
            'trend' => $service->trend($from, $to, $lineId),
            'generated_at' => now()->toIso8601String(),
        ]]);
    }

    /**
     * MRP net requirements + shortage report (#90): explode planned work orders
     * against BOMs, net against on-hand stock. Forward-looking: defaults to the
     * next 30 days.
     */
    public function netRequirements(NetRequirementsRequest $request, NetRequirementsService $service): JsonResponse
    {
        $validated = $request->validated();

        $from = isset($validated['start_date'])
            ? Carbon::parse($validated['start_date'])->startOfDay()
            : today()->startOfDay();
        $to = isset($validated['end_date'])
            ? Carbon::parse($validated['end_date'])->endOfDay()
            : today()->addDays(30)->endOfDay();
        $lineId = isset($validated['line_id']) ? (int) $validated['line_id'] : null;

        return response()->json([
            'data' => array_merge(
                $service->report($from, $to, $lineId, $request->boolean('include_open_orders')),
                ['generated_at' => now()->toIso8601String()],
            ),
        ]);
    }

    /**
     * Resolve and validate the [from, to, lineId] window for scrap reports.
     * Defaults to the last 30 days when no dates are supplied.
     *
     * @return array{0: Carbon, 1: Carbon, 2: int|null}
     */
    private function scrapReportRange(Request $request): array
    {
        $validated = $request->validate([
            'line_id' => ['bail', 'nullable', 'integer', VisibleToCaller::line()],
            'start_date' => ['nullable', 'date'],
            'end_date' => ['nullable', 'date', 'after_or_equal:start_date'],
        ]);

        $from = isset($validated['start_date'])
            ? Carbon::parse($validated['start_date'])->startOfDay()
            : today()->subDays(29)->startOfDay();
        $to = isset($validated['end_date'])
            ? Carbon::parse($validated['end_date'])->endOfDay()
            : today()->endOfDay();
        $lineId = isset($validated['line_id']) ? (int) $validated['line_id'] : null;

        return [$from, $to, $lineId];
    }

    /**
     * Export report as CSV
     */
    public function exportCsv(Request $request)
    {
        $type = $request->input('report_type', 'production_summary');
        if (! in_array($type, ['production_summary', 'batch_completion', 'downtime'], true)) {
            return response()->json(['error' => '不支持的报表类型。'], 400);
        }

        [$query, $period] = $this->selection($request, $type);
        $line = $type === 'production_summary' && $request->line_id ? Line::findOrFail($request->line_id)->name : __('All Lines');
        $filename = $type.'_'.now()->format('Y-m-d').'.csv';

        return response()->streamDownload(function () use ($type, $query, $period, $line) {
            if ($type === 'production_summary') {
                $headers = [
                    __('Start Date'), __('End Date'), __('Line'), __('Type'), __('Product Type'),
                    __('Total Work Orders'), __('Planned Qty'), __('Produced Qty'), __('Completion Rate').' (%)',
                    __('Completed'), __('In Progress'), __('Pending'), __('Blocked'), __('Cancelled'),
                ];
                $scope = [$period['start'], $period['end'], $line];
                $totals = $this->productionTotals($query);
                $orders = $totals['work_orders'];
                $production = $totals['production'];
                echo "\xEF\xBB\xBF".Csv::row($headers);
                echo Csv::row([
                    ...$scope, __('Total'), '', $orders['total'],
                    $production['total_planned'], $production['total_produced'], $production['completion_rate'],
                    $orders['completed'], $orders['in_progress'], $orders['pending'], $orders['blocked'], $orders['cancelled'],
                ]);
                foreach ($this->products($query)->lazy(200) as $product) {
                    echo Csv::row(array_pad([
                        ...$scope, __('Product'), $product->productType?->name ?? '—',
                        $product->total_orders, (float) $product->planned, (float) $product->produced,
                    ], count($headers), ''));
                }
            } elseif ($type === 'batch_completion') {
                echo "\xEF\xBB\xBF".Csv::row([
                    'Batch ID', 'Batch Number', 'Work Order', 'Product Type', 'Line', 'Target Qty',
                    'Produced Qty', 'Started At', 'Completed At', 'Cycle Time (hours)',
                ]);
                foreach ($this->batchRows($query)->lazyById(200) as $batch) {
                    $row = $this->batchRow($batch);
                    unset($row['cycle_time_minutes']);
                    echo Csv::row($row);
                }
            } else {
                echo "\xEF\xBB\xBF".Csv::row(['Issue ID', 'Title', 'Type', 'Status', 'Work Order', 'Reported At', 'Resolved At', 'Downtime (minutes)']);
                foreach ($this->issueRows($query)->lazyById(200) as $issue) {
                    $row = $this->issueRow($issue);
                    $row['resolved_at'] ??= 'N/A';
                    $row['downtime_minutes'] ??= 'N/A';
                    echo Csv::row($row);
                }
            }
        }, null, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ]);
    }
}
