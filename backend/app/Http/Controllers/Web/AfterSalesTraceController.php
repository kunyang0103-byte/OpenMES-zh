<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Services\Execution\Execution;
use App\Services\Traceability\ShippedUnitTrace;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;

class AfterSalesTraceController extends Controller
{
    public function index(Request $request, ShippedUnitTrace $trace)
    {
        Execution::authorize($request->user(), ShippedUnitTrace::PERMISSION);
        $serial = $request->validate(['serial' => ['nullable', 'string', 'max:255']])['serial'] ?? '';
        $unit = $serial !== '' ? $trace->find($serial, $request->user()) : null;

        return Inertia::render('trace/AfterSales', [
            'serial' => $serial, 'trace' => $unit ? $trace->details($unit) : null,
        ])->toResponse($request)->header('Cache-Control', 'private, no-store');
    }

    public function evidence(Request $request, ShippedUnitTrace $trace, int $test)
    {
        $serial = $request->validate(['serial' => ['required', 'string', 'max:255']])['serial'];
        $unit = $trace->find($serial, $request->user());
        abort_unless($unit, 404);
        $row = DB::table('execution_tests as t')->join('execution_cards as c', 'c.id', '=', 't.card_id')
            ->where('c.serial_unit_id', $unit->id)->where('t.id', $test)
            ->firstOrFail(['t.history_id', 't.evidence_path', 't.evidence_sha256']);
        $report = Schema::hasTable('execution_test_reports')
            ? DB::table('execution_test_reports')->where('tenant_key', $unit->tenant_id ?? 0)->where('status', 'recorded')
                ->where('history_id', $row->history_id)->first()
            : null;
        if ($report) {
            $bytes = app(\App\Services\Execution\Testing\TestReportService::class)->original($report);
        } else {
            $storage = Storage::disk('local');
            abort_unless($row->evidence_path && $storage->exists($row->evidence_path), 404);
            $bytes = $storage->get($row->evidence_path);
            abort_unless(is_string($bytes) && $row->evidence_sha256 && hash_equals($row->evidence_sha256, hash('sha256', $bytes)), 409);
        }

        return response($bytes, 200, [
            'Content-Type' => 'application/octet-stream', 'Content-Disposition' => 'attachment; filename="test-evidence-'.$test.'.bin"',
            'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
