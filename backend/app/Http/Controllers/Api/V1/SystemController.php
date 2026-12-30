<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Middleware\DynamicCors;
use App\Http\Requests\Api\V1\UpdateSystemSettingRequest;
use App\Models\DashboardWidget;
use App\Models\MachineConnection;
use App\Models\WorkOrder;
use App\Rules\VisibleToCaller;
use App\Scopes\TenantScope;
use App\Services\ModuleManager;
use App\Services\OctaneReloader;
use App\Support\CurrencyRegistry;
use App\Support\ProductionFlow;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Laravel\Octane\Events\RequestTerminated;
use Laravel\Octane\Octane;

class SystemController extends Controller
{
    // ── Settings (key/value) ────────────────────────────────────────────────

    public function listSettings(Request $request): JsonResponse
    {
        abort_unless($request->user()->hasRole('Admin') && $request->user()->tenant_id === null,
            403, '仅平台管理员可访问全局设置。');
        $rows = DB::table('system_settings')->orderBy('key')->get()
            ->map(fn ($r) => [
                'key' => $r->key,
                'value' => json_decode($r->value, true),
                'description' => $r->description,
                'updated_at' => $r->updated_at,
            ])->values();

        return response()->json(['data' => $rows]);
    }

    public function showSetting(Request $request, string $key): JsonResponse
    {
        abort_unless($request->user()->hasRole('Admin') && $request->user()->tenant_id === null,
            403, '仅平台管理员可访问全局设置。');
        $row = DB::table('system_settings')->where('key', $key)->first();
        if (! $row) {
            return response()->json(['message' => 'Setting not found'], 404);
        }

        return response()->json(['data' => [
            'key' => $row->key,
            'value' => json_decode($row->value, true),
            'description' => $row->description,
            'updated_at' => $row->updated_at,
        ]]);
    }

    public function updateSetting(UpdateSystemSettingRequest $request, string $key): JsonResponse
    {
        abort_unless($request->user()->tenant_id === null, 403, '仅平台管理员可修改全局设置。');
        $row = DB::table('system_settings')->where('key', $key)->first();
        if (! $row) {
            return response()->json(['message' => 'Setting not found'], 404);
        }
        if ($key === CurrencyRegistry::SETTING_KEY) {
            // Same path as Settings → System: relabels amounts in the old currency.
            CurrencyRegistry::change($request->input('value'));
        } else {
            DB::table('system_settings')->where('key', $key)->update([
                'value' => json_encode($request->input('value')),
                'updated_at' => now(),
            ]);
        }
        ProductionFlow::forget();
        Cache::forget(DynamicCors::CACHE_KEY);

        return response()->json([
            'message' => 'Setting updated',
            'data' => [
                'key' => $key,
                'value' => $request->input('value'),
            ],
        ]);
    }

    // ── Modules registration ────────────────────────────────────────────────

    public function listModules(Request $request, ModuleManager $manager): JsonResponse
    {
        if (! $request->user()->hasRole('Admin')) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        return response()->json(['data' => $manager->discover()->values()]);
    }

    public function enableModule(Request $request, ModuleManager $manager, string $name): JsonResponse
    {
        if (! $request->user()->hasRole('Admin')) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        if (! preg_match('/^[A-Za-z0-9_-]+$/', $name)) {
            return response()->json(['message' => 'Invalid module name'], 422);
        }

        $module = $manager->discover()->firstWhere('name', $name);
        if (! $module) {
            return response()->json(['message' => "Module {$name} not found"], 404);
        }

        $requiresCore = $manager->manifest($name)['requires_core'] ?? null;
        if (! $manager->coreSatisfies($requiresCore)) {
            return response()->json([
                'message' => sprintf(
                    'Module "%s" requires OpenMES %s; this installation is %s.',
                    $module['display_name'] ?? $name,
                    (string) $requiresCore,
                    (string) config('version.current')
                ),
            ], 422);
        }

        $manager->enable($name);
        $this->reloadModuleWorkers();

        return response()->json(['message' => "Module {$name} enabled"]);
    }

    public function disableModule(Request $request, ModuleManager $manager, string $name): JsonResponse
    {
        if (! $request->user()->hasRole('Admin')) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        if (! preg_match('/^[A-Za-z0-9_-]+$/', $name)) {
            return response()->json(['message' => 'Invalid module name'], 422);
        }

        $module = $manager->discover()->firstWhere('name', $name);
        if (! $module) {
            return response()->json(['message' => "Module {$name} not found"], 404);
        }

        $manager->disable($name);
        $this->reloadModuleWorkers();

        return response()->json(['message' => "Module {$name} disabled"]);
    }

    private function reloadModuleWorkers(): void
    {
        foreach (['config:clear', 'route:clear'] as $command) {
            try {
                Artisan::call($command);
            } catch (\Throwable) {
                // Non-fatal
            }
        }

        if (app()->runningUnitTests()) {
            if (app()->bound(OctaneReloader::class)) {
                app(OctaneReloader::class)->reload();

                return;
            }

            if (class_exists(Octane::class)) {
                Event::listen(RequestTerminated::class, function () {
                    app(OctaneReloader::class)->reload();
                });
            }

            return;
        }

        if (class_exists(Octane::class) && (isset($_SERVER['LARAVEL_OCTANE']) || config('app.laravel_octane'))) {
            Event::listen(RequestTerminated::class, function () {
                app(OctaneReloader::class)->reload();
            });

            return;
        }

        app(OctaneReloader::class)->reload();
    }

    // ── Schedule (calendar aggregate) ───────────────────────────────────────

    public function schedule(Request $request): JsonResponse
    {
        if (! $request->user()->hasAnyRole(['Admin', 'Supervisor'])) {
            abort(403, 'Unauthorized');
        }

        $request->validate([
            'from' => ['required', 'date'],
            'to' => ['required', 'date'],
            'line_id' => ['bail', 'nullable', 'integer', new VisibleToCaller(
                fn () => TenantScope::linesFor($request->user()->tenant_id, $request->user())
            )],
            'type' => ['nullable', 'in:maintenance,work_order,all'],
        ]);

        $from = $request->input('from');
        $to = $request->input('to');
        $lineId = $request->input('line_id');
        $type = $request->input('type', 'all');

        $events = collect();

        if ($type === 'all' || $type === 'maintenance') {
            $events = $events->concat(
                TenantScope::maintenanceFor($request->user())
                    ->whereBetween('scheduled_at', [$from, $to])
                    ->when($lineId, fn ($q) => $q->where('line_id', $lineId))
                    ->orderBy('scheduled_at')->orderByDesc('id')->limit(2000)
                    ->get(['id', 'line_id', 'title', 'scheduled_at', 'completed_at', 'status'])
                    ->map(fn ($e) => [
                        'type' => 'maintenance',
                        'id' => $e->id,
                        'line_id' => $e->line_id,
                        'title' => $e->title,
                        'starts_at' => $e->scheduled_at?->toIso8601String(),
                        'ends_at' => $e->completed_at?->toIso8601String(),
                        'status' => $e->status,
                        'color' => $e->status === 'completed' ? '#16a34a' : ($e->status === 'cancelled' ? '#94a3b8' : '#d97706'),
                    ])
            );
        }

        if ($type === 'all' || $type === 'work_order') {
            $events = $events->concat(
                TenantScope::ordersFor($request->user()->tenant_id, $request->user())
                    ->whereBetween('due_date', [$from, $to])
                    ->when($lineId, fn ($q) => $q->where('line_id', $lineId))
                    ->orderBy('due_date')->orderByDesc('id')->limit(2000)
                    ->get(['id', 'order_no', 'line_id', 'due_date', 'end_date', 'status'])
                    ->map(fn ($wo) => [
                        'type' => 'work_order',
                        'id' => $wo->id,
                        'line_id' => $wo->line_id,
                        'title' => "{$wo->order_no}",
                        'starts_at' => $wo->due_date?->toIso8601String(),
                        // end_date (added by 2026_05_18_100001 migration) is the
                        // scheduled span end. Fall back to due_date itself when
                        // missing so consumers always have a usable range.
                        'ends_at' => ($wo->end_date ?? $wo->due_date)?->toIso8601String(),
                        'status' => $wo->status,
                        'color' => match ($wo->status) {
                            WorkOrder::STATUS_DONE => '#16a34a',
                            WorkOrder::STATUS_BLOCKED, WorkOrder::STATUS_REJECTED, WorkOrder::STATUS_CANCELLED => '#dc2626',
                            WorkOrder::STATUS_IN_PROGRESS => '#2563eb',
                            default => '#94a3b8',
                        },
                    ])
            );
        }

        return response()->json(['data' => $events->sortBy('starts_at')->values()]);
    }

    // ── Dashboard widgets (enable/order config) ─────────────────────────────

    /**
     * List enabled dashboard widgets in sort order. Lets the mobile dashboard
     * mirror the layout configured via the web admin's Dashboard Setup page.
     */
    public function dashboardWidgets(Request $request): JsonResponse
    {
        abort_unless($request->user()->hasRole('Admin'), 403, '仅管理员可查看看板组件配置。');

        $widgets = DashboardWidget::query()
            ->where('enabled', true)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get(['id', 'widget_id', 'name', 'zone', 'description', 'source', 'module_name', 'enabled', 'sort_order', 'config'])
            ->map(fn ($w) => [
                'id' => $w->id,
                'widget_id' => $w->widget_id,
                'name' => $w->name,
                'zone' => $w->zone,
                'description' => $w->description,
                'source' => $w->source,
                'module_name' => $w->module_name,
                'enabled' => (bool) $w->enabled,
                'sort_order' => (int) $w->sort_order,
                'config' => $w->config,
            ]);

        return response()->json(['data' => $widgets]);
    }

    // ── Alerts dashboard ────────────────────────────────────────────────────

    public function alertsCounts(Request $request): JsonResponse
    {
        if (! $request->user()->hasAnyRole(['Admin', 'Supervisor'])) {
            return response()->json(['message' => 'Forbidden'], 403);
        }
        $issues = TenantScope::openIssuesFor($request->user())->count();
        $maintenance = TenantScope::maintenanceFor($request->user())->whereIn('status', ['pending', 'in_progress'])->count();
        $machinesOffline = MachineConnection::where('is_active', true)
            ->whereIn('status', ['error', 'disconnected'])->count();

        // Web AlertController categories — keep mobile + web in lockstep.
        $overdueOrders = TenantScope::ordersFor($request->user()->tenant_id, $request->user())->whereNotNull('due_date')
            ->where('due_date', '<', today()->toDateString())
            ->whereNotIn('status', WorkOrder::TERMINAL_STATUSES)
            ->count();
        $blockedOrders = TenantScope::ordersFor($request->user()->tenant_id, $request->user())->where('status', WorkOrder::STATUS_BLOCKED)->count();
        $blockingIssues = TenantScope::openIssuesFor($request->user())
            ->where('blocks_work_order', true)
            ->count();

        return response()->json([
            'data' => [
                'issues' => $issues,
                'maintenance' => $maintenance,
                'machines' => $machinesOffline,
                'overdue_orders' => $overdueOrders,
                'blocked_orders' => $blockedOrders,
                'blocking_issues' => $blockingIssues,
                'total' => $issues + $maintenance + $machinesOffline
                    + $overdueOrders + $blockedOrders + $blockingIssues,
            ],
        ]);
    }

    public function alerts(Request $request): JsonResponse
    {
        if (! $request->user()->hasAnyRole(['Admin', 'Supervisor'])) {
            return response()->json(['message' => 'Forbidden'], 403);
        }
        $type = $request->query('type', 'all');
        $alerts = collect();

        if ($type === 'all' || $type === 'issue') {
            $alerts = $alerts->concat(
                TenantScope::openIssuesFor($request->user())
                    ->with('issueType:id,name,severity')
                    ->orderByDesc('reported_at')
                    ->limit(50)
                    ->get()
                    ->map(fn ($i) => [
                        'type' => 'issue',
                        'id' => $i->id,
                        'title' => $i->title ?? $i->issueType?->name ?? 'Issue',
                        'severity' => $i->issueType?->severity ?? 'MEDIUM',
                        'status' => $i->status,
                        'created_at' => $i->reported_at?->toIso8601String(),
                        'link' => "/issues/{$i->id}",
                    ])
            );
        }

        if ($type === 'all' || $type === 'maintenance') {
            $alerts = $alerts->concat(
                TenantScope::maintenanceFor($request->user())->whereIn('status', ['pending', 'in_progress'])
                    ->orderByDesc('scheduled_at')
                    ->limit(50)
                    ->get()
                    ->map(fn ($e) => [
                        'type' => 'maintenance',
                        'id' => $e->id,
                        'title' => $e->title,
                        'severity' => $e->event_type === 'corrective' ? 'HIGH' : 'MEDIUM',
                        'status' => $e->status,
                        'created_at' => $e->scheduled_at?->toIso8601String(),
                        'link' => "/maintenance-events/{$e->id}",
                    ])
            );
        }

        if ($type === 'all' || $type === 'machine_offline') {
            $alerts = $alerts->concat(
                MachineConnection::where('is_active', true)
                    ->whereIn('status', ['error', 'disconnected'])
                    ->orderByDesc('last_connected_at')->orderByDesc('id')->limit(500)
                    ->get(['id', 'name', 'protocol', 'status', 'last_connected_at'])
                    ->map(fn ($c) => [
                        'type' => 'machine_offline',
                        'id' => $c->id,
                        'title' => "{$c->name} ({$c->protocol})",
                        'severity' => 'HIGH',
                        'status' => $c->status,
                        'created_at' => $c->last_connected_at?->toIso8601String(),
                        'link' => "/connectivity/connections/{$c->id}",
                    ])
            );
        }

        if ($type === 'all' || $type === 'overdue_order') {
            $alerts = $alerts->concat(
                TenantScope::ordersFor($request->user()->tenant_id, $request->user())->with('line:id,name')
                    ->whereNotNull('due_date')
                    ->where('due_date', '<', today()->toDateString())
                    ->whereNotIn('status', WorkOrder::TERMINAL_STATUSES)
                    ->orderBy('due_date')
                    ->orderByDesc('id')->limit(500)
                    ->get(['id', 'order_no', 'line_id', 'due_date', 'status'])
                    ->map(fn ($w) => [
                        'type' => 'overdue_order',
                        'id' => $w->id,
                        'title' => $w->order_no.($w->line ? ' · '.$w->line->name : ''),
                        'severity' => $w->due_date && $w->due_date->diffInDays(now()) > 2 ? 'CRITICAL' : 'HIGH',
                        'status' => $w->status,
                        'created_at' => $w->due_date?->toIso8601String(),
                        'link' => "/work-orders/{$w->id}",
                    ])
            );
        }

        if ($type === 'all' || $type === 'blocked_order') {
            $alerts = $alerts->concat(
                TenantScope::ordersFor($request->user()->tenant_id, $request->user())->with('line:id,name')
                    ->where('status', WorkOrder::STATUS_BLOCKED)
                    ->orderByDesc('updated_at')
                    ->orderByDesc('id')->limit(500)
                    ->get(['id', 'order_no', 'line_id', 'updated_at', 'status'])
                    ->map(fn ($w) => [
                        'type' => 'blocked_order',
                        'id' => $w->id,
                        'title' => $w->order_no.($w->line ? ' · '.$w->line->name : ''),
                        'severity' => 'HIGH',
                        'status' => $w->status,
                        'created_at' => $w->updated_at?->toIso8601String(),
                        'link' => "/work-orders/{$w->id}",
                    ])
            );
        }

        if ($type === 'all' || $type === 'blocking_issue') {
            $alerts = $alerts->concat(
                TenantScope::openIssuesFor($request->user())
                    ->where('blocks_work_order', true)
                    ->with('issueType:id,name,severity')
                    ->orderByDesc('reported_at')->orderByDesc('id')->limit(500)
                    ->get(['id', 'title', 'issue_type_id', 'status', 'reported_at'])
                    ->map(fn ($i) => [
                        'type' => 'blocking_issue',
                        'id' => $i->id,
                        'title' => $i->title ?? $i->issueType?->name ?? 'Blocking issue',
                        'severity' => 'CRITICAL',
                        'status' => $i->status,
                        'created_at' => $i->reported_at?->toIso8601String(),
                        'link' => "/issues/{$i->id}",
                    ])
            );
        }

        return response()->json(['data' => $alerts->sortByDesc('created_at')->values()]);
    }

    // ── Update Check ────────────────────────────────────────────────────────

    public function updateCheck(Request $request): JsonResponse
    {
        abort_unless($request->user()->hasRole('Admin'), 403, '仅管理员可检查系统更新。');

        $current = config('version.current', 'v0.30.0');

        return response()->json([
            'data' => [
                'current_version' => $current,
                'latest_version' => $current,
                'update_available' => false,
                'release_notes_url' => null,
            ],
        ]);
    }
}
