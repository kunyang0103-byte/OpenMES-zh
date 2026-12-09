<?php

namespace App\Services\Execution;

use App\Models\User;
use App\Services\Execution\Testing\TestReportService;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;

class TravelerDownloads
{
    public function __construct(private OperatorHandoff $handoff, private TestReportService $reports) {}

    public static function labelLinks(int $unit, int $receipt, ?int $station = null, bool $absolute = true): array
    {
        $parameters = ['serialUnit' => $unit, 'receipt' => $receipt];
        if ($station !== null) {
            $parameters['station_id'] = $station;
        }

        return [
            'pdf' => route('packaging.labels.serial-unit.pdf', $parameters, $absolute),
            'zpl' => route('packaging.labels.serial-unit.zpl', $parameters, $absolute),
        ];
    }

    public static function referencePath(int $order): string
    {
        return 'work-order-travelers/'.$order.'/reference.png';
    }

    public function reference(User $actor, int $order): Response
    {
        abort_unless($this->handoff->order($actor, $order), 404);
        $disk = Storage::disk('local');
        $path = self::referencePath($order);
        abort_unless($disk->exists($path), 404);

        return $disk->response($path, 'process-chart.png', ['Content-Type' => 'image/png', 'Cache-Control' => 'private, no-store'], 'inline');
    }

    public function original(User $actor, int $report): Response
    {
        $record = $this->reports->evidence($report, $actor);

        return response($this->reports->original($record), 200, [
            'Content-Type' => 'application/octet-stream',
            'Content-Disposition' => HeaderUtils::makeDisposition('attachment', str_replace('%', '_', $record->filename), 'test-report'),
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
