<?php

namespace App\Services\Execution;

use App\Models\ExecutionMaterialVoucherLine;
use App\Models\MaterialLot;
use App\Models\SerialUnit;
use App\Models\SerialUnitComponent;
use App\Services\Quality\MaterialLotStopService;
use App\Support\UnitSerialisation;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class LotSerialRegistry
{
    public function __construct(
        private MaterialHandoffService $handoff,
        private UnitSerialisation $serialisation,
    ) {}

    public function requiresSerialRegistration(ExecutionMaterialVoucherLine $line, MaterialLot $lot): bool
    {
        return ! $line->is_consumable && ($line->supply_mode ?? 'factory_bind') === 'factory_bind'
            && $lot->material?->tracking_type === 'serial';
    }

    /**
     * @param  Collection<int, MaterialLot>  $lots
     * @return array<int, array{available_registered: int, outstanding_binding: float, free_serials: int, serial_deficit: int}>
     */
    public function poolsForLots(?int $tenantId, Collection $lots): array
    {
        $lotsById = (new EloquentCollection($lots->all()))->loadMissing('material:id,tracking_type')
            ->filter(fn (MaterialLot $lot) => $lot->tenant_id === $tenantId && $lot->material?->tracking_type === 'serial')
            ->keyBy('id');
        if ($lotsById->isEmpty()) {
            return [];
        }

        $lotIds = $lotsById->keys();
        $registered = $this->availableRegistered($tenantId, $lotsById);
        // Issued pieces reserve a serial even while the transfer is awaiting signature.
        $transfers = DB::table('execution_transfers as t')
            ->leftJoin('execution_material_voucher_lines as l', 'l.id', '=', 't.voucher_line_id')
            ->whereIn('t.material_lot_id', $lotIds)
            ->where(fn ($q) => $q->whereNull('l.id')->orWhere(fn ($line) => $line
                ->where('l.is_consumable', false)
                ->where(fn ($mode) => $mode->whereNull('l.supply_mode')->orWhere('l.supply_mode', 'factory_bind'))))
            ->get(['t.*']);
        $netIssued = [];
        foreach ($transfers as $row) {
            $amounts = $this->handoff->transferDecimilliunits($row);
            $netIssued[$row->material_lot_id] = ($netIssued[$row->material_lot_id] ?? 0)
                + max(0, $amounts['issued'] - $amounts['written_off'] - $amounts['returned']);
        }
        $used = SerialUnitComponent::whereIn('material_lot_id', $lotIds)
            ->where(fn ($q) => $q->whereNull('unbound_at')->orWhere('restores_lot_quota', false))
            ->selectRaw('material_lot_id, SUM(quantity) as used_qty')->groupBy('material_lot_id')
            ->pluck('used_qty', 'material_lot_id');

        $pools = [];
        foreach ($lotIds as $id) {
            $available = $registered->get($id, 0);
            $outstanding = max(0.0, round(($netIssued[$id] ?? 0) / 10000 - (float) $used->get($id, 0), 4));
            $ceilOutstanding = (int) ceil($outstanding);
            $pools[$id] = [
                'available_registered' => $available,
                'outstanding_binding' => $outstanding,
                'free_serials' => max(0, $available - $ceilOutstanding),
                'serial_deficit' => max(0, $ceilOutstanding - $available),
            ];
        }

        return $pools;
    }

    private function availableRegistered(?int $tenantId, Collection $lotsById): Collection
    {
        // Older receipts can store the lot id as a JSON string. Match it portably in PHP.
        $units = SerialUnit::where('tenant_id', $tenantId)
            ->whereIn('material_id', $lotsById->pluck('material_id')->unique())
            ->where('status', SerialUnit::STATUS_COMPLETED)->whereNotNull('extra_data')
            ->get(['id', 'serial_no', 'material_id', 'status', 'extra_data']);
        $lotByUnit = [];
        foreach ($units as $unit) {
            $id = filter_var($unit->extra_data['received_lot_id'] ?? null, FILTER_VALIDATE_INT);
            if ($id !== false && isset($lotsById[$id]) && (int) $unit->material_id === (int) $lotsById[$id]->material_id) {
                $lotByUnit[$unit->id] = $id;
            }
        }
        if ($lotByUnit === []) {
            return collect();
        }

        $unitIds = array_keys($lotByUnit);
        $installed = SerialUnitComponent::whereNull('unbound_at')
            ->whereIn('component_serial_unit_id', $unitIds)->pluck('component_serial_unit_id');
        $unavailable = DB::table('execution_component_recoveries as r')
            ->join('serial_unit_components as b', 'b.id', '=', 'r.binding_id')
            ->whereIn('b.component_serial_unit_id', $unitIds)->whereNotNull('r.removed_at')
            ->where(fn ($q) => $q->whereNull('r.decision')->orWhere('r.decision', 'rejected'))
            ->pluck('b.component_serial_unit_id');
        // All candidates are completed, so the non-terminal check in holds() is satisfied.
        $held = MaterialLotStopService::heldUnits()->whereIn('u.serial_unit_id', $unitIds)->pluck('u.serial_unit_id');

        return collect($lotByUnit)->except([...$installed, ...$unavailable, ...$held])->countBy();
    }

    /** The caller holds the lot lock through dispatch and registration. */
    public function prepareForIssue(MaterialLot $lot, ExecutionMaterialVoucherLine $line, float $quantity, array $rawSerials): array
    {
        if (! $this->requiresSerialRegistration($line, $lot)) {
            Execution::require($rawSerials === [], '仅需逐台绑码的序列号物料需要录入零件 SN。');

            return [];
        }
        Execution::require((float) (int) $quantity === $quantity && (int) $quantity >= 1, '序列号物料发料数量须为正整数。');
        $pool = $this->poolsForLots($lot->tenant_id, collect([$lot]))[$lot->id];
        $missing = max(0, (int) ceil(round($pool['outstanding_binding'] + $quantity, 4)) - $pool['available_registered']);
        if ($missing === 0) {
            Execution::require($rawSerials === [], '该批次已登记足够零件序列号，无需重复录入。');

            return [];
        }

        $normalized = $this->normalize($rawSerials);
        Execution::require(count($normalized) === count(array_unique($normalized)) && count($normalized) === count($rawSerials),
            '零件序列号不能为空或重复。');
        Execution::require(count($normalized) === $missing, "该核心件批次（{$lot->lot_number}）缺少零件序列号，发料须补录 {$missing} 个零件 SN。");

        $units = SerialUnit::where('tenant_id', $lot->tenant_id);
        $taken = (clone $units)->whereIn('serial_no', $normalized)->pluck('serial_no')
            ->concat($units->whereIn('psn', $normalized)->pluck('psn'))
            ->concat(DB::table('execution_identifiers')->where('tenant_key', $lot->tenant_id ?? 0)
                ->whereIn('identifier', $normalized)->pluck('identifier'))->flip();
        foreach ($normalized as $sn) {
            Execution::require(! PreassemblyInventory::isStockCode($sn), '零件序列号不能使用预装件库存码格式。');
            Execution::require(! $taken->has($sn), "零件序列号 {$sn} 已登记，请核对后重新录入。");
        }
        sort($normalized, SORT_STRING);

        return $normalized;
    }

    public function registerForIssue(MaterialLot $lot, ExecutionMaterialVoucherLine $line, int $transferId, ?string $revision, array $normalizedSerials): void
    {
        foreach ($normalizedSerials as $sn) {
            try {
                $unit = SerialUnit::create([
                    'serial_no' => $sn, 'tenant_id' => $lot->tenant_id, 'material_id' => $lot->material_id,
                    'status' => SerialUnit::STATUS_COMPLETED,
                    'extra_data' => [
                        'revision' => $revision, 'received_lot_id' => $lot->id, 'issue_transfer_id' => $transferId,
                        'issue_voucher_line_id' => $line->id, 'registered_at_issue' => true,
                    ],
                ]);
            } catch (UniqueConstraintViolationException) {
                // A concurrent issue against another lot may have claimed this SN first.
                throw ValidationException::withMessages(['execution' => "零件序列号 {$sn} 已登记，请核对后重新录入。"]);
            }
            Execution::claim($unit, $sn);
        }
    }

    public function assertReplayMatches(MaterialLot $lot, int $transferId, array $rawSerials): void
    {
        $incoming = $this->normalize($rawSerials);
        sort($incoming, SORT_STRING);
        $saved = SerialUnit::where('tenant_id', $lot->tenant_id)->where('material_id', $lot->material_id)
            ->whereNotNull('extra_data')->get(['serial_no', 'extra_data'])
            ->filter(fn (SerialUnit $unit) => ($unit->extra_data['issue_transfer_id'] ?? null) == $transferId)
            ->pluck('serial_no')->sort(SORT_STRING)->values()->all();
        Execution::require($incoming === $saved, '重复发料的零件序列号与首笔不一致。');
    }

    private function normalize(array $rawSerials): array
    {
        $normalized = [];
        foreach ($rawSerials as $raw) {
            Execution::require(is_string($raw) && mb_strlen($raw) <= 100, '零件序列号须为不超过 100 个字符的字符串。');
            $sn = $this->serialisation->normalize($raw);
            Execution::require($sn !== null && preg_match('/\S/u', $sn) === 1, '零件序列号不能为空或重复。');
            $normalized[] = $sn;
        }

        return $normalized;
    }
}
