<?php

namespace App\Services\Execution;

use App\Models\User;
use App\Models\WorkOrder;
use Illuminate\Support\Collection;

class ProductionDispatchQueue
{
    public function __construct(private UnitWorklist $worklist) {}

    public function forOrders(Collection $orders, User $actor, ?int $station = null, bool $qualityOnly = false): array
    {
        $rows = $orders->whereNotNull('execution_release_id')->where('tenant_id', $actor->tenant_id)->values();
        $result = ['ready' => [], 'waiting' => []];
        foreach ($rows as $order) {
            $desk = $this->worklist->forOrder($order, $actor, $station, $qualityOnly);
            $task = collect($desk['tasks'])->firstWhere('reinspection', true) ?? $desk['tasks'][0] ?? null;
            $shortages = $qualityOnly ? [] : array_column($desk['shortages'], 'code');
            $materialWait = $qualityOnly ? null : ($desk['material_waits'][0] ?? null);
            $launch = $desk['can_launch'] && $shortages === [];
            $preparation = $qualityOnly ? null : $desk['pending_preparation'];
            $destination = $desk['url'].($station === null ? '' : '?'.http_build_query(['workstation' => $station]));
            $launchUrl = $destination.($station === null ? '?' : '&').'launch=1';
            $row = ['id' => $order->id, 'order_no' => $order->order_no,
                'href' => $task['href'] ?? match (true) {
                    $preparation !== null => $destination.'#order-preparation',
                    $launch => $launchUrl,
                    $materialWait !== null => $materialWait['href'],
                    default => $destination,
                }];
            if ($task || $launch || $desk['preparation_stations'] !== []) {
                $result['ready'][] = $row + ['reason' => match (true) {
                    $task !== null => $task['identifier'].' · '.(($task['reinspection'] ?? false) ? '返工复检 · ' : '').$task['action'],
                    $preparation !== null => '待工单准备 · '.$preparation['name'],
                    default => $desk['requires_unit_label'] ? '待贴标' : '待上线',
                }];
            } else {
                $unitShortages = implode('、', array_column($materialWait['shortages'] ?? [], 'code'));
                $reason = $desk['blocker'] ?? match (true) {
                    $order->status === WorkOrder::STATUS_PENDING => '等待工单接收',
                    $preparation !== null => '等待贴码前工单准备 · '.$preparation['name'],
                    $shortages !== [] => '产线缺少已签收物料 · '.implode('、', $shortages),
                    $materialWait !== null => $materialWait['identifier'].' · '.$materialWait['place'].' 缺料 '.$unitShortages,
                    collect($desk['units'])->contains(fn ($unit) => $unit['status'] === 'blocked') => '整机有待处理的质量冻结',
                    $qualityOnly => '等待工序、检测结果或本人有效工位授权',
                    default => '等待前置工序、签认或当前岗位可执行的任务',
                };
                $result['waiting'][] = $row + ['reason' => $reason];
            }
        }

        return $result;
    }
}
