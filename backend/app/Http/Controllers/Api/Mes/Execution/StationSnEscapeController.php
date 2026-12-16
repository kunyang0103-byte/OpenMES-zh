<?php

namespace App\Http\Controllers\Api\Mes\Execution;

use App\Http\Requests\Api\Mes\Execution\ExecutionJson;
use App\Http\Requests\Api\Mes\Execution\ExecutionRequest;
use App\Http\Requests\Api\Mes\Execution\StationSnEscapeRequest;
use App\Models\MaterialLot;
use App\Models\SerialUnit;
use App\Services\Execution\Execution;
use App\Services\Execution\LotSerialRegistry;
use App\Services\Execution\MaterialSerialLabelService;
use App\Services\Execution\StationAssignments;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

class StationSnEscapeController
{
    public function __construct(private LotSerialRegistry $registry) {}

    public function jitRegister(StationSnEscapeRequest $request): JsonResponse
    {
        $result = $this->registry->registerJitAtStation($request->attributes->get('stationTerminal'), $request->user(), $request->validated());

        return ExecutionJson::success($result);
    }

    public function generateLabel(StationSnEscapeRequest $request): JsonResponse
    {
        $result = $this->registry->generateAndRegisterAtStation($request->attributes->get('stationTerminal'), $request->user(), $request->validated());

        return ExecutionJson::success($result + [
            'label_url' => route('mes-inline.sn-escape.label', ['serialUnit' => $result['serial_unit_id']], false),
        ]);
    }

    public function label(StationSnEscapeRequest $request, int $serialUnit, MaterialSerialLabelService $labels): Response
    {
        $tenant = $request->user()->tenant_id;
        $terminal = $request->attributes->get('stationTerminal');
        $component = SerialUnit::where('tenant_id', $tenant)->whereNotNull('serial_no')->whereNotNull('material_id')
            ->whereNull('work_order_id')->findOrFail($serialUnit);
        $parentId = filter_var($component->extra_data['station_parent_unit_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        abort_unless($terminal && $parentId && ! empty($component->extra_data['registered_at_station']) && ! empty($component->extra_data['auto_generated'])
            && (int) ($component->extra_data['workstation_id'] ?? 0) === (int) $terminal->workstation_id, 404);
        $parent = OrderTravelerController::unit($request->user(), (int) $parentId, shiftSupport: true);
        abort_unless((int) $parent->workOrder->line_id === (int) $terminal->workstation->line_id, 404);
        $lotId = filter_var($component->extra_data['received_lot_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        abort_unless($lotId, 404);
        $lot = MaterialLot::where('tenant_id', $tenant)->where('material_id', $component->material_id)
            ->whereHas('material', fn ($q) => $q->where('tenant_id', $tenant)->where('tracking_type', 'serial'))
            ->with('material')->findOrFail($lotId);

        return response($labels->renderPdf([$component], $lot), 200, [
            'Content-Type' => 'application/pdf',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition' => 'inline; filename="'.$labels->filename($lot).'"',
        ]);
    }

    /** Receipts must remain readable after a successful bind has filled the last BOM position. */
    public function authorizeReplay(ExecutionRequest $request, array $saved): void
    {
        $actor = $request->user();
        Execution::authorize($actor, Execution::OPERATE);
        $terminal = $request->attributes->get('stationTerminal');
        $data = app(StationSnEscapeRequest::class)->validated();
        abort_unless($terminal && $terminal->active_user_id === $actor->id && $terminal->session_id === $request->header('X-Station-Session')
            && (int) $data['unit_id'] === ($saved['unit_id'] ?? null), 403);
        $unit = OrderTravelerController::unit($actor, $data['unit_id'], shiftSupport: true);
        abort_unless($unit->workOrder->line_id === $terminal->workstation->line_id, 404);
        $card = Execution::card($unit);
        OrderTravelerController::checkFocus($card, $data);
        $step = Execution::unitStep(Execution::plan($card->release_id), (int) $data['step']);
        app(StationAssignments::class)->at($unit, $card, $step, $actor, $terminal->workstation_id, shiftSupport: true);
    }
}
