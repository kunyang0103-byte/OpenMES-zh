<?php

namespace App\Http\Controllers\Web\Admin;

use App\Http\Controllers\Concerns\StaysOnList;
use App\Http\Controllers\Controller;
use App\Http\Requests\HoldMaterialLotRequest;
use App\Models\Issue;
use App\Models\Material;
use App\Models\MaterialLot;
use App\Models\MaterialSource;
use App\Models\SerialUnit;
use App\Models\SerialUnitComponent;
use App\Models\StockDocument;
use App\Models\StockDocumentLine;
use App\Services\Quality\MaterialHoldService;
use App\Services\Quality\MaterialLotStopService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class MaterialLotController extends Controller
{
    use StaysOnList;

    public function index(Request $request)
    {
        return Inertia::render('admin/material-lots/Index', [
            'materialNames' => Material::pluck('name', 'id'),
            'sourceNames' => MaterialSource::pluck('external_name', 'id'),
            // Option lists for the list page's create/edit drawer. Optional, so the
            // queries only run once someone opens it — most visits never do.
            'materials' => Inertia::optional(fn () => Material::orderBy('name')->get(['id', 'name'])),
            'sources' => Inertia::optional(fn () => MaterialSource::orderBy('external_name')->get(['id', 'external_name'])),
            'statuses' => Inertia::optional(fn () => MaterialLot::STATUSES),
        ]);
    }

    public function show(MaterialLot $materialLot)
    {
        $materialLot->load([
            'material',
            'source',
            'inspection',
            'createdBy',
            'sublots',
            // Consumption history with batch step + WO for forward genealogy
            'consumptions.batchStep.batch.workOrder',
            'consumptions.sublot',
            'consumptions.recordedBy',
        ]);

        $consumptions = $materialLot->consumptions->map(function ($c) {
            $step = $c->batchStep;
            $batch = $step?->batch;
            $wo = $batch?->workOrder;

            return [
                'id' => $c->id,
                'consumed_at' => $c->consumed_at?->toIso8601String(),
                'quantity_consumed' => $c->quantity_consumed,
                'recorded_by' => $c->recordedBy ? ['name' => $c->recordedBy->name] : null,
                'batch_step' => $step ? [
                    'name' => $step->name,
                    'batch' => $batch ? [
                        'id' => $batch->id,
                        'lot_number' => $batch->lot_number ?? null,
                        'work_order' => $wo ? [
                            'id' => $wo->id,
                            'lot_number' => $wo->lot_number ?? null,
                        ] : null,
                    ] : null,
                ] : null,
            ];
        })->values();

        return Inertia::render('admin/material-lots/Show', [
            'lot' => [
                'id' => $materialLot->id,
                'lot_number' => $materialLot->lot_number,
                'status' => $materialLot->status,
                'received_at' => $materialLot->received_at?->toIso8601String(),
                'manufacturing_date' => $materialLot->manufacturing_date?->toDateString(),
                'expiry_date' => $materialLot->expiry_date?->toDateString(),
                'quantity_received' => $materialLot->quantity_received,
                'quantity_available' => $materialLot->quantity_available,
                'unit_of_measure' => $materialLot->unit_of_measure,
                'supplier_lot_no' => $materialLot->supplier_lot_no,
                'supplier_reference' => $materialLot->supplier_reference,
                'extra_data' => $materialLot->extra_data,
                'material' => $materialLot->material ? [
                    'id' => $materialLot->material->id,
                    'name' => $materialLot->material->name,
                    'code' => $materialLot->material->code,
                ] : null,
                'source' => $materialLot->source ? [
                    'id' => $materialLot->source->id,
                    'external_name' => $materialLot->source->external_name,
                ] : null,
                'inspection' => $materialLot->inspection ? [
                    'id' => $materialLot->inspection->id,
                    'status' => $materialLot->inspection->status,
                ] : null,
                'created_by' => $materialLot->createdBy ? [
                    'name' => $materialLot->createdBy->name,
                ] : null,
                'sublots' => $materialLot->sublots->map(fn ($sub) => [
                    'id' => $sub->id,
                    'sublot_number' => $sub->sublot_number,
                    'quantity' => $sub->quantity,
                    'unit_of_measure' => $sub->unit_of_measure,
                    'status' => $sub->status,
                    'notes' => $sub->notes,
                ])->values(),
                'consumptions' => $consumptions,
            ],
        ]);
    }

    public function create()
    {
        return Inertia::render('admin/material-lots/Create', [
            'materials' => Material::orderBy('name')->get(['id', 'name']),
            'sources' => MaterialSource::orderBy('external_name')->get(['id', 'external_name']),
            'statuses' => MaterialLot::STATUSES,
        ]);
    }

    public function store(Request $request)
    {
        $data = $this->validateLot($request);
        if (in_array($data['status'], [MaterialLot::STATUS_RELEASED, MaterialLot::STATUS_CONSUMED], true)
            && (new MaterialLot($data))->isExpired()) {
            throw ValidationException::withMessages(['expiry_date' => '已过期的批次不能按已放行或已领用状态创建。']);
        }
        // On creation, available defaults to received unless explicitly given.
        $data['quantity_available'] = $data['quantity_available'] ?? $data['quantity_received'];
        $data['created_by_id'] = $request->user()?->id;

        MaterialLot::create($data);

        return $this->saved($request, redirect()->route('admin.material-lots.index'), __('Material lot created.'));
    }

    public function edit(MaterialLot $materialLot)
    {
        return Inertia::render('admin/material-lots/Edit', [
            'lot' => [
                'id' => $materialLot->id,
                'lot_number' => $materialLot->lot_number,
                'material_id' => $materialLot->material_id,
                'source_id' => $materialLot->source_id,
                'quantity_received' => $materialLot->quantity_received,
                'quantity_available' => $materialLot->quantity_available,
                'unit_of_measure' => $materialLot->unit_of_measure,
                'received_at' => $materialLot->received_at?->format('Y-m-d'),
                'manufacturing_date' => $materialLot->manufacturing_date?->format('Y-m-d'),
                'expiry_date' => $materialLot->expiry_date?->format('Y-m-d'),
                'status' => $materialLot->status,
                'supplier_lot_no' => $materialLot->supplier_lot_no,
                'supplier_reference' => $materialLot->supplier_reference,
            ],
            'materials' => Material::orderBy('name')->get(['id', 'name']),
            'sources' => MaterialSource::orderBy('external_name')->get(['id', 'external_name']),
            'statuses' => MaterialLot::STATUSES,
        ]);
    }

    public function update(Request $request, MaterialLot $materialLot)
    {
        $data = $this->validateLot($request, $materialLot);
        unset($data['quantity_available']);

        DB::transaction(function () use ($materialLot, $data) {
            $locked = MaterialLot::whereKey($materialLot->id)->lockForUpdate()->firstOrFail();

            if ($data['status'] !== $locked->status) {
                if (MaterialLotStopService::isStopped($locked->id)) {
                    throw ValidationException::withMessages([
                        'status' => '此批次有质量停用单，须从停用单本人签署放行。',
                    ]);
                }

                if ($locked->status === MaterialLot::STATUS_QUARANTINE) {
                    throw ValidationException::withMessages([
                        'status' => '隔离中的批次须通过质量放行流程解除隔离，不能直接修改状态。',
                    ]);
                }

                if ($locked->status === MaterialLot::STATUS_REJECTED) {
                    throw ValidationException::withMessages([
                        'status' => '已拒收批次为终态，不能变更状态。',
                    ]);
                }

                if ($locked->status === MaterialLot::STATUS_EXPIRED
                    && in_array($data['status'], [MaterialLot::STATUS_RELEASED, MaterialLot::STATUS_CONSUMED], true)) {
                    throw ValidationException::withMessages([
                        'status' => '已过期批次不能重新放行或转为已领用。',
                    ]);
                }

                if ($locked->status === MaterialLot::STATUS_RECEIVED
                    && in_array($data['status'], [MaterialLot::STATUS_RELEASED, MaterialLot::STATUS_CONSUMED], true)) {
                    throw ValidationException::withMessages([
                        'status' => '待检批次须通过检验判定或质量放行流程启用，不能直接修改为已放行。',
                    ]);
                }

                if ($data['status'] === MaterialLot::STATUS_RELEASED && $locked->isExpired()) {
                    throw ValidationException::withMessages([
                        'status' => '已过期批次不能修改为已放行。',
                    ]);
                }
            }

            $locked->update($data);
        }, 3);

        return $this->saved($request, redirect()->route('admin.material-lots.index'), __('Material lot updated.'));
    }

    /**
     * Soft-delete semantics: we never hard-delete a lot that has already been
     * partially consumed (the genealogy chain must remain intact). Instead, we
     * transition it to 'rejected'. Only an untouched lot can be removed.
     */
    public function destroy(MaterialLot $materialLot)
    {
        return DB::transaction(function () use ($materialLot) {
            $lot = MaterialLot::whereKey($materialLot->id)->lockForUpdate()->firstOrFail();
            $redirect = redirect()->route('admin.material-lots.index');
            if ($lot->quantity_received !== $lot->quantity_available) {
                return $redirect->with('error', __('Cannot delete a lot with recorded consumption. Mark it rejected instead.'));
            }
            if ($lot->consumptions()->exists()) {
                return $redirect->with('error', __('Cannot delete a lot referenced by batch genealogy.'));
            }
            if ($lot->warehouseStocks()->where('quantity', '!=', 0)->exists() || $lot->picks()->exists()
                || StockDocumentLine::where('material_lot_id', $lot->id)->whereHas('stockDocument',
                    fn ($query) => $query->whereIn('status', [StockDocument::STATUS_DRAFT, StockDocument::STATUS_POSTED]))->exists()
                || DB::table('execution_transfers')->where('material_lot_id', $lot->id)->exists()
                || SerialUnitComponent::where('material_lot_id', $lot->id)->whereNull('unbound_at')->exists()
                || SerialUnit::where('tenant_id', $lot->tenant_id)->whereIn('extra_data->received_lot_id', [$lot->id, (string) $lot->id])->exists()) {
                return $redirect->with('error', '该批次仍有仓存、单据、领料或序列号关联，不能删除。');
            }
            $lot->delete();

            return $redirect->with('success', __('Material lot deleted.'));
        });
    }

    /** Put a lot on quality hold (QUARANTINE), optionally against an issue. */
    public function hold(HoldMaterialLotRequest $request, MaterialLot $materialLot, MaterialHoldService $service)
    {
        $issue = $request->filled('issue_id') ? Issue::find($request->integer('issue_id')) : null;

        try {
            $service->hold($materialLot, $request->validated()['reason'], $request->user(), $issue);
        } catch (\DomainException $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }

        return redirect()->back()->with('success', __('Lot placed on hold.'));
    }

    /** Release a held lot back to RELEASED. */
    public function release(Request $request, MaterialLot $materialLot, MaterialHoldService $service)
    {
        try {
            $service->release($materialLot, $request->user());
        } catch (\DomainException $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }

        return redirect()->back()->with('success', __('Lot released.'));
    }

    /**
     * @return array<string, mixed>
     */
    private function validateLot(Request $request, ?MaterialLot $existing = null): array
    {
        $lotNumberRule = ['required', 'string', 'max:100'];
        // Uniqueness scoped to the current tenant. On update we exclude the row itself.
        $tenantId = $request->user()?->tenant_id;
        $unique = Rule::unique('material_lots', 'lot_number')
            ->where(fn ($q) => $tenantId ? $q->where('tenant_id', $tenantId) : $q);
        if ($existing) {
            $unique = $unique->ignore($existing->id);
        }
        $lotNumberRule[] = $unique;

        return $request->validate([
            'lot_number' => $lotNumberRule,
            'material_id' => ['required', 'integer', 'exists:materials,id'],
            'source_id' => ['nullable', 'integer', 'exists:material_sources,id'],
            'quantity_received' => ['required', 'numeric', 'min:0'],
            'quantity_available' => ['nullable', 'numeric', 'min:0'],
            'unit_of_measure' => ['required', 'string', 'max:20'],
            'received_at' => ['required', 'date'],
            'manufacturing_date' => ['nullable', 'date'],
            'expiry_date' => ['nullable', 'date', 'after_or_equal:manufacturing_date'],
            'status' => ['required', Rule::in(MaterialLot::STATUSES)],
            'supplier_lot_no' => ['nullable', 'string', 'max:100'],
            'supplier_reference' => ['nullable', 'string', 'max:255'],
            'source_container_no' => ['nullable', 'string', 'max:100'],
            'inspection_id' => ['nullable', 'integer', 'exists:inspections,id'],
        ]);
    }
}
