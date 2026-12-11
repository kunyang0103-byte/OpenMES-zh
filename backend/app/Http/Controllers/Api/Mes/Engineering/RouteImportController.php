<?php

namespace App\Http\Controllers\Api\Mes\Engineering;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Mes\Engineering\EngineeringEndpoint as Api;
use App\Http\Requests\Api\Mes\Engineering\RouteImportRequest;
use App\Services\Execution\Import\InspectionExcelParser;
use App\Services\Execution\Import\PickingListExcelParser;
use App\Services\Execution\Import\StaffingExcelParser;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class RouteImportController extends Controller
{
    public function inspection(RouteImportRequest $request, InspectionExcelParser $parser): JsonResponse
    {
        return $this->preview($request, $parser->parse(...));
    }

    public function picking(RouteImportRequest $request, PickingListExcelParser $parser): JsonResponse
    {
        return $this->preview($request, $parser->parse(...));
    }

    public function staffing(RouteImportRequest $request, StaffingExcelParser $parser): JsonResponse
    {
        return $this->preview($request, $parser->parse(...));
    }

    private function preview(RouteImportRequest $request, Closure $parse): JsonResponse
    {
        $data = $request->validated();

        try {
            return Api::ok($parse($data['file']->getPathname(), $data['sheet'] ?? null));
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['file' => $exception->getMessage()]);
        }
    }
}
