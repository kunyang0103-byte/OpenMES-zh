<?php

namespace App\Http\Controllers\Api\Mes\Core;

use App\Extension\HookRegistry;
use App\Http\Controllers\Api\Mes\Concerns\RespondsWithMesJson;
use App\Http\Requests\Api\Mes\Core\ShiftSettingsRequest;
use App\Models\Line;
use App\Models\Shift;
use App\Scopes\TenantScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ShiftController
{
    use RespondsWithMesJson;

    public function index(ShiftSettingsRequest $request): JsonResponse
    {
        $tenantId = $request->user()->tenant_id;
        $canManage = $request->canManage();
        $filters = $request->validated();
        $query = $this->visibleShifts($tenantId)->with('line:id,code,name');

        if (isset($filters['line_id'])) {
            $this->lines($tenantId)->findOrFail($filters['line_id']);
            $query->where('line_id', $filters['line_id']);
        }
        if (($filters['scope'] ?? null) === 'global') {
            $query->whereNull('line_id');
        } elseif (($filters['scope'] ?? null) === 'line') {
            $query->whereNotNull('line_id');
        }
        if (isset($filters['is_active'])) {
            $query->where('is_active', $request->boolean('is_active'));
        }
        if (filled($filters['q'] ?? null)) {
            $needle = '%'.$filters['q'].'%';
            $query->where(fn ($rows) => $rows->whereLike('name', $needle)->orWhereLike('code', $needle));
        }

        $page = $query->orderBy('sort_order')->orderBy('id')->paginate($filters['per_page'] ?? 25);

        return $this->ok($page->getCollection()->map(fn (Shift $shift) => $this->present(
            $shift, $canManage && ($tenantId === null || $shift->line_id !== null)
        )), meta: [
            'page' => $page->currentPage(),
            'per_page' => $page->perPage(),
            'total' => $page->total(),
            'last_page' => $page->lastPage(),
            'lines' => $this->lines($tenantId)->active()->orderBy('code')->get(['id', 'code', 'name']),
            'can_manage' => $canManage,
            'can_manage_global' => $canManage && $tenantId === null,
        ]);
    }

    public function store(ShiftSettingsRequest $request): JsonResponse
    {
        return $this->persist($request);
    }

    public function update(ShiftSettingsRequest $request, int $shift): JsonResponse
    {
        return $this->persist($request, $shift);
    }

    public function toggleActive(ShiftSettingsRequest $request, int $shift): JsonResponse
    {
        return $this->persist($request, $shift, toggle: true);
    }

    public function destroy(ShiftSettingsRequest $request, int $shift): JsonResponse
    {
        return DB::transaction(function () use ($request, $shift) {
            $record = $this->writableShift($request->user()->tenant_id, $shift);
            $record->delete();

            return $this->ok(['id' => $record->id, 'deleted' => true]);
        }, 3);
    }

    private function lines(?int $tenantId): Builder
    {
        return Line::withoutGlobalScope(TenantScope::class)->where('tenant_id', $tenantId);
    }

    private function visibleShifts(?int $tenantId): Builder
    {
        return Shift::where(fn ($rows) => $rows->whereNull('line_id')
            ->orWhereIn('line_id', $this->lines($tenantId)->select('id')));
    }

    private function writableShift(?int $tenantId, int $id): Shift
    {
        $shift = $this->visibleShifts($tenantId)->lockForUpdate()->findOrFail($id);
        $this->assertScope($tenantId, $shift->line_id);

        return $shift;
    }

    private function assertScope(?int $tenantId, ?int $lineId): void
    {
        if ($lineId !== null) {
            $this->lines($tenantId)->lockForUpdate()->findOrFail($lineId);
        } elseif ($tenantId !== null) {
            throw ValidationException::withMessages([
                'line_id' => '多租户模式下请为指定产线配置班次，全局共享班次仅限单工厂或平台全局配置。',
            ]);
        }
    }

    private function persist(ShiftSettingsRequest $request, ?int $id = null, bool $toggle = false): JsonResponse
    {
        $tenantId = $request->user()->tenant_id;

        try {
            $saved = DB::transaction(function () use ($request, $tenantId, $id, $toggle) {
                // Serialize even the first two inserts into an empty schedule.
                if (DB::getDriverName() === 'pgsql') {
                    DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ['mes-shifts:'.($tenantId ?? 'standalone')]);
                }

                $shift = $id === null ? new Shift : $this->writableShift($tenantId, $id);
                $data = $toggle ? ['is_active' => ! $shift->is_active] : $request->validated();
                $data['is_active'] ??= $shift->is_active ?? true;
                $data['sort_order'] ??= $shift->sort_order ?? 0;
                if ($id === null || array_key_exists('days_of_week', $data)) {
                    $data['days_of_week'] ??= range(1, 7);
                }
                $shift->fill($data);
                // PATCH may supply only one boundary. Compare against the locked record.
                if (substr($shift->start_time, 0, 5) === substr($shift->end_time, 0, 5)) {
                    throw ValidationException::withMessages(['end_time' => '开始时间和结束时间不能相同。']);
                }
                if ($id === null || $shift->isDirty('line_id')) {
                    $this->assertScope($tenantId, $shift->line_id);
                }
                $shift->save();
                $lineId = $shift->line_id;

                app(HookRegistry::class)->dispatch(Shift::PERSIST_HOOK, [
                    'action' => $id === null ? 'store' : 'update',
                    'shift' => $shift,
                    'input' => $data,
                ]);

                $shift->refresh();
                if ($shift->line_id !== $lineId) {
                    $this->assertScope($tenantId, $shift->line_id);
                }
                if ($this->overlaps($shift)) {
                    throw ValidationException::withMessages([
                        'start_time' => '该时段与同一范围内已启用的班次时间重叠，请调整起止时间。',
                    ]);
                }

                return $shift->load('line:id,code,name');
            }, 3);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['code' => '班次编码已存在，请使用其他编码。']);
        }

        return $this->ok($this->present($saved, true), status: $id === null ? 201 : 200);
    }

    private function overlaps(Shift $shift): bool
    {
        if (! $shift->is_active) {
            return false;
        }

        return Shift::where('line_id', $shift->line_id)->where('is_active', true)->whereKeyNot($shift->id)
            ->get()->contains(fn (Shift $other) => $shift->coverage()['key'] === $other->coverage()['key']
                && ($this->startsDuring($shift, $other) || $this->startsDuring($other, $shift)));
    }

    // Compare half-open intervals by start day. A Sunday night can cover Monday morning.
    private function startsDuring(Shift $shift, Shift $other): bool
    {
        $time = substr($shift->start_time, 0, 5);
        if ($time === substr($shift->end_time, 0, 5)) {
            return false;
        }

        $from = substr($other->start_time, 0, 5);
        $until = substr($other->end_time, 0, 5);
        $overnight = $until < $from;
        $nextDay = $overnight && $time < $until;
        if (! $nextDay && ($time < $from || (! $overnight && $time >= $until))) {
            return false;
        }

        foreach ($other->days_of_week ?? range(1, 7) as $day) {
            if ($shift->runsOnDay($nextDay ? $day % 7 + 1 : $day)) {
                return true;
            }
        }

        return false;
    }

    private function present(Shift $shift, bool $editable): array
    {
        $start = substr($shift->start_time, 0, 5);
        $end = substr($shift->end_time, 0, 5);

        return [
            'id' => $shift->id,
            'name' => $shift->name,
            'code' => $shift->code,
            'start_time' => $start,
            'end_time' => $end,
            'days_of_week' => $shift->days_of_week ?? range(1, 7),
            'line_id' => $shift->line_id,
            'line' => $shift->line?->only('id', 'code', 'name'),
            'scope' => $shift->line_id === null ? 'global' : 'line',
            'is_active' => $shift->is_active,
            'is_overnight' => $end < $start,
            'sort_order' => $shift->sort_order,
            'editable' => $editable,
        ];
    }
}
