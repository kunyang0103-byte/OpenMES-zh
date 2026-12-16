<?php

namespace App\Http\Controllers\Api\Mes\Execution;

use App\Exports\LinesideSummaryExport;
use App\Http\Requests\Api\Mes\Execution\ExecutionJson;
use App\Http\Requests\Api\Mes\Execution\LinesideRequest;
use App\Models\LinesideWarehouse;
use App\Services\Execution\LinesideStocktakeService;
use App\Services\Execution\LinesideWarehouseService;
use Illuminate\Http\JsonResponse;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\Response;

class LinesideWarehouseController
{
    public function __construct(private LinesideWarehouseService $inventory, private LinesideStocktakeService $counts) {}

    private function warehouse(LinesideRequest $request): LinesideWarehouse
    {
        return $this->inventory->resolveTarget($request->user(), $request->validated());
    }

    public function warehouses(LinesideRequest $request): JsonResponse
    {
        return ExecutionJson::success([
            ...$this->inventory->directory($request->user()),
            'can_manage' => $request->canManage(), 'can_record' => $request->canRecord(),
        ]);
    }

    public function store(LinesideRequest $request): JsonResponse
    {
        return ExecutionJson::success($this->inventory->store($request->user(), $request->validated()), 201);
    }

    public function configure(LinesideRequest $request, int $warehouse): JsonResponse
    {
        return ExecutionJson::success($this->inventory->configure($request->user(), $warehouse, $request->validated()));
    }

    public function balances(LinesideRequest $request): JsonResponse
    {
        return ExecutionJson::page($this->inventory->balances($this->warehouse($request), $request->validated())
            ->paginate($request->validated('per_page', 50)));
    }

    public function highValue(LinesideRequest $request, int $balance): JsonResponse
    {
        return ExecutionJson::success($this->inventory->highValue($request->user(), $balance, $request->validated('is_high_value_override')));
    }

    public function summary(LinesideRequest $request): JsonResponse
    {
        return ExecutionJson::success($this->inventory->summary($this->warehouse($request), $request->validated(), $request->user()));
    }

    public function export(LinesideRequest $request): Response
    {
        $warehouse = $this->warehouse($request);
        $export = new LinesideSummaryExport($warehouse, $this->inventory->summary($warehouse, $request->validated(), $request->user()), $request->validated('project_ref'));
        $tag = $warehouse->line_id !== null ? (string) $warehouse->line_id : 'wh-'.$warehouse->id;
        $name = 'lineside-'.$tag.'-'.now()->format('Ymd-His');
        $headers = ['Cache-Control' => 'private, no-store'];
        if ($request->validated('format', 'xlsx') === 'csv') {
            return response()->streamDownload(function () use ($export) {
                $stream = fopen('php://output', 'wb');
                fwrite($stream, "\xEF\xBB\xBF");
                $sheet = $export->summarySheet();
                fputcsv($stream, $sheet->headings(), ',', '"', '');
                foreach ($sheet->array() as $row) {
                    fputcsv($stream, $row, ',', '"', '');
                }
                fclose($stream);
            }, $name.'.csv', [...$headers, 'Content-Type' => 'text/csv; charset=UTF-8']);
        }

        return Excel::download($export, $name.'.xlsx', null, $headers);
    }

    public function movements(LinesideRequest $request): JsonResponse
    {
        return ExecutionJson::page($this->inventory->movements($this->warehouse($request), $request->validated(), $request->user())
            ->paginate($request->validated('per_page', 50)));
    }

    public function manual(LinesideRequest $request): JsonResponse
    {
        return ExecutionJson::success($this->inventory->manual($request->user(), $request->validated()), 201);
    }

    public function stocktakes(LinesideRequest $request): JsonResponse
    {
        $warehouse = $this->warehouse($request);
        $query = $this->counts->visible($request->user())->where('lineside_warehouse_id', $warehouse->id)
            ->when($request->validated('status'), fn ($q, $status) => $q->where('status', $status));

        return ExecutionJson::page($query->latest('id')->paginate($request->validated('per_page', 50)));
    }

    public function create(LinesideRequest $request): JsonResponse
    {
        return ExecutionJson::success($this->counts->create($request->user(), $request->validated()), 201);
    }

    public function show(LinesideRequest $request, int $stocktake): JsonResponse
    {
        return ExecutionJson::success($this->counts->detail($request->user(), $stocktake));
    }

    public function counts(LinesideRequest $request, int $stocktake): JsonResponse
    {
        return ExecutionJson::success($this->counts->counts($request->user(), $stocktake, $request->validated('lines'), $request->validated('count_version')));
    }

    public function confirm(LinesideRequest $request, int $stocktake): JsonResponse
    {
        return ExecutionJson::success($this->counts->confirm($request->user(), $stocktake, $request->validated('count_version')));
    }

    public function cancel(LinesideRequest $request, int $stocktake): JsonResponse
    {
        return ExecutionJson::success($this->counts->cancel($request->user(), $stocktake, $request->validated('reason')));
    }
}
