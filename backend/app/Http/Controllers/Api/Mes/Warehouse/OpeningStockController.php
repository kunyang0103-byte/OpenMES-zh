<?php

namespace App\Http\Controllers\Api\Mes\Warehouse;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Mes\Warehouse\OpeningStockRequest;
use App\Http\Requests\Api\Mes\Warehouse\WarehouseRequestMiddleware as Json;
use App\Models\Material;
use App\Models\OpeningStockCount;
use App\Models\ReceivingLocation;
use App\Services\Warehouse\OpeningStockService;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Validation\ValidationException;
use JsonException;

class OpeningStockController extends Controller
{
    public function __construct(private OpeningStockService $stock) {}

    public function index(OpeningStockRequest $request): JsonResponse
    {
        $actor = $request->user();
        $page = $this->stock->counts($actor)
            ->when($request->validated('state'), fn ($q, $state) => $q->where('quality_state', $state))
            ->when($request->validated('reference'), fn ($q, $reference) => $q->where('source_reference', $reference))
            ->when($request->validated('q'), fn ($q, $term) => $q->where(fn ($w) => $w
                ->whereLike('source_reference', '%'.$term.'%')->orWhereLike('source_row', '%'.$term.'%')))
            ->with('recordedBy:id,name', 'reviewedBy:id,name', 'stockDocument:id,document_no')->latest('id')
            ->paginate($request->perPage(), page: $request->pageNumber());
        $bins = ReceivingLocation::where('tenant_id', $actor->tenant_id)->where('is_active', true)
            ->whereHas('warehouse', fn ($q) => $q->where('tenant_id', $actor->tenant_id)->active()->forMaterials())
            ->orderBy('code')->orderBy('id')->get(['id', 'code', 'name', 'warehouse_id', 'is_quarantine']);
        $materials = Material::where('tenant_id', $actor->tenant_id)->where('is_active', true)
            ->orderBy('code')->orderBy('id')->get(['id', 'code', 'name', 'unit_of_measure', 'tracking_type']);

        return Json::success(['counts' => $page->getCollection()->map($this->present(...)), 'bins' => $bins, 'materials' => $materials],
            meta: ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()]);
    }

    public function preview(OpeningStockRequest $request): JsonResponse
    {
        $actor = $request->user();
        $preview = $this->stock->preview($request->validated(), $actor);
        $expires = now()->addMinutes(30);
        $token = Crypt::encryptString(json_encode([
            'purpose' => 'mes_opening_stock', 'actor' => $actor->id, 'tenant' => $actor->tenant_id,
            'expires' => $expires->timestamp, 'preview' => $preview,
        ], JSON_THROW_ON_ERROR));

        return Json::success([
            'token' => $token, 'expires_at' => $expires->toIso8601String(), 'normalized' => $preview['data'],
            'material' => $preview['material'], 'location' => $preview['location'], 'warehouse' => $preview['warehouse'],
        ]);
    }

    public function confirm(OpeningStockRequest $request): JsonResponse
    {
        $actor = $request->user();
        try {
            $ticket = json_decode(Crypt::decryptString($request->validated('token')), true, flags: JSON_THROW_ON_ERROR);
        } catch (DecryptException|JsonException) {
            $ticket = [];
        }
        if (($ticket['purpose'] ?? null) !== 'mes_opening_stock' || ($ticket['actor'] ?? null) !== $actor->id
            || $ticket['tenant'] !== $actor->tenant_id || $ticket['expires'] <= now()->timestamp) {
            return Json::error(409, 'STALE_PREVIEW', 'The opening stock preview has expired or is invalid.');
        }

        try {
            $count = $this->stock->confirm($ticket['preview'], $actor);
        } catch (ValidationException $error) {
            if (isset($error->errors()['preview'])) {
                return Json::error(409, 'STALE_PREVIEW', 'The material or bin changed. Preview the count again.');
            }
            throw $error;
        }

        return Json::success($this->present($count), $count->wasRecentlyCreated ? 201 : 200);
    }

    private function present(OpeningStockCount $count): array
    {
        $count->loadMissing('recordedBy:id,name', 'reviewedBy:id,name', 'stockDocument:id,document_no');

        return [
            ...$count->only('id', 'source_reference', 'source_row', 'quality_state', 'initial_count', 'review_count',
                'initial_unit', 'review_unit', 'material_lot_id', 'stock_document_id', 'created_at', 'reviewed_at'),
            'lot_id' => $count->material_lot_id,
            'document_no' => $count->stockDocument?->document_no,
            'recorded_by' => $count->recordedBy, 'reviewed_by' => $count->reviewedBy,
        ];
    }
}
