<?php

namespace App\Http\Controllers\Web\Operator;

use App\Http\Controllers\Controller;
use App\Models\SerialUnit;
use App\Models\WorkOrder;
use App\Services\Execution\Execution;
use App\Services\Execution\UnitLabelService;
use App\Services\Execution\WorkOrderPreparation;
use App\Services\Production\OperatorWorkstationSelection;
use App\Support\UnitSerialisation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ExecutionUnitLabelController extends Controller
{
    public function __construct(private UnitLabelService $labels) {}

    public function prepareOrder(Request $request, WorkOrder $workOrder, WorkOrderPreparation $preparation): RedirectResponse
    {
        $data = $request->validate([
            'release_id' => 'required|integer|min:1', 'action_id' => 'required|string|max:48',
            'station_id' => 'required|integer|min:1',
        ]);
        $preparation->complete($workOrder, (int) $data['release_id'], $data['action_id'],
            $this->station($request, (int) $data['station_id']), $request->user());

        return back()->with('success', '工单准备已记录。');
    }

    public function confirm(Request $request, SerialUnit $serialUnit): RedirectResponse
    {
        $data = $request->validate(['station_id' => 'required|integer|min:1', 'scan' => 'required|string|max:'.UnitSerialisation::IDENTIFIER_MAX_LENGTH]);
        $actor = $request->user();
        $station = $this->station($request, (int) $data['station_id']);
        DB::transaction(function () use ($serialUnit, $actor, $station, $data) {
            abort_unless($serialUnit->tenant_id === $actor->tenant_id, 404);
            Execution::order((int) $serialUnit->work_order_id, $actor);
            $unit = SerialUnit::lockForUpdate()->findOrFail($serialUnit->id);
            $this->labels->confirm($unit, $station, $data['scan'], $actor);
        });

        return back()->with('success', '实物 SN 已确认，可以继续本工序作业。');
    }

    public function reprint(Request $request, SerialUnit $serialUnit): JsonResponse
    {
        $data = $request->validate([
            'station_id' => 'required|integer|min:1',
            'mode' => 'required|in:readable,unreadable',
            'scan' => 'required_if:mode,readable|nullable|string|max:'.UnitSerialisation::IDENTIFIER_MAX_LENGTH,
            'reason' => 'required|string|max:500',
            'evidence' => 'required_if:mode,unreadable|nullable|string|max:500',
            'request_key' => 'required|uuid',
        ]);
        $actor = $request->user();
        $station = $this->station($request, (int) $data['station_id']);
        $receipt = DB::transaction(function () use ($serialUnit, $actor, $station, $data) {
            abort_unless($serialUnit->tenant_id === $actor->tenant_id, 404);
            Execution::order((int) $serialUnit->work_order_id, $actor);
            $unit = SerialUnit::lockForUpdate()->findOrFail($serialUnit->id);

            return $this->labels->authorizeReprint($unit, $station, $data['mode'], $data['scan'] ?? null, $data['reason'],
                $data['evidence'] ?? null, $data['request_key'], $actor);
        });
        $parameters = ['serialUnit' => $serialUnit->id, 'receipt' => $receipt];

        return response()->json([
            'pdf' => route('packaging.labels.serial-unit.pdf', $parameters),
            'zpl' => route('packaging.labels.serial-unit.zpl', $parameters),
        ]);
    }

    private function station(Request $request, int $station): int
    {
        $selected = app(OperatorWorkstationSelection::class)->storedWorkstationId($request);
        Execution::require($selected === null || $selected === $station, '请在当前登录的工位办理标签。');

        return $station;
    }
}
