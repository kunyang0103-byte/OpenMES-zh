<?php

namespace App\Http\Controllers\Web\Operator;

use App\Http\Controllers\Controller;
use App\Models\Workstation;
use App\Services\Execution\Testing\TestReportService;
use App\Support\UnitSerialisation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;

class TestReportController extends Controller
{
    public function __construct(private readonly TestReportService $reports) {}

    public function open(Request $request): RedirectResponse
    {
        $data = $request->validate(['sn' => 'required|string|max:'.UnitSerialisation::IDENTIFIER_MAX_LENGTH, 'unit_id' => 'required|integer|min:1',
            'number' => 'required|integer|min:1', 'station_id' => 'required|integer|min:1']);
        $this->reports->open($data['sn'], (int) $data['unit_id'], (int) $data['number'], (int) $data['station_id'], $request->user());

        return back()->with('success', '测试任务已登记。');
    }

    public function upload(Request $request): RedirectResponse
    {
        $data = $request->validate(['station_id' => 'required|integer|min:1', 'original' => 'required|file|max:10240']);
        $station = Workstation::findOrFail($data['station_id']);
        $file = $request->file('original');
        [$report] = $this->reports->ingest($file->get(), $file->getClientOriginalName(), $station, $request->user(), 'upload');

        return back()->with('success', $this->message($report->status));
    }

    public function start(Request $request, string $task): RedirectResponse
    {
        $this->reports->start($task, $request->user());

        return back()->with('success', '仪器开测已登记。');
    }

    public function interrupt(Request $request, string $task): RedirectResponse
    {
        $data = $request->validate(['reason' => 'required|string|max:1500', 'original' => 'nullable|file|max:10240']);
        $file = $request->file('original');
        $this->reports->interrupt($task, $data['reason'], $request->user(), $file?->get(), $file?->getClientOriginalName());

        return back()->with('success', '测试中断已留痕。需要复测时请重新领取任务。');
    }

    public function match(Request $request, string $task): RedirectResponse
    {
        $data = $request->validate(['run_key' => 'required|string|max:120', 'confirmed' => 'accepted']);
        $report = $this->reports->matchRun($task, $data['run_key'], $request->user());

        return back()->with('success', $this->message($report->status));
    }

    public function manual(Request $request, string $task): RedirectResponse
    {
        $data = $request->validate([
            'run_key' => 'required|string|max:120', 'verdict' => 'required|in:pass,fail,rework', 'ended_at' => 'required|date',
            'measurements' => 'nullable|array|list|max:50', 'measurements.*' => 'required|string|max:200',
            'reason' => 'required|string|max:1500', 'original' => 'required|file|max:10240',
        ]);
        $file = $request->file('original');
        $report = $this->reports->manual($task, $data, $file->get(), $file->getClientOriginalName(), $request->user());

        return back()->with('success', $this->message($report->status));
    }

    public function review(Request $request, int $report): RedirectResponse
    {
        $data = $request->validate(['reason' => 'required|string|max:1500']);
        $this->reports->review($report, $data['reason'], $request->user());

        return back()->with('success', '质量处置已留痕，请办理返工复测。');
    }

    public function original(Request $request, int $report): Response
    {
        $record = $this->reports->evidence($report, $request->user());

        return response($this->reports->original($record), 200, [
            'Content-Type' => 'application/octet-stream',
            'Content-Disposition' => HeaderUtils::makeDisposition('attachment', str_replace('%', '_', $record->filename), 'test-report'),
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function message(string $status): string
    {
        return match ($status) {
            'recorded' => '报告已关联并登记。',
            'review' => '报告已留档，等待质量复核。',
            default => '原始报告已留档，等待核对测试任务。',
        };
    }
}
