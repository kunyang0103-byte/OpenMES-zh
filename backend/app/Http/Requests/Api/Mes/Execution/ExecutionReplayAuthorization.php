<?php

namespace App\Http\Requests\Api\Mes\Execution;

use App\Http\Controllers\Api\Mes\Execution\BadPartController;
use App\Http\Controllers\Api\Mes\Execution\OrderTravelerController;
use App\Http\Controllers\Api\Mes\Execution\TerminalInlineController;
use App\Http\Controllers\Api\Mes\Execution\UnitShortageController;
use App\Models\ExecutionDefectCode;
use App\Models\ExecutionUnitShortage;
use App\Models\Inspection;
use App\Models\InspectionPlan;
use App\Models\MaterialLot;
use App\Models\PurchaseReceipt;
use App\Models\SerialUnit;
use App\Models\SerialUnitComponent;
use App\Models\Shipment;
use App\Models\UnitCarton;
use App\Models\User;
use App\Services\Execution\BadPartWorkflowService;
use App\Services\Execution\Execution;
use App\Services\Execution\FinishedGoodsService;
use App\Services\Execution\PreassemblyInventory;
use App\Services\Execution\ProcessInspectionService;
use App\Services\Execution\RouteRequirements;
use App\Services\Execution\SemiFinishedStockService;
use App\Services\Execution\ShiftSupport;
use App\Services\Execution\ShippingCommandAccess;
use App\Services\Execution\StationAssignments;
use App\Services\Execution\StationCrafts;
use App\Services\Execution\Testing\TestReportService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class ExecutionReplayAuthorization
{
    public function accessStamp(User $actor): string
    {
        $live = User::where('tenant_id', $actor->tenant_id)->findOrFail($actor->id);
        abort_if($live->isWorkstationAccount() || $live->force_password_change, 403);
        $qualifications = DB::table('execution_qualifications')->where('user_id', $live->id)
            ->whereDate('valid_until', '>=', today())->orderBy('id')->get(['id', 'workstation_id', 'approved_by', 'valid_until']);
        $crafts = StationCrafts::directGrants($live)->sortKeys()->map(fn ($ids) => $ids->sort()->values());
        $supportLines = app(ShiftSupport::class)->active($live)->pluck('line_id')
            ->map(fn ($id) => (int) $id)->unique()->sort()->values()->all();
        $certifications = DB::table('execution_user_certifications')
            ->where(['tenant_key' => $live->tenant_id ?? 0, 'user_id' => $live->id])
            ->where('valid_until', '>=', today()->toDateString())
            ->orderBy('cert_code')->orderBy('id')->get(['cert_code', 'cert_name', 'valid_until']);

        // The original command can combine roles, grants, delegated line
        // access and multiple qualified stations. Reuse its authorization
        // result only while every grant used by that actor could still apply.
        return hash('sha256', Execution::json([
            'roles' => $live->getRoleNames()->sort()->values()->all(),
            'permissions' => $live->getAllPermissions()->pluck('name')->sort()->values()->all(),
            'lines' => $live->lines()->where('lines.is_active', true)->orderBy('lines.id')->pluck('lines.id')->all(),
            'qualifications' => $qualifications->all(), 'crafts' => $crafts->all(),
            'shift_support_lines' => $supportLines,
            'user_crafts' => StationCrafts::personalCraftIds($live)->sort()->values()->all(),
            'certifications' => $certifications->all(),
        ]));
    }

    public function authorize(ExecutionRequest $request, array $saved): array
    {
        $actor = $request->user();
        abort_unless(isset($saved['access']) && hash_equals($saved['access'], $this->accessStamp($actor)), 403,
            '操作权限已变更，请刷新后重新核对。');
        $data = $request->validated();
        $command = $request->command();
        $terminal = $request->attributes->get('stationTerminal');
        if ($terminal) {
            app(TerminalInlineController::class)->authorizeReplay($request, $saved['body']['data'] ?? []);
        } elseif (in_array($command, ['shortage-approve', 'shortage-reject', 'shortage-authorize', 'shortage-resolve', 'shortage-cancel'], true)) {
            app(UnitShortageController::class)->authorizeReplay($request, $saved['body']['data'] ?? []);
        }
        $station = $data['station_id'] ?? $data['station'] ?? $data['workstation_id'] ?? null;
        if ($station !== null && ! in_array($command, ['shipment-scan', 'shipment-unload'], true)) {
            OrderTravelerController::workstation($actor, (int) $station);
        }

        $this->authorizeOrders($request, $data, $terminal !== null);
        $this->authorizeTenantResources($request, $data);
        if ($command === 'semi-finished-store') {
            SemiFinishedStockService::assertCurrentReceipt($actor, (int) $request->route('serialUnit'), $saved['body']['data']);
        }
        if ($command === 'shipment-create') {
            $this->authorizeShipment($request, (int) $saved['body']['data']['id']);
        } elseif ($shipment = $request->route('shipment')) {
            $row = $this->authorizeShipment($request, (int) $shipment);
            if ($command === 'shipment-confirm' && Gate::denies('viewIssueDocuments', $row)) {
                unset($saved['body']['data']['issue_documents']);
            }
        }

        return $saved['body'];
    }

    private function authorizeOrders(ExecutionRequest $request, array $data, bool $terminal): void
    {
        $actor = $request->user();
        $unit = $request->route('serialUnit') ?? $data['unit_id'] ?? null;
        if ($unit === null && ($serial = $data['serial'] ?? $data['sn'] ?? null) !== null) {
            $unit = Execution::lookup($serial, $actor)?->id;
            abort_unless($unit, 404);
        }
        if ($unit !== null) {
            $row = SerialUnit::where('tenant_id', $actor->tenant_id)->findOrFail($unit);
            $stationActions = $request->command() === 'station-actions';
            $order = Execution::order($row->work_order_id, $actor, lock: false,
                shiftSupport: $terminal || $stationActions || in_array($request->command(), ['bad-part-register', 'semi-finished-store'], true));
            if ($request->command() === 'ipqc-record') {
                Execution::authorize($actor, Execution::QUALITY);
                $card = Execution::card($row);
                $step = Execution::unitStep(Execution::plan($card->release_id), (int) $data['step']);
                app(StationAssignments::class)->at($row, $card, $step, $actor, $data['station_id'] ?? null,
                    critical: true, requireCraft: false, requireCertifications: false);
            } elseif ($request->command() === 'fqc-reject') {
                abort_unless(Execution::can($actor, Execution::FINAL) || Execution::can($actor, Execution::QUALITY), 403);
            } elseif ($request->command() === 'ng-hold') {
                abort_unless(ProcessInspectionService::canTriggerNgHold($actor), 403, '仅质量员或系统管理员可执行过程检验 NG 冻结。');
            }
            if (in_array($request->command(), ['unit-packaging-unpack', 'unit-packaging-carton-discard'], true)) {
                $unpack = $request->command() === 'unit-packaging-unpack';
                abort_unless(Execution::can($actor, Execution::OPERATE) || ($unpack && Execution::can($actor, Execution::QUALITY)), 403);
                $card = Execution::card($row);
                $pack = RouteRequirements::packStep(Execution::plan($card->release_id));
                abort_unless($pack, 404);
                $assignments = app(StationAssignments::class);
                $actual = $assignments->actual($card, $pack);
                $station = $data['station_id'] ?? $actual;
                if ($unpack && $station === null && count($choices = StationAssignments::stationIds($pack)) === 1) {
                    $station = $choices[0];
                }
                if ($station !== null) {
                    abort_if($actual !== null && (int) $station !== $actual, 403);
                    $assignments->qualify($order, $pack, (int) $station, $actor);
                }
                if (! $unpack) {
                    UnitCarton::where('tenant_id', $actor->tenant_id)->where('work_order_id', $order->id)->findOrFail($request->route('carton'));
                }
            }
            if ($request->command() === 'store-product') {
                $bin = OrderTravelerController::finishedBin($actor, $data['bin']);
                $card = Execution::card($row);
                $packing = RouteRequirements::packStep(Execution::plan($card->release_id));
                app(FinishedGoodsService::class)->authorizeStorage($row, $card, $packing, $actor, $data['station_id'] ?? null);
                abort_unless(DB::table('execution_stock_units')->where('card_id', $card->id)
                    ->where('location_id', $bin->id)->exists(), 404);
            }
            if (! $terminal && isset($data['station_id'], $data['step']) && in_array($request->command(), [
                'start', 'bind', 'remove', 'finish', 'return-station', 'bind-final-sn', 'station-actions',
                'record', 'evidence-upload', 'evidence-delete', 'mobile-token', 'sign', 'ng-hold', 'crew-checkin',
            ], true)) {
                $card = Execution::card($row);
                if ($stationActions) {
                    OrderTravelerController::checkFocus($card, $data);
                    OrderTravelerController::authorizeStationActions($request, $row, (int) $data['step'], (int) $data['station_id']);
                }
                $step = Execution::unitStep(Execution::plan($card->release_id), (int) $data['step']);
                $assignments = app(StationAssignments::class);
                $cycle = (int) ($data['cycle'] ?? Execution::stepCycle($card, $step['number']));
                $actual = $assignments->atCycle($card, $step, $cycle);
                abort_unless($actual === (int) $data['station_id'] || ($actual === null && $request->command() === 'return-station'), 403);
                $qualityBypass = Execution::can($actor, Execution::QUALITY)
                    || ($request->command() === 'ng-hold' && ProcessInspectionService::canTriggerNgHold($actor));
                $qualityMutual = $request->command() === 'sign' && ($data['role'] ?? null) === 'mutual'
                    && (Execution::can($actor, Execution::QUALITY) || Execution::can($actor, Execution::FINAL));
                $independent = ($request->command() === 'sign' && ($data['role'] ?? null) === 'supervisor')
                    || ($request->command() === 'record' && ($data['inspector_role'] ?? 'self') === 'ipqc')
                    || ($qualityBypass && in_array($request->command(), ['evidence-upload', 'evidence-delete', 'ng-hold', 'mobile-token'], true))
                    || $qualityMutual;
                $assignments->qualify($order, $step, (int) $data['station_id'], $actor,
                    shiftSupport: $stationActions,
                    requireCraft: ! $independent && ! ($request->command() === 'sign' && ($data['role'] ?? null) === 'mutual'),
                    requireCertifications: ! $independent);
            }
        }
        foreach (array_filter([$request->route('workOrder'), $data['order_id'] ?? null, $data['target_order'] ?? null]) as $order) {
            Execution::order((int) $order, $actor, lock: false, shiftSupport: $terminal);
        }
        if ($shortage = $request->route('shortage')) {
            $row = ExecutionUnitShortage::where('tenant_id', $actor->tenant_id)->findOrFail((int) $shortage);
            Execution::order($row->work_order_id, $actor, lock: false, shiftSupport: $terminal);
        }
        if ($case = $request->route('case')) {
            if ($request->command() === 'bad-part-cancel') {
                abort_unless(BadPartWorkflowService::canCancel($actor), 403);
            } elseif ($request->command() === 'bad-part-evidence-delete') {
                abort_unless(BadPartWorkflowService::canCancel($actor) || $actor->hasRole('Admin'), 403);
            }
            BadPartController::visible($actor)->findOrFail($case);
        }
        if ($batch = $request->route('batch') ?? $data['batch'] ?? null) {
            app(PreassemblyInventory::class)->batches($actor)->where('id', $batch)->firstOrFail();
        }
        if ($task = $request->route('task') ?? $data['task'] ?? null) {
            $order = DB::table('execution_test_tasks as t')->join('execution_cards as c', 'c.id', '=', 't.card_id')
                ->join('serial_units as u', 'u.id', '=', 'c.serial_unit_id')->where('t.id', $task)
                ->where('u.tenant_id', $actor->tenant_id)->firstOrFail(['c.work_order_id']);
            Execution::order($order->work_order_id, $actor, lock: false, shiftSupport: $terminal);
        }
        if ($report = $request->route('report') ?? $data['report_id'] ?? null) {
            app(TestReportService::class)->evidence((int) $report, $actor);
        }
        if (str_starts_with($request->command(), 'salvage')) {
            $binding = SerialUnitComponent::where('tenant_id', $actor->tenant_id)
                ->findOrFail($request->route('binding') ?? $data['binding_id']);
            OrderTravelerController::unit($actor, $binding->serial_unit_id);
        }
        if ($evidence = $request->route('evidence')) {
            DB::table(ProcessInspectionService::EVIDENCE)->where('tenant_id', $actor->tenant_id)->where('id', $evidence)
                ->when($unit, fn ($q) => $q->where('serial_unit_id', $unit))->firstOrFail(['id']);
        }
    }

    private function authorizeTenantResources(ExecutionRequest $request, array $data): void
    {
        $actor = $request->user();
        $tenant = $actor->tenant_id;
        if (in_array($request->command(), ['defect-code-create', 'defect-code-update', 'defect-code-delete'], true)) {
            abort_unless($actor->hasRole('Admin') || Execution::can($actor, Execution::QUALITY)
                || Execution::can($actor, Execution::SUPERVISE), 403);
            if ($id = $request->route('defectCode')) {
                ExecutionDefectCode::withTrashed()->where('tenant_id', $tenant)->findOrFail((int) $id);
            }
        }
        if ($inspection = $request->route('inspection')) {
            $record = Inspection::where('tenant_id', $tenant)->findOrFail($inspection);
            Gate::authorize(match ($request->command()) {
                'iqc-disposition' => 'disposition',
                'iqc-complete' => 'complete',
                default => 'recordResult',
            }, $record);
            if ($result = $request->route('result')) {
                $record->results()->findOrFail($result);
            }
        }
        if ($plan = $request->route('plan')) {
            Execution::authorize($actor, Execution::QUALITY);
            InspectionPlan::where('tenant_id', $tenant)->findOrFail($plan);
        }
        if ($receipt = $data['receipt_id'] ?? null) {
            PurchaseReceipt::where('tenant_id', $tenant)->findOrFail($receipt);
        }
        if ($lot = $data['lot_id'] ?? null) {
            MaterialLot::where('tenant_id', $tenant)->findOrFail($lot);
        }
        if ($stop = $data['stop_id'] ?? null) {
            DB::table('execution_lot_stops')->whereIn('material_lot_id', MaterialLot::where('tenant_id', $tenant)->select('id'))
                ->where('id', $stop)->firstOrFail();
        }
    }

    private function authorizeShipment(ExecutionRequest $request, int $id): Shipment
    {
        $actor = $request->user();
        $permission = match ($request->command()) {
            'shipment-create' => 'view',
            'shipment-confirm' => 'confirm',
            'shipment-cancel' => 'cancel',
            default => 'load',
        };
        $shipment = ShippingCommandAccess::shipment($actor, $id, $permission);
        if ($permission === 'load') {
            ShippingCommandAccess::station($actor, $request->validated('workstation_id'), $request->session()->get('selected_workstation_id'));
        }
        if ($item = $request->route('item')) {
            ShippingCommandAccess::item($shipment, (int) $item);
        }

        return $shipment;
    }
}
