<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Support\Csv;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AuditLogController extends Controller
{
    private const ACTION_RULES = ['nullable', 'string', 'max:64', 'regex:/\A[a-z0-9_.-]+\z/i'];

    /**
     * Get audit logs with filters.
     */
    public function index(Request $request): JsonResponse
    {
        abort_unless($request->user()?->hasRole('Admin'), 403);

        $request->validate([
            'entity_type' => 'nullable|string',
            'entity_id' => 'nullable|integer',
            'user_id' => 'nullable|integer',
            'action' => self::ACTION_RULES,
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date',
            'per_page' => 'nullable|integer|min:1|max:100',
        ]);

        $query = AuditLog::with('user')
            ->where('tenant_id', $request->user()->tenant_id)
            ->orderBy('created_at', 'desc');

        // Apply filters
        if ($request->filled('entity_type')) {
            $query->entity($request->entity_type);
        }

        if ($request->filled('entity_id')) {
            $query->where('entity_id', $request->entity_id);
        }

        if ($request->filled('user_id')) {
            $query->byUser($request->user_id);
        }

        if ($request->filled('action')) {
            $query->where('action', $request->action);
        }

        if ($request->filled('start_date') && $request->filled('end_date')) {
            $query->dateRange($request->start_date, $request->end_date);
        }

        $perPage = $request->input('per_page', 20);
        $auditLogs = $query->paginate($perPage)->through(fn (AuditLog $log) => $this->presentLog($log));

        return response()->json([
            'data' => $auditLogs->items(),
            'meta' => [
                'current_page' => $auditLogs->currentPage(),
                'per_page' => $auditLogs->perPage(),
                'total' => $auditLogs->total(),
                'last_page' => $auditLogs->lastPage(),
            ],
        ]);
    }

    /**
     * Get audit logs for a specific entity.
     */
    public function entity(Request $request): JsonResponse
    {
        abort_unless($request->user()?->hasRole('Admin'), 403);

        $request->validate([
            'entity_type' => 'required|string',
            'entity_id' => 'required|integer',
        ]);

        $auditLogs = AuditLog::where('tenant_id', $request->user()->tenant_id)
            ->entity($request->entity_type)
            ->where('entity_id', $request->entity_id)
            ->with('user')
            ->orderByDesc('created_at')->orderByDesc('id')->limit(500)
            ->get();

        return response()->json([
            'data' => $auditLogs->map(fn (AuditLog $log) => $this->presentLog($log)),
        ]);
    }

    /**
     * Export audit logs to CSV.
     */
    public function export(Request $request)
    {
        abort_unless($request->user()?->hasRole('Admin'), 403);

        $request->validate([
            'entity_type' => 'nullable|string',
            'user_id' => 'nullable|integer',
            'action' => self::ACTION_RULES,
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date',
        ]);

        $query = AuditLog::with('user:id,username')
            ->where('tenant_id', $request->user()->tenant_id)
            ->orderBy('created_at', 'desc');

        // Apply same filters as index
        if ($request->filled('entity_type')) {
            $query->entity($request->entity_type);
        }

        if ($request->filled('user_id')) {
            $query->byUser($request->user_id);
        }

        if ($request->filled('action')) {
            $query->where('action', $request->action);
        }

        if ($request->filled('start_date') && $request->filled('end_date')) {
            $query->dateRange($request->start_date, $request->end_date);
        }

        $filename = 'audit_log_'.date('Y-m-d_H-i-s').'.csv';

        return response()->streamDownload(function () use ($query) {
            echo "\xEF\xBB\xBF".Csv::row(['Timestamp', 'User', 'Entity', 'Action', 'IP Address', 'Changes']);
            foreach ($query->orderByDesc('id')->lazy(200)->take(10000) as $log) {
                echo Csv::row([
                    $log->created_at->toIso8601String(),
                    $log->user ? $log->user->username : 'System',
                    $log->entity_type ? $log->entity_name.' #'.$log->entity_id : '—',
                    $log->action,
                    $log->ip_address ?? 'N/A',
                    $this->formatChanges($log),
                ]);
            }
        }, null, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ]);
    }

    /**
     * Format changes for display.
     */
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

    private function presentLog(AuditLog $log): array
    {
        $row = $log->toArray();
        if (is_array($row['before_state'] ?? null)) {
            $row['before_state'] = $this->redactSensitive($row['before_state']);
        }
        if (is_array($row['after_state'] ?? null)) {
            $row['after_state'] = $this->redactSensitive($row['after_state']);
        }

        return $row;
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

    private function formatValue(mixed $value): string
    {
        return match (true) {
            $value === null => '空',
            is_string($value) => $value,
            default => (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE),
        };
    }
}
