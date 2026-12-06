<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Http\Requests\AfterSalesTraceRequest;
use App\Services\Traceability\ShippedUnitTrace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;

class AfterSalesTraceController extends Controller
{
    public function index(AfterSalesTraceRequest $request, ShippedUnitTrace $trace)
    {
        $serial = $request->validated('serial') ?? '';
        $unit = $serial !== '' ? $trace->find($serial, $request->user()) : null;

        return Inertia::render('trace/AfterSales', [
            'serial' => $serial, 'trace' => $unit ? $trace->details($unit) : null,
        ])->toResponse($request)->header('Cache-Control', 'private, no-store');
    }

    public function evidence(AfterSalesTraceRequest $request, ShippedUnitTrace $trace, int $test)
    {
        $unit = $trace->find($request->validated('serial'), $request->user());
        abort_unless($unit, 404);
        $row = DB::table('execution_tests as t')->join('execution_cards as c', 'c.id', '=', 't.card_id')
            ->join('work_orders as o', 'o.id', '=', 'c.work_order_id')->where('o.tenant_id', $unit->tenant_id)
            ->where('c.serial_unit_id', $unit->id)->where('t.id', $test)
            ->firstOrFail(['t.history_id', 't.evidence_path', 't.evidence_sha256']);
        $report = Schema::hasTable('execution_test_reports')
            ? DB::table('execution_test_reports')->where('tenant_key', $unit->tenant_id ?? 0)->where('status', 'recorded')
                ->where('history_id', $row->history_id)->first()
            : null;
        if ($report) {
            $bytes = app(\App\Services\Execution\Testing\TestReportService::class)->original($report);
        } else {
            $bytes = $this->verifiedBytes('local', $row->evidence_path, $row->evidence_sha256);
        }

        return $this->download($bytes, 'test-evidence-'.$test.'.bin');
    }

    public function inspectionEvidence(AfterSalesTraceRequest $request, ShippedUnitTrace $trace, int $id)
    {
        $unit = $trace->find($request->validated('serial'), $request->user());
        abort_unless($unit, 404);
        $row = $trace->inspectionEvidence($unit, $id);
        abort_unless($row, 404);

        return $this->download($this->verifiedBytes($row->disk, $row->path, $row->sha256), 'inspection-evidence-'.$id.'.bin');
    }

    private function verifiedBytes(string $disk, ?string $path, ?string $sha256): string
    {
        $storage = Storage::disk($disk);
        abort_unless($path && $storage->exists($path), 404);
        $bytes = $storage->get($path);
        abort_unless(is_string($bytes) && $sha256 && hash_equals($sha256, hash('sha256', $bytes)), 409);

        return $bytes;
    }

    private function download(string $bytes, string $filename)
    {
        return response($bytes, 200, [
            'Content-Type' => 'application/octet-stream', 'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
