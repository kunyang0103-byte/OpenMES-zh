<?php

namespace App\Http\Controllers\Api;

use App\Extension\Contracts\ScopeProvider;
use App\Http\Controllers\Controller;
use App\Models\LabelTemplate;
use App\Support\SoftDeleteRegistry;
use App\Sync\CollectionBroadcaster;
use App\Sync\ShapeRegistry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Initial snapshot for a synced collection (the "load once" half of the Reverb
 * sync; live deltas then arrive via CollectionChanged on the channel).
 *
 * Reuses the existing collection definitions (table / columns / where) from
 * ShapeRegistry and applies the same tenant scope as the read path.
 *
 *   GET /api/collections/{name}  →  { rows: [...], channel: "...", at: <unix ts>, watermarkSeq: <int> }
 */
class CollectionController extends Controller
{
    public function index(Request $request, ShapeRegistry $registry, string $name): JsonResponse
    {
        $shape = $registry->find($name);
        abort_unless($shape, 404, "Unknown collection: {$name}");

        $user = $request->user();

        // Same gate as the live channel (routes/channels.php). Without it any
        // signed-in user could read every collection's snapshot.
        abort_unless($user && $shape->allows($user), 403);

        $query = DB::table($shape->table())->select($shape->columns());

        $where = $shape->where($user);
        if ($where) {
            $query->whereRaw($where);
        }

        // Soft-deleted rows never reach clients. DB::table() bypasses the
        // Eloquent SoftDeletes scope, so filter explicitly here; the live path
        // is covered by CollectionBroadcaster (the `deleted` event broadcasts
        // a delete op on soft delete too).
        if (SoftDeleteRegistry::isSoftDeletable($shape->table())) {
            $query->whereNull('deleted_at');
        }

        $shape->constrainTenant($query, $user->tenant_id);

        // A scoping module (several plants in one installation) narrows the
        // snapshot to the user's current scope. DB::table() never sees the
        // Eloquent global scopes such a module puts on its models, so this is
        // where the snapshot learns about them.
        $scopes = app(ScopeProvider::class);
        $scopes->constrainSnapshot($name, $shape->table(), $query, $user);

        // Tell the client which channel to subscribe to. Global (non-tenant)
        // tables live on "g" for everyone; tenant tables on the user's tenant —
        // matching where CollectionBroadcaster publishes each row. Inside a
        // scope the user listens to that scope's partition of the channel only.
        $tenantKey = $shape->tenantChannel($user);
        $partition = $scopes->subscriptionPartition($name, $shape->table(), $user);
        if ($partition !== null) {
            $tenantKey .= '@'.$partition;
        }

        // Read the sequence watermark BEFORE executing the snapshot query so any
        // write committed after this watermark produces a delta with seq > watermarkSeq
        // (while every write with seq <= watermarkSeq already committed before this
        // query runs and is visible in $rows).
        $watermarkSeq = CollectionBroadcaster::currentSequence();
        if ($limit = ShapeRegistry::SNAPSHOT_LIMITS[$name] ?? null) {
            $query->orderByDesc($shape->table().'.id')->limit($limit);
        }
        $rows = $query->get();
        if ($name === 'label_templates' && app()->getLocale() === 'zh-CN') {
            foreach ($rows as $row) {
                $row->name = LabelTemplate::displayName($row->type ?? null, $row->name ?? null, $row->is_default ?? true);
            }
        }

        return response()->json([
            'rows' => $rows,
            'channel' => "col.{$tenantKey}.{$name}",
            'at' => now()->timestamp,
            'watermarkSeq' => $watermarkSeq,
            'truncated' => $limit !== null && $rows->count() >= $limit,
        ]);
    }
}
