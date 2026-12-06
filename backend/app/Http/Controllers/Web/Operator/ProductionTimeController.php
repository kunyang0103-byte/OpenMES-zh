<?php

namespace App\Http\Controllers\Web\Operator;

use App\Http\Controllers\Controller;
use App\Models\Line;
use App\Models\WorkOrder;
use App\Services\Execution\Execution;
use App\Services\Execution\ProductionShiftReport;
use App\Services\Execution\ProductionTimeCorrections;
use App\Services\Execution\ProductionTimeService;
use App\Support\UnitSerialisation;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class ProductionTimeController extends Controller
{
    public function index(Request $request, ProductionShiftReport $report, ProductionTimeCorrections $corrections): Response
    {
        $actor = $request->user();
        $review = $corrections->canReview($actor);
        abort_unless($review || Execution::can($actor, Execution::OPERATE), 403);
        $d = $request->validate(['date' => 'nullable|date_format:Y-m-d', 'line' => 'nullable|integer|min:1', 'serial' => 'nullable|string|max:'.UnitSerialisation::IDENTIFIER_MAX_LENGTH]);
        $lines = Line::where('tenant_id', $actor->tenant_id)
            ->when(! $actor->hasAnyRole(['Admin', 'Supervisor']), fn ($query) => $query->whereIn('id', $actor->lines()->select('lines.id')))
            ->orderBy('name')->get(['id', 'name']);
        $line = isset($d['line']) ? $lines->firstWhere('id', (int) $d['line']) : $lines->first();
        abort_if(isset($d['line']) && ! $line, 404);
        $isCorrection = $request->routeIs('operator.production-time.corrections');
        $date = isset($d['date']) ? Carbon::createFromFormat('!Y-m-d', $d['date'])
            : ($line ? \App\Support\ShiftWindow::current($line->id)->start->startOfDay() : today());
        $orders = WorkOrder::where('tenant_id', $actor->tenant_id)->forUser($actor)->whereNotNull('execution_release_id');
        $serial = $d['serial'] ?? null;
        $unit = $isCorrection && $serial ? Execution::lookup($serial, $actor) : null;
        $card = $unit && (clone $orders)->whereKey($unit->work_order_id)->exists()
            ? DB::table('execution_cards')->where('serial_unit_id', $unit->id)->first() : null;
        $passes = [];
        $segments = [];
        if ($card) {
            $plan = collect(Execution::plan($card->release_id)['steps'])->keyBy('number');
            $passes = DB::table('execution_passes')->where('card_id', $card->id)->latest('id')->get()->map(fn ($pass) => [
                'id' => $pass->id, 'step' => $plan[$pass->step_no]['name'], 'cycle' => $pass->cycle, 'finished_at' => $pass->finished_at,
            ]);
            $segments = DB::table('execution_time_segments as s')->join('execution_time_runs as r', 'r.id', '=', 's.run_id')
                ->leftJoin('users as p', 'p.id', '=', 's.user_id')->whereIn('r.pass_id', $passes->pluck('id'))
                ->where(fn ($query) => $query->whereNotNull('s.ended_at')->orWhere('s.shift_ends_at', '<=', now()))
                ->whereNull('s.superseded_at')
                ->when(! $review, fn ($query) => $query->where(fn ($query) => $query->whereNull('s.user_id')->orWhere('s.user_id', $actor->id)))
                ->latest('s.started_at')->get(['s.id', 'r.pass_id', 'p.name as person', 's.started_at', 's.ended_at']);
        }
        $requests = $isCorrection ? DB::table('execution_time_corrections as q')
            ->join('execution_passes as p', 'p.id', '=', 'q.pass_id')->join('execution_cards as c', 'c.id', '=', 'p.card_id')
            ->join('serial_units as u', 'u.id', '=', 'c.serial_unit_id')->join('users as a', 'a.id', '=', 'q.requested_by')
            ->leftJoin('users as b', 'b.id', '=', 'q.reviewed_by')->leftJoin('users as l', 'l.id', '=', 'q.user_id')
            ->whereIn('c.work_order_id', (clone $orders)->select('id'))
            ->when($serial, fn ($query) => $query->where('c.id', $card?->id ?? 0))
            ->when(! $review, fn ($query) => $query->where('q.requested_by', $actor->id))
            ->orderByRaw("case when q.state = 'pending' then 0 else 1 end")->latest('q.id')->limit(100)
            ->get(['q.*', 'u.serial_no', 'u.psn', 'a.name as requester', 'b.name as reviewer', 'l.name as person', 'p.step_no']) : [];

        return Inertia::render('operator/execution/ProductionTime', [
            'mode' => $isCorrection ? 'corrections' : 'report', 'lines' => $lines, 'line' => $line?->id, 'date' => $date->toDateString(),
            'report' => $line && ! $isCorrection ? $report->forDate($line, $actor, $date) : null,
            'serial' => $serial, 'unit' => $card ? ($unit->serial_no ?: $unit->psn) : null, 'passes' => $passes,
            'segments' => $segments, 'requests' => $requests, 'canReview' => $review, 'actorId' => $actor->id,
        ]);
    }

    public function stop(Request $request, ProductionTimeService $time): RedirectResponse
    {
        $d = $request->validate(['serial' => 'required|string|max:'.UnitSerialisation::IDENTIFIER_MAX_LENGTH, 'run_id' => 'required|integer|min:1',
            'revision' => 'required|integer|min:0', 'action' => 'required|in:leave,paused,handoff',
            'note' => 'required_if:action,handoff|nullable|string|max:500']);
        DB::transaction(function () use ($request, $d, $time) {
            $unit = Execution::unit($d['serial'], $request->user(), shiftSupport: true);
            $time->stop($unit, $d['run_id'], $request->user(), $d['action'], $d['note'] ?? null, $d['revision'], shiftSupport: true);
        }, 3);

        return back()->with('success', '作业计时已更新。');
    }

    public function store(Request $request, ProductionTimeCorrections $corrections): RedirectResponse
    {
        $d = $request->validate(['serial' => 'required|string|max:'.UnitSerialisation::IDENTIFIER_MAX_LENGTH, 'pass_id' => 'required|integer|min:1',
            'kind' => 'required|in:person,equipment', 'user_id' => 'nullable|integer|min:1', 'segment_id' => 'nullable|integer|min:1',
            'started_at' => 'required|date_format:Y-m-d\TH:i,Y-m-d\TH:i:s', 'ended_at' => 'required|date_format:Y-m-d\TH:i,Y-m-d\TH:i:s',
            'reason' => 'required|string|max:1000']);
        DB::transaction(function () use ($request, $d, $corrections) {
            $unit = Execution::unit($d['serial'], $request->user());
            $corrections->request($unit, $d['pass_id'], $request->user(), $d);
        }, 3);

        return back()->with('success', '工时补正已提交主管确认。');
    }

    public function review(Request $request, int $correction, ProductionTimeCorrections $corrections): RedirectResponse
    {
        $corrections->authorizeSupervisor($request->user());
        $d = $request->validate(['serial' => 'required|string|max:'.UnitSerialisation::IDENTIFIER_MAX_LENGTH, 'decision' => 'required|in:approve,reject', 'note' => 'required|string|max:1000']);
        DB::transaction(function () use ($request, $d, $correction, $corrections) {
            $unit = Execution::unit($d['serial'], $request->user());
            $corrections->review($unit, $correction, $request->user(), $d['decision'] === 'approve', $d['note']);
        }, 3);

        return back()->with('success', '补正确认已保存。');
    }
}
