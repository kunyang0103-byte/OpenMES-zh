<?php

namespace App\Http\Controllers\Api\Mes\Execution;

use App\Http\Requests\Api\Mes\Execution\ExecutionJson;
use App\Http\Requests\Api\Mes\Execution\ExecutionRequest;
use App\Http\Requests\Api\Mes\Execution\StationReworkRequest;
use App\Services\Execution\Execution;
use App\Services\Execution\StationAssignments;
use App\Services\Execution\UnitQualityService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class StationReworkController
{
    public function __construct(private UnitQualityService $quality, private StationAssignments $assignments) {}

    public function execute(StationReworkRequest $request): JsonResponse
    {
        return DB::transaction(function () use ($request) {
            [$unit, $card, $station] = $this->context($request);
            $actor = $request->user();
            $data = $request->validated();
            $work = QualityController::reworkFocus($unit, $card, $data);
            $target = Execution::unitStep(Execution::plan($card->release_id), $work->target_step);
            if ($request->command() === 'rework-handover') {
                $this->quality->handoverRework($unit, $actor, $station, $data['reason'] ?? null, shiftSupport: true);
            } elseif ($request->command() === 'rework-claim') {
                $this->quality->claimRework($unit, $actor, $station, $data['scanned_unit'], shiftSupport: true);
            } else {
                $this->quality->repair($unit, 'repair', $data['reason'], $actor, $station, shiftSupport: true);
            }
            if ($request->command() !== 'rework-repair') {
                $this->assignments->claimTerminal($unit, $card, $target, $station, $actor, hash('sha256', $request->header('X-Station-Session')));
            }

            return ExecutionJson::success(Execution::presentRework(Execution::openRework($card)));
        }, 3);
    }

    public function authorizeReplay(ExecutionRequest $request, array $saved): void
    {
        [$unit, $card, $station] = $this->context($request);
        abort_unless(($saved['card_id'] ?? null) === $card->id && isset($saved['target_step']), 409, '返工单与设备不匹配。');
        $target = Execution::unitStep(Execution::plan($card->release_id), $saved['target_step']);
        $this->assignments->at($unit, $card, $target, $request->user(), $station, shiftSupport: true);
    }

    private function context(ExecutionRequest $request): array
    {
        $actor = $request->user();
        Execution::authorize($actor, Execution::OPERATE);
        $terminal = $request->attributes->get('stationTerminal');
        abort_unless($terminal && filled($request->header('X-Station-Session')) && $terminal->active_user_id === $actor->id
            && $terminal->session_id === $request->header('X-Station-Session'), 403);
        $station = OrderTravelerController::workstation($actor, $terminal->workstation_id);
        $data = $request->validated();
        abort_if(isset($data['station_id']) && (int) $data['station_id'] !== $station->id, 403);
        if (! isset($data['unit_id'])) {
            $data['serial'] = $data['scanned_unit'];
        }
        $unit = OrderTravelerController::resolveUnit($actor, $data, shiftSupport: true);
        abort_unless($unit->workOrder->line_id === $station->line_id, 404);

        return [$unit, Execution::card($unit), $station->id];
    }
}
