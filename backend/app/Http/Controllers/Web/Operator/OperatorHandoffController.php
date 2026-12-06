<?php

namespace App\Http\Controllers\Web\Operator;

use App\Http\Controllers\Controller;
use App\Services\Execution\Execution;
use App\Services\Execution\OperatorHandoff;
use App\Services\Execution\ProductionTimeService;
use App\Services\Execution\ShiftSupport;
use App\Services\Execution\UnitProductionService;
use App\Support\UnitSerialisation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

class OperatorHandoffController extends Controller
{
    public function begin(Request $request, OperatorHandoff $handoff): RedirectResponse
    {
        abort_unless(app(\App\Extension\FilterRegistry::class)->filter('operator.can_logout', true, ['user' => $request->user()]), 403);
        $data = $request->validate(['station_id' => 'required|integer|min:1', 'order_id' => 'nullable|integer|min:1|required_with:unit_id',
            'unit_id' => 'nullable|integer|min:1', 'number' => 'nullable|integer|min:1']);
        $actor = $request->user();
        $station = $handoff->station($actor, $data['station_id']);
        abort_unless($station, 404);
        $context = DB::transaction(function () use ($data, $actor, $station, $handoff) {
            $orderId = $data['order_id'] ?? null;
            $unitId = $data['unit_id'] ?? null;
            $number = isset($data['number']) ? (int) $data['number'] : null;
            if ($active = $handoff->activeUnitAt($actor, $station->id)) {
                $orderId = (int) $active->work_order_id;
                $unitId = (int) $active->serial_unit_id;
                $number = (int) $active->step_no;
            }
            $order = $orderId ? $handoff->order($actor, $orderId, lock: true) : null;
            abort_if($orderId && ! $order, 404);
            $unit = $order && $unitId ? $handoff->unit($order, $unitId, lock: true) : null;
            abort_if($unitId && ! $unit, 404);
            [$card, $step] = $unit ? ($handoff->step($unit, $station->id, $number) ?? [null, null]) : [null, null];
            $run = $step ? app(ProductionTimeService::class)->status($card, $step['number'], $actor) : null;
            if ($run && $run['participating'] && (int) $run['station_id'] === $station->id) {
                app(ProductionTimeService::class)->stop($unit, $run['id'], $actor, 'leave', null);
            }

            return ['tenant_id' => $actor->tenant_id, 'station_id' => $station->id, 'order_id' => $order?->id,
                'unit_id' => $unit?->id, 'step' => $run && (int) $run['station_id'] === $station->id ? $step['number'] : null,
                'graph' => $card && Execution::hasGraph(Execution::plan($card->release_id)),
                'expires_at' => now()->addMinutes(15)->timestamp];
        });

        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        $request->session()->put(OperatorHandoff::PENDING, $context);
        Inertia::clearHistory();

        return redirect()->route('login')->with('info', '请使用自己的账号登录，共享工位将保留当前作业。');
    }

    public function resume(Request $request, OperatorHandoff $handoff, ShiftSupport $support): RedirectResponse
    {
        $context = $request->session()->pull(OperatorHandoff::PENDING);
        $actor = $request->user();
        $station = $context && $context['expires_at'] > now()->timestamp && $context['tenant_id'] === $actor->tenant_id
            && ! $actor->isWorkstationAccount() ? $handoff->station($actor, $context['station_id']) : null;
        if (! $station) {
            return redirect()->route('operator.select-line')->with('warning', '此工位交接已失效或当前账号无权进入，请选择自己的产线。');
        }
        $borrowed = ! $support->permanent($actor, $station->line_id);
        $request->session()->put(['selected_line_id' => $station->line_id, 'selected_workstation_id' => $station->id,
            'selected_shift_support_line_id' => $borrowed ? $station->line_id : null]);
        $order = $context['order_id'] ? $handoff->order($actor, $context['order_id']) : null;
        if ($order) {
            $unit = $context['unit_id'] ? $handoff->unit($order, $context['unit_id']) : null;
            if ($unit && $context['step'] && Execution::can($actor, Execution::OPERATE)) {
                $request->session()->put(OperatorHandoff::CONTEXT, [...$context, 'user_id' => $actor->id]);
            }
            $route = $order->execution_release_id ? 'operator.work-order.traveler' : 'operator.work-order.detail';

            return redirect()->route($route, ['workOrder' => $order->id, 'unit' => $unit?->id, 'line' => $station->line_id,
                'workstation' => $station->id, 'node' => ($context['graph'] ?? false) && $context['step'] ? 'm-'.$context['step'] : null])
                ->with('info', '已恢复工位作业。需要计时时，请扫描当前整机码接手。');
        }
        $route = $borrowed ? 'operator.execution.index' : 'operator.workstation';

        return redirect()->route($route, ['line' => $station->line_id, 'workstation' => $station->id])
            ->with('info', '已恢复工位，请选择当前账号可办理的工单。');
    }

    public function takeOver(Request $request, OperatorHandoff $handoff, ShiftSupport $support): RedirectResponse
    {
        $data = $request->validate(['serial' => 'required|string|max:'.UnitSerialisation::IDENTIFIER_MAX_LENGTH]);
        $context = $handoff->context($request);
        $actor = $request->user();
        Execution::authorize($actor, Execution::OPERATE);
        abort_unless($context && $handoff->station($actor, $context['station_id']), 403);
        DB::transaction(function () use ($data, $context, $actor, $handoff, $support) {
            $order = $handoff->order($actor, $context['order_id'], lock: true);
            $unit = $order ? $handoff->unit($order, $context['unit_id'], lock: true) : null;
            $code = app(UnitSerialisation::class)->normalize($data['serial']);
            Execution::require($unit && filled($code) && in_array($code, [$unit->psn, $unit->serial_no], true), '扫描码与当前交接的整机不一致。');
            $support->guardStation($actor, $order->line_id, $context['station_id']);
            $work = $handoff->step($unit, $context['station_id'], $context['step']);
            Execution::require($work && $work[1]['number'] === $context['step'], '当前工序已变化，请刷新流转卡。');
            app(UnitProductionService::class)->start($unit, $context['step'], $context['station_id'], $actor, 'scan', shiftSupport: true);
        });
        $request->session()->forget(OperatorHandoff::CONTEXT);

        return redirect()->route('operator.work-order.traveler', ['workOrder' => $context['order_id'], 'unit' => $context['unit_id'],
            'workstation' => $context['station_id'], 'node' => ($context['graph'] ?? false) ? 'm-'.$context['step'] : null])
            ->with('success', '已扫码接手并登记个人作业时间。');
    }
}
