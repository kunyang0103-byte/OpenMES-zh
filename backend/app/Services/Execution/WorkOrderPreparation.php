<?php

namespace App\Services\Execution;

use App\Models\SerialUnit;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\Workstation;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class WorkOrderPreparation
{
    public const KIND = 'order_preparation';

    public function complete(WorkOrder $order, int $releaseId, string $action, int $station, User $actor, bool $shiftSupport = false): void
    {
        Execution::authorize($actor, Execution::OPERATE);
        DB::transaction(function () use ($order, $releaseId, $action, $station, $actor, $shiftSupport) {
            $order = Execution::order($order->id, $actor, shiftSupport: $shiftSupport);
            $activeRelease = $order->execution_release_id === $releaseId || DB::table('execution_cards as c')
                ->join('execution_releases as r', 'r.id', '=', 'c.release_id')
                ->where(['c.work_order_id' => $order->id, 'r.work_order_id' => $order->id, 'c.release_id' => $releaseId])
                ->whereNull('c.completed_at')
                ->whereIn('c.serial_unit_id', SerialUnit::where('tenant_id', $actor->tenant_id)
                    ->where('work_order_id', $order->id)->whereNotIn('status', SerialUnit::TERMINAL_STATUSES)->select('id'))
                ->exists();
            Execution::require($activeRelease, '工单锁定版本已更新，请重新打开流转卡。');
            $plan = Execution::plan($releaseId);
            $actions = $this->actions($plan);
            $item = $actions->get($action);
            Execution::require($item !== null, '此动作不属于本工单贴码前的准备要求。');
            $step = $item['step'];
            Execution::require(Workstation::active()->where('line_id', $order->line_id)
                ->whereHas('line', fn ($line) => $line->where('tenant_id', $actor->tenant_id)->where('is_active', true))
                ->whereKey($station)->exists(), '工位未启用或不属于本工单产线。');
            app(StationAssignments::class)->qualify($order, $step, $station, $actor, shiftSupport: $shiftSupport);
            $records = $this->records($releaseId);
            if ($prior = $records->get($action)) {
                Execution::require((int) $prior->performed_by === $actor->id && (int) $prior->workstation_id === $station,
                    '本项准备已由其他人员或工位完成。');

                return;
            }
            Execution::require(in_array($order->status, [WorkOrder::STATUS_ACCEPTED, WorkOrder::STATUS_IN_PROGRESS], true), '请先接收有效的逐台工单。');
            $order->assertProductionAvailable();
            $next = $actions->keys()->first(fn ($key) => ! $records->has($key));
            Execution::require($action === $next, '请按锁定路线先完成上一项工单准备。');
            DB::table('execution_order_preparations')->insert([
                'release_id' => $releaseId, 'action_key' => $action, 'step_no' => $step['number'],
                'workstation_id' => $station, 'performed_by' => $actor->id, 'performed_at' => now(),
            ]);
        }, 3);
    }

    public function assertComplete(int $releaseId, array $plan): void
    {
        $actions = $this->actions($plan);
        if ($actions->isNotEmpty()) {
            Execution::require($actions->keys()->diff($this->records($releaseId)->keys())->isEmpty(), '请先完成锁定工艺中的贴码前工单准备。');
        }
    }

    public function forTraveler(int $releaseId, array $plan): array
    {
        $actions = $this->actions($plan);
        $records = $actions->isEmpty() ? collect() : $this->records($releaseId);
        $next = $actions->keys()->first(fn ($key) => ! $records->has($key));

        return $actions->map(function ($item, $key) use ($records, $next) {
            $record = $records->get($key);

            return [
                'id' => $key, 'name' => $item['action']['name'], 'text' => $item['action']['parameters']['text'],
                'step' => $item['step'], 'current' => $key === $next, 'person' => $record?->person,
                'workstation' => $record?->station, 'performed_at' => $record ? Carbon::parse($record->performed_at)->toIso8601String() : null,
            ];
        })->values()->all();
    }

    private function actions(array $plan): Collection
    {
        $items = [];
        foreach ($plan['steps'] as $step) {
            foreach ($step['actions'] ?? [] as $action) {
                if ($action['kind'] === UnitLabelService::KIND) {
                    return collect($items);
                }
                if ($action['kind'] === self::KIND) {
                    $items[$action['id']] = compact('step', 'action');
                }
            }
        }

        return collect();
    }

    private function records(int $releaseId): Collection
    {
        return DB::table('execution_order_preparations as p')->where('p.release_id', $releaseId)
            ->join('users as u', 'u.id', '=', 'p.performed_by')->join('workstations as w', 'w.id', '=', 'p.workstation_id')
            ->get(['p.*', 'u.name as person', 'w.name as station'])->keyBy('action_key');
    }
}
