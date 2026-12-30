<?php

namespace App\Http\Controllers\Web\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\User;
use App\Support\Csv;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class AuditLogController extends Controller
{
    private function filteredLogs(Request $request): Builder
    {
        abort_unless($request->user() !== null, 403);

        $query = AuditLog::with('user:id,name,username')
            ->where('tenant_id', $request->user()->tenant_id)
            ->orderBy('created_at', 'desc');

        if ($request->filled('entity_type')) {
            $query->entity($request->entity_type);
        }

        if ($request->filled('user_id')) {
            $query->where('user_id', $request->user_id);
        }

        if ($request->filled('action')) {
            $query->where('action', $request->action);
        }

        foreach (['start_date' => '>=', 'end_date' => '<='] as $field => $operator) {
            if (! $request->filled($field)) {
                continue;
            }
            $date = $request->input($field);
            if (! is_string($date) || ! preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $date, $parts)
                || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
                throw ValidationException::withMessages([$field => '请填写有效的日期。']);
            }
            $query->where('created_at', $operator, $date.($field === 'start_date' ? ' 00:00:00' : ' 23:59:59.999999'));
        }

        return $query;
    }

    public function index(Request $request)
    {
        $auditLogs = $this->filteredLogs($request)->paginate(20)->through(function (AuditLog $log) {
            $row = $log->toArray();
            foreach (['before_state', 'after_state'] as $field) {
                if (is_array($row[$field] ?? null)) {
                    $row[$field] = $this->redactSensitive($row[$field]);
                }
            }

            return $row;
        });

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

        $actions = AuditLog::where('tenant_id', $request->user()->tenant_id)
            ->distinct()->orderBy('action')->pluck('action');

        // Get all users for filter (tenant-scoped via User::HasTenant)
        $users = User::select('id', 'name', 'username')->orderBy('name')->get();

        return Inertia::render('admin/AuditLogs', [
            'auditLogs' => $auditLogs,
            'entityTypes' => $entityTypes,
            'actions' => $actions,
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
        $query = $this->filteredLogs($request);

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
