<?php

namespace App\Services\Execution;

use App\Models\ExecutionMaterialVoucherLine;
use App\Models\Line;
use App\Models\LinesideBalance;
use App\Models\LinesideMovement;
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
        $order = $groups[0]['order'];
        $line = Line::where('tenant_id', $order->tenant_id)->find($order->line_id);
        if (! $line) {
            return;
        }
        $entries = [];
        foreach ($groups as $group) {
            $source = $group['order'];
            abort_unless($source->line_id === $order->line_id && $source->tenant_id === $order->tenant_id, 404);
            foreach ($group['entries'] as $entry) {
                $entries[] = [
                    ...$entry, 'work_order_id' => $source->id, 'performed_by' => $group['actor_id'],
                    'project_ref' => $source->erp_project_no ?: $source->customer_order_no,
                ];
            }
        }
        $materials = Material::withTrashed()->where('tenant_id', $line->tenant_id)
            ->whereIn('id', array_column($entries, 'material_id'))->get()->keyBy('id');
        $resolved = [];
        foreach ($entries as $entry) {
            $material = $materials->get($entry['material_id']);
            if (! $material) {
                // Historical locked plans can outlive a purged material. Never debit another tenant.
                continue;
            }
            $entry['category'] ??= $material->is_manufactured ? 'semi_finished' : 'main_material';
            $resolved[] = [...$entry, 'uom' => $material->unit_of_measure];
        }
        if ($resolved) {
            $this->ledger->post($this->initialize($line), $resolved);
        }
    }

    public function lines(User $actor): Builder
    {
        return Line::where('tenant_id', $actor->tenant_id)->active()
            ->when(! $actor->hasAnyRole(['Admin', 'Supervisor']), fn ($q) => $q->whereIn('lines.id', $actor->lines()->select('lines.id')));
    }

    public function visible(User $actor): Builder
    {
        return LinesideWarehouse::where('tenant_id', $actor->tenant_id)->where('tenant_key', $actor->tenant_id ?? 0)
            ->whereIn('line_id', $this->lines($actor)->select('lines.id'));
    }

    public function warehouses(User $actor): Collection
    {
        $lines = $this->lines($actor)->orderBy('id')->get();
        $existing = $this->visible($actor)->get()->keyBy('line_id');

        return $lines->map(function ($line) use ($existing) {
            $warehouse = $existing->get($line->id) ?? $this->initialize($line);

            return $warehouse->setAttribute('line_name', $line->name);
        });
    }

    public function forLine(User $actor, int $lineId): LinesideWarehouse
    {
        return $this->initialize($this->lines($actor)->findOrFail($lineId));
    }

    private function initialize(Line $line): LinesideWarehouse
    {
        $identity = ['tenant_id' => $line->tenant_id, 'tenant_key' => $line->tenant_id ?? 0, 'line_id' => $line->id];
        $query = LinesideWarehouse::where($identity);
        if ($warehouse = $query->first()) {
            return $warehouse;
        }
        try {
            // Nested transaction creates a savepoint so a PG unique race leaves the caller usable.
            return DB::transaction(fn () => LinesideWarehouse::create([
                ...$identity, 'code' => 'LS-'.$line->id, 'name' => mb_substr($line->name, 0, 157).'线边仓',
                'is_active' => true, 'high_value_threshold' => 500,
            ]));
        } catch (UniqueConstraintViolationException $exception) {
            return $query->useWritePdo()->first() ?? throw $exception;
        }
    }

    public function configure(User $actor, int $id, array $data): LinesideWarehouse
    {
        $warehouse = $this->visible($actor)->findOrFail($id);
        $warehouse->update($data);

        return $warehouse->refresh()->setAttribute('line_name', $this->lines($actor)->findOrFail($warehouse->line_id)->name);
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
            ->where('lineside_warehouse_id', $warehouse->id)->where('line_id', $warehouse->line_id)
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

    public function summary(LinesideWarehouse $warehouse, array $filter): array
    {
        $balances = $this->balances($warehouse, $filter)->get();
        $parts = $this->preassemblies($warehouse, $filter['project_ref'] ?? null);

        return [
            'balances' => $balances, 'preassemblies' => $parts,
            'kpis' => [
                'balance_count' => $balances->count(), 'high_value_count' => $balances->where('is_high_value', true)->count(),
                'negative_count' => $balances->where('on_hand_qty', '<', 0)->count(), 'preassembly_count' => $parts->count(),
            ],
        ];
    }

    private function preassemblies(LinesideWarehouse $warehouse, ?string $project): Collection
    {
        // Mirror PreassemblyInventory: removed pieces with binding history cannot go back into stock.
        $query = DB::table(PreassemblyInventory::PARTS.' as p')
            ->join(PreassemblyInventory::BATCHES.' as b', 'b.id', '=', 'p.preassembly_batch_id')
            ->join('work_orders as w', 'w.id', '=', 'b.work_order_id')
            ->join('execution_cards as c', 'c.id', '=', 'p.source_card_id')
            ->join('serial_units as u', 'u.id', '=', 'c.serial_unit_id')
            ->where('b.tenant_key', $warehouse->tenant_key)->where('w.tenant_id', $warehouse->tenant_id)
            ->where('w.line_id', $warehouse->line_id)->whereNull('w.deleted_at')->whereColumn('c.work_order_id', 'w.id')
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

    public function movements(LinesideWarehouse $warehouse, array $filter = []): Builder
    {
        $query = LinesideMovement::where('lineside_movements.tenant_id', $warehouse->tenant_id)
            ->where('lineside_warehouse_id', $warehouse->id)->where('line_id', $warehouse->line_id)
            ->join('materials as m', 'm.id', '=', 'lineside_movements.material_id')->where('m.tenant_id', $warehouse->tenant_id)
            ->select('lineside_movements.*', 'm.code as material_code', 'm.name as material_name')
            ->latest('lineside_movements.id');
        foreach (['movement_type', 'project_ref'] as $field) {
            if (isset($filter[$field])) {
                $query->where($field, $filter[$field]);
            }
        }

        return $query;
    }

    public function manual(User $actor, array $data): LinesideMovement
    {
        $warehouse = $this->forLine($actor, $data['line_id']);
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
            'material_id' => $material->id, 'material_revision' => $data['material_revision'] ?? null,
            'category' => $data['category'], 'uom' => $material->unit_of_measure, 'movement_type' => $data['movement_type'],
            'quantity_delta' => (string) ($data['movement_type'] === 'opening_balance' ? $quantity : $quantity->negated()),
            'project_ref' => $data['project_ref'] ?? null, 'reason' => $data['reason'], 'performed_by' => $actor->id,
            'idempotency_key' => $key, 'payload_hash' => $hash,
        ];
        try {
            $movement = DB::transaction(fn () => $this->ledger->post($warehouse, [$entry], manual: true)->sole());
        } catch (UniqueConstraintViolationException $exception) {
            // Different materials do not share a row lock. Re-read only after the losing insert rolls back.
            return $this->replayManual($actor, $warehouse, $key, $hash) ?? throw $exception;
        }

        return $this->movements($warehouse)->findOrFail($movement->id);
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

        return $this->movements($warehouse)->findOrFail($prior->id);
    }
}
