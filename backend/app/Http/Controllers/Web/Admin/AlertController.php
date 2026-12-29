<?php

namespace App\Http\Controllers\Web\Admin;

use App\Http\Controllers\Controller;
use App\Models\WorkOrder;
use App\Scopes\TenantScope;
use Inertia\Inertia;

class AlertController extends Controller
{
    public function index()
    {
        // The page live-syncs entirely from synced collections (issues_all,
        // issue_types, work_orders_all, lines_all, users) and derives the
        // blocking / non-blocking / overdue / blocked lists client-side, so
        // state changes appear without a refresh. No server props needed.
        return Inertia::render('admin/alerts/Index');
    }

    /**
     * JSON endpoint for real-time polling.
     */
    public function check()
    {
        return response()->json([
            'total' => static::totalCount(),
            'latest_issue_at' => TenantScope::openIssuesFor(auth()->user())
                ->max('created_at'),
        ]);
    }

    /**
     * Returns total alert count for navbar badge (the `nav.alertCount` fallback).
     *
     * "Overdue" is a due date before `today()`, which runs in the plant timezone
     * (TimezoneRegistry::apply). The live badge recomputes this in the browser —
     * keep resources/js/lib/alerts.js in step with any change to this rule.
     */
    public static function totalCount(): int
    {
        $actor = auth()->user();
        $allOpenIssues = TenantScope::openIssuesFor($actor)->count();
        $orders = TenantScope::ordersFor($actor?->tenant_id, $actor);

        $overdue = (clone $orders)->whereNotNull('due_date')
            ->whereDate('due_date', '<', today())
            ->whereNotIn('status', WorkOrder::TERMINAL_STATUSES)
            ->count();

        $blocked = $orders->where('status', WorkOrder::STATUS_BLOCKED)->count();

        return $allOpenIssues + $overdue + $blocked;
    }
}
