<?php

namespace App\Services\Production;

use App\Models\Batch;
use App\Models\Line;
use App\Models\OeeRecord;
use App\Models\ProcessTemplate;
use App\Models\Shift;
use App\Support\ShiftWindow;
use App\Support\TenantContext;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class OeeCalculationService
{
    public static function dailyCacheKey(): string
    {
        $context = app(TenantContext::class);
        $tenant = $context->isEstablished() ? $context->id() : auth()->user()?->tenant_id;

        return 'oee_calculated_'.($tenant ?? 'global').'_'.today()->toDateString();
    }

    public function __construct(
        protected DowntimeService $downtimeService,
    ) {}

    /**
     * Calculate and store OEE for a line on a given date.
     * If shift is provided, calculates per-shift; otherwise whole day.
     */
    public function calculateForDate(Line $line, Carbon $date, ?Shift $shift = null): ?OeeRecord
    {
        $plannedMinutes = $this->getPlannedMinutes($line, $date, $shift);

        if ($plannedMinutes <= 0) {
            return null;
        }

        // Downtimes
        $lossDowntime = $this->downtimeService->getLossMinutes($line->id, $date, $shift?->id);
        $plannedDowntime = $this->downtimeService->getPlannedMinutes($line->id, $date, $shift?->id);

        // Subtract planned downtime from planned time (planned breaks don't count as losses)
        $netPlannedMinutes = $plannedMinutes - $plannedDowntime;
        $operatingMinutes = max(0, $netPlannedMinutes - $lossDowntime);

        // Production data
        $productionData = $this->getProductionData($line, $date, $shift);
        $totalProduced = $productionData['total_produced'];
        $scrapQty = $productionData['scrap_qty'];
        $goodProduced = max(0.0, $totalProduced - $scrapQty);

        // Ideal cycle time
        $idealCycle = $this->getIdealCycleTime($line, $date, $shift);

        // Calculate OEE components
        $availability = $netPlannedMinutes > 0
            ? self::percentage($operatingMinutes / $netPlannedMinutes * 100)
            : null;

        $performance = ($operatingMinutes > 0 && $idealCycle > 0)
            ? self::percentage($totalProduced * $idealCycle / $operatingMinutes * 100)
            : null;

        $quality = $totalProduced > 0
            ? self::percentage($goodProduced / $totalProduced * 100)
            : null;

        $oee = ($availability !== null && $performance !== null && $quality !== null)
            ? self::percentage($availability * $performance * $quality / 10000)
            : null;

        // Store/update record
        return OeeRecord::updateOrCreate(
            [
                'line_id' => $line->id,
                'workstation_id' => null,
                'shift_id' => $shift?->id,
                'record_date' => $date->toDateString(),
            ],
            [
                'tenant_id' => $line->tenant_id,
                'planned_minutes' => $netPlannedMinutes,
                'operating_minutes' => $operatingMinutes,
                'downtime_minutes' => $lossDowntime,
                'ideal_cycle_minutes' => $idealCycle,
                'total_produced' => $totalProduced,
                'good_produced' => $goodProduced,
                'scrap_qty' => $scrapQty,
                'availability_pct' => $availability !== null ? round($availability, 2) : null,
                'performance_pct' => $performance !== null ? round($performance, 2) : null,
                'quality_pct' => $quality !== null ? round($quality, 2) : null,
                'oee_pct' => $oee !== null ? round($oee, 2) : null,
            ]
        );
    }

    private static function percentage(float $value): float
    {
        return min(100.0, max(0.0, $value));
    }

    /** Decimal(8,4) cannot store even a single 10-day cycle. */
    private static function cycleMinutes(float $value): float
    {
        return min(9999.9999, max(0.0, round($value, 4)));
    }

    /**
     * Calculate OEE for all active lines for a given date.
     */
    public function calculateAll(Carbon $date, ?Line $only = null, bool $scheduled = false): array
    {
        $lines = $only ? [$only] : Line::where('is_active', true)->get();
        $records = [];
        // Loaded once: each shift's coverage is then worked out once, not per line.
        $active = Shift::where('is_active', true)->get();

        foreach ($lines as $line) {
            // At 01:00 yesterday's night shift can still be running. Finalize the
            // preceding occurrence on this run and leave the open occurrence for tomorrow.
            if ($scheduled) {
                $prior = $date->copy()->subDay();
                foreach ($this->shiftsSetFor($line, $prior, $active) as $night) {
                    $window = ShiftWindow::startingOn($night, $prior);
                    if ($window->end->gt($date->copy()->startOfDay()) && $window->end->lte(now())
                        && ($record = $this->calculateForDate($line, $prior, $night))) {
                        $records[] = $record;
                    }
                }
            }
            $shifts = $this->shiftsSetFor($line, $date, $active);

            if ($shifts->isEmpty()) {
                // No shifts defined → calculate whole day (assume 8h default)
                $record = $this->calculateForDate($line, $date);
                if ($record) {
                    $records[] = $record;
                }
            } else {
                foreach ($shifts as $shift) {
                    if ($scheduled && ShiftWindow::startingOn($shift, $date)->end->gt(now())) {
                        continue;
                    }
                    $record = $this->calculateForDate($line, $date, $shift);
                    if ($record) {
                        $records[] = $record;
                    }
                }
                $this->deleteReplacedRecords($line, $date, $active, $shifts);
            }
        }

        return $records;
    }

    /**
     * Get planned production minutes for a line/shift/date.
     */
    private function getPlannedMinutes(Line $line, Carbon $date, ?Shift $shift): int
    {
        if ($shift) {
            return $this->shiftDurationMinutes($shift);
        }

        // If no specific shift, check if line has shifts defined
        $shifts = $this->shiftsSetFor($line, $date);

        if ($shifts->isNotEmpty()) {
            return $shifts->sum(fn ($s) => $this->shiftDurationMinutes($s));
        }

        // Default: 8 hours
        return 480;
    }

    /**
     * The active shifts set for this line — its own, or its group's
     * (Shift::coverage) — that count on the date, leaving out those that run on
     * every line. Where the line's own shift overlaps its group's that day,
     * only the narrower one counts: both would plan the same hours twice.
     *
     * A shift also gets a record on its days off, where overtime is booked,
     * unless its hours are already covered by a shift that counts that day.
     */
    private function shiftsSetFor(Line $line, Carbon $date, ?Collection $active = null): Collection
    {
        $active ??= Shift::where('is_active', true)->get();
        $dow = (int) $date->format('N');
        $shifts = Shift::effectiveOn($line->id, $active, plantWide: false, isoDow: $dow);

        $active->filter(fn (Shift $s) => $s->runsOnLine($line->id, plantWide: false) && ! $s->runsOnDay($dow))
            ->sortByDesc(fn (Shift $s) => $s->specificity())
            ->each(function (Shift $off) use ($shifts) {
                if (! $shifts->contains(fn (Shift $s) => $s->clockOverlaps($off))) {
                    $shifts->push($off);
                }
            });

        return $shifts;
    }

    /**
     * Drop the date's records of shifts that gave way to another one: reports
     * add up every row, so these would count the same hours again. Only shifts
     * still set for the line — the record of one since switched off, deleted
     * or moved elsewhere is that day's history and stays.
     */
    private function deleteReplacedRecords(Line $line, Carbon $date, Collection $active, Collection $counted): void
    {
        $replaced = $active->filter(fn (Shift $s) => $s->runsOnLine($line->id, plantWide: false))
            ->pluck('id')
            ->diff($counted->pluck('id'));

        if ($replaced->isEmpty()) {
            return;
        }

        // One by one, so live screens drop the rows too.
        OeeRecord::where('line_id', $line->id)
            ->whereNull('workstation_id')
            ->whereIn('shift_id', $replaced)
            ->whereDate('record_date', $date->toDateString())
            ->get()
            ->each->delete();
    }

    private function shiftDurationMinutes(Shift $shift): int
    {
        $start = Carbon::parse($shift->start_time);
        $end = Carbon::parse($shift->end_time);

        // Handle overnight shifts
        if ($end->lte($start)) {
            $end->addDay();
        }

        return (int) $start->diffInMinutes($end);
    }

    /**
     * Get production quantities for a line on a given date/shift.
     */
    private function getProductionData(Line $line, Carbon $date, ?Shift $shift): array
    {
        $query = Batch::whereHas('workOrder', fn ($q) => $q->where('line_id', $line->id))
            ->where('status', Batch::STATUS_DONE);

        if ($shift) {
            // The occurrence, not the calendar day. A night shift's whereDate
            // and its 22:00–06:00 window intersect to two hours, so everything
            // produced after midnight was dropped — while the downtime side of
            // the same record now covers the full eight. Half-open at the end so
            // a batch landing exactly on the boundary belongs to one shift only.
            $window = ShiftWindow::startingOn($shift, $date);

            $query->where('completed_at', '>=', $window->start)
                ->where('completed_at', '<', $window->end);
        } else {
            $query->whereDate('completed_at', $date);
        }

        $totals = $query->select([
            DB::raw('COALESCE(SUM(produced_qty), 0) as total_produced'),
            DB::raw('COALESCE(SUM(scrap_qty), 0) as scrap_qty'),
        ])->first();

        return [
            'total_produced' => (float) ($totals->total_produced ?? 0),
            'scrap_qty' => (float) ($totals->scrap_qty ?? 0),
        ];
    }

    /**
     * Get ideal cycle time for a line.
     * Priority: 1) Manual on template, 2) Best historical, 3) Estimated from steps
     */
    private function getIdealCycleTime(Line $line, Carbon $date, ?Shift $shift): float
    {
        // Find most common process template used on this line recently
        $templateId = Batch::where('batches.status', Batch::STATUS_DONE)
            ->whereDate('batches.completed_at', '>=', $date->copy()->subDays(30))
            ->join('work_orders', 'batches.work_order_id', '=', 'work_orders.id')
            ->where('work_orders.line_id', $line->id)
            ->whereNull('work_orders.deleted_at')
            ->whereNotNull('work_orders.process_snapshot')
            ->selectRaw("work_orders.process_snapshot->>'template_id' as tpl_id")
            ->groupBy('tpl_id')
            ->orderByRaw('COUNT(*) DESC')
            ->value('tpl_id');

        if ($templateId) {
            $template = ProcessTemplate::find($templateId);

            // 1. Manual ideal cycle time
            if ($template?->ideal_cycle_minutes) {
                return self::cycleMinutes((float) $template->ideal_cycle_minutes);
            }
        }

        // 2. Best historical cycle time (fastest batch in last 30 days).
        // Computed in PHP so this query runs on both Postgres and SQLite (tests).
        $batches = Batch::whereHas('workOrder', fn ($q) => $q->where('line_id', $line->id))
            ->where('status', Batch::STATUS_DONE)
            ->where('produced_qty', '>', 0)
            ->whereDate('completed_at', '>=', $date->copy()->subDays(30))
            ->whereNotNull('started_at')
            ->whereNotNull('completed_at')
            ->get(['started_at', 'completed_at', 'produced_qty']);

        $bestCycle = $batches
            ->map(fn ($b) => $b->started_at->diffInMinutes($b->completed_at) / max(0.0001, (float) $b->produced_qty))
            ->filter(fn ($v) => $v > 0)
            ->min();

        if ($bestCycle !== null && $bestCycle > 0) {
            return self::cycleMinutes((float) $bestCycle);
        }

        // 3. Fallback: sum of estimated step durations
        if (isset($template)) {
            $totalEstimated = $template->steps()->sum('estimated_duration_minutes');
            if ($totalEstimated > 0) {
                return self::cycleMinutes((float) $totalEstimated);
            }
        }

        // Ultimate fallback — 1 minute (to avoid division by zero)
        return 1.0;
    }
}
