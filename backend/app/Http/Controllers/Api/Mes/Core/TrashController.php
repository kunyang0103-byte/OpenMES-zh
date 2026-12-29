<?php

namespace App\Http\Controllers\Api\Mes\Core;

use App\Http\Controllers\Api\Mes\Concerns\RespondsWithMesJson;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Mes\Core\TrashRequest;
use App\Models\User;
use App\Models\WorkstationType;
use App\Support\AccountRights;
use App\Support\SoftDeleteRegistry;
use App\Support\TrashOwnership;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class TrashController extends Controller
{
    use RespondsWithMesJson;

    private const MAX_ROWS = 100;

    public function __construct(private readonly TrashOwnership $ownership) {}

    public function index(TrashRequest $request): JsonResponse
    {
        $selected = $request->validated('type');
        $term = trim((string) $request->validated('q'));
        $tenantId = $request->user()->tenant_id;
        $registry = SoftDeleteRegistry::all();
        abort_if($selected !== null && ! isset($registry[$selected]), 404);

        $counts = $labels = $items = [];
        foreach ($registry as $type => $class) {
            $labels[$type] = $this->ownership->label($type);
            $query = $this->ownership->owned($class::onlyTrashed(), $tenantId);
            $include = $selected === null || $selected === $type;
            if ($term === '') {
                $count = $query->count();
                if (! $count) {
                    continue;
                }
                $counts[$type] = $count;
                if (! $include) {
                    continue;
                }
            }

            // 先匹配再截取，避免搜索不到较早删除的记录。
            $rows = $query->with(['deletedBy' => fn ($user) => $user->select('id', 'name')->where('tenant_id', $tenantId)])
                ->orderByDesc('deleted_at')->orderByDesc('id')->lazy(self::MAX_ROWS);
            $matches = 0;
            foreach ($rows as $row) {
                $label = SoftDeleteRegistry::labelFor($row);
                $deletedBy = $row->deletedBy?->name;
                if ($term !== '' && mb_stripos($label, $term) === false && mb_stripos((string) $deletedBy, $term) === false
                    && ! SoftDeleteRegistry::matchesIdentifier($row, $term)) {
                    continue;
                }
                if ($term !== '') {
                    $counts[$type] = ($counts[$type] ?? 0) + 1;
                    if (! $include || $matches >= self::MAX_ROWS) {
                        continue;
                    }
                }
                $items[] = [
                    'type' => $type, 'type_label' => $labels[$type], 'id' => $row->getKey(),
                    'label' => $label, 'deleted_at' => $row->deleted_at?->toIso8601String(), 'deleted_by' => $deletedBy,
                ];
                if (++$matches >= self::MAX_ROWS && $term === '') {
                    break;
                }
            }
        }

        return $this->ok([
            'items' => collect($items)->sortByDesc('deleted_at')->take(self::MAX_ROWS)->values(),
            'counts' => (object) $counts, 'type_labels' => $labels, 'selected_type' => $selected,
        ]);
    }

    public function restore(TrashRequest $request, string $type, int $id): JsonResponse
    {
        $class = SoftDeleteRegistry::modelFor($type);
        abort_unless($class, 404);
        $actor = $request->user();

        try {
            DB::transaction(function () use ($class, $id, $actor) {
                $row = $this->ownership->owned($class::onlyTrashed(), $actor->tenant_id)
                    ->whereKey($id)->lockForUpdate()->firstOrFail();
                abort_if($row instanceof User && ! AccountRights::mayManage($actor, $row), 403);
                abort_if($row instanceof WorkstationType && ! $row->isOwnedBy($actor->tenant_id), 403);
                $this->ownership->checkCascade($row, $actor->tenant_id);
                $row->restore();
            }, 3);
        } catch (UniqueConstraintViolationException) {
            return $this->fail('', '恢复失败：当前已存在相同编码或名称的有效记录，请先处理冲突后再恢复。');
        }

        return $this->ok(['type' => $type, 'id' => $id], '已恢复该记录及随其删除的关联记录。');
    }
}
