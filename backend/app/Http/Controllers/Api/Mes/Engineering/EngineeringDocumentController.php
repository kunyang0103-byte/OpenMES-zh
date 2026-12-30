<?php

namespace App\Http\Controllers\Api\Mes\Engineering;

use App\Enums\EngineeringDocumentLifecycle;
use App\Enums\EngineeringPackageType;
use App\Http\Controllers\Controller;
use App\Http\Middleware\RedirectMesBrowserEntry;
use App\Http\Requests\Api\Mes\Engineering\EngineeringDocumentRequest;
use App\Http\Requests\Api\Mes\Engineering\EngineeringEndpoint;
use App\Models\EngineeringDocument;
use App\Models\WorkOrder;
use App\Services\Engineering\EngineeringDocumentAccess;
use App\Services\Engineering\EngineeringDocumentService;
use App\Services\Execution\Execution;
use finfo;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class EngineeringDocumentController extends Controller
{
    private const HEADERS = ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff'];

    public function __construct(
        private EngineeringDocumentAccess $access,
        private EngineeringDocumentService $service,
    ) {}

    public function index(EngineeringDocumentRequest $request): JsonResponse
    {
        $this->authorizeLibrary($request);

        $type = $request->validated('entity_type');
        $id = $request->integer('entity_id');
        $this->access->assertOwnedEntity($type, $id, $request->user()->tenant_id);

        return EngineeringEndpoint::ok(EngineeringDocument::forEntity($type, $id)->latest('id')->get());
    }

    public function store(EngineeringDocumentRequest $request): JsonResponse
    {
        $actor = $request->user();
        $this->access->assertOwnedEntity($request->validated('entity_type'), $request->integer('entity_id'), $actor->tenant_id);
        try {
            $doc = $this->service->store($request->validated(), $request->file('file'), $actor);
        } catch (UniqueConstraintViolationException) {
            // Two simultaneous uploads can pass the service's preflight check.
            throw ValidationException::withMessages(['file' => '该版本已存在相同类型的工程文档。']);
        }

        return EngineeringEndpoint::ok($doc, 201);
    }

    public function release(EngineeringDocumentRequest $request, int $document): JsonResponse
    {
        return DB::transaction(function () use ($request, $document) {
            $doc = $this->locked($request, $document);
            if ($doc->lifecycle_status !== EngineeringDocumentLifecycle::Draft) {
                throw ValidationException::withMessages(['lifecycle_status' => '只能发布草稿。']);
            }

            return EngineeringEndpoint::ok($this->service->release($doc, $request->user()));
        });
    }

    public function obsolete(EngineeringDocumentRequest $request, int $document): JsonResponse
    {
        return DB::transaction(function () use ($request, $document) {
            $doc = $this->locked($request, $document);
            if (! $doc->isReleased()) {
                throw ValidationException::withMessages(['lifecycle_status' => '只能作废已发布的工程文档。']);
            }

            return EngineeringEndpoint::ok($this->service->obsolete($doc));
        });
    }

    public function destroy(EngineeringDocumentRequest $request, int $document): JsonResponse
    {
        return DB::transaction(function () use ($request, $document) {
            $doc = $this->locked($request, $document);
            if ($doc->isReleased() || $doc->released_at !== null) {
                throw ValidationException::withMessages(['lifecycle_status' => '曾发布的工程文档须保留追溯记录，不能删除。']);
            }
            $doc->delete();

            return EngineeringEndpoint::ok(['id' => $document]);
        });
    }

    private function locked(EngineeringDocumentRequest $request, int $document): EngineeringDocument
    {
        return $this->access->ownedDocumentsQuery($request->user()->tenant_id)->lockForUpdate()->findOrFail($document);
    }

    public function download(EngineeringDocumentRequest $request, int $document): StreamedResponse
    {
        $this->authorizeLibrary($request);

        return $this->file($this->access->findOwnedDocument($document, $request->user()->tenant_id));
    }

    public function viewerUrl(EngineeringDocumentRequest $request, int $document): JsonResponse
    {
        $this->authorizeLibrary($request);

        return $this->viewer($this->access->findOwnedDocument($document, $request->user()->tenant_id));
    }

    public function orderDocuments(EngineeringDocumentRequest $request, int $workOrder): JsonResponse
    {
        $order = Execution::order($workOrder, $request->user(), lock: false);

        return EngineeringEndpoint::ok($this->access->frozenOrderDocuments($order));
    }

    public function orderViewerUrl(EngineeringDocumentRequest $request, int $workOrder, int $document): JsonResponse
    {
        $order = Execution::order($workOrder, $request->user(), lock: false);

        return $this->viewer($this->access->findFrozenOrderDocument($order, $document));
    }

    public function orderDownload(EngineeringDocumentRequest $request, int $workOrder, int $document): StreamedResponse
    {
        $order = Execution::order($workOrder, $request->user(), lock: false);

        return $this->file($this->access->findFrozenOrderDocument($order, $document));
    }

    private function stationOrder(EngineeringDocumentRequest $request, int $workOrder): WorkOrder
    {
        $station = $request->attributes->get('stationTerminal')->workstation;
        $actor = $request->attributes->get('stationBadgeUser');
        $order = Execution::order($workOrder, $actor, lock: false, shiftSupport: true);
        abort_unless($station && $station->tenant_id === $order->tenant_id && $station->line_id === $order->line_id, 404);

        return $order;
    }

    public function terminalOrderDocuments(EngineeringDocumentRequest $request, int $workOrder): JsonResponse
    {
        return EngineeringEndpoint::ok($this->access->frozenOrderDocuments($this->stationOrder($request, $workOrder)));
    }

    public function terminalViewerUrl(EngineeringDocumentRequest $request, int $workOrder, int $document): JsonResponse
    {
        $order = $this->stationOrder($request, $workOrder);

        return $this->viewer($this->access->findFrozenOrderDocument($order, $document));
    }

    public function terminalDownload(EngineeringDocumentRequest $request, int $workOrder, int $document): StreamedResponse
    {
        $order = $this->stationOrder($request, $workOrder);

        return $this->file($this->access->findFrozenOrderDocument($order, $document));
    }

    private function viewer(EngineeringDocument $doc): JsonResponse
    {
        if (! $doc->package_type->isInteractive() || ! preg_match('/\.html?\z/i', (string) $doc->entry_point)) {
            throw ValidationException::withMessages(['document' => '该文档没有可用的交互式预览入口。']);
        }

        $url = URL::temporarySignedRoute('engineering.viewer', now()->addSeconds((int) config('engineering.viewer_url_ttl')), [
            'engineeringDocument' => $doc->id, 'path' => $doc->entry_point,
        ]);

        return EngineeringEndpoint::ok([
            'url' => RedirectMesBrowserEntry::browserUrl(request(), $url), 'entry_point' => $doc->entry_point,
        ])->withHeaders(self::HEADERS);
    }

    private function file(EngineeringDocument $doc): StreamedResponse
    {
        $disk = Storage::disk($doc->disk());
        $path = $doc->storage_path;
        abort_unless($disk->exists($path), 404);

        // Flysystem can fall back to the extension for plain text or unknown bytes.
        $mime = null;
        if ($doc->package_type->isInlineViewable()) {
            $stream = $disk->readStream($path);
            abort_unless(is_resource($stream), 404);
            try {
                $bytes = fread($stream, 8192);
                $mime = $bytes === false ? null : (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
            } finally {
                fclose($stream);
            }
        }
        $inline = match ($doc->package_type) {
            EngineeringPackageType::Pdf => $mime === 'application/pdf',
            EngineeringPackageType::Image => in_array($mime, ['image/png', 'image/jpeg', 'image/gif', 'image/webp'], true),
            default => false,
        };

        return $disk->response($path, $doc->original_filename, [
            ...self::HEADERS,
            'Content-Type' => $inline ? $mime : 'application/octet-stream',
        ], $inline ? 'inline' : 'attachment');
    }

    private function authorizeLibrary(EngineeringDocumentRequest $request): void
    {
        $actor = $request->user();
        abort_if($actor->hasAnyRole(['Operator', 'Tester']) && ! EngineeringDocumentRequest::permitted($actor, false), 403);
    }
}
