<?php

namespace App\Http\Controllers\Web\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreTemplateStepMediaRequest;
use App\Models\ProcessTemplate;
use App\Models\ProductType;
use App\Models\TemplateStepMedia;
use App\Services\Media\ImageSanitizer;
use App\Services\Production\OperatorWorkstationSelection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Rich work-instruction media (image / PDF / video) for process template steps.
 *
 * Security model mirrors ProcessTemplatePhotoController:
 *  - Upload/delete are admin-only + throttled; images are re-encoded by
 *    ImageSanitizer (polyglots/EXIF stripped). PDFs/videos are stored as-is
 *    after strict type validation and always served with X-Content-Type-Options:
 *    nosniff and an inline Content-Type, so the browser can't sniff them into
 *    something executable.
 *  - Files live on the PRIVATE disk under a server-generated random name;
 *    viewing goes through the authenticated streaming endpoint (Range-enabled
 *    so videos seek), never a public URL.
 *  - Every route is scoped to its template/product-type (mismatch = 404, IDOR).
 */
class TemplateStepMediaController extends Controller
{
    /**
     * Fixed extension -> inert MIME allowlist per media_type, mirroring
     * EngineeringDocumentController::safeServeType(). Never trust client MIME.
     *
     * @var array<string, array<string, string>>
     */
    private const ALLOWED_MIME_BY_TYPE = [
        TemplateStepMedia::TYPE_IMAGE => [
            'png' => 'image/png',
            'jpg' => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'webp' => 'image/webp',
            'gif' => 'image/gif',
        ],
        TemplateStepMedia::TYPE_PDF => [
            'pdf' => 'application/pdf',
        ],
        TemplateStepMedia::TYPE_VIDEO => [
            'mp4' => 'video/mp4',
            'webm' => 'video/webm',
        ],
    ];

    public function store(
        StoreTemplateStepMediaRequest $request,
        ProductType $productType,
        ProcessTemplate $processTemplate,
        ImageSanitizer $sanitizer,
    ) {
        $this->ensureBelongs($productType, $processTemplate);

        $stepId = $request->validated('template_step_id');
        if ($stepId) {
            abort_unless($processTemplate->steps()->whereKey($stepId)->exists(), 404);
        }

        $type = $request->validated('media_type');
        $file = $request->file('file');

        if ($type === TemplateStepMedia::TYPE_IMAGE) {
            try {
                $clean = $sanitizer->sanitize($file->getRealPath());
            } catch (InvalidArgumentException $e) {
                return back()->withErrors(['file' => $e->getMessage()]);
            }
            $ext = strtolower($clean['extension']);
            $mime = self::ALLOWED_MIME_BY_TYPE[TemplateStepMedia::TYPE_IMAGE][$ext] ?? $clean['mime'];
            $path = $this->path($processTemplate, $ext);
            Storage::put($path, $clean['bytes']);
            $size = strlen($clean['bytes']);
        } else {
            // PDF / video: derive Content-Type strictly from allowlisted extension,
            // never from the client-supplied Content-Type header.
            $allowed = self::ALLOWED_MIME_BY_TYPE[$type] ?? [];
            $ext = strtolower((string) ($file->getClientOriginalExtension() ?: $file->guessExtension() ?: ''));
            if (! isset($allowed[$ext])) {
                return back()->withErrors(['file' => __('Unsupported file type for the selected media category.')]);
            }

            $path = $this->path($processTemplate, $ext);
            Storage::putFileAs(dirname($path), $file, basename($path));
            $mime = $allowed[$ext];
            $size = $file->getSize();
        }

        $safeName = Str::limit(
            basename(str_replace('\\', '/', (string) $file->getClientOriginalName())),
            255,
            ''
        ) ?: basename($path);

        $processTemplate->stepMedia()->create([
            'template_step_id' => $stepId,
            'media_type' => $type,
            'title' => $request->validated('title'),
            'storage_path' => $path,
            'original_name' => $safeName,
            'mime_type' => $mime,
            'file_size' => $size,
            'sort_order' => ($processTemplate->stepMedia()->max('sort_order') ?? 0) + 1,
            'uploaded_by_id' => $request->user()->id,
        ]);

        return back()->with('success', 'Media uploaded.');
    }

    public function destroy(
        ProductType $productType,
        ProcessTemplate $processTemplate,
        TemplateStepMedia $media,
    ) {
        $this->ensureBelongs($productType, $processTemplate, $media);

        $media->delete(); // model event removes the file from disk

        return back()->with('success', 'Media deleted.');
    }

    /**
     * Stream media to any authenticated user (operators need work instructions).
     * Uses a BinaryFileResponse so HTTP Range requests work - videos seek and
     * large PDFs load progressively.
     */
    public function show(
        ProcessTemplate $processTemplate,
        TemplateStepMedia $media,
    ) {
        abort_if(auth()->user()->isWorkstationAccount(), 403);
        abort_unless(OperatorWorkstationSelection::mayViewTemplate(auth()->user(), $processTemplate), 404);
        abort_unless($media->process_template_id === $processTemplate->id, 404);
        abort_unless(Storage::exists($media->storage_path), 404);

        [$contentType, $inline] = $this->safeServeType($media);

        return response()->file(Storage::path($media->storage_path), [
            'Content-Type' => $contentType,
            'Content-Disposition' => $inline ? 'inline' : 'attachment',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /**
     * Resolve served Content-Type and inline disposition from stored extension
     * and media_type, mirroring EngineeringDocumentController::safeServeType().
     *
     * @return array{0: string, 1: bool}
     */
    private function safeServeType(TemplateStepMedia $media): array
    {
        $ext = strtolower(pathinfo((string) $media->storage_path, PATHINFO_EXTENSION));
        $allowed = self::ALLOWED_MIME_BY_TYPE[$media->media_type] ?? [];

        if ($ext !== '' && isset($allowed[$ext])) {
            return [$allowed[$ext], true];
        }

        return ['application/octet-stream', false];
    }

    /** Server-generated private path; never the client filename. */
    private function path(ProcessTemplate $processTemplate, string $extension): string
    {
        return 'template-step-media/'.$processTemplate->id.'/'.Str::random(40).'.'.$extension;
    }

    private function ensureBelongs(
        ProductType $productType,
        ProcessTemplate $processTemplate,
        ?TemplateStepMedia $media = null,
    ): void {
        abort_if(auth()->user()->isWorkstationAccount(), 403);
        abort_unless($processTemplate->tenant_id === auth()->user()->tenant_id && $productType->tenant_id === auth()->user()->tenant_id, 404);
        abort_unless($processTemplate->product_type_id === $productType->id, 404);

        if ($media) {
            abort_unless($media->process_template_id === $processTemplate->id, 404);
        }
    }
}
