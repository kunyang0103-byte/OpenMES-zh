<?php

namespace App\Http\Controllers\Api\Mes\Execution;

use App\Enums\PalletStatus;
use App\Http\Requests\Api\Mes\Execution\ExecutionJson;
use App\Http\Requests\Api\Mes\Execution\OrderPackagingRequest;
use App\Models\Pallet;
use App\Models\SerialUnit;
use App\Models\UnitCarton;
use App\Models\User;
use App\Services\Execution\Execution;
use App\Services\Execution\FinishedGoodsService;
use App\Services\Execution\RouteRequirements;
use App\Services\Execution\StationAssignments;
use App\Services\Packaging\UnitPackingService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class OrderPackagingController
{
    public function __construct(
        private UnitPackingService $packing,
        private FinishedGoodsService $goods,
        private StationAssignments $assignments,
    ) {}

    public function show(OrderPackagingRequest $request, int $serialUnit)
    {
        $actor = $request->user();
        [$unit, $card, $pack, $station] = $this->resolve($request, $serialUnit, $actor, lock: false, claimIfMissing: false);

        return ExecutionJson::success($this->statePayload($unit, $card, $pack, $station));
    }

    public function openCarton(OrderPackagingRequest $request, int $serialUnit)
    {
        $actor = $request->user();
        $data = $request->validated();

        return DB::transaction(function () use ($request, $serialUnit, $actor, $data) {
            [$unit, $card, $pack, $station] = $this->resolve($request, $serialUnit, $actor, lock: true, claimIfMissing: true);
            $this->goods->assertPackable($unit);
            $pallet = isset($data['pallet_id'])
                ? Pallet::where('tenant_id', $unit->tenant_id)->where('work_order_id', $unit->work_order_id)
                    ->where('batch_id', $unit->batch_id)->lockForUpdate()->findOrFail((int) $data['pallet_id'])
                : null;
            $carton = $this->packing->openCarton($actor, $unit->workOrder, $pallet, $station);
            if (! empty($data['code'])) {
                abort_if(
                    UnitCarton::where('tenant_id', $unit->tenant_id)->where('carton_no', $data['code'])->whereKeyNot($carton->id)->exists(),
                    409,
                    'This carton code is already assigned.',
                );
                $carton->update(['carton_no' => $data['code']]);
            }

            return ExecutionJson::success([
                'container' => ['id' => $carton->id, 'type' => 'carton', 'code' => $carton->carton_no, 'status' => $carton->status, 'qty' => $carton->qty],
                ...$this->statePayload($unit->fresh(), $card, $pack, $station),
            ], 201);
        }, 3);
    }

    public function openPallet(OrderPackagingRequest $request, int $serialUnit)
    {
        $actor = $request->user();
        $data = $request->validated();

        return DB::transaction(function () use ($request, $serialUnit, $actor, $data) {
            [$unit, $card, $pack, $station] = $this->resolve($request, $serialUnit, $actor, lock: true, claimIfMissing: true);
            $this->goods->assertPackable($unit);
            if (! empty($data['code'])) {
                abort_if(
                    Pallet::where('tenant_id', $unit->tenant_id)->where('pallet_no', $data['code'])->exists(),
                    409,
                    'This pallet code is already assigned.',
                );
            }
            $pallet = Pallet::create([
                'tenant_id' => $unit->tenant_id,
                'work_order_id' => $unit->work_order_id,
                'batch_id' => $unit->batch_id,
                'pallet_no' => $data['code'] ?? null,
                'qty' => 0,
                'status' => PalletStatus::Open,
                'active_by_id' => $actor->id,
                'active_workstation_id' => $station,
                'activated_at' => now(),
            ]);

            return ExecutionJson::success([
                'container' => ['id' => $pallet->id, 'type' => 'pallet', 'code' => $pallet->pallet_no, 'status' => $pallet->status->value, 'qty' => $pallet->qty],
                ...$this->statePayload($unit->fresh(), $card, $pack, $station),
            ], 201);
        }, 3);
    }

    public function pack(OrderPackagingRequest $request, int $serialUnit)
    {
        $actor = $request->user();
        $data = $request->validated();

        return DB::transaction(function () use ($request, $serialUnit, $actor, $data) {
            [$unit, $card, $pack, $station] = $this->resolve($request, $serialUnit, $actor, lock: true, claimIfMissing: true);
            $this->goods->assertPackable($unit);
            $carton = isset($data['carton_id'])
                ? UnitCarton::where('tenant_id', $unit->tenant_id)->where('work_order_id', $unit->work_order_id)
                    ->lockForUpdate()->findOrFail((int) $data['carton_id'])
                : null;
            $pallet = isset($data['pallet_id'])
                ? Pallet::where('tenant_id', $unit->tenant_id)->where('work_order_id', $unit->work_order_id)
                    ->where('batch_id', $unit->batch_id)->lockForUpdate()->findOrFail((int) $data['pallet_id'])
                : null;
            if (! $carton && ! $pallet) {
                $pallet = Pallet::create([
                    'tenant_id' => $unit->tenant_id,
                    'work_order_id' => $unit->work_order_id,
                    'batch_id' => $unit->batch_id,
                    'qty' => 0,
                    'status' => PalletStatus::Open,
                    'active_by_id' => $actor->id,
                    'active_workstation_id' => $station,
                    'activated_at' => now(),
                ]);
            }
            $packed = $this->packing->packUnit($unit, $actor, $carton, $pallet, $station);

            return ExecutionJson::success($this->statePayload($packed, $card, $pack, $station));
        }, 3);
    }

    public function assignCartonPallet(OrderPackagingRequest $request, int $serialUnit, int $carton)
    {
        $actor = $request->user();
        $data = $request->validated();

        return DB::transaction(function () use ($request, $serialUnit, $carton, $actor, $data) {
            [$unit, $card, $pack, $station] = $this->resolve($request, $serialUnit, $actor, lock: true, claimIfMissing: true);
            $cartonRow = UnitCarton::where('tenant_id', $unit->tenant_id)->where('work_order_id', $unit->work_order_id)
                ->lockForUpdate()->findOrFail($carton);
            $pallet = Pallet::where('tenant_id', $unit->tenant_id)->where('work_order_id', $unit->work_order_id)
                ->where('batch_id', $unit->batch_id)->lockForUpdate()->findOrFail((int) $data['pallet_id']);
            $this->packing->assignCartonToPallet($cartonRow, $pallet, $actor, $station);

            return ExecutionJson::success($this->statePayload($unit->fresh(), $card, $pack, $station));
        }, 3);
    }

    public function closeCarton(OrderPackagingRequest $request, int $serialUnit, int $carton)
    {
        $actor = $request->user();

        return DB::transaction(function () use ($request, $serialUnit, $carton, $actor) {
            [$unit, $card, $pack, $station] = $this->resolve($request, $serialUnit, $actor, lock: true, claimIfMissing: true);
            $cartonRow = UnitCarton::where('tenant_id', $unit->tenant_id)->where('work_order_id', $unit->work_order_id)
                ->lockForUpdate()->findOrFail($carton);
            $this->packing->closeCarton($cartonRow, $actor);

            return ExecutionJson::success($this->statePayload($unit->fresh(), $card, $pack, $station));
        }, 3);
    }

    public function closePallet(OrderPackagingRequest $request, int $serialUnit, int $pallet)
    {
        $actor = $request->user();

        return DB::transaction(function () use ($request, $serialUnit, $pallet, $actor) {
            [$unit, $card, $pack, $station] = $this->resolve($request, $serialUnit, $actor, lock: true, claimIfMissing: true);
            $palletRow = Pallet::where('tenant_id', $unit->tenant_id)->where('work_order_id', $unit->work_order_id)
                ->where('batch_id', $unit->batch_id)->lockForUpdate()->findOrFail($pallet);
            if ($palletRow->status !== PalletStatus::Closed) {
                abort_unless(
                    $palletRow->isOpen()
                    && ($palletRow->units()->exists() || $palletRow->cartons()->where('qty', '>', 0)->exists())
                    && ! $palletRow->cartons()->where('status', UnitCarton::STATUS_OPEN)->exists(),
                    409,
                    '请先装入整机并关闭所有包装箱后再封托。',
                );
                Pallet::whereKey($palletRow->id)->update([
                    'status' => PalletStatus::Closed,
                    'active_by_id' => null,
                    'active_workstation_id' => null,
                    'activated_at' => null,
                ]);
                $palletRow->refresh();
                $this->packing->palletClosed($palletRow);
            }

            return ExecutionJson::success($this->statePayload($unit->fresh(), $card, $pack, $station));
        }, 3);
    }

    private function resolve(Request $request, int $serialUnit, User $actor, bool $lock, bool $claimIfMissing): array
    {
        $unit = OrderTravelerController::unit($actor, $serialUnit, lock: $lock);
        $card = Execution::card($unit);
        $plan = Execution::plan($card->release_id);
        $pack = RouteRequirements::packStep($plan);
        Execution::require($pack !== null, '该工艺路线未配置包装入库工序。');

        $stationInput = $request->input('station_id');
        $station = $stationInput !== null && $stationInput !== '' ? (int) $stationInput : null;
        if ($station !== null) {
            $workstation = OrderTravelerController::workstation($actor, $station);
            Execution::require((int) $workstation->line_id === (int) $unit->workOrder->line_id, '工位未启用或不属于本工单产线。');
        }

        $actual = $this->assignments->actual($card, $pack);
        if ($claimIfMissing) {
            if ($actual === null && isset($pack['stations'])) {
                $target = $station ?? (count($pack['stations']) === 1 ? (int) $pack['stations'][0] : null);
                Execution::require($target !== null, '请先选择包装工位。');
                $this->assignments->claim($unit, $card, $pack, $target, $actor);
                $station = $target;
            } else {
                $station = $this->assignments->at($unit, $card, $pack, $actor, $station);
            }
        } else {
            $choices = StationAssignments::stationIds($pack);
            $station ??= $actual ?? (count($choices) === 1 ? $choices[0] : null);
        }

        return [$unit, $card, $pack, $station];
    }

    private function statePayload(SerialUnit $unit, object $card, array $pack, ?int $station): array
    {
        return [
            'unit' => OrderTravelerController::unitData($unit),
            'station_id' => $station,
            'station_choices' => StationAssignments::stationIds($pack),
            'package' => $this->goods->packageStatus($unit),
            'putaway' => OrderTravelerController::putawayState($unit, $card),
            'cartons' => UnitCarton::where('tenant_id', $unit->tenant_id)
                ->where('work_order_id', $unit->work_order_id)
                ->where('status', UnitCarton::STATUS_OPEN)
                ->orderBy('id')->limit(100)->get(),
            'pallets' => Pallet::where('tenant_id', $unit->tenant_id)
                ->where('work_order_id', $unit->work_order_id)
                ->where('batch_id', $unit->batch_id)
                ->where('status', PalletStatus::Open)
                ->orderBy('id')->limit(100)->get(),
        ];
    }
}
