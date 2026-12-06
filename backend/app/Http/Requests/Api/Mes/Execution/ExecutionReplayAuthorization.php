<?php

namespace App\Http\Requests\Api\Mes\Execution;

use App\Http\Controllers\Api\Mes\Execution\BadPartController;
use App\Http\Controllers\Api\Mes\Execution\OrderTravelerController;
use App\Http\Controllers\Api\Mes\Execution\TerminalInlineController;
use App\Models\Inspection;
use App\Models\InspectionPlan;
use App\Models\MaterialLot;
use App\Models\PurchaseReceipt;
use App\Models\SerialUnit;
use App\Models\SerialUnitComponent;
use App\Models\Shipment;
use App\Models\User;
use App\Services\Execution\Execution;
use App\Services\Execution\PreassemblyInventory;
use App\Services\Execution\ProcessInspectionService;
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
        $crafts = StationCrafts::forUser($live)->sortKeys()->map(fn ($ids) => $ids->sort()->values());

        // The original command can combine roles, grants, delegated line
        // access and multiple qualified stations. Reuse its authorization
        // result only while every grant used by that actor could still apply.
        return hash('sha256', Execution::json([
            'roles' => $live->getRoleNames()->sort()->values()->all(),
            'permissions' => $live->getAllPermissions()->pluck('name')->sort()->values()->all(),
            'lines' => $live->lines()->orderBy('lines.id')->pluck('lines.id')->all(),
            'qualifications' => $qualifications->all(), 'crafts' => $crafts->all(),
        ]));
    }

    public function authorize(ExecutionRequest $request, array $saved): array
    {
        $actor = $request->user();
        abort_unless(isset($saved['access']) && hash_equals($saved['access'], $this->accessStamp($actor)), 403,
            'Your access has changed since this command was recorded.');
        $data = $request->validated();
        $command = $request->command();
        $terminal = $request->attributes->get('stationTerminal');
        if ($terminal) {
            app(TerminalInlineController::class)->authorizeReplay($request, $saved['body']['data'] ?? []);
        }
        $station = $data['station_id'] ?? $data['station'] ?? $data['workstation_id'] ?? null;
        if ($station !== null) {
            OrderTravelerController::workstation($actor, (int) $station);
        }

        $this->authorizeOrders($request, $data, $terminal !== null);
        $this->authorizeTenantResources($request, $data);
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
            $order = Execution::order($row->work_order_id, $actor, lock: false, shiftSupport: $terminal || $stationActions);
            if (! $terminal && isset($data['station_id'], $data['step']) && in_array($request->command(), [
                'start', 'bind', 'remove', 'finish', 'return-station', 'bind-final-sn', 'station-actions',
                'record', 'evidence-upload', 'evidence-delete', 'mobile-token', 'sign', 'ng-hold',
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
                $assignments->qualify($order, $step, (int) $data['station_id'], $actor,
                    shiftSupport: $stationActions,
                    requireCraft: ! ($request->command() === 'sign' && ($data['role'] ?? null) === 'mutual'));
            }
        }
        foreach (array_filter([$request->route('workOrder'), $data['order_id'] ?? null, $data['target_order'] ?? null]) as $order) {
            Execution::order((int) $order, $actor, lock: false, shiftSupport: $terminal);
        }
        if ($case = $request->route('case')) {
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
        $shipment = Shipment::where('tenant_id', $actor->tenant_id)->findOrFail($id);
        $permission = match ($request->command()) {
            'shipment-create' => 'view',
            'shipment-confirm' => 'confirm',
            'shipment-cancel' => 'cancel',
            default => 'load',
        };
        Gate::authorize($permission, $shipment);
        if ($item = $request->route('item')) {
            $shipment->items()->where('tenant_id', $actor->tenant_id)->findOrFail($item);
        }
        $orders = DB::table('execution_dispatch_units as d')->join('execution_cards as c', 'c.id', '=', 'd.card_id')
            ->where('d.shipment_id', $id)->distinct()->pluck('c.work_order_id');
        if ($orders->isNotEmpty() || $request->command() === 'shipment-create') {
            Execution::authorize($actor, Execution::SHIP);
        }
        foreach ($orders as $order) {
            Execution::order($order, $actor, lock: false);
        }

        return $shipment;
    }
}
