<?php

namespace App\Http\Controllers\Web\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\WorkstationType;
use App\Support\AccountRights;
use App\Support\SoftDeleteRegistry;
use App\Support\TrashOwnership;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

/**
 * Admin Trash: every soft-deleted row across the registry, with who deleted
 * it and when, restorable in place. Restoring cascades to the children that
 * were soft-deleted together with the row (SoftDeletesWithAudit).
 */
class TrashController extends Controller
{
    private const PER_TYPE_PREVIEW = 10;

    private const MAX_ROWS = 100;

    public function __construct(private readonly TrashOwnership $ownership) {}

    public function index(Request $request)
    {
        $tenantId = $request->user()->tenant_id;
        $selected = $request->query('type');
        if ($selected !== null && (! is_string($selected) || SoftDeleteRegistry::modelFor($selected) === null)) {
            abort(404);
        }

        // Per-type counts feed the filter dropdown; only non-empty types listed.
        $counts = [];
        $typeLabels = [];
        foreach (SoftDeleteRegistry::all() as $type => $class) {
            $typeLabels[$type] = $this->ownership->label($type);
            $count = $this->ownership->owned($class::onlyTrashed(), $tenantId)->count();
            if ($count > 0) {
                $counts[$type] = $count;
            }
        }

        $types = $selected ? [$selected => SoftDeleteRegistry::modelFor($selected)] : SoftDeleteRegistry::all();

        $items = collect();
        foreach ($types as $type => $class) {
            if (! $selected && ! isset($counts[$type])) {
                continue; // skip empty types in the all-types view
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

        return Inertia::render('admin/trash/Index', [
            'items' => $items->sortByDesc('deleted_at')->take(self::MAX_ROWS)->values(),
            'counts' => $counts,
            'typeLabels' => $typeLabels,
            'selectedType' => $selected,
        ]);
    }

    public function restore(string $type, int $id)
    {
        $class = SoftDeleteRegistry::modelFor($type);
        abort_unless($class, 404);

        $actor = request()->user();

        try {
            return DB::transaction(function () use ($class, $id, $actor) {
                $row = $this->ownership->owned($class::onlyTrashed(), $actor->tenant_id)
                    ->whereKey($id)->lockForUpdate()->firstOrFail();
                if ($row instanceof User && ! AccountRights::mayManage($actor, $row)) {
                    return back()->with('error', __('This account has rights you do not have. Only an administrator can change it.'));
                }
                abort_if($row instanceof WorkstationType && ! $row->isOwnedBy($actor->tenant_id), 403);
                $this->ownership->checkCascade($row, $actor->tenant_id);
                $row->restore();

                return back()->with('success', __('Item restored (including related records deleted with it).'));
            }, 3);
        } catch (UniqueConstraintViolationException) {
            return redirect()->route('admin.trash.index')->with('error', SoftDeleteRegistry::RESTORE_CONFLICT);
        }
    }
}
