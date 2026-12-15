<?php

namespace App\Http\Controllers\Api\Mes\Warehouse;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Mes\Warehouse\MaterialSerialSupplementRequest;
use App\Http\Requests\Api\Mes\Warehouse\WarehouseRequestMiddleware as Json;
use App\Models\MaterialLot;
use App\Services\Execution\LotSerialRegistry;
use App\Services\Execution\MaterialSerialLabelService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

class MaterialSerialSupplementController extends Controller
{
    public function __construct(private LotSerialRegistry $registry) {}

    private function lot(MaterialSerialSupplementRequest $request, int $lot): MaterialLot
    {
        return MaterialLot::where('tenant_id', $request->user()->tenant_id)->with('material')->findOrFail($lot);
    }

    public function index(MaterialSerialSupplementRequest $request, int $lot): JsonResponse
    {
        return Json::success($this->registry->listForLot($this->lot($request, $lot)));
    }

    public function store(MaterialSerialSupplementRequest $request, int $lot): JsonResponse
    {
        $batch = $this->lot($request, $lot);
        $data = $request->validated();
        $created = $this->registry->supplementLotSerials(
            $batch, $data['serials'] ?? [], $data['auto_generate_count'] ?? null, $request->user(),
            $data['external_source'] ?? null, $data['delivery_note_no'] ?? null,
        );

        return Json::success([
            ...$this->registry->listForLot($batch->refresh()),
            'created_serials' => $created->pluck('serial_no')->all(),
        ]);
    }

    public function labels(MaterialSerialSupplementRequest $request, int $lot, MaterialSerialLabelService $labels): Response
    {
        $batch = $this->lot($request, $lot);
        $units = $this->registry->serialsForLabels($batch, $request->validated('serials'));

        return response($labels->renderPdf($units, $batch), 200, [
            'Content-Type' => 'application/pdf',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition' => 'inline; filename="'.$labels->filename($batch).'"',
        ]);
    }
}
