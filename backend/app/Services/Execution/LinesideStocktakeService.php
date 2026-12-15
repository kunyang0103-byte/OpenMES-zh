<?php

namespace App\Services\Execution;

use App\Models\LinesideBalance;
use App\Models\LinesideMovement;
use App\Models\LinesideStocktake as Stocktake;
use App\Models\LinesideStocktakeLine;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class LinesideStocktakeService
{
    public function __construct(private LinesideWarehouseService $warehouses, private LinesideLedger $ledger) {}

    public function visible(User $actor): Builder
    {
        return Stocktake::where('tenant_id', $actor->tenant_id)->where('tenant_key', $actor->tenant_id ?? 0)
            ->whereIn('lineside_warehouse_id', $this->warehouses->visible($actor)->select('id'));
    }

    public function detail(User $actor, int $id, bool $lock = false): Stocktake
    {
        return $this->visible($actor)->when($lock, fn ($q) => $q->lockForUpdate())
            ->with(['lines' => fn ($q) => $q->where('tenant_id', $actor->tenant_id)])->findOrFail($id);
    }

    public function create(User $actor, array $data): Stocktake
    {
        return DB::transaction(function () use ($actor, $data) {
            $warehouse = $this->warehouses->forLine($actor, $data['line_id']);
            $scope = $data['scope'];
            $selected = array_map('intval', $data['balance_ids'] ?? []);
            sort($selected);
            $hash = hash('sha256', Execution::json([
                $warehouse->id, $scope, $selected, $data['project_ref'] ?? null, $data['notes'] ?? null,
            ]));
            $identity = ['tenant_key' => $actor->tenant_id ?? 0, 'request_id' => $data['request_id']];
            // createOrFirst isolates a concurrent unique collision in a savepoint on PostgreSQL.
            $stocktake = Stocktake::where('tenant_id', $actor->tenant_id)->firstOrCreate($identity, [
                'tenant_id' => $actor->tenant_id, 'line_id' => $warehouse->line_id, 'lineside_warehouse_id' => $warehouse->id,
                'request_hash' => $hash, 'stocktake_no' => 'LS-'.Str::ulid(), 'scope' => $scope,
                'project_ref' => $data['project_ref'] ?? null, 'notes' => $data['notes'] ?? null,
                'status' => 'draft', 'created_by' => $actor->id,
            ]);
            if (! $stocktake->wasRecentlyCreated) {
                $existing = $this->detail($actor, $stocktake->id);
                abort_unless(hash_equals((string) $existing->request_hash, $hash), 409, '此请求编号已用于不同的盘点单。');

                return $existing;
            }

            Execution::require($warehouse->is_active, '该线边仓已停用。');
            $balances = $this->warehouses->balances($warehouse, [
                'project_ref' => $stocktake->project_ref,
                'high_value' => $scope === 'high_value' ? true : null,
                'category' => in_array($scope, ['consumable', 'semi_finished'], true) ? $scope : null,
            ])->when($scope === 'selected', fn ($q) => $q->whereKey($selected))
                ->addSelect(['book_movement_id' => LinesideMovement::select('id')
                    ->whereColumn('balance_id', 'lineside_balances.id')->where('tenant_id', $actor->tenant_id)
                    ->latest('id')->limit(1)])->get();
            Execution::require($balances->isNotEmpty() && ($scope !== 'selected' || count($selected) === $balances->count()),
                '没有可盘点的余额，或所选物料超出当前盘点范围。');
            $now = now();
            foreach ($balances->chunk(50) as $chunk) {
                LinesideStocktakeLine::insert($chunk->map(fn ($row) => [
                    'tenant_id' => $actor->tenant_id, 'stocktake_id' => $stocktake->id, 'balance_id' => $row->id,
                    'material_id' => $row->material_id, 'material_code' => $row->material_code, 'material_name' => $row->material_name,
                    'material_revision' => $row->material_revision, 'category' => $row->category, 'uom' => $row->uom,
                    'unit_price' => $row->unit_price, 'is_high_value' => $row->is_high_value,
                    'book_qty' => $row->on_hand_qty, 'book_movement_id' => $row->book_movement_id,
                    'created_at' => $now, 'updated_at' => $now,
                ])->all());
            }

            return $this->detail($actor, $stocktake->id);
        });
    }

    private function checkVersion(Stocktake $stocktake, ?int $version): void
    {
        abort_if($version !== null && $version !== (int) $stocktake->count_version,
            409, '其他人员已修改实盘量或处置方式，请重新打开盘点单核对。');
    }

    public function counts(User $actor, int $id, array $counts, ?int $version): Stocktake
    {
        return DB::transaction(function () use ($actor, $id, $counts, $version) {
            $stocktake = $this->detail($actor, $id, lock: true);
            abort_unless($stocktake->status === 'draft', 409, '仅草稿盘点单可录入数量。');
            $this->checkVersion($stocktake, $version);
            $lines = $stocktake->lines->keyBy('id');
            foreach ($counts as $count) {
                $line = $lines->get((int) $count['id']);
                Execution::require($line !== null, '请核对盘点明细是否属于当前盘点单。');
                $quantity = LinesideLedger::quantity($count['counted_qty']);
                $line->update([
                    'counted_qty' => (string) $quantity,
                    'variance_qty' => (string) $quantity->minus($line->book_qty),
                    'disposition' => $count['disposition'] ?? $line->disposition,
                    'notes' => array_key_exists('notes', $count) ? $count['notes'] : $line->notes,
                    'counted_at' => now(), 'counted_by' => $actor->id,
                ]);
            }
            $stocktake->increment('count_version');

            return $stocktake;
        });
    }

    public function confirm(User $actor, int $id, ?int $version): Stocktake
    {
        return DB::transaction(function () use ($actor, $id, $version) {
            $stocktake = $this->detail($actor, $id, lock: true);
            if ($stocktake->status === 'confirmed') {
                return $stocktake;
            }
            abort_unless($stocktake->status === 'draft', 409, '已取消的盘点单不能确认。');
            $this->checkVersion($stocktake, $version);
            Execution::require($stocktake->lines->isNotEmpty() && $stocktake->lines->whereNull('counted_qty')->isEmpty(),
                '请先录入全部盘点明细的实盘数量。');
            $balances = LinesideBalance::where('tenant_id', $actor->tenant_id)
                ->where('lineside_warehouse_id', $stocktake->lineside_warehouse_id)->where('line_id', $stocktake->line_id)
                ->whereKey($stocktake->lines->pluck('balance_id')->all())->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $latest = LinesideMovement::where('tenant_id', $actor->tenant_id)
                ->where('lineside_warehouse_id', $stocktake->lineside_warehouse_id)
                ->whereIntegerInRaw('balance_id', $balances->keys()->all())
                ->groupBy('balance_id')->selectRaw('balance_id, MAX(id) AS last_id')->pluck('last_id', 'balance_id');
            foreach ($stocktake->lines as $line) {
                $balance = $balances->get($line->balance_id);
                abort_unless($balance && $latest->get($balance->id) === $line->book_movement_id
                    && LinesideLedger::quantity($balance->on_hand_qty)->isEqualTo($line->book_qty),
                    409, '盘点期间账面数量已变动，请取消此单并重新盘点。');
                $count = LinesideLedger::quantity($line->counted_qty);
                $variance = $count->minus($balance->on_hand_qty);
                $line->update(['book_qty_at_confirm' => $balance->on_hand_qty, 'variance_qty' => (string) $variance]);
                $source = [
                    'stocktake_id' => $id, 'project_ref' => $stocktake->project_ref, 'reference' => $stocktake->stocktake_no,
                    'performed_by' => $actor->id, 'reason' => $line->notes ?? $stocktake->notes,
                ];
                if (! $variance->isZero()) {
                    $this->ledger->append($balance, [
                        ...$source, 'movement_type' => 'stocktake_adjust', 'quantity_delta' => (string) $variance,
                        'idempotency_key' => "stocktake_adjust:$id:{$line->id}",
                    ]);
                }
                if ($line->disposition === 'scrap_writeoff' && ! $count->isZero()) {
                    $this->ledger->append($balance, [
                        ...$source, 'movement_type' => 'scrap_writeoff', 'quantity_delta' => (string) $count->negated(),
                        'idempotency_key' => "stocktake_scrap:$id:{$line->id}",
                    ]);
                }
            }
            $stocktake->update(['status' => 'confirmed', 'confirmed_at' => now(), 'confirmed_by' => $actor->id]);

            return $stocktake;
        });
    }

    public function cancel(User $actor, int $id, string $reason): Stocktake
    {
        return DB::transaction(function () use ($actor, $id, $reason) {
            $stocktake = $this->detail($actor, $id, lock: true);
            if ($stocktake->status === 'cancelled' && $stocktake->cancel_reason === $reason) {
                return $stocktake;
            }
            abort_unless($stocktake->status === 'draft', 409, '仅草稿盘点单可取消。');
            $stocktake->update([
                'status' => 'cancelled', 'cancelled_at' => now(), 'cancelled_by' => $actor->id, 'cancel_reason' => $reason,
            ]);

            return $stocktake;
        });
    }
}
