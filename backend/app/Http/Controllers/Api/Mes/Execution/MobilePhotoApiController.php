<?php

namespace App\Http\Controllers\Api\Mes\Execution;

use App\Http\Requests\Api\Mes\Execution\ExecutionJson;
use App\Http\Requests\Api\Mes\Execution\ExecutionRequest;
use App\Models\SerialUnit;
use App\Models\User;
use App\Services\Execution\Execution;
use App\Services\Execution\MobilePhotoTokenService;
use App\Services\Execution\ProcessInspectionService;
use App\Services\Execution\StationActionSequence;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class MobilePhotoApiController
{
    public function __construct(private MobilePhotoTokenService $tokens, private ProcessInspectionService $inspection) {}

    public function info(Request $request)
    {
        [$token, $unit, $step, $item] = $this->context($this->token($request));
        $count = DB::table(ProcessInspectionService::EVIDENCE)->where([
            'tenant_id' => $token->tenant_id, 'card_id' => $token->card_id, 'serial_unit_id' => $unit->id,
            'step_no' => $token->step_no, 'cycle' => $token->cycle, 'action_id' => $token->action_id, 'item_id' => $token->item_id,
        ])->whereNull('invalidated_at')->count();

        return ExecutionJson::success([
            'masked_ref' => $this->maskedReference($unit->serial_no ?? $unit->psn),
            'step_label' => $step['name'], 'item_label' => $item['label'],
            'remaining_uploads' => $token->max_uploads - $token->uploads_count, 'thumbnails_count' => $count,
            'expires_at' => Carbon::parse($token->expires_at)->toIso8601String(),
        ]);
    }

    private function maskedReference(?string $serial): string
    {
        return '••••'.($serial !== null && mb_strlen($serial) > 4 ? mb_substr($serial, -4) : '');
    }

    public function upload(ExecutionRequest $request)
    {
        $raw = $this->token($request);
        $this->context($raw);
        $row = $this->tokens->uploadWithToken($raw, $request->file('photo'));

        return ExecutionJson::success(['evidence' => [
            'id' => $row->id, 'filename' => $row->original_name, 'media_type' => $row->mime_type,
            'bytes' => $row->size_bytes, 'sha256' => $row->sha256, 'uploaded_at' => $row->uploaded_at,
        ]], 201);
    }

    private function token(Request $request): string
    {
        $raw = $request->header('X-Inspection-Token');
        abort_unless(is_string($raw) && preg_match('/\A[a-f0-9]{64}\z/', $raw), 401);

        return $raw;
    }

    private function context(string $raw): array
    {
        try {
            $token = $this->tokens->validateToken($raw);
        } catch (\Illuminate\Database\RecordNotFoundException) {
            abort(401);
        }

        $unit = SerialUnit::where('tenant_id', $token->tenant_id)->findOrFail($token->serial_unit_id);
        $actor = User::where('tenant_id', $token->tenant_id)->findOrFail($token->created_by);
        abort_unless((Execution::can($actor, Execution::OPERATE) || Execution::can($actor, Execution::QUALITY)) && ! $actor->force_password_change, 401);
        $card = Execution::card($unit);
        abort_unless((int) $card->id === (int) $token->card_id && Execution::stepCycle($card, $token->step_no) === (int) $token->cycle, 409);
        $step = Execution::unitStep(Execution::plan($card->release_id), $token->step_no);
        $sheet = collect(ProcessInspectionService::sheets(StationActionSequence::actions($step)))->firstWhere('id', $token->action_id);
        abort_unless($sheet && $token->station_id, 409);
        $this->inspection->context($unit, $token->step_no, $token->cycle, $token->action_id, $token->station_id, $actor,
            shiftSupport: true, photoItem: $token->item_id, allowQuality: true);

        return [$token, $unit, $step, $this->inspection->item($sheet['parameters'], $token->item_id, photo: true)];
    }
}
