<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Attachment;
use App\Models\Batch;
use App\Models\Issue;
use App\Models\MaintenanceEvent;
use App\Models\WorkOrder;
use App\Services\Media\ExifOrientation;
use App\Services\Media\ImageSanitizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class AttachmentController extends Controller
{
    private const MIME_BY_EXTENSION = [
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png' => 'image/png',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
        'pdf' => 'application/pdf',
        'doc' => 'application/msword',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'xls' => 'application/vnd.ms-excel',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'csv' => 'text/csv',
        'txt' => 'text/plain',
        'zip' => 'application/zip',
    ];

    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Attachment::class);

        $request->validate([
            'entity_type' => ['required', 'string', Rule::in(['work_order', 'issue', 'batch', 'maintenance_event'])],
            'entity_id' => ['required', 'integer'],
        ]);

        $this->authorizeParentEntity(
            $request->string('entity_type')->toString(),
            $request->integer('entity_id'),
            checkViewAccess: true,
        );

        $attachments = Attachment::where('entity_type', $request->entity_type)
            ->where('entity_id', $request->entity_id)
            ->with('uploadedBy')
            ->orderByDesc('created_at')
            ->get();

        return response()->json(['data' => $attachments]);
    }

    public function show(Attachment $attachment): JsonResponse
    {
        $this->authorize('view', $attachment);
        $attachment->load('uploadedBy');

        return response()->json(['data' => $attachment]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorize('create', Attachment::class);

        $request->validate([
            'entity_type' => ['required', 'string', Rule::in(['work_order', 'issue', 'batch', 'maintenance_event'])],
            'entity_id' => ['required', 'integer'],
            'file' => ['required', 'file', 'max:20480', 'mimes:jpg,jpeg,png,gif,webp,pdf,doc,docx,xls,xlsx,csv,txt,zip'], // 20 MB
        ]);

        $this->authorizeParentEntity(
            $request->string('entity_type')->toString(),
            $request->integer('entity_id'),
            checkViewAccess: false,
        );

        $file = $request->file('file');
        $ext = strtolower((string) ($file->getClientOriginalExtension() ?: $file->guessExtension() ?: ''));
        $mimeType = self::MIME_BY_EXTENSION[$ext] ?? 'application/octet-stream';
        $safeOriginalName = Str::limit(
            basename(str_replace('\\', '/', (string) $file->getClientOriginalName())),
            255,
            ''
        ) ?: ('attachment'.($ext !== '' ? '.'.$ext : ''));

        $path = null;
        $fileSize = $file->getSize();
        $realPath = $file->getRealPath();
        if (in_array($ext, ['jpg', 'jpeg', 'webp'], true) && is_string($realPath) && ExifOrientation::readFromFile($realPath) !== ExifOrientation::NORMAL) {
            try {
                $clean = app(ImageSanitizer::class)->sanitize($realPath);
                $candidate = 'attachments/'.Str::random(40).'.'.$clean['extension'];
                if (Storage::put($candidate, $clean['bytes'])) {
                    $path = $candidate;
                    $mimeType = $clean['mime'];
                    $fileSize = strlen($clean['bytes']);
                }
            } catch (Throwable) {
                // Fall back to storing the original upload bytes if sanitization fails.
            }
        }
        if ($path === null) {
            $path = $file->store('attachments');
        }

        $attachment = Attachment::create([
            'tenant_id' => $request->user()->tenant_id,
            'entity_type' => $request->input('entity_type'),
            'entity_id' => $request->input('entity_id'),
            'original_name' => $safeOriginalName,
            'storage_path' => $path,
            'mime_type' => $mimeType,
            'file_size' => $fileSize,
            'uploaded_by_id' => $request->user()->id,
        ]);

        return response()->json([
            'message' => 'File uploaded',
            'data' => $attachment->load('uploadedBy'),
        ], 201);
    }

    public function destroy(Attachment $attachment): JsonResponse
    {
        $this->authorize('delete', $attachment);
        Storage::delete($attachment->storage_path);
        $attachment->delete();

        return response()->json(['message' => 'Attachment deleted']);
    }

    public function download(Attachment $attachment): StreamedResponse|JsonResponse
    {
        $this->authorize('view', $attachment);

        if (! Storage::exists($attachment->storage_path)) {
            return response()->json(['message' => 'File no longer exists on storage.'], 404);
        }

        $ext = strtolower(pathinfo((string) $attachment->storage_path, PATHINFO_EXTENSION));
        $contentType = self::MIME_BY_EXTENSION[$ext] ?? 'application/octet-stream';

        return Storage::download(
            $attachment->storage_path,
            $attachment->original_name,
            [
                'Content-Type' => $contentType,
                'X-Content-Type-Options' => 'nosniff',
            ],
        );
    }

    /**
     * Ensure the parent entity exists in the caller's tenant and, when listing,
     * verify the caller is allowed to view that entity.
     */
    private function authorizeParentEntity(string $entityType, int $entityId, bool $checkViewAccess): void
    {
        if ($entityType === 'work_order') {
            $workOrder = WorkOrder::findOrFail($entityId);
            if ($checkViewAccess) {
                $this->authorize('view', $workOrder);
            }

            return;
        }

        if ($entityType === 'batch') {
            $batch = Batch::with('workOrder')->findOrFail($entityId);
            abort_if($batch->workOrder === null, 404);
            if ($checkViewAccess) {
                $this->authorize('view', $batch->workOrder);
            }

            return;
        }

        if ($entityType === 'issue') {
            $issue = Issue::with(['workOrder', 'material', 'productionDowntime', 'issueType'])->findOrFail($entityId);
            if ($issue->work_order_id !== null) {
                abort_if($issue->workOrder === null, 404);
                if ($checkViewAccess) {
                    $this->authorize('view', $issue->workOrder);
                }

                return;
            }
            abort_if($issue->material_id !== null && $issue->material === null, 404);
            abort_if($issue->production_downtime_id !== null && $issue->productionDowntime === null, 404);
            abort_if($issue->issue_type_id !== null && $issue->issueType === null, 404);

            return;
        }

        if ($entityType === 'maintenance_event') {
            $event = MaintenanceEvent::with(['line', 'tool', 'assignedTo'])->findOrFail($entityId);
            $belongsToTenant = ($event->line_id !== null && $event->line !== null)
                || ($event->tool_id !== null && $event->tool !== null)
                || ($event->assigned_to_id !== null && $event->assignedTo !== null)
                || ($event->line_id === null && $event->tool_id === null && $event->assigned_to_id === null);
            abort_unless($belongsToTenant, 404);
            if ($checkViewAccess) {
                $this->authorize('view', $event);
            }
        }
    }
}
