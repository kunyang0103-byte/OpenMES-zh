<?php

namespace App\Services\Execution;

use App\Models\User;
use App\Models\WorkOrder;
use Illuminate\Support\Collection;

class ProductionDispatchQueue
{
    public function __construct(private UnitWorklist $worklist) {}

    public function forOrders(Collection $orders, User $actor): array
    {
        $rows = $orders->whereNotNull('execution_release_id')->where('tenant_id', $actor->tenant_id)->values();
        $result = ['ready' => [], 'waiting' => []];
        foreach ($rows as $order) {
            $desk = $this->worklist->forOrder($order, $actor);
            $task = $desk['tasks'][0] ?? null;
            $shortages = array_column($desk['shortages'], 'code');
            $materialWait = $desk['material_waits'][0] ?? null;
            $launch = $desk['can_launch'] && $shortages === [];
            $row = ['id' => $order->id, 'order_no' => $order->order_no, 'href' => $task['href'] ?? $desk['url']];
            if ($task || $launch) {
                $result['ready'][] = $row + ['reason' => $task ? $task['identifier'].' · '.$task['action'] : '待上线'];
            } else {
                $unitShortages = implode('、', array_column($materialWait['shortages'] ?? [], 'code'));
                $reason = $desk['blocker'] ?? match (true) {
                    $order->status === WorkOrder::STATUS_PENDING => '等待工单接收',
                    $shortages !== [] => '产线缺少已签收物料 · '.implode('、', $shortages),
                    $materialWait !== null => $materialWait['identifier'].' · '.$materialWait['place'].' 缺料 '.$unitShortages,
                    collect($desk['units'])->contains(fn ($unit) => $unit['status'] === 'blocked') => '整机有待处理的质量冻结',
                    default => '等待前置工序、签认或当前岗位可执行的任务',
                };
                $result['waiting'][] = $row + ['reason' => $reason];
            }
        }

        return $result;
    }
}
