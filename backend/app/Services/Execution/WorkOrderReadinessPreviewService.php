<?php

namespace App\Services\Execution;

use App\Models\Material;
use App\Models\User;
use App\Models\WorkOrder;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Validation\ValidationException;

class WorkOrderReadinessPreviewService
{
    public function __construct(
        private WorkOrderPlanService $planning,
        private ReleaseService $release,
        private MaterialPrepListService $prep,
        private SubstituteApprovals $substitutes,
    ) {}

    public function preview(User $actor, int $revisionId, int $quantity, ?int $lineId): array
    {
        abort_unless(WorkOrderPlanService::canPlan($actor), 403);
        $revision = $this->planning->revisions($actor)->with('processTemplate.steps.workstation')->findOrFail($revisionId);
        $lines = $this->planning->availableLines($actor)->when($lineId !== null, fn ($q) => $q->whereKey($lineId))
            ->orderBy('code')->orderBy('id')->pluck('id');
        $lineError = ['line_id' => '未找到有权限且与该版本兼容的生产线。'];
        if ($lines->isEmpty()) {
            throw ValidationException::withMessages($lineError);
        }
        $source = $this->release->preparationSource($revision);
        foreach ($lines as $id) {
            $order = (new WorkOrder)->forceFill(['tenant_id' => $actor->tenant_id, 'line_id' => $id, 'planned_qty' => $quantity]);
            try {
                $plan = $this->release->prepare($order, $revision, $source);
            } catch (ValidationException) {
                continue;
            }

            return ['revision_id' => $revisionId, 'quantity' => $quantity, 'line_id' => $id,
                ...$this->estimate($plan, $actor->tenant_id, $revisionId, $quantity)];
        }

        throw ValidationException::withMessages($lineError);
    }

    private function estimate(array $plan, ?int $tenant, int $revision, int $quantity): array
    {
        $bom = collect(Execution::directBom($plan))->filter(fn ($line) => Execution::requiresMaterialBinding($line)
            || (($line['supply_mode'] ?? null) === 'factory_consumable' && $line['qty'] > 0))
            ->sortBy(fn ($line) => [Execution::issueStep($line), (int) $line['step']]);
        $names = Material::withTrashed()->where('tenant_id', $tenant)->whereIn('id', $bom->pluck('id'))->pluck('name', 'id');
        $approvals = $this->substitutes->permanentForPlan($tenant, $revision, $plan);
        $stock = $this->prep->availableStock($tenant, $bom->pluck('id')->merge($approvals->pluck('actual_material_id'))->unique()->all());
        $steps = collect($plan['steps'])->keyBy('number');
        $demand = $requiredByLine = $remaining = $available = [];
        foreach ($stock as $key => $balance) {
            $available[$key] = $balance['total'];
        }
        foreach ($bom as $i => $line) {
            $key = Execution::json([$line['id'], $line['revision']]);
            $requiredByLine[$i] = $remaining[$i] = BigDecimal::of($line['qty'])->multipliedBy($quantity)->toScale(4, RoundingMode::HalfUp);
            $demand[$key] = ($demand[$key] ?? BigDecimal::zero())->plus($remaining[$i]);
        }

        // Reserve primary demand across the whole order. Only surplus physical stock
        // may be converted, once, and only for a step covered by a permanent approval.
        $uncovered = $demand;
        foreach ($bom as $i => $line) {
            $key = Execution::json([$line['id'], $line['revision']]);
            $primary = $available[$key] ?? BigDecimal::zero();
            foreach ($approvals as $approval) {
                $gap = BigDecimal::min($remaining[$i], $uncovered[$key]->minus($primary));
                if (! $gap->isPositive()) {
                    break;
                }
                if ((int) $approval->step_no !== (int) $line['step'] || (int) $approval->primary_material_id !== (int) $line['id']
                    || $approval->primary_revision !== $line['revision']) {
                    continue;
                }
                $actual = Execution::json([$approval->actual_material_id, $approval->actual_revision]);
                $surplus = ($available[$actual] ?? BigDecimal::zero())->minus($demand[$actual] ?? 0);
                if (! $surplus->isPositive()) {
                    continue;
                }
                $credit = BigDecimal::min($gap, $surplus->multipliedBy((string) $approval->primary_quantity)
                    ->dividedBy((string) $approval->actual_quantity, 4, RoundingMode::Down));
                $consumed = $credit->multipliedBy((string) $approval->actual_quantity)
                    ->dividedBy((string) $approval->primary_quantity, 4, RoundingMode::Up);
                $available[$actual] = $available[$actual]->minus($consumed);
                $remaining[$i] = $remaining[$i]->minus($credit);
                $uncovered[$key] = $uncovered[$key]->minus($credit);
            }
        }

        $groups = [];
        $binding = $consumables = 0;
        foreach ($bom as $i => $line) {
            $number = $line['step'];
            $key = Execution::json([$line['id'], $line['revision']]);
            $required = $requiredByLine[$i];
            $alternative = $required->minus($remaining[$i]);
            $balance = $available[$key] ?? BigDecimal::zero();
            $short = BigDecimal::max(0, $remaining[$i]->minus($balance));
            $available[$key] = BigDecimal::max(0, $balance->minus($remaining[$i]));
            $groups[$number] ??= ['step_no' => $number, 'step_name' => $steps[$number]['name'] ?? null,
                'step_stage' => $steps[$number]['stage'] ?? null, 'ready_count' => 0, 'shortage_count' => 0, 'items' => []];
            $groups[$number][$short->isPositive() ? 'shortage_count' : 'ready_count']++;
            if ($short->isPositive()) {
                Execution::requiresMaterialBinding($line) ? $binding++ : $consumables++;
            }
            $issueStepNo = isset($line['issue_step']) && (int) $line['issue_step'] !== (int) $number ? (int) $line['issue_step'] : null;
            $groups[$number]['items'][] = [
                'material_id' => $line['id'], 'material_code' => $line['code'], 'material_name' => $names->get($line['id']),
                'material_revision' => $line['revision'], 'supply_mode' => $line['supply_mode'] ?? 'factory_bind',
                'issue_step_no' => $issueStepNo, 'issue_step_name' => $issueStepNo === null ? null : ($steps[$issueStepNo]['name'] ?? null),
                'required_qty' => $required->toFloat(), 'order_required_qty' => $demand[$key]->toFloat(),
                'warehouse_available_qty' => $balance->plus($alternative)->toFloat(), 'substitute_qty' => $alternative->toFloat(),
                'shortage_qty' => $short->toFloat(), 'status' => $short->isPositive() ? 'warehouse_shortage' : 'ready',
            ];
        }

        return ['is_ready' => $binding + $consumables === 0, 'total_items' => $bom->count(),
            'shortage_items_count' => $binding + $consumables, 'binding_shortage_count' => $binding,
            'consumable_shortage_count' => $consumables, 'steps' => array_values($groups)];
    }
}
