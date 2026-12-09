<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Http\Requests\AfterSalesTraceRequest;
use App\Services\Traceability\ShippedUnitTrace;
use App\Support\DownloadName;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\HeaderUtils;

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
        $evidence = $trace->testEvidence($unit, $test);
        abort_unless($evidence, 404);
        ['report' => $report, 'run' => $row] = $evidence;
        if ($report) {
            $bytes = app(\App\Services\Execution\Testing\TestReportService::class)->original($report);
        } else {
            $bytes = $this->verifiedBytes('local', $row->evidence_path, $row->evidence_sha256);
        }

        $basename = basename(str_replace('\\', '/', $report?->filename ?? $row->evidence_path ?? ''));
        $original = trim(preg_replace('/[[:cntrl:]%:"<>|?*]/', '_', $basename), ' .');
        $extension = pathinfo($original, PATHINFO_EXTENSION);
        $filename = preg_match('/^[a-z0-9]{1,12}$/iD', $extension) && pathinfo($original, PATHINFO_FILENAME) !== ''
            ? $original
            : 'test-evidence-'.$test.'.bin';
        $fallback = DownloadName::safe(pathinfo($filename, PATHINFO_FILENAME), 'test-evidence-'.$test).'.'.pathinfo($filename, PATHINFO_EXTENSION);

        return $this->download($bytes, $filename, $fallback);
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

    private function download(string $bytes, string $filename, string $fallback = '')
    {
        return response($bytes, 200, [
            'Content-Type' => 'application/octet-stream', 'Content-Disposition' => HeaderUtils::makeDisposition('attachment', $filename, $fallback),
            'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
