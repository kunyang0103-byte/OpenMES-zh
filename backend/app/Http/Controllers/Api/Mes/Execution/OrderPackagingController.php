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
use App\Services\Execution\UnitShortageService;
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
            $this->checkStation($station, $pallet);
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
            $palletId = $data['pallet_id'] ?? $carton?->pallet_id;
            $pallet = $palletId
                ? Pallet::where('tenant_id', $unit->tenant_id)->where('work_order_id', $unit->work_order_id)
                    ->where('batch_id', $unit->batch_id)->lockForUpdate()->findOrFail((int) $palletId)
                : null;
            $this->checkStation($station, $carton, $pallet);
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

    public function unpack(OrderPackagingRequest $request, int $serialUnit)
    {
        $actor = $request->user();

        return DB::transaction(function () use ($request, $serialUnit, $actor) {
            // unpackUnit locks the containers before the serial row.
            [$unit, $card, $pack, $station] = $this->resolve($request, $serialUnit, $actor, lock: false, claimIfMissing: false);
            Execution::order($unit->work_order_id, $actor, lock: true);
            if ($this->assignments->actual($card, $pack) === null) {
                // An interruption releases the claim. Check eligibility without starting production again.
                Execution::require($station !== null, '请先选择包装工位。');
                $this->assignments->qualify($unit->workOrder, $pack, $station, $actor);
            } else {
                $station = $this->assignments->at($unit, $card, $pack, $actor, $station);
            }
            $unit = $this->packing->unpackUnit($unit, $actor, $request->validated('reason'), $station);

            return ExecutionJson::success($this->statePayload($unit, $card, $pack, $station));
        }, 3);
    }

    public function discardCarton(OrderPackagingRequest $request, int $serialUnit, int $carton)
    {
        $actor = $request->user();

        return DB::transaction(function () use ($request, $serialUnit, $carton, $actor) {
            [$unit, $card, $pack, $station] = $this->resolve($request, $serialUnit, $actor, lock: true, claimIfMissing: true);
            $row = UnitCarton::where('tenant_id', $unit->tenant_id)->where('work_order_id', $unit->work_order_id)
                ->lockForUpdate()->findOrFail($carton);
            $this->checkStation($station, $row);
            $this->packing->discardEmptyCarton($row, $actor);

            return ExecutionJson::success($this->statePayload($unit->fresh(), $card, $pack, $station));
        }, 3);
    }

    private function checkStation(?int $station, UnitCarton|Pallet|null ...$containers): void
    {
        foreach ($containers as $container) {
            abort_if($station !== null && $container?->active_workstation_id !== null && (int) $container->active_workstation_id !== $station,
                409, '请选择当前工位的包装箱或托盘。');
        }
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
            $this->checkStation($station, $cartonRow, $pallet);
            $this->assertContainerReady($cartonRow);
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
            $this->checkStation($station, $cartonRow);
            $this->assertContainerReady($cartonRow);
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
                ->where('batch_id', $unit->batch_id)->findOrFail($pallet);
            $palletRow = $this->packing->lockPalletForClose($palletRow);
            $this->checkStation($station, $palletRow);
            $this->assertContainerReady($palletRow);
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

    private function assertContainerReady(UnitCarton|Pallet $container): void
    {
        $members = SerialUnit::where('tenant_id', $container->tenant_id);
        if ($container instanceof UnitCarton) {
            $members->where('carton_id', $container->id);
        } else {
            $members->where(fn ($q) => $q->where('pallet_id', $container->id)
                ->orWhereHas('carton', fn ($cartons) => $cartons->where('pallet_id', $container->id)));
        }
        $service = app(UnitShortageService::class);
        $blocked = $service->openCountsForUnits($members->pluck('id')->all());
        if ($blocked !== []) {
            $service->assertNoOpenShortages($members->findOrFail(array_key_first($blocked)));
        }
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
            if ($request->route()->getActionMethod() !== 'discardCarton') {
                app(UnitShortageService::class)->assertNoOpenShortages($unit);
            }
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
