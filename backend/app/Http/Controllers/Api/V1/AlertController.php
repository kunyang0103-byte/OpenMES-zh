<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Issue;
use App\Models\WorkOrder;
use Illuminate\Http\JsonResponse;

/**
 * Admin alerts for the mobile/tablet app, mirroring the web alerts page
 * (Pages/admin/alerts/Index.jsx). The web page derives the four lists
 * client-side from synced collections; here we compute them server-side:
 * blocking issues, non-blocking (open) issues, overdue work orders, blocked
 * work orders — plus the combined total used for the nav badge.
 */
class AlertController extends Controller
{
    private const OPEN_STATUSES = [Issue::STATUS_OPEN, Issue::STATUS_ACKNOWLEDGED];

    public function index(): JsonResponse
    {
        $issues = Issue::whereIn('status', self::OPEN_STATUSES)->whereHas('issueType', fn ($q) => $q->withTrashed())
            ->where(fn ($q) => $q->whereNull('work_order_id')->orWhereHas('workOrder', fn ($order) => $order->withTrashed()));
        $listIssues = fn (bool $blocking) => (clone $issues)
            ->with(['issueType:id,name', 'workOrder:id,order_no', 'reportedBy:id,name'])
            ->where('blocks_work_order', $blocking)
            ->orderByDesc('created_at')->orderByDesc('id')->limit(500)
            ->get(['id', 'title', 'description', 'status', 'issue_type_id', 'work_order_id', 'reported_by_id', 'blocks_work_order', 'created_at'])
            ->map(fn (Issue $i) => [
                'id' => $i->id,
                'title' => $i->title,
                'description' => $i->description,
                'status' => $i->status,
                'type_name' => optional($i->issueType)->name,
                'is_blocking' => $i->blocks_work_order,
                'order' => $i->workOrder ? ['id' => $i->workOrder->id, 'order_no' => $i->workOrder->order_no] : null,
                'reporter_name' => optional($i->reportedBy)->name,
                'created_at' => optional($i->created_at)->toIso8601String(),
            ]);

        $overdueQuery = WorkOrder::where('due_date', '<', today()->toDateString())
            ->whereNotIn('status', WorkOrder::TERMINAL_STATUSES);
        $overdue = (clone $overdueQuery)->with('line:id,name')
            ->orderBy('due_date')->orderBy('id')->limit(500)
            ->get(['id', 'order_no', 'line_id', 'due_date', 'status'])
            ->map(fn (WorkOrder $o) => [
                'id' => $o->id,
                'order_no' => $o->order_no,
                'line_name' => optional($o->line)->name,
                'due_date' => optional($o->due_date)->toIso8601String(),
                'status' => $o->status,
            ]);

        $blockedQuery = WorkOrder::where('status', WorkOrder::STATUS_BLOCKED);
        $blocked = (clone $blockedQuery)->with('line:id,name')
            ->orderByDesc('updated_at')->orderByDesc('id')->limit(500)
            ->get(['id', 'order_no', 'line_id', 'updated_at'])
            ->map(fn (WorkOrder $o) => [
                'id' => $o->id,
                'order_no' => $o->order_no,
                'line_name' => optional($o->line)->name,
                'updated_at' => optional($o->updated_at)->toIso8601String(),
            ]);

        return response()->json([
            'data' => [
                'blocking_issues' => $listIssues(true),
                'non_blocking_issues' => $listIssues(false),
                'overdue_orders' => $overdue,
                'blocked_orders' => $blocked,
                'total' => $issues->count() + $overdueQuery->count() + $blockedQuery->count(),
            ],
        ]);
    }
}
