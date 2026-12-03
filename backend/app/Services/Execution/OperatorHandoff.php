<?php

namespace App\Services\Execution;

use App\Models\SerialUnit;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\Workstation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class OperatorHandoff
{
    public const PENDING = 'operator_handoff.pending';

    public const CONTEXT = 'operator_handoff.context';

    public function __construct(private ShiftSupport $support) {}

    public function station(User $actor, int $id): ?Workstation
    {
        $station = Workstation::active()->whereHas('line', fn ($line) => $line
            ->where('is_active', true)->where('tenant_id', $actor->tenant_id))->find($id);
        if (! $station) {
            return null;
        }
        if ($actor->isWorkstationAccount()) {
            return (int) $actor->workstation_id === $id ? $station : null;
        }

        return $this->support->permanent($actor, $station->line_id) || $this->support->allows($actor, $station->line_id)
            ? $station : null;
    }

    public function order(User $actor, int $id, bool $lock = false): ?WorkOrder
    {
        $order = $this->support->constrainOrders(WorkOrder::where('tenant_id', $actor->tenant_id), $actor)
            ->when($lock, fn ($query) => $query->lockForUpdate())->find($id);

        return $order && (Gate::forUser($actor)->allows('view', $order)
            || ($actor->checkPermissionTo('view work orders') && $this->support->allows($actor, (int) $order->line_id)))
            ? $order : null;
    }

    public function unit(WorkOrder $order, int $id, bool $lock = false): ?SerialUnit
    {
        return SerialUnit::where('tenant_id', $order->tenant_id)->where('work_order_id', $order->id)
            ->whereIn('id', DB::table('execution_cards')->where('work_order_id', $order->id)->select('serial_unit_id'))
            ->when($lock, fn ($query) => $query->lockForUpdate())->find($id);
    }

    public function step(SerialUnit $unit, int $station, ?int $number = null): ?array
    {
        $card = Execution::card($unit);
        $assignments = app(StationAssignments::class);
        $steps = array_values(array_filter(Execution::readySteps($card, Execution::plan($card->release_id)),
            fn (array $step) => ($number === null || $step['number'] === $number) && $assignments->actual($card, $step) === $station));
        if (count($steps) !== 1) {
            return null;
        }

        return [$card, $steps[0]];
    }

    public function activeUnitAt(User $actor, int $station): ?object
    {
        return DB::table('execution_time_segments as s')
            ->join('execution_time_runs as r', 'r.id', '=', 's.run_id')
            ->join('execution_passes as p', 'p.id', '=', 'r.pass_id')
            ->join('execution_cards as c', 'c.id', '=', 'p.card_id')
            ->where('s.user_id', $actor->id)->where('r.workstation_id', $station)->where('r.state', 'active')
            ->whereNull('s.ended_at')->whereNull('s.superseded_at')->where('s.shift_ends_at', '>', now())
            ->whereNull('p.finished_at')->whereNull('p.invalidated_at')
            ->latest('s.id')->first(['c.work_order_id', 'c.serial_unit_id', 'p.step_no']);
    }

    public function pending(Request $request): bool
    {
        return $request->session()->has(self::PENDING);
    }

    public function context(Request $request): ?array
    {
        $context = $request->session()->get(self::CONTEXT);

        return $context && $context['user_id'] === $request->user()?->id ? $context : null;
    }
}
