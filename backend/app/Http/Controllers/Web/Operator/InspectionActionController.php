<?php

namespace App\Http\Controllers\Web\Operator;

use App\Http\Requests\Execution\InspectionActionRequest;
use App\Models\SerialUnit;
use App\Services\Execution\Execution;
use App\Services\Execution\MobilePhotoTokenService;
use App\Services\Execution\ProcessInspectionService;
use App\Services\Execution\UnitProductionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class InspectionActionController
{
    public function __construct(private ProcessInspectionService $inspection, private MobilePhotoTokenService $tokens) {}

    public function show(Request $request, int $unit, int $step): JsonResponse
    {
        $actor = $request->user();
        abort_unless(Execution::can($actor, Execution::OPERATE) || Execution::can($actor, Execution::QUALITY), 403);
        $unit = SerialUnit::where('tenant_id', $actor->tenant_id)->findOrFail($unit);
        Execution::order($unit->work_order_id, $actor, lock: false);
        $card = Execution::card($unit);
        $cycle = DB::table('execution_passes')->where(['card_id' => $card->id, 'step_no' => $step])
            ->whereNull('invalidated_at')->whereNotNull('finished_at')->value('cycle') ?? Execution::stepCycle($card, $step);

        return response()->json($this->inspection->getSheetState($card, $step, $cycle))
            ->header('Cache-Control', 'private, no-store');
    }

    public function store(InspectionActionRequest $request, int $unit): JsonResponse
    {
        $data = $request->validated();
        $actor = $request->user();
        if ($data['kind'] === 'inspection_ng_hold') {
            abort_unless(ProcessInspectionService::canTriggerNgHold($actor), 403, '仅质量员或系统管理员可执行过程检验 NG 冻结。');
        }
        $photo = null;
        if ($data['kind'] === 'inspection_photo') {
            Execution::authorize($actor, Execution::OPERATE);
            $subject = SerialUnit::where('tenant_id', $actor->tenant_id)->findOrFail($unit);
            Execution::order($subject->work_order_id, $actor, lock: false);
            $photo = $this->inspection->preparePhoto($data['photo']);
        }
        $perform = function () use ($unit, $data, $actor, $photo) {
            $unit = $this->inspection->lockUnit($unit, $actor);
            $card = Execution::card($unit);
            $step = (int) $data['step'];
            $cycle = (int) $data['cycle'];
            Execution::require((int) $card->release_id === (int) $data['release'] && Execution::stepCycle($card, $step) === $cycle,
                'The inspection release or cycle has changed.');
            $station = (int) $data['station_id'];
            $action = $data['action_id'] ?? null;

            return match ($data['kind']) {
                'inspection_record' => ['gate' => $this->inspection->recordItems($unit, $step, $cycle, $action, $data['items'], $station, $actor,
                    inspectorRole: $data['inspector_role'] ?? 'self')],
                'inspection_photo' => ['evidence' => $this->inspection->uploadEvidence($unit, $step, $cycle, $action, $data['item_id'], $photo, $station, $actor)],
                'inspection_invalidate_photo' => $this->inspection->invalidateEvidence($unit, $step, $cycle, $action, $data['item_id'], $data['evidence_id'], $data['reason'], $station, $actor),
                'inspection_issue_token' => ['photo_token' => $this->tokens->issueToken($unit, $step, $cycle, $action, $data['item_id'], $station, $actor)],
                'inspection_revoke_token' => $this->tokens->revokeToken($data['token_id'], $unit, $step, $cycle, $actor),
                'inspection_sign' => $this->inspection->signInspection($unit, $step, $cycle, $action, $data['role'], $station, $actor, $data),
                'inspection_ng_hold' => ['hold_id' => $this->inspection->triggerNgHold($unit, $step, $cycle, $station, $actor,
                    reason: $data['reason'] ?? null, defectCodeId: $data['defect_code_id'] ?? null)],
                UnitProductionService::BIND_FINAL_SN => ['binding' => app(UnitProductionService::class)
                    ->bindFinalSn($unit, $step, $station, $data['code'], $actor, $data['rescan'] ?? null)],
                UnitProductionService::CANCEL_FINAL_SN => app(UnitProductionService::class)->cancelFinalSn($unit, $step, $station, $actor),
            };
        };
        $result = $photo ? $photo->transaction($perform) : DB::transaction($perform);

        return response()->json($result ?? ['status' => 'recorded'])->header('Cache-Control', 'private, no-store');
    }

    public function photo(Request $request, int $evidence): Response
    {
        return $this->inspection->streamEvidence($evidence, $request->user());
    }
}
