<?php

namespace App\Http\Controllers\Web\Operator;

use App\Models\LabelTemplate;
use App\Models\SerialUnit;
use App\Models\Workstation;
use App\Services\Execution\Execution;
use App\Services\Execution\ShiftSupport;
use App\Services\Execution\StationTerminalExecution;
use App\Services\Execution\StationTerminalWork;
use App\Services\Execution\UnitLabelService;
use App\Services\Packaging\LabelGenerator;
use App\Support\DownloadName;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class StationTerminalWorkController
{
    public function __construct(private StationTerminalWork $work, private StationTerminalExecution $execution) {}

    public function page(): Response
    {
        return Inertia::render('operator/StationTerminal');
    }

    public function work(Request $request): JsonResponse
    {
        $focus = $request->validate([
            'unit' => 'required_with:step,cycle,release|integer|min:1',
            'step' => 'required_with:cycle,release|integer|min:1',
            'cycle' => 'required_with:step,release|integer|min:1',
            'release' => 'required_with:step,cycle|integer|min:1',
        ]);

        return $this->json($this->work->desk($this->station($request), $request->user(),
            $request->integer('unit') ?: null, $this->session($request), isset($focus['step']) ? $focus : null));
    }

    public function scan(Request $request): JsonResponse
    {
        $data = $request->validate(['code' => 'required|string|max:100', 'operation' => 'required|uuid',
            'unit' => 'sometimes|integer|min:1', 'step' => 'required_with:unit|integer|min:1', 'cycle' => 'required_with:unit|integer|min:1',
            'release' => 'required_with:unit|integer|min:1', 'selected_step' => 'sometimes|integer|min:1',
            'selected_cycle' => 'required_with:selected_step|integer|min:1', 'selected_release' => 'required_with:selected_step|integer|min:1']);

        return $this->mutate($request, $data, fn () => $this->execution->scan($this->station($request), $request->user(), $data, $this->session($request)));
    }

    public function action(Request $request): JsonResponse
    {
        $kind = $request->input('kind');
        $id = 'required|integer|min:1';
        $context = ['unit' => $id, 'step' => $id, 'cycle' => $id, 'release' => $id];
        $checks = ['checks' => 'present|array|list|max:100', 'checks.*' => 'required|string|max:200|distinct:strict'];
        $reason = 'required|string|max:1500';
        $rules = match ($kind) {
            'preparation' => ['order_id' => $id, 'release' => $id, 'preparation' => 'required|string|max:48'],
            'issue_label', 'launch_process' => ['order_id' => $id, 'release' => $id, 'code' => 'sometimes|nullable|string|max:100'],
            'material' => [...$context, 'code' => 'required|string|max:100', 'quantity' => 'required|numeric|decimal:0,3|gt:0|max:999999999'],
            'store' => [...$context, 'code' => 'required|string|max:100'],
            'manual', 'legacy_manual' => [...$context, ...$checks, 'records' => 'sometimes|array|max:16', 'records.*' => 'required|string|max:250'],
            'legacy_feeders' => [...$context, 'feeders' => 'required|array|max:16', 'feeders.*' => 'required|string|max:100'],
            'stock_feeders' => [...$context, 'stock_feeders' => 'required|array|max:16', 'stock_feeders.*' => 'required|array|max:20',
                'stock_feeders.*.*' => 'required|string|max:32'],
            'ipqc' => [...$context, 'passed' => 'required|boolean', 'reason' => $reason],
            'test_match' => [...$context, 'run_key' => 'required|string|max:120'],
            'test_review' => [...$context, 'report' => $id, 'reason' => $reason],
            'fqc_prepare', 'fqc' => [...$context, ...$checks],
            'timed', 'sign', 'test_open', 'test_start', 'continue', 'cancel_finish' => $context,
            default => abort(404),
        };
        $data = $request->validate(['operation' => 'required|uuid', ...$rules]) + ['kind' => $kind];
        $perform = fn () => $this->execution->action($this->station($request), $request->user(), $request, $data, $this->session($request));

        return $kind === 'fqc_prepare' ? $this->json($perform()) : $this->mutate($request, $data, $perform);
    }

    public function label(Request $request, int $unit, UnitLabelService $labels, LabelGenerator $generator)
    {
        $station = $this->station($request);
        $actor = $request->user();
        $unit = SerialUnit::where('tenant_id', $actor->tenant_id)->whereIn('work_order_id', $this->work->orders($station, $actor)->select('id'))
            ->findOrFail($unit);
        abort_unless($labels->authorizePrint($unit, $actor, null, $station->id, shiftSupport: true), 403);
        $template = LabelTemplate::defaultFor(LabelTemplate::TYPE_SERIAL_UNIT);
        abort_unless($template && ($template->hasField('barcode') || $template->hasField('qr')), 422, '请配置包含条码或二维码的整机标签模板。');

        $response = $generator->pdfForSerialUnits(collect([$unit]), $template)
            ->stream('label-unit-'.DownloadName::safe($unit->display_id, 'unit').'.pdf');
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    private function station(Request $request): Workstation
    {
        $station = $request->attributes->get('stationTerminal')->workstation;
        app(ShiftSupport::class)->guardStation($request->user(), (int) $station->line_id, $station->id);

        return $station;
    }

    private function mutate(Request $request, array $data, Closure $perform): JsonResponse
    {
        $identity = ['worker_session' => $this->session($request), 'operation_id' => strtolower($data['operation'])];
        $digest = hash_hmac('sha256', Execution::json([
            'path' => $request->path(), 'body' => $data,
        ]), (string) config('app.key'));
        [$result, $replayed] = DB::transaction(function () use ($identity, $digest, $perform) {
            $receipt = DB::table('station_terminal_work_receipts')->where($identity)->first();
            if ($receipt) {
                abort_unless(hash_equals($receipt->digest, $digest), 409, '此请求编号已用于其他扫码或作业。');

                return [json_decode($receipt->result, true, 512, JSON_THROW_ON_ERROR), true];
            }
            $result = $perform();
            DB::table('station_terminal_work_receipts')->insert([...$identity, 'digest' => $digest,
                'result' => Execution::json($result), 'created_at' => now()]);

            return [$result, false];
        });

        return $this->json($result + ['replayed' => $replayed, ...$this->work->desk(
            $this->station($request), $request->user(), $result['unit'] ?? null, $this->session($request), $result['focus'] ?? null)]);
    }

    private function session(Request $request): ?string
    {
        $id = $request->header('X-Station-Session');

        return $id === null ? null : hash('sha256', $id);
    }

    private function json(array $data): JsonResponse
    {
        return response()->json($data)->header('Cache-Control', 'private, no-store');
    }
}
