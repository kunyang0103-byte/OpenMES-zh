<?php

namespace App\Http\Controllers\Web\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\User;
use App\Support\Csv;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Response;
use Inertia\Inertia;

class AuditLogController extends Controller
{
    public function index(Request $request)
    {
        abort_unless($request->user() !== null, 403);

        $query = AuditLog::with('user')
            ->where('tenant_id', $request->user()->tenant_id)
            ->orderBy('created_at', 'desc');

        // Apply filters
        if ($request->filled('entity_type')) {
            $query->where('entity_type', 'like', "%{$request->entity_type}%");
        }

        if ($request->filled('user_id')) {
            $query->where('user_id', $request->user_id);
        }

        if ($request->filled('action')) {
            $query->where('action', $request->action);
        }

        if ($request->filled('start_date') && $request->filled('end_date')) {
            $query->whereBetween('created_at', [
                $request->start_date.' 00:00:00',
                $request->end_date.' 23:59:59',
            ]);
        }

        $auditLogs = $query->paginate(20);

        // Get distinct entity types for filter
        // A row with no entity (a login, a settings change) has no type to list.
        $entityTypes = AuditLog::query()
            ->where('tenant_id', $request->user()->tenant_id)
            ->selectRaw('DISTINCT entity_type')
            ->whereNotNull('entity_type')
            ->pluck('entity_type')
            ->map(function ($type) {
                return class_basename($type);
            })
            ->unique()
            ->sort()
            ->values();

        // Get all users for filter (tenant-scoped via User::HasTenant)
        $users = User::select('id', 'name', 'username')->orderBy('name')->get();

        return Inertia::render('admin/AuditLogs', [
            'auditLogs' => $auditLogs,
            'entityTypes' => $entityTypes,
            'users' => $users,
            'filters' => [
                'entity_type' => $request->input('entity_type', ''),
                'user_id' => $request->input('user_id', ''),
                'action' => $request->input('action', ''),
                'start_date' => $request->input('start_date', ''),
                'end_date' => $request->input('end_date', ''),
            ],
        ]);
    }

    public function export(Request $request)
    {
        abort_unless($request->user() !== null, 403);

        $query = AuditLog::with('user')
            ->where('tenant_id', $request->user()->tenant_id)
            ->orderBy('created_at', 'desc');

        // Apply same filters as index
        if ($request->filled('entity_type')) {
            $query->where('entity_type', 'like', "%{$request->entity_type}%");
        }

        if ($request->filled('user_id')) {
            $query->where('user_id', $request->user_id);
        }

        if ($request->filled('action')) {
            $query->where('action', $request->action);
        }

        if ($request->filled('start_date') && $request->filled('end_date')) {
            $query->whereBetween('created_at', [
                $request->start_date.' 00:00:00',
                $request->end_date.' 23:59:59',
            ]);
        }

        $auditLogs = $query->limit(10000)->get();

        // Generate CSV
        $csv = Csv::row(['Timestamp', 'User', 'Entity', 'Action', 'IP Address', 'Changes']);

        foreach ($auditLogs as $log) {
            $changes = $this->formatChanges($log);

            $csv .= Csv::row([
                $log->created_at->toIso8601String(),
                $log->user ? $log->user->username : 'System',
                $log->entity_type ? $log->entity_name.' #'.$log->entity_id : '—',
                $log->action,
                $log->ip_address ?? 'N/A',
                $changes,
            ]);
        }

        return Response::make($csv, 200, [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => 'attachment; filename="audit_log_'.date('Y-m-d_H-i-s').'.csv"',
        ]);
    }

    protected function formatChanges(AuditLog $log): string
    {
        if ($log->action === 'created') {
            return 'Created with '.count((array) $log->after_state).' fields';
        }

        if ($log->action === 'deleted') {
            return 'Deleted';
        }

        if ($log->action === 'updated') {
            $before = $this->redactSensitive((array) $log->before_state);
            $after = $this->redactSensitive((array) $log->after_state);
            $changes = [];
            foreach ($after as $field => $newValue) {
                $changes[] = $field.': '.$this->formatValue($before[$field] ?? null).' -> '.$this->formatValue($newValue);
            }

            return implode('; ', $changes);
        }

        return '';
    }

    private function redactSensitive(array $items): array
    {
        foreach ($items as $key => $item) {
            if (preg_match('/password|secret|token|credential|private_key|api_key|ca_cert|badge_code|authorization|passphrase|recovery_code|(^|_)pin($|_)/i', (string) $key)) {
                $items[$key] = '[REDACTED]';
            } elseif (is_array($item)) {
                $items[$key] = $this->redactSensitive($item);
            }
        }

        return $items;
    }

    private function formatValue(mixed $value): string
    {
        return match (true) {
            $value === null => '空',
            is_string($value) => $value,
            default => (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE),
        };
    }
}
