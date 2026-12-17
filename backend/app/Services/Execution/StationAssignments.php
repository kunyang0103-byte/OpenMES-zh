<?php

namespace App\Services\Execution;

use App\Models\ExecutionStationException;
use App\Models\ExecutionUnitShortage;
use App\Models\SerialUnit;
use App\Models\StationTerminal;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\Workstation;
use App\Models\WorkstationType;
use App\Services\Execution\Testing\TestReportService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StationAssignments
{
    public function freeze(WorkOrder $order, array $step): array
    {
        $capability = (int) ($step['capability_id'] ?? 0);
        $label = '工序 '.$step['number'].' '.$step['name'];
        if (! $capability) {
            $station = (int) ($step['station'] ?? 0);
            Execution::require($this->lineStations($order->line_id, $order->tenant_id)->whereKey($station)->exists(),
                $label.'缺少本产线启用的工位。');

            return ['station' => $station];
        }

        $stations = $this->candidates($order, $capability)->modelKeys();
        Execution::require($stations !== [], $label.'在所选产线未映射到启用的工位能力，请在产线工位维护中配置。');

        return ['station' => $stations[0], 'stations' => $stations, 'capability_id' => $capability];
    }

    public function candidates(WorkOrder $order, int $capabilityId): Collection
    {
        return $this->stations($order->line_id, $order->tenant_id, $capabilityId);
    }

    public function stations(int $lineId, ?int $tenantId, int $capabilityId): Collection
    {
        if (! WorkstationType::availableTo($tenantId)->active()->whereKey($capabilityId)->exists()) {
            return new Collection;
        }

        return $this->lineStations($lineId, $tenantId)
            ->where(fn ($q) => $q->where('workstation_type_id', $capabilityId)
                ->orWhereHas('executionCapabilities', fn ($types) => $types->whereKey($capabilityId)))
            ->orderBy('id')->get();
    }

    private function lineStations(int $lineId, ?int $tenantId): Builder
    {
        return Workstation::active()->where('line_id', $lineId)
            ->whereHas('line', fn ($q) => $q->where('tenant_id', $tenantId)->where('is_active', true));
    }

    public static function stationIds(array $step): array
    {
        return array_map('intval', $step['stations'] ?? [$step['station']]);
    }

    public function qualify(WorkOrder $order, array $step, int $station, User $actor, ?bool $critical = null, bool $shiftSupport = false, bool $requireCraft = true, bool $requireCertifications = true): void
    {
        Execution::require(in_array($station, self::stationIds($step), true), '扫描工位不属于本台锁定的工序。');
        if (isset($step['stations']) || isset($step['craft_id']) || isset($step['capability_id'])) {
            Execution::require($order->tenant_id === $actor->tenant_id
                && $this->lineStations($order->line_id, $order->tenant_id)->whereKey($station)->exists(), '工位未启用或不属于本工单产线。');
        }
        Execution::order($order->id, $actor, false, shiftSupport: $shiftSupport);
        Execution::qualify($actor, $station, $critical ?? $step['critical'], isset($step['capability_id']) ? (int) $step['capability_id'] : null, $shiftSupport);
        if ($requireCraft && ! StationCrafts::permitted($actor, $step, $station)) {
            Execution::require(false, '操作人缺少当前工序所需的小能力（作业工种）：'.($step['craft_name'] ?? '#'.$step['craft_id']).'。');
        }
        if ($requireCertifications && ($required = $step['required_certifications'] ?? [])) {
            $certifications = DB::table('execution_user_certifications')
                ->where(['tenant_key' => $actor->tenant_id ?? 0, 'user_id' => $actor->id])
                ->where('valid_until', '>=', today()->toDateString())->get(['cert_code', 'cert_name']);
            $missing = array_diff($required, [...$certifications->pluck('cert_code')->all(), ...$certifications->pluck('cert_name')->all()]);
            Execution::require($missing === [], '操作人缺少该工序要求的有效特种/上岗资质：'.implode('、', $missing));
        }
    }

    private function key(object $card, array $step): array
    {
        return ['card_id' => $card->id, 'step_no' => $step['number'], 'cycle' => Execution::stepCycle($card, $step['number'])];
    }

    public function eligibleSteps(SerialUnit $unit, object $card, array $plan, User $actor, int $station, bool $shiftSupport = false): array
    {
        if (! Execution::can($actor, Execution::OPERATE) || $unit->tenant_id !== $actor->tenant_id) {
            return [];
        }
        Execution::order($unit->work_order_id, $actor, false, $shiftSupport);
        $production = app(UnitProductionService::class);

        return array_values(array_filter(Execution::readySteps($card, $plan), function (array $step) use ($unit, $card, $plan, $actor, $station, $shiftSupport, $production) {
            $actual = $this->actual($card, $step);
            if ($actual !== null && $actual !== $station) {
                return false;
            }
            try {
                $this->qualify($unit->workOrder, $step, $station, $actor, shiftSupport: $shiftSupport);
                $production->assertAvailable($unit, $card, $plan, $step, $actor, true);
            } catch (ValidationException) {
                return false;
            }

            return true;
        }));
    }

    public function actual(object $card, array $step): ?int
    {
        if (! isset($step['stations'])) {
            return (int) $step['station'];
        }
        $claim = $this->record($card, $step);

        return $claim ? (int) $claim->workstation_id : null;
    }

    public function atCycle(object $card, array $step, int $cycle): ?int
    {
        if (! isset($step['stations'])) {
            return (int) $step['station'];
        }

        $claim = $this->record($card, $step, $cycle);

        return $claim === null ? null : (int) $claim->workstation_id;
    }

    public function record(object $card, array $step, ?int $cycle = null): ?object
    {
        if (! isset($step['stations'])) {
            return null;
        }
        $key = $this->key($card, $step);
        // A valid completed pass from a previous cycle stays on the bench that completed it.
        $key['cycle'] = $cycle ?? DB::table('execution_passes')->where('card_id', $card->id)->where('step_no', $step['number'])
            ->whereNull('invalidated_at')->whereNotNull('finished_at')->value('cycle') ?? $key['cycle'];

        return DB::table('execution_station_claims')->where($key)
            ->where(fn ($q) => $q->whereNull('released_at')->orWhereNotNull('finished_at'))->first();
    }

    public function at(SerialUnit $unit, object $card, array $step, User $actor, ?int $station = null, ?bool $critical = null, bool $shiftSupport = false, bool $requireCraft = true, bool $requireCertifications = true): int
    {
        $actual = $this->actual($card, $step);
        Execution::require($actual !== null && ($station === null || $station === $actual), '请在本台本工序实际认领的工位办理。');
        $this->qualify($unit->workOrder, $step, $actual, $actor, $critical, $shiftSupport, $requireCraft, $requireCertifications);

        return $actual;
    }

    /** Called with the order and serial row locked. The workstation lock serializes capacity across orders. */
    public function claim(SerialUnit $unit, object $card, array $step, int $station, User $actor, bool $shiftSupport = false): void
    {
        if (! isset($step['stations'])) {
            return;
        }
        $bench = $this->lineStations($unit->workOrder->line_id, $unit->tenant_id)->whereKey($station)->lockForUpdate()->first();
        Execution::require((bool) $bench, '工位未启用或不属于本工单产线。');
        $this->qualify($unit->workOrder, $step, $station, $actor, shiftSupport: $shiftSupport);
        $key = $this->key($card, $step);
        $existing = DB::table('execution_station_claims')->where($key)->first();
        if ($existing) {
            Execution::require(! $existing->released_at && (int) $existing->workstation_id === $station,
                '该台该工序已由其他工位认领。');

            return;
        }
        Execution::require(
            $this->occupied(
                $station,
                true,
                packToStock: (bool) ($step['traveler']['pack_to_stock'] ?? false),
                workOrderId: $unit->work_order_id,
            ) < $bench->execution_capacity,
            '所选工位已达到并行容量，请选择其他合格工位。'
        );
        DB::table('execution_station_claims')->insert([...$key, 'workstation_id' => $station, 'claimed_by' => $actor->id,
            'claimed_at' => now()->format('Y-m-d H:i:s.u')]);
        Execution::event($unit, $actor, 'station_claimed', ['step' => $step['number'], 'cycle' => $key['cycle']], $station);
    }

    public function occupied(int $station, bool $lock = false, bool $packToStock = false, ?int $workOrderId = null): int
    {
        $claims = DB::table('execution_station_claims as a')->where('a.workstation_id', $station)->whereNull('a.released_at')
            ->whereExists(fn ($q) => $q->from('execution_cards as c')->join('serial_units as u', 'u.id', '=', 'c.serial_unit_id')
                ->join('work_orders as o', 'o.id', '=', 'c.work_order_id')->whereColumn('c.id', 'a.card_id')
                ->whereNotIn('u.status', SerialUnit::TERMINAL_STATUSES)->where('o.status', '!=', WorkOrder::STATUS_CANCELLED)
                ->when($packToStock && $workOrderId !== null, fn ($query) => $query->whereNot(fn ($packedOpen) => $packedOpen
                    ->where('o.id', $workOrderId)
                    ->whereNotNull('u.packed_at')
                    ->where(fn ($container) => $container
                        ->whereExists(fn ($c) => $c->from('unit_cartons as uc')->whereColumn('uc.id', 'u.carton_id')->where('uc.status', 'open'))
                        ->orWhereExists(fn ($p) => $p->from('pallets as p')->whereColumn('p.id', 'u.pallet_id')->where('p.status', 'open'))))));

        return $lock ? $claims->lockForUpdate()->get(['a.id'])->count() : $claims->count();
    }

    /** The caller already holds the order and unit locks, including on the first insert. */
    public function claimTerminal(SerialUnit $unit, object $card, array $step, int $station, User $actor, string $session): bool
    {
        $key = ['workstation_id' => $station, ...$this->key($card, $step)];
        $state = DB::table('station_terminal_step_state')->where($key);
        $previous = (clone $state)->lockForUpdate()->first();
        if ($previous?->owner_session === $session && (int) $previous->owner_user_id === $actor->id) {
            return false;
        }
        if ($previous?->owner_session !== null) {
            $binding = StationTerminal::where('tenant_id', $actor->tenant_id)->where('workstation_id', $station)
                ->where('active_user_id', $previous->owner_user_id)->whereNotNull('token_hash')->whereNotNull('session_id')
                ->where('bound_at', '>', now()->subDays(StationBadgeAccess::BINDING_DAYS))->first();
            $badges = app(StationBadgeAccess::class);
            Execution::require(! $binding || ! hash_equals($previous->owner_session, hash('sha256', $binding->session_id))
                || ! $badges->station($binding) || ! $badges->currentUser($binding, persist: false),
                '该设备工序正在另一终端作业，请原操作人先离岗后再扫码接手。');
            DB::table('station_terminal_presentations')->where($key)->where('session_hash', $previous->owner_session)->delete();
        }
        $version = (int) ($previous->ownership_version ?? 0) + 1;
        $values = ['owner_user_id' => $actor->id, 'owner_session' => $session, 'ownership_version' => $version,
            'finish_requested_by' => null, 'finish_session' => null, 'scanned_at' => now()->format('Y-m-d H:i:s.u')];
        if ($previous) {
            $state->update($values);
        } else {
            DB::table('station_terminal_step_state')->insert([...$key, ...$values]);
        }
        if ($version > 1) {
            Execution::event($unit, $actor, 'terminal_ownership_transferred', [
                'step' => $step['number'], 'cycle' => $key['cycle'], 'previous_user_id' => $previous->owner_user_id,
                'owner_user_id' => $actor->id, 'ownership_version' => $version,
            ], $station);
        }

        return $version > 1;
    }

    public static function releaseTerminalWork(array $cards, ?array $numbers = null, ?int $cycle = null): void
    {
        $rows = fn (string $table) => DB::table($table)->whereIn('card_id', $cards)
            ->when($numbers !== null, fn ($query) => $query->whereIn('step_no', $numbers))
            ->when($cycle !== null, fn ($query) => $query->where('cycle', $cycle));
        $rows('station_terminal_step_state')->update([
            'owner_user_id' => null, 'owner_session' => null, 'finish_requested_by' => null, 'finish_session' => null,
            'presented_by' => null, 'presented_session' => null,
        ]);
        $rows('station_terminal_presentations')->delete();
    }

    public function finish(object $card, array $step, \DateTimeInterface $at): void
    {
        self::releaseTerminalWork([$card->id], [$step['number']], Execution::stepCycle($card, $step['number']));
        if (isset($step['stations'])) {
            DB::table('execution_station_claims')->where($this->key($card, $step))->whereNull('released_at')
                ->update(['finished_at' => $at, 'released_at' => $at]);
        }
    }

    public function interrupt(object $card, ?array $numbers = null): void
    {
        self::releaseTerminalWork([$card->id], $numbers);
        DB::table('execution_station_claims')->where('card_id', $card->id)->whereNull('released_at')
            ->when($numbers !== null, fn ($query) => $query->whereIn('step_no', $numbers))
            ->update(['released_at' => now()]);
    }

    public function hasExceptionOrShortage(SerialUnit $unit, object $card, array $step, bool $includeResolvedExceptions = false): bool
    {
        $key = $this->key($card, $step);

        // Station exceptions identify the card by its serial unit.
        return ExecutionStationException::where('tenant_id', $unit->tenant_id)->where('serial_unit_id', $unit->id)
            ->where('step_no', $key['step_no'])->where('cycle', $key['cycle'])
            ->when(! $includeResolvedExceptions, fn ($q) => $q->where('status', ExecutionStationException::STATUS_OPEN))->exists()
            || ExecutionUnitShortage::where('tenant_id', $unit->tenant_id)->where($key)
                ->whereIn('status', [ExecutionUnitShortage::STATUS_PENDING, ExecutionUnitShortage::STATUS_OPEN, ExecutionUnitShortage::STATUS_RESOLVED])->exists();
    }

    public function returnBlocker(SerialUnit $unit, object $card, array $step, object $claim): ?string
    {
        $key = $this->key($card, $step);
        if ($this->hasExceptionOrShortage($unit, $card, $step)) {
            return '本轮工序存在未解除的工位异常或未撤销的欠料记录，不能退回待领。';
        }
        if (DB::table('execution_tests')->where($key)->exists() || DB::table('execution_ipqc')->where($key)->exists()
            || DB::table(ProcessInspectionService::RESULTS)->where($key)->exists()
            || DB::table(ProcessInspectionService::EVIDENCE)->where($key)->exists()
            || DB::table(ProcessInspectionService::SIGNATURES)->where($key)->exists()
            || DB::table(MobilePhotoTokenService::TABLE)->where($key)->exists()
            || DB::table('execution_holds')->where('card_id', $card->id)->where('step_no', $step['number'])
                ->where('inspection_cycle', $key['cycle'])->exists()
            || DB::table('execution_route_tasks')->where($key)->where('kind', 'signer')->exists()
            || DB::table('execution_passes')->where($key)->whereNotNull('finished_at')->exists()) {
            return '已有测试、巡检、签认或完工结果，请提交质量处置或返工。';
        }
        $record = app(StationActionSequence::class)->record($card, $step);
        if (collect($record['action_records'] ?? [])->contains(fn ($entry) => ! ($entry['auto_displayed'] ?? false)) || ! empty($record['stock_feeders'])) {
            return '已有工序记录或预装安装，请提交质量处置或返工。';
        }
        $batchStep = $unit->batch->steps()->where('step_number', $step['number'])->value('id');
        if (($batchStep && $unit->components()->installed()->where('batch_step_id', $batchStep)->where('bound_at', '>=', Carbon::parse($claim->claimed_at)->startOfSecond())->exists())
            || (($step['traveler']['pack_to_stock'] ?? false) && $unit->packed_at)) {
            return '已有安装或包装记录，请提交质量处置或返工。';
        }

        return null;
    }

    public function returnUnused(SerialUnit $unit, object $card, array $step, int $station, User $actor, string $reason, bool $managerOverride = false): bool
    {
        Execution::require(isset($step['stations']), '该工序按旧版固定工位执行。');
        Execution::require(trim($reason) !== '', '退回待领必须填写原因。');
        $a = DB::table('execution_station_claims')->where($this->key($card, $step))->whereNull('released_at')->lockForUpdate()->first();
        $manager = $managerOverride && (Execution::can($actor, Execution::SUPERVISE) || Execution::can($actor, Execution::QUALITY));
        Execution::require($a && (int) $a->workstation_id === $station && ((int) $a->claimed_by === $actor->id || $manager),
            '仅原认领人、主管或获准释放返工签收的质量人员可在实际工位退回。');
        $blocker = $this->returnBlocker($unit, $card, $step, $a);
        Execution::require($blocker === null, $blocker ?? '');
        app(TestReportService::class)->cancelUnused($unit, $card, $step, $actor);
        self::releaseTerminalWork([$card->id], [$step['number']], $a->cycle);
        DB::table('execution_station_claims')->where('id', $a->id)->delete();
        Execution::event($unit, $actor, 'station_returned', ['step' => $step['number'], 'cycle' => $a->cycle,
            'claimed_by' => $a->claimed_by, 'reason' => trim($reason)], $station);

        return true;
    }
}
