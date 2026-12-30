<?php

namespace App\Services\Quality;

use App\Enums\IssueDisposition;
use App\Models\Issue;
use App\Models\IssueAction;
use App\Models\User;
use App\Models\WorkOrder;
use App\Scopes\TenantScope;
use App\Support\TenantContext;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Aggregations for the non-conformance module (#11): a Pareto distribution of
 * issues by type, a disposition breakdown, open-by-type counts and the overdue
 * corrective/preventive action count. Reused by the report page and the
 * dashboard widgets.
 */
class NonConformanceReportService
{
    /**
     * Pareto of non-conformances by issue type over a window: count + summed
     * non-conforming quantity per type, sorted desc by count, with the running
     * cumulative percentage (the classic 80/20 view).
     */
    public function pareto(Carbon $from, Carbon $to): array
    {
        $issues = $this->visibleIssues()->with('issueType:id,name')
            ->whereBetween('reported_at', [$from, $to])
            ->get(['id', 'issue_type_id', 'non_conforming_qty', 'reported_at']);

        $types = $issues
            ->groupBy('issue_type_id')
            ->map(function (Collection $rows) {
                $type = $rows->first()->issueType;

                return [
                    'issue_type_id' => $type?->id,
                    'name' => $type?->name ?? __('Unknown'),
                    'count' => $rows->count(),
                    'nc_qty' => round((float) $rows->sum('non_conforming_qty'), 2),
                ];
            })
            ->sortByDesc('count')
            ->values();

        $total = (int) $types->sum('count');
        $running = 0;

        $types = $types->map(function (array $row) use ($total, &$running) {
            $running += $row['count'];
            $row['pct'] = $total > 0 ? round(($row['count'] / $total) * 100, 2) : 0.0;
            $row['cumulative_pct'] = $total > 0 ? round(($running / $total) * 100, 2) : 0.0;

            return $row;
        })->values();

        return [
            'total_count' => $total,
            'total_nc_qty' => round((float) $issues->sum('non_conforming_qty'), 2),
            'types' => $types->all(),
        ];
    }

    /**
     * Count of issues per disposition (#11) — drives the disposition summary
     * widget. Returns every disposition key (including zero buckets).
     */
    public function dispositionSummary(?Carbon $from = null, ?Carbon $to = null): array
    {
        $query = $this->visibleIssues();
        if ($from && $to) {
            $query->whereBetween('reported_at', [$from, $to]);
        }

        $counts = $query->selectRaw('disposition, COUNT(*) as total')
            ->groupBy('disposition')
            ->pluck('total', 'disposition');

        $summary = [];
        foreach (IssueDisposition::values() as $value) {
            $summary[$value] = (int) ($counts[$value] ?? 0);
        }

        return $summary;
    }

    /**
     * Open (OPEN/ACKNOWLEDGED) non-conformances grouped by issue type — drives
     * the "open non-conformances by type" widget.
     *
     * @return array<int, array{name: string, count: int}>
     */
    public function openByType(): array
    {
        return $this->visibleIssues()->with('issueType:id,name')
            ->open()
            ->get(['id', 'issue_type_id'])
            ->groupBy('issue_type_id')
            ->map(fn (Collection $rows) => [
                'name' => $rows->first()->issueType?->name ?? __('Unknown'),
                'count' => $rows->count(),
            ])
            ->sortByDesc('count')
            ->values()
            ->all();
    }

    /**
     * Count of outstanding corrective/preventive actions past their due date.
     */
    public function overdueActionsCount(): int
    {
        return IssueAction::overdue()->whereIn('issue_id', $this->visibleIssues()->select('id'))->count();
    }

    /** Issues have no tenant column. Every populated ownership link must be visible. */
    public function visibleIssues(?User $actor = null): Builder
    {
        $actor ??= auth()->user();
        $tenant = $actor?->tenant_id ?? app(TenantContext::class)->id();
        $orders = WorkOrder::where('tenant_id', $tenant)->when($actor, fn ($q) => $q->forUser($actor))->select('id');
        $lines = TenantScope::linesFor($tenant, $actor)->select('id');

        return Issue::query()
            ->where(fn ($q) => $q->whereNull('work_order_id')->orWhereIn('work_order_id', $orders))
            ->where(fn ($q) => $q->whereNull('batch_step_id')->orWhereHas('batchStep.batch',
                fn ($batch) => $batch->whereIn('work_order_id', $orders)))
            ->where(fn ($q) => $q->whereNull('production_downtime_id')->orWhereHas('productionDowntime',
                fn ($stop) => $stop->where('tenant_id', $tenant)->whereIn('line_id', $lines)))
            ->where(fn ($q) => $q->whereNull('material_id')->orWhereHas('material', fn ($m) => $m->where('tenant_id', $tenant)))
            ->where(fn ($q) => $q->whereNull('issue_type_id')->orWhereHas('issueType', fn ($type) => $type->where('tenant_id', $tenant)))
            ->where(fn ($q) => $q->whereNotNull('work_order_id')->orWhereNotNull('batch_step_id')->orWhereNotNull('production_downtime_id')
                ->orWhereNotNull('material_id')->orWhereHas('reportedBy', fn ($reporter) => $reporter->withTrashed()->where('tenant_id', $tenant))
                ->orWhere(fn ($fallback) => $fallback->whereNull('reported_by_id')
                    ->when($tenant !== null, fn ($linked) => $linked->whereNotNull('issue_type_id'))));
    }
}
