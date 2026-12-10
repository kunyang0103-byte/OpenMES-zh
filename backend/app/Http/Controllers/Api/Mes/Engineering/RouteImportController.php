<?php

namespace App\Http\Controllers\Api\Mes\Engineering;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Mes\Engineering\EngineeringEndpoint as Api;
use App\Services\Execution\Import\InspectionExcelParser;
use App\Services\Execution\Import\PickingListExcelParser;
use App\Services\Execution\Import\StaffingExcelParser;
use App\Services\Execution\Import\XlsxWorkbookReader;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class RouteImportController extends Controller
{
    public function inspection(Request $request, InspectionExcelParser $parser): JsonResponse
    {
        return $this->preview($request, $parser->parse(...));
    }

    public function picking(Request $request, PickingListExcelParser $parser): JsonResponse
    {
        return $this->preview($request, $parser->parse(...));
    }

    public function staffing(Request $request, StaffingExcelParser $parser): JsonResponse
    {
        return $this->preview($request, $parser->parse(...));
    }

    private function preview(Request $request, Closure $parse): JsonResponse
    {
        $data = $request->validate([
            'file' => 'required|file|extensions:xlsx|max:'.(XlsxWorkbookReader::MAX_UPLOAD_BYTES / 1024),
        ]);
        $sheet = validator($request->query(), ['sheet' => 'nullable|string|max:100'])->validate()['sheet'] ?? null;

        try {
            return Api::ok($parse($data['file']->getPathname(), $sheet));
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['file' => $exception->getMessage()]);
        }
    }
}
