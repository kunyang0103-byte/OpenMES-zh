<?php

namespace App\Services\Execution;

use App\Models\ExecutionMaterialVoucherLine;
use App\Models\Line;
use App\Models\LinesideBalance;
use App\Models\LinesideMovement;
use App\Models\LinesideStocktake;
use App\Models\LinesideWarehouse;
use App\Models\Material;
use App\Models\MaterialLot;
use App\Models\SerialUnit;
use App\Models\SerialUnitComponent;
use App\Models\User;
use App\Models\WorkOrder;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

#[Scoped]
class LinesideWarehouseService
{
    /** Compound operations (batch issue, ERP slices, reinstall, scan + finish) post only after all source writes. */
    private ?array $pending = null;

    public function __construct(private LinesideLedger $ledger) {}

    public function transaction(callable $work, int $attempts = 1): mixed
    {
        return DB::transaction(function () use ($work) {
            $outer = $this->pending;
            $this->pending = [];
            try {
                $result = $work();
                $entries = $this->pending;
            } finally {
                $this->pending = $outer;
            }
            if ($outer !== null) {
                array_push($this->pending, ...$entries);
            } elseif ($entries) {
                $this->postAutomatic($entries);
            }

            return $result;
        }, $attempts);
    }

    public function transfer(WorkOrder $order, int $id, string|float $quantity, ?User $actor, string $type = 'receive_transfer', ?string $ref = null, ?string $reason = null): void
    {
        if ($order->line_id === null || (float) $quantity <= 0) {
            return;
        }
        $row = DB::table('execution_transfers')->where('work_order_id', $order->id)->find($id);
        $lot = MaterialLot::withTrashed()->where('tenant_id', $order->tenant_id)->findOrFail($row->material_lot_id);
        $consumable = $row->voucher_line_id && ExecutionMaterialVoucherLine::withTrashed()
            ->where('tenant_id', $order->tenant_id)->whereKey($row->voucher_line_id)->where('is_consumable', true)->exists();
        $key = match ($type) {
            'receive_transfer' => "transfer_sign:$id",
            'receive_supplement' => "transfer_supplement:$id:$ref",
            'return_to_warehouse' => "transfer_return:$id:$ref",
        };
        $this->automatic($order, $actor, [[
            'material_id' => $lot->material_id, 'material_lot_id' => $lot->id, 'material_revision' => $row->actual_revision,
            'category' => $consumable ? 'consumable' : null, 'movement_type' => $type,
            'quantity_delta' => $type === 'return_to_warehouse' ? '-'.$quantity : $quantity,
            'idempotency_key' => $key, 'reference' => $ref ?? $row->reference, 'reason' => $reason,
        ]]);
    }

    public function component(WorkOrder $order, SerialUnitComponent $component, User $actor, bool $restore = false): void
    {
        if ($order->line_id === null || ! $component->material_lot_id) {
            return;
        }
        $lot = MaterialLot::withTrashed()->where('tenant_id', $order->tenant_id)->findOrFail($component->material_lot_id);
        $this->automatic($order, $actor, [[
            'material_id' => $lot->material_id, 'material_lot_id' => $lot->id, 'material_revision' => $component->actual_revision,
            'serial_unit_id' => $component->serial_unit_id, 'movement_type' => $restore ? 'bind_restore' : 'component_bind',
            'quantity_delta' => $restore ? $component->quantity : '-'.$component->quantity,
            'idempotency_key' => ($restore ? 'component_restore:' : 'component_bind:').$component->id,
            'reference' => mb_substr($component->identifier, 0, 128),
        ]]);
    }

    public function backflush(SerialUnit $unit, object $card, array $plan, int $number, User $actor): void
    {
        $order = $unit->workOrder;
        if (! $order?->line_id) {
            return;
        }
        $entries = [];
        foreach (Execution::directBom($plan) as $item) {
            if (($item['supply_mode'] ?? 'factory_bind') !== 'factory_consumable' || (int) ($item['step'] ?? 0) !== $number || (float) $item['qty'] <= 0) {
                continue;
            }
            $revision = LinesideLedger::revision($item['revision'] ?? null);
            $key = "consumable_backflush:{$card->id}:{$number}:{$item['id']}:{$revision}";
            // Multiple BOM positions can share the same material and revision at this step.
            $amount = LinesideLedger::quantity($entries[$key]['quantity_delta'] ?? 0)->minus(LinesideLedger::quantity($item['qty']));
            $entries[$key] = [
                'material_id' => (int) $item['id'], 'material_revision' => $revision, 'category' => 'consumable',
                'serial_unit_id' => $unit->id, 'movement_type' => 'consumable_backflush', 'quantity_delta' => (string) $amount,
                'idempotency_key' => $key, 'reference' => "工序 $number",
            ];
        }
        // Include invalidated passes: the original finish can predate this ledger's opening balance.
        if ($entries && DB::table('execution_passes')->where('card_id', $card->id)->where('step_no', $number)
            ->whereNotNull('finished_at')->count() === 1) {
            $this->automatic($order, $actor, $entries);
        }
    }

    private function automatic(WorkOrder $order, ?User $actor, array $entries): void
    {
        $group = ['order' => $order, 'actor_id' => $actor?->id, 'entries' => $entries];
        if ($this->pending !== null) {
            $this->pending[] = $group;

            return;
        }
        DB::transaction(fn () => $this->postAutomatic([$group]));
    }

    private function postAutomatic(array $groups): void
    {
        $first = $groups[0]['order'];
        $lineIds = collect($groups)->pluck('order.line_id')->filter()->unique()->values()->all();
        if ($lineIds === []) {
            return;
        }
        $lines = Line::where('tenant_id', $first->tenant_id)->whereIn('id', $lineIds)->get()->keyBy('id');
        // Initialisation takes the exclusive topology lock. Resolve missing
        // warehouses before taking a shared lock to avoid lock upgrades.
        $warehouses = $lines->map(fn (Line $line) => $this->resolveForLine($line));
        if (DB::getDriverName() === 'pgsql') {
            $this->lockTopologyForPosting($first->tenant_id);
            $warehouses = $lines->map(fn (Line $line) => $this->findAssignedOrWorkshop($line, writePdo: true));
        }
        $buckets = [];
        $materialIds = [];
        foreach ($groups as $group) {
            $source = $group['order'];
            abort_unless($source->tenant_id === $first->tenant_id, 404);
            $line = $source->line_id ? $lines->get($source->line_id) : null;
            if (! $line) {
                continue;
            }
            $warehouse = $warehouses->get($line->id);
            Execution::require($warehouse !== null, '线边仓归属已变更，请刷新后重试。');
            $buckets[$warehouse->id]['warehouse'] ??= $warehouse;
            foreach ($group['entries'] as $entry) {
                $materialIds[] = $entry['material_id'];
                $buckets[$warehouse->id]['entries'][] = [
                    ...$entry,
                    'line_id' => $line->id,
                    'work_order_id' => $source->id,
                    'performed_by' => $group['actor_id'],
                    'project_ref' => $source->erp_project_no ?: $source->customer_order_no,
                ];
            }
        }
        if ($buckets === []) {
            return;
        }
        $materials = Material::withTrashed()->where('tenant_id', $first->tenant_id)
            ->whereIn('id', array_values(array_unique($materialIds)))->get()->keyBy('id');
        ksort($buckets);
        foreach ($buckets as $bucket) {
            $resolved = [];
            foreach ($bucket['entries'] as $entry) {
                $material = $materials->get($entry['material_id']);
                if (! $material) {
                    // Historical locked plans can outlive a purged material. Never debit another tenant.
                    continue;
                }
                $entry['category'] ??= $material->is_manufactured ? 'semi_finished' : 'main_material';
                $resolved[] = [...$entry, 'uom' => $material->unit_of_measure];
            }
            if ($resolved) {
                $this->ledger->post($bucket['warehouse'], $resolved);
            }
        }
    }

    public function isFullAccessActor(User $actor): bool
    {
        return $actor->hasAnyRole(['Admin', 'Supervisor']);
    }

    public function lines(User $actor): Builder
    {
        return Line::where('tenant_id', $actor->tenant_id)->active()
            ->when(! $this->isFullAccessActor($actor), fn ($q) => $q->whereIn('lines.id', $actor->lines()->select('lines.id')));
    }

    public function visible(User $actor): Builder
    {
        $tenantKey = $actor->tenant_id ?? 0;
        $query = LinesideWarehouse::where('tenant_id', $actor->tenant_id)->where('tenant_key', $tenantKey);
        if ($this->isFullAccessActor($actor)) {
            return $query;
        }

        $allowedLines = $this->lines($actor)->select('lines.id');

        return $query->where(function (Builder $q) use ($tenantKey, $allowedLines) {
            $q->whereExists(fn ($link) => $link->from('lineside_warehouse_lines as lwl')
                ->whereColumn('lwl.lineside_warehouse_id', 'lineside_warehouses.id')
                ->where('lwl.tenant_key', $tenantKey)
                ->whereIn('lwl.line_id', $allowedLines))
                ->orWhere(function (Builder $w) use ($tenantKey, $allowedLines) {
                    $w->where('lineside_warehouses.scope', LinesideWarehouse::SCOPE_WORKSHOP)
                        ->whereExists(fn ($line) => $line->from('lines as l')
                            ->whereIn('l.id', $allowedLines)
                            ->whereNotExists(fn ($bound) => $bound->from('lineside_warehouse_lines as lwl')
                                ->join('lineside_warehouses as lw', 'lw.id', '=', 'lwl.lineside_warehouse_id')
                                ->whereColumn('lwl.line_id', 'l.id')
                                ->where('lwl.tenant_key', $tenantKey)
                                ->whereNull('lw.deleted_at')));
                });
        });
    }

    public function warehouses(User $actor): Collection
    {
        return $this->directory($actor)['warehouses'];
    }

    public function directory(User $actor): array
    {
        $lines = $this->lines($actor)->orderBy('code')->orderBy('id')->get(['id', 'tenant_id', 'code', 'name']);
        $tenantKey = $actor->tenant_id ?? 0;
        $workshop = LinesideWarehouse::where('tenant_id', $actor->tenant_id)
            ->where('tenant_key', $tenantKey)
            ->where('scope', LinesideWarehouse::SCOPE_WORKSHOP)
            ->first();

        $links = $this->activeLineLinks($actor->tenant_id, $tenantKey, $lines->modelKeys());
        if (! $workshop) {
            foreach ($lines as $line) {
                if (! $links->has($line->id)) {
                    $created = $this->initialize($line);
                    $links->put($line->id, $created->id);
                }
            }
        }

        $warehouses = $this->visible($actor)
            ->orderByRaw("case when scope = 'workshop' then 0 else 1 end")
            ->orderBy('id')
            ->get();

        $hydrated = $this->hydrate($actor, $warehouses);

        return [
            'warehouses' => $hydrated,
            'lines' => $lines->map(fn (Line $line) => [
                'id' => $line->id,
                'code' => $line->code,
                'name' => $line->name,
                'lineside_warehouse_id' => $links->get($line->id) ?? $workshop?->id,
            ])->values()->all(),
        ];
    }

    public function forLine(User $actor, int $lineId): LinesideWarehouse
    {
        return $this->resolveForLine($this->lines($actor)->findOrFail($lineId));
    }

    public function resolveTarget(User $actor, array $data): LinesideWarehouse
    {
        $warehouseId = isset($data['lineside_warehouse_id']) ? (int) $data['lineside_warehouse_id'] : null;
        $lineId = isset($data['line_id']) ? (int) $data['line_id'] : null;

        if ($warehouseId !== null && $lineId !== null) {
            $warehouse = $this->visible($actor)->findOrFail($warehouseId);
            $line = $this->lines($actor)->findOrFail($lineId);
            $byLine = $this->findAssignedOrWorkshop($line);
            Execution::require($byLine !== null && $warehouse->id === $byLine->id, '所选产线不属于该线边仓。');

            return $warehouse;
        }

        if ($warehouseId !== null) {
            return $this->visible($actor)->findOrFail($warehouseId);
        }

        if ($lineId !== null) {
            return $this->forLine($actor, $lineId);
        }

        Execution::require(false, '请选择产线或线边仓。');
    }

    public function resolveForLine(Line $line): LinesideWarehouse
    {
        if ($existing = $this->findAssignedOrWorkshop($line)) {
            return $existing;
        }

        return $this->initialize($line);
    }

    private function findAssignedOrWorkshop(Line $line, bool $writePdo = false): ?LinesideWarehouse
    {
        $tenantKey = $line->tenant_id ?? 0;
        $assignedQuery = LinesideWarehouse::where('lineside_warehouses.tenant_id', $line->tenant_id)
            ->where('lineside_warehouses.tenant_key', $tenantKey)
            ->whereExists(fn ($q) => $q->from('lineside_warehouse_lines as lwl')
                ->whereColumn('lwl.lineside_warehouse_id', 'lineside_warehouses.id')
                ->where('lwl.tenant_key', $tenantKey)
                ->where('lwl.line_id', $line->id));
        if ($writePdo) {
            $assignedQuery->useWritePdo();
        }
        if ($assigned = $assignedQuery->first()) {
            return $assigned;
        }

        $workshopQuery = LinesideWarehouse::where('tenant_id', $line->tenant_id)
            ->where('tenant_key', $tenantKey)
            ->where('scope', LinesideWarehouse::SCOPE_WORKSHOP);
        if ($writePdo) {
            $workshopQuery->useWritePdo();
        }

        return $workshopQuery->first();
    }

    private function initialize(Line $line): LinesideWarehouse
    {
        $tenantKey = $line->tenant_id ?? 0;
        if ($existing = $this->findAssignedOrWorkshop($line)) {
            return $existing;
        }

        try {
            // Nested transaction creates a savepoint so a PG unique race leaves the caller usable.
            return DB::transaction(function () use ($line, $tenantKey) {
                if (DB::getDriverName() === 'pgsql') {
                    DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ['lineside-topology:'.$tenantKey]);
                }
                if ($existing = $this->findAssignedOrWorkshop($line, writePdo: true)) {
                    return $existing;
                }
                $code = 'LS-'.$line->id;
                if (LinesideWarehouse::where('tenant_id', $line->tenant_id)->where('tenant_key', $tenantKey)->where('code', $code)->exists()) {
                    do {
                        $code = 'LS-'.$line->id.'-'.strtoupper(Str::random(4));
                    } while (LinesideWarehouse::where('tenant_id', $line->tenant_id)->where('tenant_key', $tenantKey)->where('code', $code)->exists());
                }
                $warehouse = LinesideWarehouse::create([
                    'tenant_id' => $line->tenant_id,
                    'tenant_key' => $tenantKey,
                    'line_id' => $line->id,
                    'scope' => LinesideWarehouse::SCOPE_LINES,
                    'code' => $code,
                    'name' => mb_substr($line->name, 0, 157).'线边仓',
                    'is_active' => true,
                    'high_value_threshold' => 500,
                ]);
                $trashedIds = LinesideWarehouse::onlyTrashed()
                    ->where('tenant_id', $line->tenant_id)
                    ->where('tenant_key', $tenantKey)
                    ->whereExists(fn ($q) => $q->from('lineside_warehouse_lines as lwl')
                        ->whereColumn('lwl.lineside_warehouse_id', 'lineside_warehouses.id')
                        ->where('lwl.tenant_key', $tenantKey)
                        ->where('lwl.line_id', $line->id))
                    ->pluck('id')
                    ->all();
                if ($trashedIds !== []) {
                    DB::table('lineside_warehouse_lines')
                        ->where('tenant_key', $tenantKey)
                        ->where('line_id', $line->id)
                        ->whereIn('lineside_warehouse_id', $trashedIds)
                        ->delete();
                    LinesideWarehouse::onlyTrashed()
                        ->whereIn('id', $trashedIds)
                        ->where('line_id', $line->id)
                        ->update(['line_id' => null]);
                }
                $now = now();
                DB::table('lineside_warehouse_lines')->insert([
                    'tenant_id' => $line->tenant_id,
                    'tenant_key' => $tenantKey,
                    'lineside_warehouse_id' => $warehouse->id,
                    'line_id' => $line->id,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                return $warehouse;
            });
        } catch (UniqueConstraintViolationException $exception) {
            return $this->findAssignedOrWorkshop($line, writePdo: true) ?? throw $exception;
        }
    }

    public function store(User $actor, array $data): LinesideWarehouse
    {
        $tenantKey = $actor->tenant_id ?? 0;
        $scope = $data['scope'];

        return DB::transaction(function () use ($actor, $tenantKey, $scope, $data) {
            if (DB::getDriverName() === 'pgsql') {
                DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ['lineside-topology:'.$tenantKey]);
            }

            $targetLineIds = null;
            if ($scope === LinesideWarehouse::SCOPE_WORKSHOP) {
                $this->assertFullWorkshopAuthority($actor);
                Execution::require(empty($data['line_ids']), '全车间共用线边仓无需指定具体产线。');
                $duplicate = LinesideWarehouse::where('tenant_id', $actor->tenant_id)
                    ->where('tenant_key', $tenantKey)
                    ->where('scope', LinesideWarehouse::SCOPE_WORKSHOP)
                    ->exists();
                Execution::require(! $duplicate, '本组织已存在全车间共用线边仓，请直接编辑原共用仓或先调整其适用范围。');
            } else {
                $targetLineIds = $this->validateTargetLines($actor, $data['line_ids'] ?? null);
            }

            $code = $this->resolveUniqueCode($actor->tenant_id, $tenantKey, $scope, $data['code'] ?? null);
            $warehouse = LinesideWarehouse::create([
                'tenant_id' => $actor->tenant_id,
                'tenant_key' => $tenantKey,
                'line_id' => $scope === LinesideWarehouse::SCOPE_LINES && count($targetLineIds) === 1 ? $targetLineIds[0] : null,
                'scope' => $scope,
                'code' => $code,
                'name' => trim((string) $data['name']),
                'high_value_threshold' => $data['high_value_threshold'] ?? 500,
                'is_active' => $data['is_active'] ?? true,
                'notes' => $data['notes'] ?? null,
            ]);

            $this->applyTopology($actor, $warehouse, $scope, $targetLineIds, (bool) ($data['detach_other_lines'] ?? false));

            return $this->hydrateOne($actor, $warehouse->refresh());
        });
    }

    public function configure(User $actor, int $id, array $data): LinesideWarehouse
    {
        $tenantKey = $actor->tenant_id ?? 0;

        return DB::transaction(function () use ($actor, $tenantKey, $id, $data) {
            if (DB::getDriverName() === 'pgsql') {
                DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ['lineside-topology:'.$tenantKey]);
            }

            $warehouse = $this->visible($actor)->lockForUpdate()->findOrFail($id);
            $this->assertCanConfigureWarehouse($actor, $warehouse);
            $targetScope = $data['scope'] ?? $warehouse->scope;
            $switchingScope = $targetScope !== $warehouse->scope;
            $hasLineIds = array_key_exists('line_ids', $data);
            $targetLineIds = null;

            if ($targetScope === LinesideWarehouse::SCOPE_WORKSHOP) {
                $this->assertFullWorkshopAuthority($actor);
                Execution::require(empty($data['line_ids']), '全车间共用线边仓无需指定具体产线。');
                $duplicate = LinesideWarehouse::where('tenant_id', $actor->tenant_id)
                    ->where('tenant_key', $tenantKey)
                    ->where('scope', LinesideWarehouse::SCOPE_WORKSHOP)
                    ->whereKeyNot($warehouse->id)
                    ->exists();
                Execution::require(! $duplicate, '本组织已存在全车间共用线边仓，请直接编辑原共用仓或先调整其适用范围。');
            } elseif ($switchingScope || $hasLineIds) {
                $targetLineIds = $this->validateTargetLines($actor, $data['line_ids'] ?? null);
            }

            $fields = array_intersect_key($data, array_flip(['name', 'high_value_threshold', 'is_active', 'notes']));
            if ($switchingScope) {
                if ($warehouse->scope === LinesideWarehouse::SCOPE_WORKSHOP) {
                    $this->assertEmptyBalances([$warehouse->id]);
                }
                $fields['scope'] = $targetScope;
            }
            if ($fields !== []) {
                $warehouse->update($fields);
            }

            if ($targetScope === LinesideWarehouse::SCOPE_WORKSHOP) {
                $this->applyTopology($actor, $warehouse, $targetScope, null, (bool) ($data['detach_other_lines'] ?? false));
            } elseif ($targetLineIds !== null) {
                $this->applyTopology($actor, $warehouse, $targetScope, $targetLineIds, false);
            }

            return $this->hydrateOne($actor, $warehouse->refresh());
        });
    }

    private function assertCanConfigureWarehouse(User $actor, LinesideWarehouse $warehouse): void
    {
        if ($this->isFullAccessActor($actor)) {
            return;
        }
        if ($warehouse->scope === LinesideWarehouse::SCOPE_WORKSHOP) {
            $this->assertFullWorkshopAuthority($actor);

            return;
        }

        $tenantKey = $actor->tenant_id ?? 0;
        $currentLineIds = DB::table('lineside_warehouse_lines as lwl')
            ->join('lines as l', 'l.id', '=', 'lwl.line_id')
            ->where('lwl.lineside_warehouse_id', $warehouse->id)
            ->where('lwl.tenant_key', $tenantKey)
            ->where('l.tenant_id', $actor->tenant_id)
            ->where('l.is_active', true)
            ->whereNull('l.deleted_at')
            ->pluck('lwl.line_id')
            ->all();

        abort_if($currentLineIds === [], 403, '仅全厂主管可管理未绑定产线的历史线边仓。');
        $allowedCount = $this->lines($actor)->whereIn('lines.id', $currentLineIds)->count();
        abort_unless($allowedCount === count($currentLineIds), 403, '您无权管理该共用线边仓的全部关联产线。');
    }

    private function assertFullWorkshopAuthority(User $actor): void
    {
        if ($this->isFullAccessActor($actor)) {
            return;
        }
        $allActiveCount = Line::where('tenant_id', $actor->tenant_id)->active()->count();
        $actorActiveCount = $this->lines($actor)->count();
        abort_unless($allActiveCount > 0 && $actorActiveCount === $allActiveCount, 403, '仅可访问全部活跃产线的主管可配置全车间共用线边仓。');
    }

    /** @return list<int> */
    private function validateTargetLines(User $actor, mixed $rawLineIds): array
    {
        $lineIds = array_values(array_unique(array_map('intval', is_array($rawLineIds) ? $rawLineIds : [])));
        Execution::require($lineIds !== [], '指定产线共用仓请至少选择一条产线。');

        $tenantLines = Line::where('tenant_id', $actor->tenant_id)->active()->whereIn('id', $lineIds)->pluck('id');
        Execution::require($tenantLines->count() === count($lineIds), '所选产线不存在、已停用或不属于当前组织。');

        $allowedCount = $this->lines($actor)->whereIn('lines.id', $lineIds)->count();
        abort_unless($allowedCount === count($lineIds), 403, '您无权管理部分所选产线。');

        return $lineIds;
    }

    private function resolveUniqueCode(?int $tenantId, int $tenantKey, string $scope, ?string $requestedCode): string
    {
        $trimmed = trim((string) $requestedCode);
        if ($trimmed !== '') {
            $exists = LinesideWarehouse::where('tenant_id', $tenantId)
                ->where('tenant_key', $tenantKey)
                ->where('code', $trimmed)
                ->exists();
            Execution::require(! $exists, '线边仓编码已被占用，请更换编码。');

            return $trimmed;
        }

        if ($scope === LinesideWarehouse::SCOPE_WORKSHOP) {
            $candidate = 'LS-SHOP';
            if (! LinesideWarehouse::where('tenant_id', $tenantId)->where('tenant_key', $tenantKey)->where('code', $candidate)->exists()) {
                return $candidate;
            }

            do {
                $candidate = 'LS-SHOP-'.strtoupper(Str::random(4));
            } while (LinesideWarehouse::where('tenant_id', $tenantId)->where('tenant_key', $tenantKey)->where('code', $candidate)->exists());

            return $candidate;
        }

        do {
            $candidate = 'LS-G-'.strtoupper(Str::random(6));
        } while (LinesideWarehouse::where('tenant_id', $tenantId)->where('tenant_key', $tenantKey)->where('code', $candidate)->exists());

        return $candidate;
    }

    private function applyTopology(User $actor, LinesideWarehouse $warehouse, string $scope, ?array $targetLineIds, bool $detachOtherLines): void
    {
        $tenantKey = $actor->tenant_id ?? 0;
        $now = now();

        if ($scope === LinesideWarehouse::SCOPE_WORKSHOP) {
            DB::table('lineside_warehouse_lines')->where('lineside_warehouse_id', $warehouse->id)->delete();
            if ($warehouse->line_id !== null) {
                $warehouse->update(['line_id' => null]);
            }

            if ($detachOtherLines) {
                $others = LinesideWarehouse::where('tenant_id', $actor->tenant_id)
                    ->where('tenant_key', $tenantKey)
                    ->where('scope', LinesideWarehouse::SCOPE_LINES)
                    ->whereKeyNot($warehouse->id)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();
                if ($others->isNotEmpty()) {
                    $otherIds = $others->modelKeys();
                    $this->assertEmptyBalances($otherIds);
                    DB::table('lineside_warehouse_lines')->whereIn('lineside_warehouse_id', $otherIds)->delete();
                    foreach ($others as $other) {
                        if ($other->line_id !== null) {
                            $other->update(['line_id' => null]);
                        }
                        $this->archiveIfEmpty($other);
                    }
                }
            }

            return;
        }

        // A line without an explicit link currently draws from the workshop store.
        $linked = $this->activeLineLinks($actor->tenant_id, $tenantKey, $targetLineIds);
        if (array_diff($targetLineIds, $linked->keys()->all()) !== []) {
            $workshop = LinesideWarehouse::where('tenant_key', $tenantKey)->where('scope', LinesideWarehouse::SCOPE_WORKSHOP)
                ->whereKeyNot($warehouse->id)->lockForUpdate()->first();
            if ($workshop) {
                $this->assertEmptyBalances([$workshop->id]);
            }
        }
        if (DB::table('lineside_warehouse_lines')->where('lineside_warehouse_id', $warehouse->id)
            ->whereNotIn('line_id', $targetLineIds)->exists()) {
            $this->assertEmptyBalances([$warehouse->id]);
        }

        $affectedIds = DB::table('lineside_warehouse_lines')
            ->where('tenant_key', $tenantKey)
            ->whereIn('line_id', $targetLineIds)
            ->where('lineside_warehouse_id', '!=', $warehouse->id)
            ->distinct()
            ->pluck('lineside_warehouse_id')
            ->sort()
            ->values()
            ->all();

        $affectedWarehouses = $affectedIds === []
            ? collect()
            : LinesideWarehouse::where('tenant_id', $actor->tenant_id)
                ->where('tenant_key', $tenantKey)
                ->whereIn('id', $affectedIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

        $affectedIds = $affectedWarehouses->keys()->all();
        $trashedIds = DB::table('lineside_warehouse_lines')
            ->where('tenant_key', $tenantKey)
            ->whereIn('line_id', $targetLineIds)
            ->where('lineside_warehouse_id', '!=', $warehouse->id)
            ->whereNotIn('lineside_warehouse_id', $affectedIds)
            ->distinct()
            ->pluck('lineside_warehouse_id')
            ->all();

        $this->assertEmptyBalances($affectedIds);
        DB::table('lineside_warehouse_lines')
            ->where('tenant_key', $tenantKey)
            ->whereIn('line_id', $targetLineIds)
            ->delete();
        if ($trashedIds !== []) {
            LinesideWarehouse::onlyTrashed()
                ->whereIn('id', $trashedIds)
                ->whereIn('line_id', $targetLineIds)
                ->update(['line_id' => null]);
        }
        DB::table('lineside_warehouse_lines')
            ->where('lineside_warehouse_id', $warehouse->id)
            ->whereNotIn('line_id', $targetLineIds)
            ->delete();

        DB::table('lineside_warehouse_lines')->insert(array_map(fn (int $lineId) => [
            'tenant_id' => $actor->tenant_id,
            'tenant_key' => $tenantKey,
            'lineside_warehouse_id' => $warehouse->id,
            'line_id' => $lineId,
            'created_at' => $now,
            'updated_at' => $now,
        ], $targetLineIds));

        $warehouse->update(['line_id' => count($targetLineIds) === 1 ? $targetLineIds[0] : null]);

        $affectedIdsList = $affectedWarehouses->keys()->all();
        if ($affectedIdsList !== []) {
            DB::table('lineside_warehouse_lines')
                ->where('tenant_key', $tenantKey)
                ->whereIn('lineside_warehouse_id', $affectedIdsList)
                ->whereNotIn('line_id', Line::where('tenant_id', $actor->tenant_id)->active()->select('id'))
                ->delete();
        }

        foreach ($affectedWarehouses as $affected) {
            $remaining = DB::table('lineside_warehouse_lines')
                ->where('lineside_warehouse_id', $affected->id)
                ->orderBy('line_id')
                ->pluck('line_id');
            $affected->update(['line_id' => $remaining->count() === 1 ? $remaining->first() : null]);
            if ($remaining->isEmpty()) {
                $this->archiveIfEmpty($affected);
            }
        }
    }

    private function lockTopologyForPosting(?int $tenantId): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::select('SELECT pg_advisory_xact_lock_shared(hashtext(?))', ['lineside-topology:'.($tenantId ?? 0)]);
        }
    }

    private function assertEmptyBalances(array $warehouseIds): void
    {
        if ($warehouseIds !== []) {
            $balances = LinesideBalance::whereIn('lineside_warehouse_id', $warehouseIds)->orderBy('id')
                ->lockForUpdate()->pluck('on_hand_qty');
            Execution::require(! $balances->contains(fn ($qty) => (float) $qty != 0),
                '原线边仓仍有非零库存，请先完成盘点并结清余额，再调整产线归属。');
        }
    }

    private function archiveIfEmpty(LinesideWarehouse $warehouse): void
    {
        $hasLinks = DB::table('lineside_warehouse_lines')->where('lineside_warehouse_id', $warehouse->id)->exists();
        if ($hasLinks) {
            return;
        }
        $hasHistory = LinesideBalance::where('lineside_warehouse_id', $warehouse->id)->exists()
            || LinesideMovement::where('lineside_warehouse_id', $warehouse->id)->exists()
            || LinesideStocktake::withTrashed()->where('lineside_warehouse_id', $warehouse->id)->exists();
        if (! $hasHistory) {
            $warehouse->delete();
        }
    }

    private function activeLineLinks(?int $tenantId, int $tenantKey, array $lineIds): Collection
    {
        if ($lineIds === []) {
            return collect();
        }

        return DB::table('lineside_warehouse_lines as lwl')
            ->join('lineside_warehouses as lw', 'lw.id', '=', 'lwl.lineside_warehouse_id')
            ->where('lw.tenant_id', $tenantId)
            ->where('lwl.tenant_key', $tenantKey)
            ->whereNull('lw.deleted_at')
            ->whereIn('lwl.line_id', $lineIds)
            ->pluck('lwl.lineside_warehouse_id', 'lwl.line_id');
    }

    private function hydrateOne(User $actor, LinesideWarehouse $warehouse): LinesideWarehouse
    {
        return $this->hydrate($actor, new \Illuminate\Database\Eloquent\Collection([$warehouse]))->first();
    }

    private function hydrate(User $actor, Collection $warehouses): Collection
    {
        if ($warehouses->isEmpty()) {
            return $warehouses;
        }

        $ids = $warehouses->modelKeys();
        $tenantKey = $actor->tenant_id ?? 0;
        $isFull = $this->isFullAccessActor($actor);
        $allowedLineIds = $isFull ? null : $this->lines($actor)->pluck('lines.id')->flip();

        $boundRows = DB::table('lineside_warehouse_lines as lwl')
            ->join('lines as l', 'l.id', '=', 'lwl.line_id')
            ->whereIn('lwl.lineside_warehouse_id', $ids)
            ->where('lwl.tenant_key', $tenantKey)
            ->where('l.tenant_id', $actor->tenant_id)
            ->where('l.is_active', true)
            ->whereNull('l.deleted_at')
            ->orderBy('l.code')
            ->orderBy('l.id')
            ->get(['lwl.lineside_warehouse_id', 'l.id', 'l.code', 'l.name'])
            ->groupBy('lineside_warehouse_id');

        $hasBalances = LinesideBalance::whereIn('lineside_warehouse_id', $ids)->distinct()->pluck('lineside_warehouse_id')->flip();
        $hasMovements = LinesideMovement::whereIn('lineside_warehouse_id', $ids)->distinct()->pluck('lineside_warehouse_id')->flip();
        $hasStocktakes = LinesideStocktake::whereIn('lineside_warehouse_id', $ids)->distinct()->pluck('lineside_warehouse_id')->flip();

        $workshopCoveredCount = null;
        if ($warehouses->contains('scope', LinesideWarehouse::SCOPE_WORKSHOP)) {
            $workshopCoveredCount = $this->lines($actor)
                ->whereNotExists(fn ($q) => $q->from('lineside_warehouse_lines as lwl')
                    ->join('lineside_warehouses as lw', 'lw.id', '=', 'lwl.lineside_warehouse_id')
                    ->whereColumn('lwl.line_id', 'lines.id')
                    ->where('lwl.tenant_key', $tenantKey)
                    ->whereNull('lw.deleted_at'))
                ->count();
        }

        return $warehouses->map(function (LinesideWarehouse $warehouse) use ($boundRows, $hasBalances, $hasMovements, $hasStocktakes, $workshopCoveredCount, $isFull, $allowedLineIds) {
            $bound = $boundRows->get($warehouse->id, collect());
            $allLineItems = $bound->map(fn ($row) => ['id' => (int) $row->id, 'code' => $row->code, 'name' => $row->name])->values()->all();
            $visibleItems = $isFull
                ? $allLineItems
                : array_values(array_filter($allLineItems, fn (array $item) => $allowedLineIds->has($item['id'])));
            $visibleLineIds = array_column($visibleItems, 'id');
            $hasHistory = $hasBalances->has($warehouse->id) || $hasMovements->has($warehouse->id) || $hasStocktakes->has($warehouse->id);

            if ($warehouse->scope === LinesideWarehouse::SCOPE_WORKSHOP) {
                $lineName = $workshopCoveredCount > 0 ? "全车间共用（{$workshopCoveredCount} 条产线）" : '全车间共用';
                $warehouse->setAttribute('covered_line_count', $workshopCoveredCount);
            } elseif (! $isFull && count($allLineItems) > count($visibleItems) && $visibleItems !== []) {
                $lineName = implode('、', array_column($visibleItems, 'name')).' 等共用';
            } elseif (count($visibleItems) === 1) {
                $lineName = $visibleItems[0]['name'];
            } elseif (count($visibleItems) > 1) {
                $lineName = implode('、', array_column($visibleItems, 'name'));
            } else {
                $lineName = '历史台账（未绑定产线）';
            }

            return $warehouse
                ->setAttribute('line_id', $warehouse->scope === LinesideWarehouse::SCOPE_LINES && count($allLineItems) === 1 && count($visibleItems) === 1 ? $visibleLineIds[0] : null)
                ->setAttribute('line_name', $lineName)
                ->setAttribute('line_ids', $visibleLineIds)
                ->setAttribute('lines', $visibleItems)
                ->setAttribute('has_history', $hasHistory);
        });
    }

    public function highValue(User $actor, int $id, ?bool $override): LinesideBalance
    {
        $balance = LinesideBalance::where('tenant_id', $actor->tenant_id)
            ->whereIn('lineside_warehouse_id', $this->visible($actor)->select('id'))->findOrFail($id);
        $balance->update(['is_high_value_override' => $override]);
        $warehouse = $this->visible($actor)->findOrFail($balance->lineside_warehouse_id);

        return $this->balances($warehouse)->findOrFail($id);
    }

    public function balances(LinesideWarehouse $warehouse, array $filter = []): Builder
    {
        $high = 'COALESCE(lineside_balances.is_high_value_override, COALESCE(m.unit_price >= ?, false))';
        $threshold = [$warehouse->high_value_threshold];
        $query = LinesideBalance::where('lineside_balances.tenant_id', $warehouse->tenant_id)
            ->where('lineside_warehouse_id', $warehouse->id)
            ->join('materials as m', 'm.id', '=', 'lineside_balances.material_id')->where('m.tenant_id', $warehouse->tenant_id)
            ->select('lineside_balances.*', 'm.code as material_code', 'm.name as material_name', 'm.unit_price')
            ->selectRaw("$high AS is_high_value", $threshold)
            ->withCasts(['is_high_value' => 'boolean', 'unit_price' => 'decimal:4'])
            ->orderBy('lineside_balances.id');
        if (isset($filter['q'])) {
            $pattern = '%'.$filter['q'].'%';
            $query->where(fn ($q) => $q->whereLike('m.code', $pattern)->orWhereLike('m.name', $pattern));
        }
        if (isset($filter['project_ref'])) {
            $query->whereIn('lineside_balances.id', LinesideMovement::where('tenant_id', $warehouse->tenant_id)
                ->where('lineside_warehouse_id', $warehouse->id)->where('project_ref', $filter['project_ref'])->select('balance_id'));
        }
        if (isset($filter['category'])) {
            $query->where('lineside_balances.category', $filter['category']);
        }
        if (isset($filter['high_value'])) {
            $query->whereRaw($filter['high_value'] ? $high : "NOT ($high)", $threshold);
        }

        return $query;
    }

    public function summary(LinesideWarehouse $warehouse, array $filter, ?User $actor = null): array
    {
        $balances = $this->balances($warehouse, $filter)->get();
        $parts = $this->preassemblies($warehouse, $filter['project_ref'] ?? null, $actor);

        return [
            'balances' => $balances, 'preassemblies' => $parts,
            'kpis' => [
                'balance_count' => $balances->count(), 'high_value_count' => $balances->where('is_high_value', true)->count(),
                'negative_count' => $balances->where('on_hand_qty', '<', 0)->count(), 'preassembly_count' => $parts->count(),
            ],
        ];
    }

    /** @return list<int> */
    private function coveredLineIds(LinesideWarehouse $warehouse, ?User $actor = null): array
    {
        $tenantKey = $warehouse->tenant_key ?? ($warehouse->tenant_id ?? 0);
        if ($warehouse->scope === LinesideWarehouse::SCOPE_WORKSHOP) {
            $baseQuery = $actor !== null && ! $this->isFullAccessActor($actor)
                ? $this->lines($actor)
                : Line::where('tenant_id', $warehouse->tenant_id)->active();

            return $baseQuery
                ->whereNotExists(fn ($q) => $q->from('lineside_warehouse_lines as lwl')
                    ->join('lineside_warehouses as lw', 'lw.id', '=', 'lwl.lineside_warehouse_id')
                    ->whereColumn('lwl.line_id', 'lines.id')
                    ->where('lwl.tenant_key', $tenantKey)
                    ->whereNull('lw.deleted_at'))
                ->pluck('lines.id')
                ->map(fn ($id) => (int) $id)
                ->all();
        }

        $query = DB::table('lineside_warehouse_lines as lwl')
            ->join('lines as l', 'l.id', '=', 'lwl.line_id')
            ->where('lwl.lineside_warehouse_id', $warehouse->id)
            ->where('lwl.tenant_key', $tenantKey)
            ->where('l.tenant_id', $warehouse->tenant_id)
            ->where('l.is_active', true)
            ->whereNull('l.deleted_at');
        if ($actor !== null && ! $this->isFullAccessActor($actor)) {
            $query->whereIn('l.id', $this->lines($actor)->select('lines.id'));
        }

        return $query->pluck('l.id')->map(fn ($id) => (int) $id)->all();
    }

    private function preassemblies(LinesideWarehouse $warehouse, ?string $project, ?User $actor = null): Collection
    {
        $lineIds = $this->coveredLineIds($warehouse, $actor);
        if ($lineIds === []) {
            return collect();
        }

        // Mirror PreassemblyInventory: removed pieces with binding history cannot go back into stock.
        $query = DB::table(PreassemblyInventory::PARTS.' as p')
            ->join(PreassemblyInventory::BATCHES.' as b', 'b.id', '=', 'p.preassembly_batch_id')
            ->join('work_orders as w', 'w.id', '=', 'b.work_order_id')
            ->join('execution_cards as c', 'c.id', '=', 'p.source_card_id')
            ->join('serial_units as u', 'u.id', '=', 'c.serial_unit_id')
            ->where('b.tenant_key', $warehouse->tenant_key)->where('w.tenant_id', $warehouse->tenant_id)
            ->whereIn('w.line_id', $lineIds)->whereNull('w.deleted_at')->whereColumn('c.work_order_id', 'w.id')
            ->where('u.tenant_id', $warehouse->tenant_id)->whereNotNull('c.completed_at')->whereNotNull('u.produced_at')
            ->whereNotIn('u.status', [SerialUnit::STATUS_BLOCKED, ...SerialUnit::TERMINAL_STATUSES])
            ->whereNotExists(fn ($q) => $q->from(PreassemblyInventory::BINDINGS.' as binding')->whereColumn('binding.preassembly_part_id', 'p.id'));
        if ($project !== null) {
            $query->whereRaw("COALESCE(NULLIF(w.erp_project_no, ''), w.customer_order_no) = ?", [$project]);
        }

        return $query->orderBy('p.id')->get([
            'b.code as batch_code', 'p.code as part_code', 'u.psn', 'w.order_no', 'b.status', 'p.recorded_at',
        ]);
    }

    public function movements(LinesideWarehouse $warehouse, array $filter = [], ?User $actor = null): Builder
    {
        $query = LinesideMovement::where('lineside_movements.tenant_id', $warehouse->tenant_id)
            ->where('lineside_warehouse_id', $warehouse->id)
            ->join('materials as m', 'm.id', '=', 'lineside_movements.material_id')->where('m.tenant_id', $warehouse->tenant_id)
            ->leftJoin('lines as l', fn ($join) => $join->on('l.id', '=', 'lineside_movements.line_id')->where('l.tenant_id', $warehouse->tenant_id))
            ->leftJoin('work_orders as wo', fn ($join) => $join->on('wo.id', '=', 'lineside_movements.work_order_id')
                ->where('wo.tenant_id', $warehouse->tenant_id))
            ->leftJoin('serial_units as u', fn ($join) => $join->on('u.id', '=', 'lineside_movements.serial_unit_id')
                ->where('u.tenant_id', $warehouse->tenant_id))
            ->leftJoin('users as actor', fn ($join) => $join->on('actor.id', '=', 'lineside_movements.performed_by')
                ->where('actor.tenant_id', $warehouse->tenant_id))
            ->when($actor !== null && ! $this->isFullAccessActor($actor), fn ($q) => $q->where(fn ($sub) => $sub
                ->whereNull('lineside_movements.line_id')
                ->orWhereIn('lineside_movements.line_id', $this->lines($actor)->select('lines.id'))))
            ->select('lineside_movements.*', 'm.code as material_code', 'm.name as material_name', 'l.code as line_code', 'l.name as line_name',
                'wo.order_no as work_order_no', 'u.serial_no', 'actor.name as performed_by_name')
            ->latest('lineside_movements.id');
        foreach (['movement_type', 'project_ref'] as $field) {
            if (isset($filter[$field])) {
                $query->where('lineside_movements.'.$field, $filter[$field]);
            }
        }

        return $query;
    }

    public function manual(User $actor, array $data): LinesideMovement
    {
        $warehouse = $this->resolveTarget($actor, $data);
        $quantity = LinesideLedger::quantity($data['quantity']);
        $key = 'manual:'.$data['idempotency_key'];
        $hash = hash('sha256', Execution::json([
            $warehouse->id, (int) ($data['material_id'] ?? 0), $data['material_code'] ?? null, $data['material_revision'] ?? null,
            $data['category'], $data['movement_type'], (string) $quantity, $data['reason'], $data['project_ref'] ?? null,
        ]));
        if ($prior = $this->replayManual($actor, $warehouse, $key, $hash)) {
            return $prior;
        }
        Execution::require($warehouse->is_active, '该线边仓已停用。');
        $material = Material::where('tenant_id', $actor->tenant_id)->active()
            ->when(isset($data['material_id']), fn ($q) => $q->whereKey($data['material_id']))
            ->when(isset($data['material_code']), fn ($q) => $q->where('code', $data['material_code']))->firstOrFail();
        $entry = [
            'line_id' => isset($data['line_id']) ? (int) $data['line_id'] : $warehouse->line_id,
            'material_id' => $material->id, 'material_revision' => $data['material_revision'] ?? null,
            'category' => $data['category'], 'uom' => $material->unit_of_measure, 'movement_type' => $data['movement_type'],
            'quantity_delta' => (string) ($data['movement_type'] === 'opening_balance' ? $quantity : $quantity->negated()),
            'project_ref' => $data['project_ref'] ?? null, 'reason' => $data['reason'], 'performed_by' => $actor->id,
            'idempotency_key' => $key, 'payload_hash' => $hash,
        ];
        try {
            $movement = DB::transaction(function () use ($actor, $data, $warehouse, $entry) {
                $this->lockTopologyForPosting($actor->tenant_id);
                $current = $this->resolveTarget($actor, ['lineside_warehouse_id' => $warehouse->id] + $data);
                Execution::require($current->id === $warehouse->id && $current->is_active, '线边仓归属或状态已变更，请刷新后重试。');

                return $this->ledger->post($current, [$entry], manual: true)->sole();
            });
        } catch (UniqueConstraintViolationException $exception) {
            // Different materials do not share a row lock. Re-read only after the losing insert rolls back.
            return $this->replayManual($actor, $warehouse, $key, $hash) ?? throw $exception;
        }

        return $this->movements($warehouse, [], $actor)->findOrFail($movement->id);
    }

    private function replayManual(User $actor, LinesideWarehouse $warehouse, string $key, string $hash): ?LinesideMovement
    {
        $prior = LinesideMovement::where('tenant_id', $actor->tenant_id)->where('tenant_key', $actor->tenant_id ?? 0)
            ->where('idempotency_key', $key)->useWritePdo()->first();
        if (! $prior) {
            return null;
        }
        $this->visible($actor)->findOrFail($prior->lineside_warehouse_id);
        abort_unless(hash_equals((string) $prior->payload_hash, $hash), 409, '此操作编号已用于不同的手工流水。');

        return $this->movements($warehouse, [], $actor)->findOrFail($prior->id);
    }
}
