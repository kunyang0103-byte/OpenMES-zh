<?php

namespace App\Http\Requests;

use App\Models\Batch;
use App\Models\BatchStep;
use App\Models\LabelTemplate;
use App\Models\MaterialLot;
use App\Models\Pallet;
use App\Models\SerialUnit;
use App\Models\UnitCarton;
use App\Models\WorkOrder;
use App\Services\Auth\WorkbenchSession;
use App\Services\Execution\Execution;
use App\Services\Execution\ShiftSupport;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Shared by single labels, the pallet packing list and both batch print entry points. */
class PrintMultipleLabelsRequest extends FormRequest
{
    public function authorize(): bool
    {
        $actor = $this->user();
        if (! $actor || WorkbenchSession::invalidateIfLoginDisabled($this, $actor)
            || $actor->isWorkstationAccount() || $actor->force_password_change) {
            return false;
        }

        // A query parameter must never change the permission required by a single-label route.
        $materialLot = $this->isMethodSafe()
            ? $this->routeIs('packaging.labels.material-lot.*')
            : $this->input('type') === LabelTemplate::TYPE_MATERIAL_LOT;
        if ($materialLot) {
            return $actor->hasAnyRole(['Admin', 'Supervisor', 'Warehouse Manager', 'Operator'])
                || $actor->hasAnyPermission(['receiving.receive', 'warehouse.issue', 'warehouse.inventory', 'tab:warehouse',
                    Execution::QUALITY, 'inspections.perform', 'inspections.disposition']);
        }

        return $actor->hasAnyRole(['Admin', 'Supervisor', 'Operator'])
            || $actor->hasAnyPermission(['view work orders', Execution::OPERATE, Execution::QUALITY, Execution::SHIP]);
    }

    public function ensureVisible(Model $target): void
    {
        abort_unless($this->visibleQuery($target::class)->whereKey($target->getKey())->exists(), 404);
    }

    /** Reject the whole print job if even one requested record is outside the actor's scope. */
    public function visibleItems(string $model, array $ids): Collection
    {
        $ids = array_unique(array_map('intval', $ids));
        $items = $this->visibleQuery($model)->whereKey($ids)->get();
        abort_unless($items->count() === count($ids), 404);

        return $items;
    }

    private function visibleQuery(string $model): Builder
    {
        $actor = $this->user();
        if ($model === MaterialLot::class) {
            return MaterialLot::where('tenant_id', $actor->tenant_id);
        }

        $orders = WorkOrder::where('tenant_id', $actor->tenant_id);
        $shipping = in_array($model, [Pallet::class, UnitCarton::class], true)
            && ($actor->hasAnyRole(['Admin', 'Supervisor']) || $actor->checkPermissionTo(Execution::SHIP));
        if (! $shipping) {
            $selectedLine = $this->hasSession() ? $this->session()->get('selected_line_id') : null;
            if (is_numeric($selectedLine) && ! $actor->hasAnyRole(['Admin', 'Supervisor']) && ! $actor->lines()->exists()) {
                $orders->where('line_id', (int) $selectedLine);
            } else {
                app(ShiftSupport::class)->constrainOrders($orders, $actor);
            }
        }

        $orderIds = (clone $orders)->select('id');
        // Legacy units and containers may be independent of any work order.
        $visibleOrder = fn ($q) => $q->whereIn('work_order_id', $orderIds)->orWhereNull('work_order_id');
        $targets = match ($model) {
            WorkOrder::class => $orders,
            Batch::class => Batch::whereIn('work_order_id', $orderIds),
            BatchStep::class => BatchStep::whereIn('batch_id', Batch::whereIn('work_order_id', $orderIds)->select('id')),
            SerialUnit::class, Pallet::class, UnitCarton::class => $model::where('tenant_id', $actor->tenant_id)
                ->where($visibleOrder),
        };
        if (in_array($model, [Pallet::class, SerialUnit::class], true)) {
            // Batches have no tenant scope, so a linked batch must share the visible order.
            $orderColumn = $targets->qualifyColumn('work_order_id');
            $targets->where(fn ($q) => $q->whereNull('batch_id')
                ->orWhereHas('batch', fn ($batch) => $batch->whereColumn('batches.work_order_id', $orderColumn)));
        } elseif ($model === UnitCarton::class) {
            $targets->where(fn ($q) => $q->whereNull('pallet_id')
                ->orWhereHas('pallet', fn ($pallet) => $pallet->where('tenant_id', $actor->tenant_id)->where($visibleOrder)));
        }

        return $targets;
    }

    public function rules(): array
    {
        if ($this->isMethodSafe()) {
            return [];
        }

        return [
            'type' => ['bail', 'required', 'string', Rule::in(array_keys(LabelTemplate::TYPES))],
            'format' => ['required', Rule::in(['pdf', 'zpl'])],
            // The controller picks the generator by `type`, so an explicit
            // template must be of that same type — reject mismatches here.
            'template_id' => [
                'nullable',
                'integer',
                Rule::exists('label_templates', 'id')->where('tenant_id', $this->user()->tenant_id)
                    ->whereNull('deleted_at')->where('type', is_string($this->input('type')) ? $this->input('type') : ''),
            ],
            'ids' => 'required|array|min:1|max:200',
            'ids.*' => 'required|integer|min:1',
        ];
    }
}
