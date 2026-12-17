<?php

namespace App\Http\Controllers\Api\Mes\Core;

use App\Exports\ShiftTimeReportExport;
use App\Http\Controllers\Api\Mes\Concerns\RespondsWithMesJson;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Mes\Core\ShiftReportRequest;
use App\Http\Requests\Api\Mes\Core\ShiftSettingsRequest;
use App\Models\ExecutionShiftStaffing;
use App\Models\Line;
use App\Models\SerialUnit;
use App\Models\Shift;
use App\Models\User;
use App\Models\WorkOrder;
use App\Services\Execution\Execution;
use App\Services\Execution\ProductionShiftReport;
use App\Services\Execution\ProductionTimeCorrections;
use App\Support\DownloadName;
use App\Support\ShiftWindow;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\Response;

class ShiftReportController extends Controller
{
    use RespondsWithMesJson;

    public function index(ShiftReportRequest $request, ProductionShiftReport $reports): JsonResponse
    {
        return $this->ok($this->buildReport($request->user(), $request->validated(), $reports));
    }

    public function export(ShiftReportRequest $request, ProductionShiftReport $reports): Response
    {
        $report = $this->buildReport($request->user(), $request->validated(), $reports);
        $export = new ShiftTimeReportExport($report);
        $name = DownloadName::safe("shift-time-{$report['line']['code']}-{$report['business_date']}");
        $headers = ['Cache-Control' => 'private, no-store'];
        if ($request->validated('format', 'xlsx') === 'csv') {
            return response()->streamDownload(function () use ($export) {
                $stream = fopen('php://output', 'wb');
                fwrite($stream, "\xEF\xBB\xBF");
                $sheet = $export->segmentsSheet();
                fputcsv($stream, $sheet->headings(), ',', '"', '');
                foreach ($sheet->array() as $row) {
                    fputcsv($stream, $row, ',', '"', '');
                }
                fclose($stream);
            }, $name.'.csv', [...$headers, 'Content-Type' => 'text/csv; charset=UTF-8']);
        }

        return Excel::download($export, $name.'.xlsx', null, $headers)->setPrivate();
    }

    private function buildReport(User $actor, array $data, ProductionShiftReport $reports): array
    {
        $line = Line::where('tenant_id', $actor->tenant_id)->findOrFail($data['line_id']);
        $this->authorize('view', $line);
        $day = $data['business_date'] ?? $data['date'];
        $date = Carbon::parse($day);
        $schedule = Shift::forActiveTenantLines($actor->tenant_id);
        $eligible = Shift::effectiveOn($line->id, $schedule, isoDow: $date->isoWeekday());
        $selected = isset($data['shift_id']) ? $schedule->firstWhere('id', $data['shift_id']) : null;
        abort_if(isset($data['shift_id']) && ! $selected?->runsOnLine($line->id), 404);
        $filter = $selected?->name ?? $data['shift'] ?? null;
        $report = $reports->forDate($line, $actor, $date);
        $staffing = ExecutionShiftStaffing::where([
            'tenant_id' => $actor->tenant_id, 'line_id' => $line->id, 'business_date' => $day,
        ])->get()->keyBy('shift_name');

        $pending = $this->corrections($actor)->where('w.line_id', $line->id)->where('x.state', 'pending')
            ->leftJoin('execution_time_segments as s', 's.id', '=', 'x.segment_id')
            ->where('x.started_at', '>=', $date)->where('x.started_at', '<', $date->copy()->addDays(2))
            ->orderBy('x.started_at')->orderBy('x.id')->addSelect('s.business_date', 's.shift_name')->get();
        $visiblePending = $pending->filter(function ($row) use ($line, $schedule, $day, $filter) {
            $at = Carbon::parse($row->started_at);
            $window = ShiftWindow::at($line->id, $at, $schedule) ?? ShiftWindow::fallbackAround($at);
            $shiftName = $window->shift?->name ?? ($window->start->hour === 6 ? ExecutionShiftStaffing::DEFAULT_SHIFT : "\u{591C}\u{73ED}");

            return ($row->business_date ?? $window->businessDate) === $day
                && ($filter === null || ($row->shift_name ?? $shiftName) === $filter);
        })->values();

        $shifts = collect($report['shifts'])->keyBy(fn (array $shift) => $this->iso($shift['start']));
        foreach ($eligible as $shift) {
            $ref = WallboardController::shiftRef(ShiftWindow::startingOn($shift, $date));
            if (! $shifts->has($ref['start'])) {
                $shifts->put($ref['start'], [
                    ...$ref, 'segments' => [], 'workers' => [], 'equipment' => [],
                    'completed_steps' => 0, 'completed_units' => 0, 'pending' => 0, 'recorded_man_seconds' => 0,
                ]);
            }
        }
        $rows = $shifts->sortKeys()->when($filter !== null, fn ($rows) => $rows->where('name', $filter))
            ->map(function (array $shift) use ($staffing, $schedule, $line, $day) {
                $shiftStaffing = $staffing->get($shift['name']);
                $window = ShiftWindow::at($line->id, Carbon::parse($shift['start']), $schedule);
                $id = $shift['id'] ?? $shiftStaffing?->shift_id ?? $window?->shift?->id;
                $multiplier = (float) ($shiftStaffing?->crew_multiplier ?? 1);
                $labor = (int) $shift['recorded_man_seconds'];
                $adjusted = (int) round($labor * $multiplier, 0, PHP_ROUND_HALF_UP);

                return [
                    'shift' => ['id' => $id, 'name' => $shift['name'], 'start' => $this->iso($shift['start']),
                        'end' => $this->iso($shift['end']), 'business_date' => $day],
                    'crew_multiplier' => $multiplier, 'staffing_id' => $shiftStaffing?->id,
                    'staffing_version' => $shiftStaffing ? WallboardController::version($shiftStaffing) : null,
                    ...Arr::only($shift, ['completed_steps', 'completed_units', 'pending', 'workers', 'equipment']),
                    'segments' => collect($shift['segments'])->map(fn ($row) => [
                        ...Arr::only($row, ['id', 'pass_id', 'user_id', 'order_no', 'serial_no', 'psn', 'cycle', 'source', 'end_reason', 'state']),
                        'work_order_no' => $row['order_no'], 'workstation_code' => $row['station_code'], 'user_name' => $row['person'],
                        'station_id' => $row['workstation_id'], 'step' => $row['step_no'],
                        'started_at' => $this->iso($row['started_at']), 'ended_at' => $this->iso($row['ended_at']),
                    ])->values(),
                    'labor_seconds' => $labor, 'crew_adjusted_labor_seconds' => $adjusted,
                    'recorded_man_hours' => round($labor / 3600, 2),
                    'crew_adjusted_man_hours' => round($adjusted / 3600, 2),
                ];
            })->values();
        $alerts = fn ($items) => collect($items)->map(fn ($row) => [
            ...(array) $row, 'started_at' => $this->iso(((array) $row)['started_at']), 'ended_at' => $this->iso(((array) $row)['ended_at']),
        ])->values();

        return [
            'line' => $line->only('id', 'code', 'name'), 'business_date' => $day, 'shifts' => $rows,
            'recorded_man_hours' => round($rows->sum('labor_seconds') / 3600, 2),
            'crew_adjusted_man_hours' => round($rows->sum('crew_adjusted_labor_seconds') / 3600, 2),
            'issues' => $alerts($report['issues']), 'holds' => $alerts($report['holds']),
            'pending_corrections' => $visiblePending->map(fn ($row) => $this->present($row)),
        ];
    }

    public function store(ShiftReportRequest $request, ProductionTimeCorrections $corrections): JsonResponse
    {
        $data = $request->validated();
        $actor = $request->user();
        $row = DB::transaction(function () use ($data, $actor, $corrections) {
            if (isset($data['serial'])) {
                $unit = Execution::unit($data['serial'], $actor);
            } else {
                $unit = SerialUnit::where('tenant_id', $actor->tenant_id)->findOrFail($data['serial_unit_id']);
                Execution::order($unit->work_order_id, $actor);
                $unit = SerialUnit::where('tenant_id', $actor->tenant_id)->lockForUpdate()->findOrFail($unit->id);
            }
            $id = $corrections->request($unit, $data['pass_id'], $actor, $data);

            return $this->corrections($actor)->where('x.id', $id)->firstOrFail();
        }, 3);

        return $this->ok($this->present($row), status: 201);
    }

    public function approve(ShiftReportRequest $request, int $id, ProductionTimeCorrections $corrections): JsonResponse
    {
        return $this->review($request->user(), $id, $corrections, true, $request->validated('note', ''));
    }

    public function reject(ShiftSettingsRequest $request, int $id, ProductionTimeCorrections $corrections): JsonResponse
    {
        return $this->review($request->user(), $id, $corrections, false, $request->validated('note'));
    }

    private function review(User $actor, int $id, ProductionTimeCorrections $corrections, bool $approve, string $note): JsonResponse
    {
        $corrections->authorizeSupervisor($actor);

        return DB::transaction(function () use ($actor, $id, $note, $approve, $corrections) {
            $row = $this->corrections($actor)->where('x.id', $id)->firstOrFail();
            $unit = SerialUnit::where('tenant_id', $actor->tenant_id)->findOrFail($row->serial_unit_id);
            Execution::order($unit->work_order_id, $actor);
            $unit = SerialUnit::where('tenant_id', $actor->tenant_id)->lockForUpdate()->findOrFail($unit->id);
            abort_if((int) $row->requested_by === $actor->id || (int) $row->user_id === $actor->id, 403);
            $current = DB::table('execution_time_corrections')->where('id', $id)->lockForUpdate()->firstOrFail();
            if ($current->state === ($approve ? 'rejected' : 'approved')) {
                return $this->fail('STATE_CONFLICT', $approve ? '该工时补正已被驳回。' : '该工时补正已通过审批。', 409);
            }
            $corrections->review($unit, $id, $actor, $approve, $note);

            return $this->ok($this->present($this->corrections($actor)->where('x.id', $id)->firstOrFail()));
        }, 3);
    }

    private function corrections(User $actor): Builder
    {
        $orders = WorkOrder::where('tenant_id', $actor->tenant_id)->forUser($actor)->select('work_orders.id');

        return DB::table('execution_time_corrections as x')
            ->join('execution_passes as p', 'p.id', '=', 'x.pass_id')
            ->join('execution_cards as c', 'c.id', '=', 'p.card_id')
            ->join('serial_units as u', 'u.id', '=', 'c.serial_unit_id')
            ->join('work_orders as w', 'w.id', '=', 'c.work_order_id')
            ->leftJoin('users as requester', fn ($join) => $join->on('requester.id', 'x.requested_by')->where('requester.tenant_id', $actor->tenant_id))
            ->leftJoin('users as worker', fn ($join) => $join->on('worker.id', 'x.user_id')->where('worker.tenant_id', $actor->tenant_id))
            ->leftJoin('workstations as station', fn ($join) => $join->on('station.id', 'x.workstation_id')->on('station.line_id', 'w.line_id'))
            ->select('x.*', 'c.serial_unit_id', 'requester.name as requested_by_name', 'worker.name as user_name',
                'w.order_no as work_order_no', 'u.serial_no', 'u.psn', 'station.code as workstation_code')
            ->where('u.tenant_id', $actor->tenant_id)->whereColumn('u.work_order_id', 'w.id')->whereIn('w.id', $orders);
    }

    private function present(object $row): array
    {
        return [
            ...Arr::only((array) $row, ['id', 'pass_id', 'workstation_id', 'user_id', 'segment_id', 'requested_by', 'state', 'reason', 'reviewed_by', 'review_note']),
            'requested_by_name' => $row->requested_by_name, 'user_name' => $row->user_name,
            'work_order_no' => $row->work_order_no, 'serial_no' => $row->serial_no ?? $row->psn,
            'workstation_code' => $row->workstation_code,
            'started_at' => $this->iso($row->started_at), 'ended_at' => $this->iso($row->ended_at),
            'reviewed_at' => $this->iso($row->reviewed_at),
        ];
    }

    private function iso(?string $date): ?string
    {
        $timezone = config('app.timezone');

        return $date === null ? null : Carbon::parse($date, $timezone)->setTimezone($timezone)->toIso8601String();
    }
}
