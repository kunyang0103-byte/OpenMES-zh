<?php

namespace App\Http\Controllers\Api\V1\Agent;

use App\Http\Controllers\Api\Mes\Execution\LinesideWarehouseController;
use App\Http\Controllers\Api\Mes\Execution\QualityAnalyticsController;
use App\Http\Requests\Api\V1\Agent\LinesideQueryRequest;
use App\Http\Requests\Api\V1\Agent\QualityOverviewRequest;
use Illuminate\Http\JsonResponse;

class AgentController
{
    public function balances(LinesideQueryRequest $request, LinesideWarehouseController $warehouse): JsonResponse
    {
        return $warehouse->balances($request);
    }

    public function summary(LinesideQueryRequest $request, LinesideWarehouseController $warehouse): JsonResponse
    {
        return $warehouse->summary($request);
    }

    public function overview(QualityOverviewRequest $request, QualityAnalyticsController $analytics): JsonResponse
    {
        return $analytics->overview($request);
    }
}
