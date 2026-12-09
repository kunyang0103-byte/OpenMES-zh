<?php

namespace App\Services\Execution;

use App\Models\SerialUnit;
use App\Models\User;
use App\Support\ShiftWindow;
use Carbon\Carbon;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ProductionTimeCorrections
{
    public function __construct(private ProductionTimeService $time) {}

    public function request(SerialUnit $unit, int $passId, User $actor, array $input): int
    {
        $card = Execution::card($unit);
        $pass = $this->pass($card, $passId);
        $segment = null;
        if ($input['segment_id'] ?? null) {
            $segment = DB::table('execution_time_segments as s')->join('execution_time_runs as r', 'r.id', '=', 's.run_id')
                ->where('r.pass_id', $passId)->where('s.id', $input['segment_id'])->first(['s.*', 'r.workstation_id']);
            Execution::require($segment && ! $segment->superseded_at
                && ($segment->ended_at || Carbon::parse($segment->shift_ends_at)->lessThanOrEqualTo(now())),
                '该时段仍在运行或已经被更正。');
        }
        $person = $segment ? $segment->user_id : ($input['kind'] === 'equipment' ? null : ($input['user_id'] ?? $actor->id));
        if (($person !== null && (int) $person !== $actor->id) || ! Execution::can($actor, Execution::OPERATE)) {
            $this->authorizeSupervisor($actor);
        }
        if ($person !== null) {
            User::where('tenant_id', $actor->tenant_id)->where('account_type', '!=', 'workstation')->findOrFail($person);
        }
        $from = $this->plantTime($input['started_at']);
        $until = $this->plantTime($input['ended_at']);
        $this->validateBounds($unit, $card, $pass, $from, $until, $segment);
        $station = $segment?->workstation_id ?? $this->recordedStation($card, $pass);
        $details = ['pass_id' => $passId, 'workstation_id' => $station, 'user_id' => $person,
            'segment_id' => $segment?->id, 'started_at' => $from, 'ended_at' => $until,
            'requested_by' => $actor->id, 'state' => 'pending'];
        $existing = DB::table('execution_time_corrections')->where($details)->value('id');
        if ($existing !== null) {
            return (int) $existing;
        }
        $id = DB::table('execution_time_corrections')->insertGetId([...$details, 'reason' => $input['reason'],
            'created_at' => now(), 'updated_at' => now()]);
        Execution::event($unit, $actor, 'production_time_correction_requested', ['correction' => $id, 'step' => $pass->step_no], $station);

        return (int) $id;
    }

    public function review(SerialUnit $unit, int $correctionId, User $actor, bool $approve, string $note): void
    {
        $this->authorizeSupervisor($actor);
        $card = Execution::card($unit);
        $row = DB::table('execution_time_corrections')->where('id', $correctionId)->lockForUpdate()->firstOrFail();
        $pass = $this->pass($card, $row->pass_id);
        Execution::require((int) $row->requested_by !== $actor->id && (int) $row->user_id !== $actor->id, '请由其他主管确认这项补正。');
        if ($row->state !== 'pending') {
            return;
        }

        $result = $approve ? $this->apply($unit, $card, $pass, $row, $actor) : null;
        DB::table('execution_time_corrections')->where('id', $row->id)->update([
            'state' => $approve ? 'approved' : 'rejected', 'reviewed_by' => $actor->id, 'review_note' => $note,
            'reviewed_at' => now(), 'result_id' => $result, 'updated_at' => now(),
        ]);
        Execution::event($unit, $actor, $approve ? 'production_time_correction_approved' : 'production_time_correction_rejected',
            ['correction' => $row->id, 'step' => $pass->step_no], $row->workstation_id);
    }

    public function canReview(User $actor): bool
    {
        return Execution::can($actor, Execution::SUPERVISE);
    }

    public function authorizeSupervisor(User $actor): void
    {
        abort_unless($this->canReview($actor), 403);
    }

    private function apply(SerialUnit $unit, object $card, object $pass, object $row, User $actor): int
    {
        $segment = $row->segment_id ? DB::table('execution_time_segments')->where('id', $row->segment_id)->lockForUpdate()->firstOrFail() : null;
        Execution::require(! $segment?->superseded_at, '该时段已由其他补正代替，请驳回并重新核对。');
        $from = $this->plantTime($row->started_at);
        $until = $this->plantTime($row->ended_at);
        $window = $this->validateBounds($unit, $card, $pass, $from, $until, $segment);

        if ($row->user_id) {
            $this->time->assertWorkerAvailable($row->user_id, $from, $until, $row->segment_id);
        } else {
            $overlap = DB::table('execution_time_segments as s')->join('execution_time_runs as r', 'r.id', '=', 's.run_id')
                ->where('r.pass_id', $pass->id)->where('r.workstation_id', $row->workstation_id)->whereNull('s.user_id')->whereNull('s.superseded_at')
                ->when($row->segment_id, fn ($q) => $q->where('s.id', '!=', $row->segment_id))
                ->where('s.started_at', '<', $until)->where('s.shift_ends_at', '>', $from)
                ->where(fn ($q) => $q->whereNull('s.ended_at')->orWhere('s.ended_at', '>', $from))->exists();
            Execution::require(! $overlap, '本工序已有重叠的设备占用记录。');
        }

        if ($segment) {
            DB::table('execution_time_segments')->where('id', $segment->id)->update(['superseded_at' => now()]);

            return DB::table('execution_time_segments')->insertGetId([
                ...Arr::only((array) $segment, ['run_id', 'user_id', 'shift_id', 'shift_name', 'business_date', 'shift_started_at', 'shift_ends_at']),
                'started_at' => $from, 'ended_at' => $until, 'source' => 'correction', 'end_reason' => 'correction',
            ]);
        }

        $run = DB::table('execution_time_runs')->where('pass_id', $pass->id)
            ->where('workstation_id', $row->workstation_id)->latest('id')->value('id');
        $run ??= DB::table('execution_time_runs')->insertGetId(['pass_id' => $pass->id, 'workstation_id' => $row->workstation_id,
            'coordinator_id' => $actor->id, 'state' => 'correction', 'shift_started_at' => $window->start, 'shift_ends_at' => $window->end,
            'created_at' => now(), 'updated_at' => now()]);

        return $this->time->addSegment($run, $row->user_id, $window, $from, 'correction', $until);
    }

    private function validateBounds(SerialUnit $unit, object $card, object $pass, Carbon $from, Carbon $until, ?object $segment): ?ShiftWindow
    {
        $end = $pass->finished_at ?? $pass->invalidated_at;
        Execution::require($from->lessThan($until) && $until->lessThanOrEqualTo(now())
            && $from->greaterThanOrEqualTo($this->plantTime($card->created_at))
            && (! $end || $until->lessThanOrEqualTo($this->plantTime($end))), '补正区间须在整机上线之后、该工序结束之前。');
        if ($segment) {
            Execution::require($from->greaterThanOrEqualTo($this->plantTime($segment->shift_started_at))
                && $until->lessThanOrEqualTo($this->plantTime($segment->shift_ends_at)),
                '补正已有时段时必须使用原班次。另一个班次请另行登记。');

            return null;
        }
        $window = $this->time->window((int) $unit->workOrder->line_id, $from);
        Execution::require($until->lessThanOrEqualTo($window->end), '请按实际班次拆分补正区间。');

        return $window;
    }

    private function plantTime(string $value): Carbon
    {
        $timezone = config('app.timezone');

        return Carbon::parse($value, $timezone)->setTimezone($timezone);
    }

    private function pass(object $card, int $id): object
    {
        return DB::table('execution_passes')->where('card_id', $card->id)->where('id', $id)->firstOrFail();
    }

    private function recordedStation(object $card, object $pass): int
    {
        $station = DB::table('execution_time_runs')->where('pass_id', $pass->id)->latest('id')->value('workstation_id');
        if (! $station && Schema::hasTable('execution_station_claims')) {
            $station = DB::table('execution_station_claims')->where(['card_id' => $card->id, 'step_no' => $pass->step_no, 'cycle' => $pass->cycle])
                ->latest('id')->value('workstation_id');
        }

        return (int) ($station ?? Execution::step(Execution::plan($card->release_id), $pass->step_no)['station']);
    }
}
