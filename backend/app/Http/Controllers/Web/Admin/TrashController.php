<?php

namespace App\Http\Controllers\Web\Admin;

use App\Http\Controllers\Api\Mes\Core\TrashController as MesTrashController;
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
    public function __construct(private readonly TrashOwnership $ownership) {}

    public function index(Request $request, MesTrashController $trash)
    {
        $page = $trash->listing($request);

        return Inertia::render('admin/trash/Index', [
            'items' => $page['items'],
            'counts' => $page['counts'],
            'typeLabels' => $page['type_labels'],
            'selectedType' => $page['selected_type'],
            'meta' => $page['meta'],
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
