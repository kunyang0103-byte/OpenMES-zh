<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\WorkstationType;
use App\Support\AccountRights;
use App\Support\SoftDeleteRegistry;
use App\Support\TrashOwnership;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Admin Trash for the mobile app, mirroring the web TrashController: every
 * soft-deleted row across the SoftDeleteRegistry, with who deleted it and when,
 * restorable in place (restore cascades to children soft-deleted with it).
 */
class TrashController extends Controller
{
    private const PER_TYPE_PREVIEW = 10;

    private const MAX_ROWS = 100;

    public function __construct(private readonly TrashOwnership $ownership) {}

    public function index(Request $request): JsonResponse
    {
        $tenantId = $request->user()->tenant_id;
        $selected = $request->query('type');
        if ($selected !== null && (! is_string($selected) || SoftDeleteRegistry::modelFor($selected) === null)) {
            abort(404);
        }

        $counts = [];
        foreach (SoftDeleteRegistry::all() as $type => $class) {
            $count = $this->ownership->owned($class::onlyTrashed(), $tenantId)->count();
            if ($count > 0) {
                $counts[$type] = $count;
            }
        }

        $types = $selected ? [$selected => SoftDeleteRegistry::modelFor($selected)] : SoftDeleteRegistry::all();

        $items = collect();
        foreach ($types as $type => $class) {
            if (! $selected && ! isset($counts[$type])) {
                continue;
            }

            $rows = $this->ownership->owned($class::onlyTrashed(), $tenantId)
                ->with(['deletedBy' => fn ($user) => $user->select('id', 'name')->where('tenant_id', $tenantId)])
                ->orderByDesc('deleted_at')
                ->limit($selected ? self::MAX_ROWS : self::PER_TYPE_PREVIEW)
                ->get()
                ->map(fn ($row) => [
                    'type' => $type,
                    'id' => $row->getKey(),
                    'label' => SoftDeleteRegistry::labelFor($row),
                    'deleted_at' => $row->deleted_at?->toIso8601String(),
                    'deleted_by' => $row->deletedBy?->name,
                ]);

            $items = $items->concat($rows);
        }

        return response()->json(['data' => [
            'items' => $items->sortByDesc('deleted_at')->take(self::MAX_ROWS)->values(),
            'counts' => $counts,
            'selected_type' => $selected,
        ]]);
    }

    public function restore(string $type, int $id): JsonResponse
    {
        $class = SoftDeleteRegistry::modelFor($type);
        abort_unless($class, 404);

        $actor = request()->user();

        // Shared types are visible to named tenants but only the platform may restore them.
        if ($class === WorkstationType::class && $actor->tenant_id !== null) {
            abort_if(WorkstationType::onlyTrashed()->whereNull('tenant_key')->whereKey($id)->exists(), 403);
        }

        try {
            DB::transaction(function () use ($class, $id, $actor) {
                $row = $this->ownership->owned($class::onlyTrashed(), $actor->tenant_id)
                    ->whereKey($id)->lockForUpdate()->firstOrFail();
                abort_if($row instanceof User && ! AccountRights::mayManage($actor, $row), 403);
                if ($row instanceof WorkstationType) {
                    $this->authorize('update', $row);
                }
                $this->ownership->checkCascade($row, $actor->tenant_id);
                $row->restore();
            }, 3);
        } catch (UniqueConstraintViolationException) {
            return response()->json(['message' => SoftDeleteRegistry::RESTORE_CONFLICT], 422);
        }

        return response()->json(['message' => 'Item restored (including related records deleted with it).']);
    }
}
