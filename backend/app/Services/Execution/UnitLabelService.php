<?php

namespace App\Services\Execution;

use App\Models\LabelTemplate;
use App\Models\LotSequence;
use App\Models\SerialUnit;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\Workstation;
use App\Services\Lot\LotService;
use App\Support\UnitSerialisation;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class UnitLabelService
{
    public const KIND = 'unit_label_confirm';

    public const BLOCKER = '请先将最终 SN 标签贴在本台实物上并回扫确认。';

    private const REPRINT_EVENT = 'unit_label_reprint_authorized';

    public function __construct(private UnitSerialisation $serials, private LotService $lots) {}

    public static function canBatchManageLabels(User $actor): bool
    {
        return Execution::can($actor, Execution::OPERATE)
            || Execution::can($actor, Execution::SUPERVISE)
            || WorkOrderPlanService::canPlan($actor);
    }

    public static function required(array $plan): bool
    {
        return self::labelStep($plan) !== null;
    }

    public static function labelStep(array $plan): ?array
    {
        return collect($plan['steps'])->first(fn ($step) => self::action($step) !== null);
    }

    public function printTemplate(?int $tenantId): ?LabelTemplate
    {
        $type = LabelTemplate::TYPE_SERIAL_UNIT;
        $template = LabelTemplate::defaultFor($type, $tenantId);
        if (! $template && $tenantId === null && ! LabelTemplate::forScope(null)->forType($type)->withTrashed()->exists()) {
            LabelTemplate::ensureDefaultsForScope(null);
            $template = LabelTemplate::defaultFor($type);
        }

        return $template && ($template->hasField('barcode') || $template->hasField('qr')) ? $template : null;
    }

    private static function action(array $step): ?array
    {
        return collect($step['actions'] ?? [])->firstWhere('kind', self::KIND);
    }

    public function existingPreparation(WorkOrder $order, string $key, ?string $entered, ?int $station, User $actor): ?SerialUnit
    {
        $prior = DB::table('execution_unit_labels as l')->join('execution_cards as c', 'c.id', '=', 'l.card_id')
            ->where('l.work_order_id', $order->id)->where('l.request_key', $key)
            ->first(['l.*', 'c.serial_unit_id']);
        if (! $prior) {
            return null;
        }
        $preparedStation = $prior->workstation_id === null ? null : (int) $prior->workstation_id;
        Execution::require((int) $prior->prepared_by === $actor->id && $preparedStation === $station
            && ($entered === null || $this->serials->normalize($entered) === $prior->serial_no), '此发号请求已用于另一项标签准备。');

        return SerialUnit::where('tenant_id', $actor->tenant_id)->findOrFail($prior->serial_unit_id);
    }

    public function reserveSerial(WorkOrder $order, User $actor, ?string $entered): string
    {
        if ($entered === null) {
            $purpose = LotSequence::PURPOSE_UNIT_SERIAL;
            Execution::require($this->lots->previewNext($order->productType, $purpose, $order->erp_project_no) !== null, '请配置成品 SN 发号规则，或登记已分配的最终 SN。');
            $entered = $this->lots->generate($order->productType, $purpose, $order->erp_project_no);
        }
        $serial = $this->serials->normalize($entered);
        Validator::make(['sn' => $serial], ['sn' => $this->serials->serialRules()])->validate();
        Execution::require(! Execution::lookup($serial, $actor), '该 SN 已登记。请打开原设备记录，使用原号打印或补打。');

        return $serial;
    }

    public function recordPreparation(SerialUnit $unit, object $card, array $step, string $key, ?int $station, User $actor): void
    {
        DB::table('execution_unit_labels')->insert([
            'card_id' => $card->id, 'work_order_id' => $unit->work_order_id, 'request_key' => $key,
            'serial_no' => $unit->serial_no, 'workstation_id' => $station, 'prepared_by' => $actor->id, 'prepared_at' => now(),
        ]);
        Execution::event($unit, $actor, 'unit_label_prepared', [
            'sn' => $unit->serial_no, 'step' => $step['number'], 'action_id' => self::action($step)['id'],
        ], $station);
    }

    public function assertConfirmed(object $card, array $plan): void
    {
        if (self::required($plan)) {
            $valid = DB::table('execution_unit_labels as l')->where('l.card_id', $card->id)->whereNotNull('l.confirmed_at')
                ->whereExists(fn ($q) => $q->from('serial_units as u')->where('u.id', $card->serial_unit_id)
                    ->whereColumn('l.serial_no', 'u.serial_no')->whereColumn('u.serial_no', 'u.psn'))->exists();
            Execution::require($valid, self::BLOCKER);
        }
    }

    public function record(object $card): ?object
    {
        return DB::table('execution_unit_labels')->where('card_id', $card->id)->first();
    }

    // The web mutation holds the order and serial locks before these operations.
    public function confirm(SerialUnit $unit, int $station, string $scanned, User $actor, bool $shiftSupport = false): void
    {
        Execution::authorize($actor, Execution::OPERATE);
        $card = Execution::card($unit);
        $plan = Execution::plan($card->release_id);
        $label = $this->label($unit, $card);
        $step = self::labelStep($plan);
        Execution::require($step && ($label->workstation_id === null || (int) $label->workstation_id === $station), '请在登记本台 SN 的贴标工位回扫。');
        $this->qualifyLabelStation($unit->workOrder, $step, $station, $actor, $shiftSupport);
        Execution::require($this->serials->normalize($scanned) === $label->serial_no, '实物回扫的 SN 与本台标签不一致。');
        if ($label->confirmed_at !== null) {
            return;
        }
        Execution::eligible($unit, $card);
        Execution::require(Execution::readyStep($card, $plan, $step['number']) !== null, '本台当前不在锁定路线的贴标工序。');
        app(WorkOrderPreparation::class)->assertComplete($card->release_id, $plan);
        app(UnitProductionService::class)->assertMaterialReady($unit, $plan, $step);
        app(StationAssignments::class)->claim($unit, $card, $step, $station, $actor, $shiftSupport);
        DB::table('execution_unit_labels')->where('card_id', $card->id)->update([
            'workstation_id' => $label->workstation_id ?? $station, 'confirmed_at' => now(), 'confirmed_by' => $actor->id,
        ]);
        Execution::event($unit, $actor, 'unit_label_confirmed', [
            'sn' => $label->serial_no, 'step' => $step['number'], 'action_id' => self::action($step)['id'],
        ], $station);
    }

    public function authorizeReprint(SerialUnit $unit, int $station, string $mode, ?string $scanned, string $reason, ?string $evidence, string $key, User $actor, bool $shiftSupport = false): int
    {
        $this->authorizeReprintMode($mode, $actor);
        $card = Execution::card($unit);
        $label = $this->label($unit, $card);
        $reason = trim($reason);
        $evidence = trim((string) $evidence);
        Execution::require($reason !== '', '请填写补打原因。');
        Execution::require($mode === 'unreadable' ? $evidence !== '' : $this->serials->normalize($scanned) === $label->serial_no,
            $mode === 'unreadable' ? '请记录用于核实本台原 SN 的依据。' : '请扫描损坏标签上仍可识读的原 SN。');
        $key = strtolower($key);
        $details = ['sn' => $label->serial_no, 'mode' => $mode, 'reason' => $reason, 'evidence' => $evidence, 'request_key' => $key];
        $prior = $unit->history()->where('parameters->event', self::REPRINT_EVENT)->where('parameters->request_key', $key)->first();
        if ($prior) {
            Execution::require($prior->operator_id === $actor->id && $prior->workstation_id === $station
                && collect($prior->parameters)->only(array_keys($details))->all() == $details, '此补打请求已登记为其他作业。');

            return $prior->id;
        }
        Execution::require(! in_array($unit->status, SerialUnit::TERMINAL_STATUSES, true), '已报废或发运的设备不能从工位补打。');
        $plan = Execution::plan($card->release_id);
        $steps = Execution::readySteps($card, $plan);
        $step = $steps[0] ?? collect($plan['steps'])->last();
        if ($label->confirmed_at === null) {
            $step = self::labelStep($plan);
            Execution::require($step && ($label->workstation_id === null
                ? in_array($station, StationAssignments::stationIds($step), true)
                : (int) $label->workstation_id === $station), '请在登记本台 SN 的贴标工位补打。');
        } else {
            $assignments = app(StationAssignments::class);
            if (Execution::hasGraph($plan) && $steps !== []) {
                $step = collect($steps)->first(fn (array $candidate) => ($assignments->actual($card, $candidate) ?? $station) === $station
                    && in_array($station, StationAssignments::stationIds($candidate), true));
                Execution::require($step !== null, '请在本台当前工序的合格工位补打。');
            }
            $actual = $assignments->actual($card, $step);
            Execution::require($actual === null || $actual === $station, '请在本台本工序实际认领的工位补打。');
        }
        $this->authorizeAtStation($unit->workOrder, $step, $station, $actor, $mode === 'readable', shiftSupport: $shiftSupport);

        return $unit->history()->create([
            'operator_id' => $actor->id, 'workstation_id' => $station, 'processed_at' => now(),
            'parameters' => ['event' => self::REPRINT_EVENT, ...$details, 'critical' => $step['critical'], 'capability_id' => $step['capability_id'] ?? null],
        ])->id;
    }

    /** Guard the existing serial-label download endpoints for labels prepared in execution. */
    public function authorizePrint(SerialUnit $unit, User $actor, ?int $receipt, ?int $selectedStation, bool $shiftSupport = false): bool
    {
        $card = DB::table('execution_cards')->where('serial_unit_id', $unit->id)->first();
        if (! $card || ! ($label = $this->record($card))) {
            return false;
        }
        abort_unless($unit->tenant_id === $actor->tenant_id, 404);
        Execution::order($unit->work_order_id, $actor, false, $shiftSupport);
        $this->label($unit, $card);
        abort_if(in_array($unit->status, SerialUnit::TERMINAL_STATUSES, true), 403);
        if ($receipt !== null) {
            $approval = $unit->history()->whereKey($receipt)->where('operator_id', $actor->id)
                ->where('parameters->event', self::REPRINT_EVENT)->firstOrFail();
            $this->authorizeReprintMode($approval->parameters['mode'], $actor);
            abort_if($selectedStation !== null && (int) $approval->workstation_id !== $selectedStation, 403);
            abort_unless(Workstation::active()->where('line_id', $unit->workOrder->line_id)->whereKey($approval->workstation_id)->exists(), 403);
            if ($approval->parameters['mode'] === 'readable') {
                Execution::qualify($actor, $approval->workstation_id, (bool) ($approval->parameters['critical'] ?? false),
                    $approval->parameters['capability_id'] ?? null, shiftSupport: $shiftSupport);
            }

            return true;
        }

        abort_if($label->confirmed_at !== null, 403, '已确认的实物标签请从工位办理补打。');
        abort_if($selectedStation !== null && $label->workstation_id !== null && (int) $label->workstation_id !== $selectedStation, 403);
        $plan = Execution::plan($card->release_id);
        $step = self::labelStep($plan);
        abort_unless($step, 403);
        if ($label->workstation_id !== null) {
            Execution::authorize($actor, Execution::OPERATE);
            $this->qualifyLabelStation($unit->workOrder, $step, (int) $label->workstation_id, $actor, $shiftSupport);
        } elseif ($selectedStation !== null) {
            Execution::authorize($actor, Execution::OPERATE);
            abort_unless(in_array($selectedStation, StationAssignments::stationIds($step), true), 403, '请选择贴标工序的候选工位。');
            $this->qualifyLabelStation($unit->workOrder, $step, $selectedStation, $actor, $shiftSupport);
        } elseif (! self::canBatchManageLabels($actor)) {
            Execution::authorize($actor, Execution::OPERATE);
            $stations = Workstation::active()->where('tenant_id', $actor->tenant_id)->where('line_id', $unit->workOrder->line_id)
                ->whereIn('id', StationAssignments::stationIds($step))->get();
            $qualified = StationQualifications::forStations($actor, $stations, $shiftSupport);
            $crafts = StationCrafts::forUser($actor, $stations);
            abort_unless($stations->contains(fn (Workstation $station) => $qualified($station->id, $step['critical'], $step['capability_id'] ?? null)
                && StationCrafts::allows($crafts, $step, $station->id)), 403, '当前人员缺少贴标工位有效资质。');
        }

        return true;
    }

    public function qualifyLabelStation(WorkOrder $order, array $step, int $station, User $actor, bool $shiftSupport = false): void
    {
        $this->authorizeAtStation($order, $step, $station, $actor, true, $shiftSupport);
    }

    public function forTraveler(SerialUnit $unit, object $card, array $plan, ?array $current, User $actor, ?int $selected, bool $shiftSupport = false): ?array
    {
        if (! self::required($plan) || ! ($label = $this->record($card))) {
            return null;
        }
        $step = $label->confirmed_at ? ($current ?? collect($plan['steps'])->last()) : self::labelStep($plan);
        $station = $label->confirmed_at ? app(StationAssignments::class)->actual($card, $step)
            : ($label->workstation_id === null ? null : (int) $label->workstation_id);
        $candidates = $station !== null ? [$station] : StationAssignments::stationIds($step);
        $stations = in_array($unit->status, SerialUnit::TERMINAL_STATUSES, true) ? collect()
            : Workstation::active()->where('line_id', $unit->workOrder->line_id)->whereIn('id', $candidates)
                ->when($selected !== null, fn ($query) => $query->whereKey($selected))->orderBy('id')->get(['id', 'name', 'workstation_type_id', 'tenant_id', 'line_id']);
        $qualified = StationQualifications::forStations($actor, $stations, $shiftSupport);
        $craftGrants = StationCrafts::forUser($actor, $stations);
        $readable = Execution::can($actor, Execution::OPERATE) ? $stations
            ->filter(fn ($bench) => $qualified($bench->id, $step['critical'], $step['capability_id'] ?? null)
                && StationCrafts::allows($craftGrants, $step, $bench->id))->values() : collect();
        $unreadable = $this->canVerifyUnreadable($actor) ? $stations : collect();
        $canPrint = ! $label->confirmed_at && $readable->isNotEmpty();
        $receipt = ($readable->isNotEmpty() || $unreadable->isNotEmpty())
            ? $unit->history()->where('operator_id', $actor->id)
                ->where('parameters->event', self::REPRINT_EVENT)
                ->where(function ($query) use ($readable, $unreadable) {
                    $query->where(fn ($mode) => $mode->where('parameters->mode', 'readable')->whereIn('workstation_id', $readable->pluck('id')))
                        ->orWhere(fn ($mode) => $mode->where('parameters->mode', 'unreadable')->whereIn('workstation_id', $unreadable->pluck('id')));
                })->latest('id')->value('id')
            : null;

        return [
            'sn' => $label->serial_no, 'station_id' => $station,
            'confirmed_at' => $label->confirmed_at ? Carbon::parse($label->confirmed_at)->toIso8601String() : null,
            'can_confirm' => $canPrint && $unit->status !== SerialUnit::STATUS_BLOCKED
                && ! Execution::holds($card)->exists() && ! Execution::openRework($card) && ! Execution::orderBlocker($unit->workOrder),
            'can_print' => $canPrint,
            'can_reprint' => $readable->isNotEmpty(),
            'can_verify' => $unreadable->isNotEmpty(),
            'reprint_stations' => ['readable' => $readable, 'unreadable' => $unreadable],
            'reprint_receipt' => $receipt,
        ];
    }

    private function authorizeAtStation(WorkOrder $order, array $step, int $station, User $actor, bool $qualified, bool $shiftSupport = false): void
    {
        Execution::require(in_array($station, StationAssignments::stationIds($step), true)
            && Workstation::whereKey($station)->where('line_id', $order->line_id)->where('is_active', true)->exists(), '工位与本台锁定的工艺不符。');
        if ($qualified) {
            app(StationAssignments::class)->qualify($order, $step, $station, $actor, shiftSupport: $shiftSupport);
        }
    }

    private function label(SerialUnit $unit, object $card): object
    {
        $label = $this->record($card);
        Execution::require($label && $label->serial_no === $unit->serial_no && $unit->psn === $unit->serial_no, '本台缺少一致的最终 SN 记录，请由主管核查。');

        return $label;
    }

    private function authorizeReprintMode(string $mode, User $actor): void
    {
        abort_unless($mode === 'unreadable' ? $this->canVerifyUnreadable($actor) : Execution::can($actor, Execution::OPERATE), 403);
    }

    private function canVerifyUnreadable(User $actor): bool
    {
        return Execution::can($actor, Execution::SUPERVISE) || Execution::can($actor, Execution::QUALITY);
    }
}
