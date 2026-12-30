<?php

namespace App\Http\Controllers\Web\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\IndexOeeRecordsRequest;
use App\Models\Line;
use App\Models\OeeRecord;
use App\Models\ProductionDowntime;
use App\Services\Packaging\SerialUnitPdfFontMetrics;
use App\Services\Production\DowntimeService;
use App\Services\Production\OeeCalculationService;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class OeeController extends Controller
{
    private const MAX_ROWS = 5000;

    private const PDF_ROWS = 200;

    private const PDF_LINES = 20;

    public function __construct(
        protected DowntimeService $downtimeService,
        protected OeeCalculationService $oeeService,
    ) {}

    public function index(IndexOeeRecordsRequest $request)
    {
        $lines = Line::where('is_active', true)->orderBy('name')->get(['id', 'name', 'code']);
        $lineId = $request->query('line_id');
        [$dateFrom, $dateTo] = $this->dateRange($request);
        $granularity = in_array($request->query('granularity'), ['day', 'week', 'month'], true)
            ? $request->query('granularity')
            : 'day';

        $this->ensureOeeCalculated();

        $query = OeeRecord::with(['line:id,name', 'shift:id,name'])
            ->whereBetween('record_date', [$dateFrom, $dateTo])
            ->orderByDesc('record_date');

        if ($lineId) {
            $query->where('line_id', $lineId);
        }

        $records = $query->limit(self::MAX_ROWS + 1)->get();
        abort_if($records->count() > self::MAX_ROWS, 422, '记录超过 5000 条，请缩小日期范围或选择单条产线。');

        $summary = $records->groupBy('line_id')->map(function ($lineRecords) {
            return [
                'avg_oee' => $lineRecords->whereNotNull('oee_pct')->avg('oee_pct'),
                'avg_availability' => $lineRecords->whereNotNull('availability_pct')->avg('availability_pct'),
                'avg_performance' => $lineRecords->whereNotNull('performance_pct')->avg('performance_pct'),
                'avg_quality' => $lineRecords->whereNotNull('quality_pct')->avg('quality_pct'),
                'total_produced' => $lineRecords->sum('total_produced'),
                'total_scrap' => $lineRecords->sum('scrap_qty'),
                'total_downtime' => $lineRecords->sum('downtime_minutes'),
                'days' => $lineRecords->count(),
            ];
        });

        $bucketKey = function ($record) use ($granularity): string {
            $date = Carbon::parse($record->record_date);

            return match ($granularity) {
                'week' => $date->isoFormat('GGGG-[W]WW'),
                'month' => $date->format('Y-m'),
                default => $date->toDateString(),
            };
        };

        // Combined trend (average across all lines per bucket).
        $trend = $records->groupBy($bucketKey)->map(function ($bucket, $key) {
            return [
                'date' => $key,
                'oee' => round($bucket->whereNotNull('oee_pct')->avg('oee_pct') ?? 0, 1),
                'availability' => round($bucket->whereNotNull('availability_pct')->avg('availability_pct') ?? 0, 1),
                'performance' => round($bucket->whereNotNull('performance_pct')->avg('performance_pct') ?? 0, 1),
                'quality' => round($bucket->whereNotNull('quality_pct')->avg('quality_pct') ?? 0, 1),
            ];
        })->sortKeys()->values();

        // Per-line trend (multi-series). Only meaningful when no specific line is filtered.
        $buckets = $records->pluck($bucketKey)->unique()->sort()->values();
        abort_if(! $lineId && $lines->count() * $buckets->count() > 50000, 422, '趋势图数据过多，请缩小日期范围或选择单条产线。');
        $byLine = $records->groupBy('line_id');
        $trendByLine = $lines
            ->filter(fn ($l) => ! $lineId || $l->id == $lineId)
            ->map(function (Line $line) use ($byLine, $bucketKey, $buckets) {
                $byBucket = $byLine->get($line->id, collect())->groupBy($bucketKey);

                return [
                    'line_id' => $line->id,
                    'line_name' => $line->name,
                    'points' => $buckets->map(fn ($b) => [
                        'date' => $b,
                        'oee' => round($byBucket->get($b, collect())->whereNotNull('oee_pct')->avg('oee_pct') ?? 0, 1),
                    ])->values(),
                ];
            })
            ->values();

        return Inertia::render('admin/oee/Index', [
            'lines' => $lines,
            'lineId' => $lineId,
            'dateFrom' => $dateFrom,
            'dateTo' => $dateTo,
            'records' => $records->map(fn ($r) => array_merge($r->toArray(), [
                'record_date' => $r->record_date->toDateString(),
                'line' => $r->line ? ['id' => $r->line->id, 'name' => $r->line->name] : null,
                'shift' => $r->shift ? ['id' => $r->shift->id, 'name' => $r->shift->name] : null,
            ]))->values(),
            'summary' => $summary,
            'trend' => $trend,
            'trendByLine' => $trendByLine,
            'granularity' => $granularity,
        ]);
    }

    public function show(Line $line, IndexOeeRecordsRequest $request)
    {
        [$dateFrom, $dateTo] = $this->dateRange($request);

        $this->ensureOeeCalculated();

        $records = OeeRecord::where('line_id', $line->id)
            ->whereBetween('record_date', [$dateFrom, $dateTo])
            ->with('shift:id,name')
            ->orderByDesc('record_date')
            ->limit(self::MAX_ROWS + 1)->get();
        abort_if($records->count() > self::MAX_ROWS, 422, '记录超过 5000 条，请缩小日期范围。');

        $downtimeByReason = $this->downtimeService->getByReason(
            $line->id,
            Carbon::parse($dateFrom),
            Carbon::parse($dateTo)
        );

        return Inertia::render('admin/oee/Show', [
            'line' => $line,
            'records' => $records->map(fn ($r) => array_merge($r->toArray(), [
                'record_date' => $r->record_date->toDateString(),
                'shift' => $r->shift ? ['id' => $r->shift->id, 'name' => $r->shift->name] : null,
            ]))->values(),
            'downtimeByReason' => $downtimeByReason,
            'dateFrom' => $dateFrom,
            'dateTo' => $dateTo,
        ]);
    }

    public function print(Request $request)
    {
        $data = $this->gatherPrintData($request);

        return view('admin.oee.print', $data);
    }

    public function printPdf(Request $request)
    {
        $data = $this->gatherPrintData($request, pdf: true);

        $pdf = Pdf::loadView('admin.oee.print-pdf', $data)
            ->setPaper('a4', 'portrait');

        $rangeSlug = $data['dateFrom'].'_'.$data['dateTo'];
        $scopeSlug = $data['singleLine'] && $data['perLine']->count() === 1
            ? str(($data['perLine']->first()['line']->code ?? 'line'))->slug()
            : 'all-lines';
        $filename = "oee-report-{$scopeSlug}-{$rangeSlug}.pdf";

        return SerialUnitPdfFontMetrics::register($pdf)->download($filename);
    }

    private function dateRange(IndexOeeRecordsRequest $request): array
    {
        $from = $request->validated('date_from') ?? today()->subDays(6)->toDateString();
        $to = $request->validated('date_to') ?? today()->toDateString();
        foreach (['date_from' => $from, 'date_to' => $to] as $field => $date) {
            if (! is_string($date) || ! Carbon::hasFormat($date, 'Y-m-d') || str_starts_with($date, '0000')) {
                throw ValidationException::withMessages([$field => '日期须使用有效的 YYYY-MM-DD 格式。']);
            }
        }
        if ($to < $from) {
            throw ValidationException::withMessages(['date_to' => '结束日期不能早于开始日期。']);
        }

        abort_if(Carbon::parse($from)->diffInDays(Carbon::parse($to)) > 366, 422, '查询日期范围不能超过 366 天。');

        return [$from, $to];
    }

    private function gatherPrintData(Request $request, bool $pdf = false): array
    {
        $validated = $request->validate([
            'line_id' => ['nullable', 'integer', 'min:1', 'exists:lines,id'],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
        ]);

        $dateFrom = $validated['date_from'] ?? today()->subDays(6)->toDateString();
        $dateTo = $validated['date_to'] ?? today()->toDateString();
        $lineId = $validated['line_id'] ?? null;

        if (Carbon::parse($dateFrom)->diffInDays(Carbon::parse($dateTo)) > 366) {
            abort(422, '打印日期范围不能超过 366 天。');
        }

        $this->ensureOeeCalculated();

        $linesQuery = Line::where('is_active', true);
        if ($lineId !== null) {
            $linesQuery->where('id', $lineId);
        }
        $maxRows = $pdf ? self::PDF_ROWS : self::MAX_ROWS;
        $maxLines = $pdf ? self::PDF_LINES : 500;
        $lines = $linesQuery->orderBy('name')->limit($maxLines + 1)->get(['id', 'name', 'code']);
        abort_if($lines->count() > $maxLines, 422, "打印最多支持 {$maxLines} 条产线，请选择单条产线。");

        $records = OeeRecord::whereIntegerInRaw('line_id', $lines->modelKeys())
            ->whereBetween('record_date', [$dateFrom, $dateTo])->with('shift:id,name')
            ->orderBy('record_date')->orderBy('id')->limit($maxRows + 1)->get();
        abort_if($records->count() > $maxRows, 422, "打印最多支持 {$maxRows} 条记录，请缩小日期范围或选择单条产线。");
        $byLine = $records->groupBy('line_id');
        $downtimeCount = ProductionDowntime::whereIntegerInRaw('line_id', $lines->modelKeys())
            ->whereBetween('started_at', [Carbon::parse($dateFrom), Carbon::parse($dateTo)->endOfDay()])
            ->whereNotNull('duration_minutes')->count();
        abort_if($downtimeCount > self::MAX_ROWS, 422, '停机记录过多，请缩小打印范围。');

        $remaining = $maxRows;
        $perLine = $lines->map(function (Line $line) use ($dateFrom, $dateTo, $byLine, &$remaining) {
            $records = $byLine->get($line->id, collect());

            $downtimeByReason = $this->downtimeService->getByReason(
                $line->id,
                Carbon::parse($dateFrom),
                Carbon::parse($dateTo)
            );

            $remaining -= $records->count() + count($downtimeByReason);
            abort_if($remaining < 0, 422, '打印明细及停机原因过多，请缩小日期范围或选择单条产线。');

            $summary = [
                'avg_oee' => $records->whereNotNull('oee_pct')->avg('oee_pct'),
                'avg_availability' => $records->whereNotNull('availability_pct')->avg('availability_pct'),
                'avg_performance' => $records->whereNotNull('performance_pct')->avg('performance_pct'),
                'avg_quality' => $records->whereNotNull('quality_pct')->avg('quality_pct'),
                'total_produced' => $records->sum('total_produced'),
                'total_scrap' => $records->sum('scrap_qty'),
                'total_downtime' => $records->sum('downtime_minutes'),
                'days' => $records->count(),
            ];

            return [
                'line' => $line,
                'records' => $records,
                'downtimeByReason' => $downtimeByReason,
                'summary' => $summary,
            ];
        });

        return [
            'perLine' => $perLine,
            'dateFrom' => $dateFrom,
            'dateTo' => $dateTo,
            'singleLine' => $lineId !== null,
            'generatedAt' => now(),
        ];
    }

    /**
     * Auto-calculate OEE for today and yesterday if not already done.
     * Cached for 15 minutes to avoid recalculating on every page load.
     */
    private function ensureOeeCalculated(): void
    {
        Cache::remember(OeeCalculationService::dailyCacheKey(), 900, function () {
            $this->oeeService->calculateAll(today());
            $this->oeeService->calculateAll(Carbon::yesterday());

            return true;
        });
    }
}
