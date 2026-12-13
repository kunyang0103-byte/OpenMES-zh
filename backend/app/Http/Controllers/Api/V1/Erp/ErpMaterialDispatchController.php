<?php

namespace App\Http\Controllers\Api\V1\Erp;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Erp\ImportMaterialDispatchesRequest;
use App\Services\Erp\ErpMaterialDispatchService;
use Illuminate\Http\JsonResponse;

class ErpMaterialDispatchController extends Controller
{
    public function store(ImportMaterialDispatchesRequest $request, ErpMaterialDispatchService $service): JsonResponse
    {
        $report = $service->import($request->validated('dispatches'));

        return response()->json(['data' => $report], $report['errors'] === [] ? 200 : 207);
    }
}
