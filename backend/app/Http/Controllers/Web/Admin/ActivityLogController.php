<?php

namespace App\Http\Controllers\Web\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\RequestLog;
use App\Models\User;
use App\Support\Csv;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Inertia\Inertia;

class ActivityLogController extends Controller
{
    /**
     * Per-source safety cap when merging.
     */
    protected const SOURCE_LIMIT = 200;

    /**
     * Per-source safety cap on CSV export.
     */
    protected const EXPORT_LIMIT = 5000;

    /**
     * Display a unified timeline of audit_logs + request_logs.
     */
    public function index(Request $request)
    {
        abort_unless($request->user() !== null, 403);

        [$from, $to] = $this->resolveRange($request);

        $source = $request->input('source');
        $userId = $request->input('user_id');
        $action = $request->input('action');
        $entityType = $request->input('entity_type');

        $audits = collect();
        $requests = collect();

        // Audit logs (Tier A + Tier C — login/logout/login_failed inherit this table)
        if ($source !== 'request') {
            $auditQuery = AuditLog::with('user')
                ->where('tenant_id', $request->user()->tenant_id)
                ->whereBetween('created_at', [$from, $to]);

            if ($userId) {
                $auditQuery->where('user_id', $userId);
            }
            if ($action) {
                $auditQuery->where('action', $action);
            }
            if ($entityType) {
                $auditQuery->where('entity_type', $entityType);
            }

            $audits = $auditQuery->orderByDesc('created_at')
                ->limit(self::SOURCE_LIMIT)
                ->get()
                ->map(function (AuditLog $log) {
                    foreach (['before_state', 'after_state'] as $field) {
                        if (is_array($log->{$field})) {
                            $log->setAttribute($field, $this->redactSensitive($log->{$field}));
                        }
                    }
                    $log->setAttribute('source', 'audit');

                    return $log;
                });
        }

        // Request logs (Tier B)
        if ($source !== 'audit') {
            // If user filtered to a specific entity_type or audit action, hide requests
            // (those filters do not apply to request_logs).
            $skipRequests = $entityType || $action;

            if (! $skipRequests) {
                $requestQuery = RequestLog::with('user')
                    ->whereHas('user', fn ($u) => $u->withTrashed()->where('tenant_id', $request->user()->tenant_id))
                    ->whereBetween('created_at', [$from, $to]);

                if ($userId) {
                    $requestQuery->where('user_id', $userId);
                }

                $requests = $requestQuery->orderByDesc('created_at')
                    ->limit(self::SOURCE_LIMIT)
                    ->get()
                    ->map(function (RequestLog $log) {
                        $log->setAttribute('source', 'request');

                        return $log;
                    });
            }
        }

        // PHP merge — simpler than SQL union and dialect-agnostic.
        $merged = $audits->concat($requests)
            ->sortByDesc(fn ($row) => $row->created_at?->timestamp ?? 0)
            ->values();

        $perPage = 50;
        $page = max(1, (int) $request->input('page', 1));
        $total = $merged->count();

        $logs = new LengthAwarePaginator(
            $merged->slice(($page - 1) * $perPage, $perPage)->values(),
            $total,
            $perPage,
            $page,
            [
                'path' => $request->url(),
                'query' => $request->query(),
            ]
        );

        // Lookups for the filter dropdowns
        $users = User::orderBy('name')->get(['id', 'name']);
        $actions = AuditLog::query()->where('tenant_id', $request->user()->tenant_id)->distinct()->pluck('action')->filter()->sort()->values();
        $entityTypes = AuditLog::query()->where('tenant_id', $request->user()->tenant_id)->distinct()->pluck('entity_type')->filter()->sort()->values();

        return Inertia::render('admin/logs/Activity', [
            'logs' => $logs,
            'users' => $users,
            'actions' => $actions,
            'entityTypes' => $entityTypes,
            'filters' => [
                'from' => $from->format('Y-m-d'),
                'to' => $to->format('Y-m-d'),
                'user_id' => $request->input('user_id', ''),
                'source' => $request->input('source', ''),
                'entity_type' => $request->input('entity_type', ''),
                'action' => $request->input('action', ''),
            ],
        ]);
    }

    /**
     * Stream a CSV export of the same merged timeline.
     */
    public function export(Request $request)
    {
        abort_unless($request->user() !== null, 403);

        [$from, $to] = $this->resolveRange($request);

        $source = $request->input('source');
        $userId = $request->input('user_id');
        $action = $request->input('action');
        $entityType = $request->input('entity_type');

        // Select only the export columns. Merge the two sorted streams without
        // hydrating request payloads or the before/after audit snapshots.
        $audits = AuditLog::with('user:id,name')
            ->select('id', 'created_at', 'user_id', 'entity_type', 'entity_id', 'action', 'ip_address')
            ->where('tenant_id', $request->user()->tenant_id)
            ->whereBetween('created_at', [$from, $to])
            ->when($userId, fn ($q) => $q->where('user_id', $userId))
            ->when($action, fn ($q) => $q->where('action', $action))
            ->when($entityType, fn ($q) => $q->where('entity_type', $entityType));
        $requests = RequestLog::with('user:id,name')
            ->select('id', 'created_at', 'user_id', 'path', 'method', 'status', 'duration_ms', 'ip_address')
            ->whereHas('user', fn ($q) => $q->withTrashed()->where('tenant_id', $request->user()->tenant_id))
            ->whereBetween('created_at', [$from, $to])
            ->when($userId, fn ($q) => $q->where('user_id', $userId));

        $stream = fn ($query) => $query->orderByDesc('created_at')->orderByDesc('id')
            ->lazy(200)->take(self::EXPORT_LIMIT)->getIterator();
        $audit = $source !== 'request' ? $stream($audits) : null;
        $log = $source !== 'audit' && ! $entityType && ! $action ? $stream($requests) : null;
        $filename = 'activity_log_'.date('Y-m-d_H-i-s').'.csv';

        return response()->streamDownload(function () use ($audit, $log) {
            echo "\xEF\xBB\xBF".Csv::row([
                'created_at', 'user', 'source', 'entity', 'action',
                'path', 'method', 'status', 'duration_ms', 'ip',
            ]);

            while ($audit?->valid() || $log?->valid()) {
                if (! $log?->valid() || ($audit?->valid() && $audit->current()->created_at >= $log->current()->created_at)) {
                    $row = $audit->current();
                    $entity = class_basename($row->entity_type ?? '').($row->entity_id ? ' #'.$row->entity_id : '');
                    echo Csv::row([
                        $row->created_at?->toIso8601String(), $row->user?->name ?? 'System', 'audit',
                        $entity, $row->action, '', '', '', '', $row->ip_address ?? '',
                    ]);
                    $audit->next();
                } else {
                    $row = $log->current();
                    echo Csv::row([
                        $row->created_at?->toIso8601String(), $row->user?->name ?? 'Guest', 'request',
                        '', '', $row->path, $row->method, $row->status, $row->duration_ms, $row->ip_address ?? '',
                    ]);
                    $log->next();
                }
            }
        }, null, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ]);
    }

    /**
     * Resolve the from/to range with a sensible 7-day default.
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    protected function resolveRange(Request $request): array
    {
        $from = $request->filled('from')
            ? Carbon::parse($request->input('from'))->startOfDay()
            : Carbon::now()->subDays(7)->startOfDay();

        $to = $request->filled('to')
            ? Carbon::parse($request->input('to'))->endOfDay()
            : Carbon::now()->endOfDay();

        return [$from, $to];
    }

    private function redactSensitive(array $items): array
    {
        foreach ($items as $key => $item) {
            if (preg_match('/password|secret|token|credential|private[_-]?key|api[_-]?key|ca[_-]?cert|badge[_-]?code|authorization|passphrase|recovery[_-]?code|headers|cookie|(^|[_.-])pins?($|[_.-])/i', (string) $key)) {
                $items[$key] = '[REDACTED]';
            } elseif (is_array($item)) {
                $items[$key] = $this->redactSensitive($item);
            }
        }

        return $items;
    }
}
