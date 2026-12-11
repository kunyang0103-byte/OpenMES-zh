<?php

namespace App\Services\Execution;

use App\Models\SerialUnit;
use App\Models\User;
use App\Scopes\TenantScope;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StepCrew
{
    public const TABLE = 'execution_step_crew_checkins';

    public function __construct(private StationAssignments $assignments, private ProductionTimeService $time) {}

    public function change(SerialUnit $unit, array $data, int $station, User $actor, bool $checkIn, bool $shiftSupport = false): Collection
    {
        return DB::transaction(function () use ($unit, $data, $station, $actor, $checkIn, $shiftSupport) {
            Execution::authorize($actor, Execution::OPERATE);
            abort_unless($actor->isUserAccount() && ! $actor->force_password_change, 403);
            $unit = app(ProcessInspectionService::class)->lockUnit($unit->id, $actor, $shiftSupport);
            $card = Execution::card($unit);
            $number = (int) $data['step'];
            $cycle = Execution::stepCycle($card, $number);
            abort_if((isset($data['release']) && (int) $data['release'] !== (int) $card->release_id)
                || (isset($data['cycle']) && (int) $data['cycle'] !== $cycle), 409, 'The execution release or cycle has changed.');
            $step = Execution::unitStep(Execution::plan($card->release_id), $number);
            $pass = StationActionSequence::pass($card, $step)->first();
            $key = ['card_id' => $card->id, 'step_no' => $number, 'cycle' => $cycle, 'workstation_id' => $station];
            $query = DB::table(self::TABLE)->where($key)->whereNull('checked_out_at');
            if ($checkIn) {
                app(UnitProductionService::class)->station($unit, $number, $station, $actor, shiftSupport: $shiftSupport);
                $this->checkIn($unit, $card, $step, $pass, $actor, $data, $key, $shiftSupport);
            } elseif ($member = (clone $query)->where('user_id', $data['user_id'])->first()) {
                if ($pass) {
                    $this->time->leaveCrew($pass, (int) $member->user_id);
                }
                $this->close((clone $query)->where('id', $member->id), $actor, 'checkout', now());
            }

            return $this->active($card->id, $number, $cycle);
        }, 3);
    }

    private function checkIn(SerialUnit $unit, object $card, array $step, ?object $pass, User $actor, array $data, array $key, bool $shiftSupport): void
    {
        $station = $key['workstation_id'];
        $verifier = app(UnitQualitySignature::class);
        $member = $data['method'] === 'badge'
            ? $verifier->verifyBadge($actor, $data['badge_code'])
            : $verifier->verifyInspectionCredential($actor, (int) $data['user_id'], $data['method'], $data['credential']);
        abort_if(isset($data['user_id']) && (int) $data['user_id'] !== $member->id, 403);
        $primary = $this->time->coordinator($pass) ?? $pass?->started_by ?? $this->assignments->record($card, $step)?->claimed_by;
        Execution::require($member->id !== $actor->id && $member->id !== (int) $primary, '协同或监护人员须与主操作人不同。');
        abort_unless($member->isUserAccount() && ! $member->force_password_change, 403);
        Execution::order($unit->work_order_id, $member, lock: false, shiftSupport: $shiftSupport);
        $this->assignments->qualify($unit->workOrder, $step, $station, $member, shiftSupport: $shiftSupport);
        if ($pass) {
            $this->time->joinCrew($unit, $pass, $station, $member->id);
        }

        $location = [...$key, 'user_id' => $member->id];
        if (DB::table(self::TABLE)->where($location)->whereNull('checked_out_at')->exists()) {
            return;
        }
        $now = now();
        $role = $data['role'] ?? 'assistant';
        $id = DB::table(self::TABLE)->insertGetId([...$location, 'tenant_id' => $unit->tenant_id, 'serial_unit_id' => $unit->id,
            'role' => $role, 'method' => $data['method'], 'checked_in_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
        Execution::event($unit, $actor, 'crew_checked_in', ['step' => $step['number'], 'cycle' => $key['cycle'], 'checkin_id' => $id,
            'user_id' => $member->id, 'role' => $role, 'method' => $data['method']], $station);
    }

    public function active(int $card, int $step, int $cycle): Collection
    {
        return DB::table(self::TABLE.' as c')
            ->leftJoin('users as u', 'u.id', '=', 'c.user_id')
            ->where(['c.card_id' => $card, 'c.step_no' => $step, 'c.cycle' => $cycle])
            ->whereNull('c.checked_out_at')
            ->orderBy('c.id')
            ->get(['c.*', 'u.name as user_name', 'u.username']);
    }

    public function countOperators(SerialUnit $unit, object $card, array $step, ?User $actor, bool $shiftSupport): int
    {
        $pass = StationActionSequence::pass($card, $step)->first();
        $coordinator = $this->time->coordinator($pass);
        $primary = $actor?->id ?? $coordinator ?? $pass?->started_by ?? $this->assignments->record($card, $step)?->claimed_by;
        $station = $this->assignments->actual($card, $step);
        $crew = $this->active($card->id, $step['number'], Execution::stepCycle($card, $step['number']))->where('workstation_id', $station);
        if ($step['timed'] && $pass) {
            $crew = $crew->whereIn('user_id', $this->time->activeCrew($pass));
        }
        $members = User::where('tenant_id', $unit->tenant_id)->whereIn('id', $crew->pluck('user_id'))
            ->where('account_type', 'user')->where('force_password_change', false)->get();
        $count = $members->filter(function (User $member) use ($unit, $step, $station, $primary, $shiftSupport) {
            if ($member->id === (int) $primary) {
                return false;
            }
            try {
                $this->assignments->qualify($unit->workOrder, $step, $station, $member, shiftSupport: $shiftSupport);
            } catch (ValidationException|ModelNotFoundException) {
                return false;
            }

            return true;
        })->count();

        return $count + (int) ($primary !== null);
    }

    public function close(Builder $query, User $actor, string $reason, Carbon $at): void
    {
        foreach ($query->whereNull('checked_out_at')->orderBy('id')->lockForUpdate()->get() as $member) {
            if (! DB::table(self::TABLE)->where('id', $member->id)->whereNull('checked_out_at')
                ->update(['checked_out_at' => $at, 'updated_at' => $at])) {
                continue;
            }
            $unit = SerialUnit::withoutGlobalScope(TenantScope::class)->where('tenant_id', $member->tenant_id)->findOrFail($member->serial_unit_id);
            Execution::event($unit, $actor, 'crew_checked_out', ['step' => $member->step_no, 'cycle' => $member->cycle,
                'checkin_id' => $member->id, 'user_id' => $member->user_id, 'role' => $member->role, 'reason' => $reason], $member->workstation_id);
        }
    }
}
