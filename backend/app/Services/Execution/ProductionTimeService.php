<?php

namespace App\Services\Execution;

use App\Models\SerialUnit;
use App\Models\User;
use App\Models\Workstation;
use App\Scopes\TenantScope;
use App\Support\ShiftWindow;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class ProductionTimeService
{
    public function start(SerialUnit $unit, object $card, object $pass, int $station, User $actor, string $mode = 'manual'): void
    {
        $now = now()->startOfSecond();
        $run = $this->latest($pass->id, true);
        $window = $this->window((int) $unit->workOrder->line_id, $now);
        $action = 'start';
        if ($run && ! in_array($run->state, ['returned', 'interrupted', 'correction'], true)) {
            Execution::require((int) $run->workstation_id === $station, '计时属于当前认领的实际工位。');
            $newShift = ! $this->sameShift($run, $window);
            if ($newShift || $run->state === 'handoff') {
                Execution::require($mode === 'scan', $newShift ? '请由下一班在本工位扫码接续。' : '请在本工位扫码恢复交接中的作业。');
                $reason = $newShift ? 'shift_end' : 'handoff_takeover';
                $this->close($run, $now, $reason);
                app(StepCrew::class)->close($this->crewForPass($pass), $actor, $reason, $now);
                $action = 'takeover';
            } elseif ($run->state === 'active') {
                if ($this->open($run->id)->where('user_id', $actor->id)->exists()) {
                    return;
                }
                $action = 'join';
            } else {
                Execution::require($run->state === 'paused', '该项作业已结束。');
                $action = 'resume';
            }
        } else {
            $run = (object) ['id' => DB::table('execution_time_runs')->insertGetId([
                'pass_id' => $pass->id, 'workstation_id' => $station, 'coordinator_id' => $actor->id, 'state' => 'active',
                'shift_started_at' => $window->start, 'shift_ends_at' => $window->end, 'created_at' => $now, 'updated_at' => $now,
            ])];
        }

        $this->assertWorkerAvailable($actor->id, $now, $window->end);
        if ($action !== 'join') {
            DB::table('execution_time_runs')->where('id', $run->id)->update([
                'state' => 'active', 'coordinator_id' => $actor->id, 'shift_started_at' => $window->start,
                'shift_ends_at' => $window->end, 'updated_at' => $now, 'revision' => DB::raw('revision + 1'), 'handoff_note' => null,
            ]);
            $this->addSegment($run->id, null, $window, $now, $mode);
        }
        $this->addSegment($run->id, $actor->id, $window, $now, $mode);
        if ($action !== 'join') {
            foreach ($this->crewForPass($pass)->where('workstation_id', $station)->whereNull('checked_out_at')
                ->where('user_id', '!=', $actor->id)->distinct()->orderBy('user_id')->pluck('user_id') as $member) {
                $this->addCrewSegment($run->id, (int) $member, $window, $now);
            }
        }
        $this->event($unit, $pass, $actor, $run->id, $station, $action, ['entry' => $mode]);
    }

    public function coordinator(?object $pass): ?int
    {
        $run = $pass ? $this->latest($pass->id) : null;

        return $run && in_array($run->state, ['active', 'paused', 'handoff'], true) ? (int) $run->coordinator_id : null;
    }

    public function activeCrew(object $pass): array
    {
        $run = $this->latest($pass->id);

        return $run?->state === 'active'
            ? $this->open($run->id)->whereNotNull('user_id')->where('shift_ends_at', '>', now())->pluck('user_id')->all()
            : [];
    }

    public function joinCrew(SerialUnit $unit, object $pass, int $station, int $member): void
    {
        $run = $this->latest($pass->id, true);
        if ($run?->state !== 'active') {
            return;
        }
        $now = now()->startOfSecond();
        $window = $this->window((int) $unit->workOrder->line_id, $now);
        Execution::require((int) $run->workstation_id === $station && $this->sameShift($run, $window), '请先在本工位扫码接续当前班次，再登记协作人员。');
        if (! $this->open($run->id)->where('user_id', $member)->exists()) {
            $this->addCrewSegment($run->id, $member, $window, $now);
        }
    }

    private function addCrewSegment(int $run, int $member, ShiftWindow $window, Carbon $now): void
    {
        $this->assertWorkerAvailable($member, $now, $window->end);
        $this->addSegment($run, $member, $window, $now, 'crew_checkin');
    }

    public function leaveCrew(object $pass, int $member): void
    {
        if ($run = $this->latest($pass->id, true)) {
            $this->close($run, now()->startOfSecond(), 'crew_checkout', $member);
        }
    }

    private function crewForPass(object $pass): Builder
    {
        return DB::table(StepCrew::TABLE)->where(['card_id' => $pass->card_id, 'step_no' => $pass->step_no, 'cycle' => $pass->cycle]);
    }

    public function finish(SerialUnit $unit, object $card, object $pass, int $station, User $actor, Carbon $finishedAt): void
    {
        $run = $this->latest($pass->id, true);
        $window = $this->window((int) $unit->workOrder->line_id, $finishedAt);
        if ($run && ! in_array($run->state, ['returned', 'correction'], true)) {
            Execution::require($run->state !== 'handoff' && $this->sameShift($run, $window), '前班已交接，请先由本班扫码接续。');
            Execution::require($run->state === 'active', '作业计时已暂停，请先恢复再完工。');
            Execution::require((int) $run->workstation_id === $station, '请在实际占用工位完工。');
            $this->close($run, $finishedAt, 'finish');
            $this->setState($run, 'completed', $finishedAt);
            $this->event($unit, $pass, $actor, $run->id, $station, 'finish');
        }
        DB::table('execution_passes')->where('id', $pass->id)->update([
            'completion_shift' => Execution::json($this->shiftSnapshot($window)),
        ]);
        app(StepCrew::class)->close($this->crewForPass($pass), $actor, 'finish', $finishedAt);
    }

    public function returnUnused(object $pass, User $actor): void
    {
        $this->stopPass($pass, $actor, 'returned');
    }

    /** Badge departure closes only the person's time at this station. */
    public function leaveStation(int $stationId, User $actor, Carbon $at, string $reason): void
    {
        $segments = $this->stationParticipation($stationId, $actor)
            ->where('s.started_at', '<=', $at)->orderBy('s.id')
            ->get(['s.id', 's.run_id', 's.shift_ends_at', 'p.step_no', 'p.cycle', 'c.serial_unit_id']);

        foreach ($segments as $segment) {
            $shiftEnd = Carbon::parse($segment->shift_ends_at);
            $updated = DB::table('execution_time_segments')->where('id', $segment->id)
                ->whereNull('ended_at')->whereNull('superseded_at')->update([
                    'ended_at' => $at->min($shiftEnd),
                    'end_reason' => $at->greaterThanOrEqualTo($shiftEnd) ? 'shift_end' : $reason,
                ]);
            if ($updated) {
                $unit = SerialUnit::withoutGlobalScope(TenantScope::class)->findOrFail($segment->serial_unit_id);
                app(StepCrew::class)->close(DB::table(StepCrew::TABLE)->where(['serial_unit_id' => $unit->id,
                    'step_no' => $segment->step_no, 'cycle' => $segment->cycle, 'user_id' => $actor->id, 'workstation_id' => $stationId,
                ]), $actor, $reason, $at->min($shiftEnd));
                $this->event($unit, $segment, $actor, $segment->run_id, $stationId, 'leave', ['reason' => $reason]);
            }
        }
    }

    /** An open run from an earlier shift cannot keep a fresh badge session open. */
    public function participationShiftEnd(int $stationId, User $actor, Carbon $badgeOpenedAt, Carbon $at): ?Carbon
    {
        $shiftEnd = $this->stationParticipation($stationId, $actor)
            ->where('r.state', 'active')->whereNull('p.finished_at')->whereNull('p.invalidated_at')
            ->where('s.started_at', '<=', $at)
            ->where('s.shift_ends_at', '>', $badgeOpenedAt)->max('s.shift_ends_at');

        return $shiftEnd ? Carbon::parse($shiftEnd) : null;
    }

    private function stationParticipation(int $stationId, User $actor): Builder
    {
        return DB::table('execution_time_segments as s')
            ->join('execution_time_runs as r', 'r.id', '=', 's.run_id')
            ->join('execution_passes as p', 'p.id', '=', 'r.pass_id')
            ->join('execution_cards as c', 'c.id', '=', 'p.card_id')
            ->join('serial_units as u', 'u.id', '=', 'c.serial_unit_id')
            ->where('r.workstation_id', $stationId)->where('u.tenant_id', $actor->tenant_id)
            ->where('s.user_id', $actor->id)->whereNull('s.ended_at')->whereNull('s.superseded_at');
    }

    /** The existing quality/issue transaction freezes the same order before ending its clocks. */
    public function interrupt(SerialUnit $unit, object $card, User $actor): void
    {
        $this->interruptCards(DB::table('execution_cards')->where('id', $card->id), $actor);
    }

    public function interruptCards(Builder $cards, User $actor): void
    {
        $passes = DB::table('execution_passes')->whereIn('card_id', (clone $cards)->select('id'))
            ->whereNull('finished_at')->whereNull('invalidated_at')
            ->whereIn('id', DB::table('execution_time_runs')->whereIn('state', ['active', 'paused', 'handoff'])->select('pass_id'))
            ->orderBy('id')->lockForUpdate()->get();
        foreach ($passes as $pass) {
            $this->stopPass($pass, $actor, 'interrupted');
        }
        app(StepCrew::class)->close(DB::table(StepCrew::TABLE)->whereIn('card_id', (clone $cards)->select('id')), $actor, 'interrupted', now());
    }

    private function stopPass(object $pass, User $actor, string $reason): void
    {
        $run = $this->latest($pass->id, true);
        if (! $run || ! in_array($run->state, ['active', 'paused', 'handoff'], true)) {
            return;
        }
        $now = now()->startOfSecond();
        $this->close($run, $now, $reason);
        $this->setState($run, $reason, $now);
        $unit = SerialUnit::findOrFail(DB::table('execution_cards')->where('id', $pass->card_id)->value('serial_unit_id'));
        $this->event($unit, $pass, $actor, $run->id, $run->workstation_id, $reason);
    }

    public function stop(SerialUnit $unit, int $runId, User $actor, string $action, ?string $note, ?int $revision = null, bool $shiftSupport = false): void
    {
        Execution::authorize($actor, Execution::OPERATE);
        $card = Execution::card($unit);
        $run = DB::table('execution_time_runs')->where('id', $runId)->lockForUpdate()->firstOrFail();
        $pass = DB::table('execution_passes')->where('id', $run->pass_id)->where('card_id', $card->id)->firstOrFail();
        if ($shiftSupport) {
            app(ShiftSupport::class)->guardStation($actor, $unit->workOrder->line_id, $run->workstation_id);
        }
        Execution::require(! $pass->finished_at && ! $pass->invalidated_at && (int) $pass->cycle === Execution::stepCycle($card, $pass->step_no)
            && (int) $this->latest($pass->id)?->id === $runId, '作业已结束或已更换认领，请刷新流转卡。');
        if ($run->state === $action) {
            return;
        }
        Execution::require($revision === null || $revision === (int) $run->revision, '作业计时已变化，请刷新流转卡。');

        $myTime = $this->open($runId)->where('user_id', $actor->id);
        $participating = $myTime->exists();
        $coordinating = (int) $run->coordinator_id === $actor->id;
        $now = now()->startOfSecond();
        if ($action === 'leave') {
            if ($participating) {
                $this->close($run, $now, 'leave', $actor->id);
                app(StepCrew::class)->close($this->crewForPass($pass)->where('user_id', $actor->id), $actor, 'leave', $now);
                $this->event($unit, $pass, $actor, $runId, $run->workstation_id, 'leave');
            }

            return;
        }

        Execution::require($participating || $coordinating, '请由参与人员处理暂停或交接。');
        Execution::require($run->state === 'active' || ($run->state === 'paused' && $action === 'handoff'), '当前作业状态已变化，请刷新流转卡。');
        $this->close($run, $now, $action);
        if ($action === 'handoff') {
            app(StepCrew::class)->close($this->crewForPass($pass), $actor, 'handoff', $now);
        }
        $this->setState($run, $action, $now, $action === 'handoff' ? $note : null);
        $this->event($unit, $pass, $actor, $runId, $run->workstation_id, $action, ['note' => $note]);
    }

    public function status(object $card, int $number, User $actor): ?array
    {
        $pass = DB::table('execution_passes')->where(['card_id' => $card->id, 'step_no' => $number, 'cycle' => Execution::stepCycle($card, $number)])
            ->whereNull('invalidated_at')->whereNull('finished_at')->first();
        $run = $pass ? $this->latest($pass->id) : null;
        if (! $run || ! in_array($run->state, ['active', 'paused', 'handoff'], true)) {
            return null;
        }
        $line = Workstation::withTrashed()->findOrFail($run->workstation_id)->line_id;
        $window = $this->window((int) $line, now());
        $active = $this->open($run->id)->whereNotNull('user_id')->where('shift_ends_at', '>', now())->get(['user_id', 'started_at']);
        $sameShift = $this->sameShift($run, $window);
        $participating = $active->contains(fn ($row) => (int) $row->user_id === $actor->id);

        return [
            'id' => $run->id, 'state' => $sameShift ? $run->state : 'awaiting_scan', 'step' => $number,
            'station_id' => $run->workstation_id, 'participating' => $participating, 'revision' => $run->revision,
            'can_stop' => $participating || ((int) $run->coordinator_id === $actor->id && $sameShift),
            'participant_count' => $active->count(), 'handoff_note' => $run->handoff_note,
        ];
    }

    public function window(int $line, Carbon $time): ShiftWindow
    {
        return ShiftWindow::at($line, $time) ?? ShiftWindow::fallbackAround($time);
    }

    public function addSegment(int $runId, ?int $userId, ShiftWindow $window, Carbon $from, string $source, ?Carbon $until = null): int
    {
        return DB::table('execution_time_segments')->insertGetId([
            'run_id' => $runId, 'user_id' => $userId, 'shift_id' => $window->shift?->id,
            'shift_name' => $window->shift?->name ?? ($window->start->hour === 6 ? '白班' : '夜班'),
            'business_date' => $window->businessDate, 'shift_started_at' => $window->start, 'shift_ends_at' => $window->end,
            'started_at' => $from, 'ended_at' => $until, 'source' => $source, 'end_reason' => $until ? 'correction' : null,
        ]);
    }

    public function shiftSnapshot(ShiftWindow $window): array
    {
        return [
            'name' => $window->shift?->name ?? ($window->start->hour === 6 ? '白班' : '夜班'),
            'start' => $window->start->toDateTimeString(), 'end' => $window->end->toDateTimeString(), 'business_date' => $window->businessDate,
        ];
    }

    public function assertWorkerAvailable(int $person, Carbon $from, Carbon $until, ?int $excluding = null): void
    {
        User::whereKey($person)->lockForUpdate()->firstOrFail();
        $overlap = DB::table('execution_time_segments')->where('user_id', $person)->whereNull('superseded_at')
            ->when($excluding, fn (Builder $q) => $q->where('id', '!=', $excluding))
            ->where('started_at', '<', $until)->where('shift_ends_at', '>', $from)
            ->where(fn (Builder $q) => $q->whereNull('ended_at')->orWhere('ended_at', '>', $from))
            ->lockForUpdate()->first(['id']);
        Execution::require($overlap === null, '此人已有重叠的个人工时，请先结束原作业参与或核对补正时间。');
    }

    private function latest(int $pass, bool $lock = false): ?object
    {
        return DB::table('execution_time_runs')->where('pass_id', $pass)->latest('id')
            ->when($lock, fn (Builder $q) => $q->lockForUpdate())->first();
    }

    private function open(int $run): Builder
    {
        return DB::table('execution_time_segments')->where('run_id', $run)->whereNull('ended_at')->whereNull('superseded_at');
    }

    private function sameShift(object $run, ShiftWindow $window): bool
    {
        return $window->start->equalTo(Carbon::parse($run->shift_started_at));
    }

    private function setState(object $run, string $state, Carbon $at, ?string $handoffNote = null): void
    {
        DB::table('execution_time_runs')->where('id', $run->id)->update([
            'state' => $state, 'updated_at' => $at, 'revision' => DB::raw('revision + 1'), 'handoff_note' => $handoffNote,
        ]);
    }

    private function close(object $run, Carbon $at, string $reason, ?int $person = null): void
    {
        $cutoff = Carbon::parse($run->shift_ends_at);
        $this->open($run->id)->when($person, fn (Builder $q) => $q->where('user_id', $person))->update([
            'ended_at' => $at->min($cutoff), 'end_reason' => $at->greaterThanOrEqualTo($cutoff) ? 'shift_end' : $reason,
        ]);
    }

    private function event(SerialUnit $unit, object $pass, User $actor, int $run, int $station, string $action, array $details = []): void
    {
        Execution::event($unit, $actor, 'production_time_'.$action, [
            'step' => $pass->step_no, 'cycle' => $pass->cycle, 'run' => $run, ...$details,
        ], $station);
    }
}
