<?php

namespace App\Services\Quality;

use App\Models\Issue;
use App\Models\IssueType;
use App\Models\SerialUnit;
use App\Models\Shift;
use App\Models\User;
use App\Models\WorkOrder;
use App\Services\Execution\Execution;
use App\Services\IssueService;
use App\Support\InspectionPermissions;
use Illuminate\Support\Facades\DB;

class ExecutionIssueRouting
{
    public const AREAS = [
        'quality' => Execution::QUALITY,
        'engineering' => Execution::ENGINEER,
        'warehouse' => InspectionPermissions::RECEIVE,
        'equipment' => 'manage maintenance events',
        'planning' => 'create work orders',
    ];

    public const CAUSES = ['quality', 'engineering', 'warehouse', 'equipment'];

    public const IMPACTS = ['unit', 'line', 'delivery'];

    public static function areas(User $actor): array
    {
        return array_keys(array_filter(self::AREAS, fn ($permission) => Execution::can($actor, $permission)));
    }

    public function route(SerialUnit $unit, WorkOrder $order, array $data, User $actor): array
    {
        Execution::require(! in_array($unit->status, SerialUnit::TERMINAL_STATUSES, true), '终态整机从追溯记录办理，现场待办只接收在制异常。');
        $query = Issue::query()->open()->where('work_order_id', $order->id);
        $owner = $data['owner_area'];
        $impact = $data['impact'];
        $routing = DB::table('execution_issue_routing')->where('serial_unit_id', $unit->id)->where('owner_area', $owner);
        $existing = (clone $query)->whereIn('id', (clone $routing)->select('issue_id'))->latest('id')->first();
        if (! empty($data['existing_issue_id'])) {
            $selected = $query->findOrFail($data['existing_issue_id']);
            Execution::require(! $existing || $selected->id === $existing->id, '该整机已有同一归口的未结待办。');
            $existing = $selected;
        }

        // A native quality hold/rework is already a quality queue item.
        if (! $existing && $owner === 'quality' && $impact === 'unit') {
            $card = DB::table('execution_cards')->where('serial_unit_id', $unit->id)->first();
            if ($card && (Execution::holds($card)->exists() || Execution::openRework($card))) {
                return ['existing_quality_work' => true];
            }
        }

        $type = fn () => IssueType::where('tenant_id', $actor->tenant_id)->active()->findOrFail($data['issue_type_id']);
        $issue = $existing ?? app(IssueService::class)->createIssue([
            'work_order_id' => $order->id, 'issue_type_id' => $type()->id,
            'source' => $owner === 'quality' ? Issue::SOURCE_IN_PROCESS : null,
            'blocks_work_order' => false, 'blocks_line' => false,
            'title' => $data['title'], 'description' => $data['description'], 'reported_by_id' => $actor->id,
        ]);
        $prior = DB::table('execution_issue_routing')->where('issue_id', $issue->id)->lockForUpdate()->first();
        if ($prior) {
            Execution::require($prior->serial_unit_id === $unit->id && $prior->owner_area === $owner, '该待办已关联另一台设备或其他归口。');
            if ($impact !== 'unit' && $prior->impact !== $impact) {
                DB::table('execution_issue_routing')->where('issue_id', $issue->id)->update(['impact' => $impact]);
                Execution::event($unit, $actor, 'issue_escalated', ['issue' => $issue->id, 'impact' => $impact]);
            }

            return ['issue_id' => $issue->id, 'reused' => true];
        }

        DB::table('execution_issue_routing')->insert([
            'issue_id' => $issue->id, 'serial_unit_id' => $unit->id, 'owner_area' => $owner, 'impact' => $impact,
            'origin_shift_id' => Shift::current($order->line_id)?->id, 'created_at' => now(),
        ]);
        Execution::event($unit, $actor, 'issue_routed', ['issue' => $issue->id, 'owner_area' => $owner, 'impact' => $impact]);

        return ['issue_id' => $issue->id, 'reused' => $existing !== null];
    }

    public function queue(User $actor)
    {
        $areas = self::areas($actor);
        $query = DB::table('execution_issue_routing as r')
            ->join('issues as i', 'r.issue_id', '=', 'i.id')
            ->join('serial_units as u', 'u.id', '=', 'r.serial_unit_id')
            ->join('work_orders as o', 'o.id', '=', 'i.work_order_id')
            ->leftJoin('shifts as s', 's.id', '=', 'r.origin_shift_id')
            ->where('u.tenant_id', $actor->tenant_id)->where('o.tenant_id', $actor->tenant_id)
            ->whereNull('i.deleted_at')->whereIn('i.status', [Issue::STATUS_OPEN, Issue::STATUS_ACKNOWLEDGED])
            ->where(fn ($q) => $q->whereIn('r.owner_area', $areas)
                ->when(in_array('planning', $areas, true), fn ($q) => $q->orWhereIn('r.impact', ['line', 'delivery'])));

        return $query->orderByDesc('r.created_at')->select([
            'r.issue_id', 'r.owner_area', 'r.impact', 's.name as shift', 'r.created_at', 'i.title', 'i.description',
            'u.serial_no', 'u.psn', 'o.order_no',
        ])->paginate(50);
    }
}
