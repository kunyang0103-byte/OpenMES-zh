<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Http\Requests\PerformQualityControlTaskRequest;
use App\Http\Requests\StoreRoamingQualityControlTaskRequest;
use App\Models\Batch;
use App\Models\QualityControlTask;
use App\Models\QualityControlTrigger;
use App\Scopes\TenantScope;
use App\Services\Quality\QualityTriggerService;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * The outstanding-quality-controls queue, shared by supervisor and admin (#105).
 * Lists due controls (fed live by the quality_control_tasks_due shape) and lets
 * the user perform a control (records a QualityCheck) or skip it. Roaming
 * controls can be raised ad-hoc from a roaming trigger.
 */
class QualityControlTaskController extends Controller
{
    public function __construct(private QualityTriggerService $triggerService) {}

    public function index(Request $request)
    {
        $actor = $request->user();
        $tenantId = $actor->tenant_id;
        // Trigger metadata (name, blocking, and the parameters the operator must
        // record) so the queue can build the "perform" form per task.
        $triggers = $this->triggerService->triggersFor($tenantId, $actor)->with('template')->get()->mapWithKeys(fn ($t) => [
            $t->id => [
                'name' => $t->name,
                'trigger_type' => $t->trigger_type,
                'is_blocking' => $t->is_blocking,
                'parameters' => $t->template?->parameters ?? [],
                'samples_per_check' => $t->template?->samples_per_check ?? 1,
            ],
        ]);

        return Inertia::render('shared/quality-tasks/Index', [
            'triggers' => $triggers,
            'workOrderNos' => TenantScope::ordersFor($tenantId, $actor)->pluck('order_no', 'id'),
            'lineNames' => TenantScope::linesFor($tenantId, $actor)->pluck('name', 'id'),
            'batchNumbers' => $this->triggerService->batchesFor($tenantId, $actor)->pluck('batch_number', 'id'),
            'roamingTriggers' => $this->triggerService->triggersFor($tenantId, $actor)->active()
                ->ofType(QualityControlTrigger::TYPE_ROAMING)
                ->get(['id', 'name']),
            // In-progress batches a roaming control can be raised against.
            'activeBatches' => $this->triggerService->batchesFor($tenantId, $actor)->where('status', Batch::STATUS_IN_PROGRESS)
                ->with('workOrder:id,order_no')
                ->get()
                ->map(fn ($b) => [
                    'id' => $b->id,
                    'label' => trim(($b->workOrder?->order_no ?? '').' · #'.$b->batch_number, ' ·'),
                ]),
            // Pallets a recorded control can be linked to (#106) — not yet shipped.
            'pallets' => $this->triggerService->palletsFor($actor)->whereIn('status', ['open', 'closed'])
                ->get(['id', 'pallet_no', 'work_order_id'])
                ->map(fn ($p) => ['id' => $p->id, 'pallet_no' => $p->pallet_no, 'work_order_id' => $p->work_order_id]),
        ]);
    }

    public function perform(PerformQualityControlTaskRequest $request, QualityControlTask $task)
    {
        $task = $this->triggerService->tasksFor($request->user())->findOrFail($task->id);
        $validated = $request->validated();

        $samples = collect($validated['samples'])->map(fn ($s) => [
            'sample_number' => $s['sample_number'],
            'parameter_name' => $s['parameter_name'],
            'parameter_type' => $s['parameter_type'],
            'value_numeric' => $s['value_numeric'] ?? null,
            'value_boolean' => isset($s['value_boolean']) ? (bool) $s['value_boolean'] : null,
            'is_passed' => isset($s['is_passed']) ? (bool) $s['is_passed'] : null,
        ])->toArray();

        // Optional pallet link (#106): the pallet must belong to the task's work order.
        $pallet = null;
        if (! empty($validated['pallet_id'])) {
            $pallet = $this->triggerService->palletsFor($request->user())->findOrFail($validated['pallet_id']);
            if ($pallet && $task->work_order_id && $pallet->work_order_id !== $task->work_order_id) {
                return back()->with('error', __('That pallet belongs to a different work order.'));
            }
        }

        try {
            $task = $this->triggerService->performTask(
                $task,
                $request->user(),
                $samples,
                $validated['production_quantity'] ?? null,
                $validated['notes'] ?? null,
                $pallet,
            );
        } catch (\DomainException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with(
            $task->qualityCheck?->all_passed ? 'success' : 'warning',
            $task->qualityCheck?->all_passed
                ? __('Quality control passed.')
                : __('Quality control recorded — some samples failed; a non-conformance was raised.'),
        );
    }

    public function skip(QualityControlTask $task)
    {
        try {
            $this->triggerService->skipTask($task, request()->user());
        } catch (\DomainException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', __('Quality control skipped.'));
    }

    public function storeRoaming(StoreRoamingQualityControlTaskRequest $request)
    {
        $validated = $request->validated();

        $trigger = $this->triggerService->triggersFor($request->user()->tenant_id, $request->user())->findOrFail($validated['quality_control_trigger_id']);

        if ($trigger->trigger_type !== QualityControlTrigger::TYPE_ROAMING) {
            return back()->with('error', __('Only roaming triggers can be raised manually.'));
        }

        try {
            $this->triggerService->createRoamingTask($trigger, [
                'line_id' => $validated['line_id'] ?? null,
                'workstation_id' => $validated['workstation_id'] ?? null,
                'work_order_id' => $validated['work_order_id'] ?? null,
                'batch_id' => $validated['batch_id'] ?? null,
            ], actor: $request->user());
        } catch (\DomainException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', __('Roaming quality control raised.'));
    }
}
