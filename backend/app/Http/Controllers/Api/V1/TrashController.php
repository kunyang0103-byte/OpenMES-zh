<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\Mes\Core\TrashController as MesTrashController;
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
    public function __construct(private readonly TrashOwnership $ownership) {}

    public function index(Request $request, MesTrashController $trash): JsonResponse
    {
        $page = $trash->listing($request);
        $meta = $page['meta'];
        unset($page['type_labels'], $page['meta']);

        return response()->json(['data' => $page, 'meta' => $meta]);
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
