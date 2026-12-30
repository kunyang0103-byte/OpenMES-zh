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
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use SplPriorityQueue;

class TrashController extends Controller
{
    use RespondsWithMesJson;

    private const MAX_ROWS = 100;

    public function __construct(private readonly TrashOwnership $ownership) {}

    public function index(TrashRequest $request): JsonResponse
    {
        $page = $this->listing($request);
        $page['counts'] = (object) $page['counts'];
        foreach ($page['items'] as &$item) {
            $item['type_label'] = $page['type_labels'][$item['type']];
        }

        $meta = $page['meta'];
        unset($page['meta']);

        return $this->ok($page, meta: [
            'page' => $meta['current_page'], 'per_page' => $meta['per_page'],
            'total' => $meta['total'], 'last_page' => $meta['last_page'],
        ]);
    }

    /** Shared by all three trash views. Only hydrate the selected page for display. */
    public function listing(Request $request): array
    {
        $registry = SoftDeleteRegistry::all();
        $selected = $request->query('type');
        abort_if($selected !== null && (! is_string($selected) || ! isset($registry[$selected])), 404);
        $term = $request->query('q') ?? '';
        if (! is_string($term) || mb_strlen($term) > 120) {
            throw ValidationException::withMessages(['q' => '请输入不超过 120 个字符的搜索关键字。']);
        }
        $term = trim($term);
        $page = $this->pageNumber($request, 'page', 1, 1000000);
        $perPage = $this->pageNumber($request, 'per_page', self::MAX_ROWS, self::MAX_ROWS);
        $tenantId = $request->user()->tenant_id;
        $deletedBy = ['deletedBy' => fn ($user) => $user->select('id', 'name')->where('tenant_id', $tenantId)];
        $counts = $labels = [];
        $union = null;
        $matches = new SplPriorityQueue;

        foreach ($registry as $type => $class) {
            $labels[$type] = $this->ownership->label($type);
            $query = $this->ownership->owned($class::onlyTrashed(), $tenantId);
            $include = $selected === null || $selected === $type;
            if ($term === '') {
                $count = $query->count();
                if ($count > 0) {
                    $counts[$type] = $count;
                    if ($include) {
                        $keys = $query->select('id', 'deleted_at')->selectRaw('CAST(? AS TEXT) as trash_type', [$type])->toBase();
                        $union = $union ? $union->unionAll($keys) : $keys;
                    }
                }

                continue;
            }

            // Labels can be computed attributes. Match the registry exactly while
            // walking the primary key once, retaining only the newest page keys.
            $query->with($deletedBy)->chunkById(100, function ($rows) use ($term, $type, $include, &$counts, $matches, $page, $perPage) {
                foreach ($rows as $row) {
                    if (mb_stripos(SoftDeleteRegistry::labelFor($row), $term) === false
                        && mb_stripos((string) $row->deletedBy?->name, $term) === false
                        && ! SoftDeleteRegistry::matchesIdentifier($row, $term)) {
                        continue;
                    }
                    $counts[$type] = ($counts[$type] ?? 0) + 1;
                    if ($include) {
                        $matches->insert((object) ['trash_type' => $type, 'id' => $row->id], [
                            -(float) $row->deleted_at->format('U.u'), $type, -$row->id,
                        ]);
                        if ($matches->count() > $page * $perPage) {
                            $matches->extract();
                        }
                    }
                }
            });
        }

        if ($term === '') {
            $keys = $union ? DB::query()->fromSub($union, 'trash')
                ->orderByDesc('deleted_at')->orderBy('trash_type')->orderByDesc('id')
                ->forPage($page, $perPage)->get() : collect();
        } else {
            // The heap begins with the oldest retained row. Only pop the page
            // being returned, including a short last page or an empty page.
            $keys = collect();
            $take = $matches->count() - ($page - 1) * $perPage;
            while ($take-- > 0) {
                $keys->prepend($matches->extract());
            }
        }
        $rows = [];
        foreach ($keys->groupBy('trash_type') as $type => $group) {
            $rows[$type] = $this->ownership->owned($registry[$type]::onlyTrashed(), $tenantId)
                ->with($deletedBy)->whereKey($group->pluck('id')->all())->get()->keyBy('id');
        }

        $items = [];
        foreach ($keys as $key) {
            $row = $rows[$key->trash_type]->get($key->id);
            if ($row) {
                $items[] = [
                    'type' => $key->trash_type, 'id' => $row->getKey(), 'label' => SoftDeleteRegistry::labelFor($row),
                    'deleted_at' => $row->deleted_at?->toIso8601String(), 'deleted_by' => $row->deletedBy?->name,
                ];
            }
        }
        $total = $selected === null ? array_sum($counts) : ($counts[$selected] ?? 0);

        return [
            'items' => $items, 'counts' => $counts, 'type_labels' => $labels, 'selected_type' => $selected,
            'meta' => [
                'current_page' => $page, 'per_page' => $perPage, 'total' => $total,
                'last_page' => max(1, (int) ceil($total / $perPage)),
            ],
        ];
    }

    private function pageNumber(Request $request, string $field, int $default, int $max): int
    {
        $value = filter_var($request->query($field) ?? $default, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => $max],
        ]);
        if ($value === false) {
            throw ValidationException::withMessages([$field => "请输入 1 至 {$max} 之间的整数。"]);
        }

        return $value;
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
