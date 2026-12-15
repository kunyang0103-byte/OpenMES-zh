<?php

namespace App\Http\Controllers\Api\Mes\Execution;

use App\Http\Requests\Api\Mes\Execution\BadPartEvidenceRequest;
use App\Http\Requests\Api\Mes\Execution\ExecutionJson;
use App\Http\Requests\Api\Mes\Execution\ExecutionRequest;
use App\Models\AuditLog;
use App\Models\ExecutionBadPartCase;
use App\Models\ExecutionBadPartEvidence;
use App\Services\Execution\Execution;
use App\Services\Execution\InspectionPhotoUpload;
use App\Services\Execution\StationAssignments;
use App\Services\Media\ImageSanitizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use League\Flysystem\FilesystemException;
use Symfony\Component\HttpFoundation\Response;

class BadPartEvidenceController
{
    public function index(BadPartEvidenceRequest $request, int $case): JsonResponse
    {
        $row = $this->accessibleCase($request, $case);
        $photos = $row->evidences()->where('tenant_id', $row->tenant_id)->orderBy('id')->get();

        return ExecutionJson::success($photos->map($this->metadata(...)));
    }

    public function store(BadPartEvidenceRequest $request, int $case, ImageSanitizer $images): JsonResponse
    {
        $row = $this->accessibleCase($request, $case, write: true);
        $file = $request->file('photo');
        try {
            $image = $images->sanitize($file->getRealPath());
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages(['photo' => '照片无法解码或尺寸超限，请更换 JPEG、PNG 或 WebP 照片。']);
        }
        $photo = new InspectionPhotoUpload($image['bytes'], $image['mime'], $image['extension'],
            mb_substr(basename(str_replace('\\', '/', $file->getClientOriginalName())), 0, 255));

        return $photo->transaction(function () use ($request, $row, $photo) {
            $tenant = $row->tenant_id ?? 0;
            try {
                $path = $photo->store("bad-part-evidence/{$tenant}/case-{$row->id}");
            } catch (ValidationException|FilesystemException) {
                throw ValidationException::withMessages(['photo' => '坏件照片保存失败，请稍后重试。']);
            }
            $evidence = $row->evidences()->create([
                'tenant_id' => $row->tenant_id, 'storage_path' => $path, 'original_name' => $photo->originalName,
                'mime_type' => $photo->mime, 'size_bytes' => strlen($photo->bytes), 'sha256' => $photo->sha256,
                'uploaded_by' => $request->user()->id, 'uploaded_at' => now(),
            ]);
            $this->audit($request, $evidence, 'bad_part_evidence_added');

            return ExecutionJson::success($this->metadata($evidence), 201);
        });
    }

    public function show(BadPartEvidenceRequest $request, int $case, int $evidence): Response
    {
        $row = $this->accessibleCase($request, $case);
        $photo = $row->evidences()->where('tenant_id', $row->tenant_id)->findOrFail($evidence);
        try {
            $bytes = Storage::disk('local')->get($photo->storage_path);
        } catch (FilesystemException) {
            abort(404, '坏件照片不存在。');
        }
        abort_unless(is_string($bytes) && strlen($bytes) === $photo->size_bytes
            && hash_equals($photo->sha256, hash('sha256', $bytes)), 404, '坏件照片不存在或校验失败。');

        return response($bytes, 200, [
            'Content-Type' => $photo->mime_type, 'Content-Length' => $photo->size_bytes,
            'Content-Disposition' => 'inline', 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store',
        ]);
    }

    public function destroy(BadPartEvidenceRequest $request, int $case): JsonResponse
    {
        $row = $this->accessibleCase($request, $case, write: true);
        $photo = $row->evidences()->where('tenant_id', $row->tenant_id)->lockForUpdate()->findOrFail($request->integer('evidence_id'));
        $actor = $request->user();
        abort_unless($photo->uploaded_by === $actor->id || $actor->hasRole('Admin')
            || Execution::can($actor, Execution::QUALITY) || Execution::can($actor, Execution::SUPERVISE), 403);
        $this->audit($request, $photo, 'bad_part_evidence_deleted');
        $photo->delete();
        DB::afterCommit(fn () => Storage::disk('local')->delete($photo->storage_path));

        return ExecutionJson::success(['id' => $photo->id]);
    }

    public function authorizeReplay(ExecutionRequest $request, array $saved): void
    {
        Execution::authorize($request->user(), Execution::OPERATE);
        $terminal = $request->attributes->get('stationTerminal');
        abort_unless($terminal && $terminal->active_user_id === $request->user()->id && filled($terminal->session_id)
            && $terminal->session_id === $request->header('X-Station-Session') && isset($saved['id']), 403);
        $row = $this->accessibleCase($request, (int) $request->route('case'));
        $row->evidences()->where('tenant_id', $row->tenant_id)->where('uploaded_by', $request->user()->id)
            ->findOrFail($saved['id']);
    }

    private function accessibleCase(Request $request, int $id, bool $write = false): ExecutionBadPartCase
    {
        $actor = $request->user();
        $case = BadPartController::visible($actor)->findOrFail($id);
        $order = Execution::order($case->work_order_id, $actor, lock: $write, shiftSupport: true);
        if ($write) {
            // ExecutionReceipt holds the transaction. Match the order-before-case lock order of the workflow.
            $case = ExecutionBadPartCase::where('tenant_id', $actor->tenant_id)->where('work_order_id', $order->id)
                ->lockForUpdate()->findOrFail($id);
            abort_if(in_array($case->status, [ExecutionBadPartCase::CLOSED, ExecutionBadPartCase::CANCELLED], true),
                409, '已关闭或作废的坏件单不能修改照片。');
        }
        if ($terminal = $request->attributes->get('stationTerminal')) {
            $station = $terminal->workstation;
            abort_unless((int) $order->line_id === (int) $station->line_id, 404);
            if ($case->card_id && $case->step_no) {
                $card = DB::table('execution_cards')->where('work_order_id', $order->id)
                    ->where('serial_unit_id', $case->serial_unit_id)->where('id', $case->card_id)->firstOrFail();
                $step = Execution::unitStep(Execution::plan($card->release_id), $case->step_no);
                $assignments = app(StationAssignments::class);
                $actual = $assignments->atCycle($card, $step, $case->cycle ?? Execution::stepCycle($card, $case->step_no));
                abort_if($actual !== null && $actual !== $station->id, 403);
                $assignments->qualify($order, $step, $station->id, $actor, shiftSupport: true);
            }
        }

        return $case;
    }

    private function metadata(ExecutionBadPartEvidence $photo): array
    {
        return $photo->only(['id', 'bad_part_case_id', 'original_name', 'mime_type', 'size_bytes', 'sha256', 'uploaded_by', 'uploaded_at'])
            + ['download_url' => route('mes-execution.bad-part-evidence', ['case' => $photo->bad_part_case_id, 'evidence' => $photo->id], false)];
    }

    private function audit(BadPartEvidenceRequest $request, ExecutionBadPartEvidence $photo, string $action): void
    {
        AuditLog::create([
            'tenant_id' => $photo->tenant_id, 'user_id' => $request->user()->id, 'action' => $action,
            'entity_type' => ExecutionBadPartEvidence::class, 'entity_id' => $photo->id,
            'after_state' => $photo->only(['bad_part_case_id', 'sha256', 'uploaded_by']),
        ]);
    }
}
