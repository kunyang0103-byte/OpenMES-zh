<?php

namespace App\Services\Execution;

use App\Models\ProductRevision;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\Workstation;
use App\Services\WorkOrder\WorkOrderService;
use Illuminate\Support\Facades\DB;

class ReleaseService
{
    public function configure(ProductRevision $revision, array $rules, array $checks, User $actor): void
    {
        Execution::authorize($actor, Execution::ENGINEER);
        Execution::require($revision->productType?->tenant_id === $actor->tenant_id, '产品不属于当前组织。');
        $template = $revision->processTemplate;
        Execution::require($revision->isReleased() && (bool) $template, '请选择已发布、已关联工艺模板的产品版本。');
        $steps = $template->steps->keyBy('step_number');
        Execution::require(count($rules) === $steps->count() && $steps->isNotEmpty(), '每道工序都需要一条工艺规则。');
        $seen = [];
        foreach ($rules as $index => $rule) {
            $n = (int) $rule['number'];
            Execution::require(isset($steps[$n]) && $steps[$n]->workstation_id && ! isset($seen[$n]), '工序编号重复、没有工位或不在模板内。');
            $seen[$n] = true;
            unset($rules[$index]['traveler']);
            $meta = app(RouteRequirements::class)->freeze($steps[$n]->config['traveler'] ?? [], (int)$steps[$n]->workstation->line_id);
            if ($meta) { $rules[$index]['traveler'] = $meta; }
        }
        Execution::require($checks !== [] && count($checks) === count(array_unique($checks)), '请填写不重复的 FQC 必检项。');
        DB::table('execution_recipes')->updateOrInsert(['product_revision_id' => $revision->id], [
            'rules' => Execution::json($rules), 'fqc_checks' => Execution::json(array_values($checks)),
            'configured_by' => $actor->id, 'quality_by' => null, 'updated_at' => now(),
        ]);
    }

    public function approve(ProductRevision $revision, User $actor): void
    {
        Execution::authorize($actor, Execution::QUALITY);
        Execution::require($revision->productType?->tenant_id === $actor->tenant_id, '产品不属于当前组织。');
        DB::transaction(function () use ($revision, $actor) {
            $rule = DB::table('execution_recipes')->where('product_revision_id', $revision->id)->lockForUpdate()->firstOrFail();
            Execution::require($rule->configured_by !== $actor->id, '工艺编制和质量确认须由不同人员操作。');
            DB::table('execution_recipes')->where('id', $rule->id)->update(['quality_by' => $actor->id, 'updated_at' => now()]);
        });
    }

    public static function managedProduct(?int $productId): bool
    {
        return $productId && DB::table('execution_boms')->join('product_revisions', 'product_revisions.id', '=', 'execution_boms.product_revision_id')
            ->where('product_revisions.product_type_id', $productId)->exists();
    }

    public function selectedTemplate(array $data): array
    {
        if (! self::managedProduct($data['product_type_id'] ?? null)) {
            return $data;
        }
        $revision = ProductRevision::where('product_type_id', $data['product_type_id'])->find($data['product_revision_id'] ?? 0);
        Execution::require($revision && $revision->isReleased() && $revision->process_template_id, '受控产品必须选择与该产品匹配、已发布的 BOM 和工艺版本。');
        Execution::require(empty($data['bom_template_ids']) || array_map('intval', $data['bom_template_ids']) === [(int) $revision->process_template_id], '所选 BOM 模板与已发布版本不符。');
        $data['bom_template_ids'] = [$revision->process_template_id];

        return $data;
    }

    public function release(WorkOrder $order, ProductRevision $revision, ?User $actor, string $reason = ''): int
    {
        Execution::require($order->product_type_id === $revision->product_type_id && $revision->isReleased(), '产品和已发布版本不匹配。');
        Execution::require((float) $order->planned_qty === floor((float) $order->planned_qty) && $order->planned_qty > 0
            && $order->line_id, '逐台工单需要整数计划量和生产线。');
        $erp = DB::table('execution_boms')->where('product_revision_id', $revision->id)->first();
        $rule = DB::table('execution_recipes')->where('product_revision_id', $revision->id)->whereNotNull('quality_by')->first();
        Execution::require($erp && $rule, '该版本缺 ERP 已发布 BOM 或质量已确认的工艺规则。');
        $snapshot = $revision->processTemplate->toSnapshot();
        $policies = collect(json_decode($rule->rules, true, 512, JSON_THROW_ON_ERROR))->keyBy('number');
        $steps = [];
        $variants = $order->selectedVariantSteps($snapshot['steps']);
        foreach ($snapshot['steps'] as $s) {
            if ($s['variant_group'] !== null && $variants[$s['variant_group']] != $s['step_number']) {
                continue;
            }
            $n = (int) $s['step_number'];
            $r = $policies->get($n);
            Execution::require($r && Workstation::whereKey($s['workstation_id'])->where('line_id', $order->line_id)->where('is_active', true)->exists(), '工艺有未配置或不属于本产线的工位。');
            $steps[] = ['number' => $n, 'name' => $s['name'], 'station' => (int) $s['workstation_id'],
                'instruction' => $s['instruction'], 'sop' => (bool) $s['requires_confirmation'], 'timed' => (bool) ($r['timed'] ?? false),
                'traveler' => $r['traveler'] ?? [],
                'test' => (bool) ($r['test'] ?? false), 'critical' => (bool) ($r['critical'] ?? false),
                'ipqc_every' => (int) ($r['ipqc_every'] ?? 0), 'checks' => array_values($r['checks'] ?? [])];
        }
        usort($steps, fn ($a, $b) => $a['number'] <=> $b['number']);
        foreach ($steps as $i => $step) {
            if ($step['traveler']['pack_to_stock'] ?? false) {
                Execution::require($i > 0 && $i===count($steps)-1 && ! $step['timed'] && ! $step['test'], '包装入库必须是质检之后的最后一道非计时工序。');
            }
        }
        $materials = json_decode($erp->materials, true, 512, JSON_THROW_ON_ERROR);
        Execution::require($steps !== [] && $materials !== [], 'ERP BOM 或工艺路线为空。');
        foreach ($materials as $m) {
            Execution::require(in_array($m['step'], array_column($steps, 'number'), true), 'ERP 物料没有对应的有效安装工序。');
        }
        // The native work-order screens must show the very same ERP quantities
        // and component versions as the unit station.
        $process = $order->process_snapshot ?? $snapshot;
        $process['bom'] = $this->nativeBom($materials);
        $order->process_snapshot = $process;
        $version = (int) DB::table('execution_releases')->where('work_order_id', $order->id)->max('version') + 1;
        $plan = ['route_title'=>$snapshot['template_name'], 'version' => $version, 'revision' => $revision->revision_code, 'erp_ref' => $erp->source_ref,
            'bom' => $materials, 'steps' => $steps, 'fqc' => json_decode($rule->fqc_checks, true, 512, JSON_THROW_ON_ERROR)];

        return DB::table('execution_releases')->insertGetId(['work_order_id' => $order->id, 'product_revision_id' => $revision->id,
            'version' => $version, 'plan' => Execution::json($plan), 'released_by' => $actor?->id, 'reason' => $reason, 'created_at' => now()]);
    }

    private function nativeBom(array $materials): array
    {
        $master = \App\Models\Material::whereIn('id', array_column($materials, 'id'))->get()->keyBy('id');

        return array_map(function ($row) use ($master) {
            $m = $master->get($row['id']);

            return ['material_id' => $m->id, 'material_code' => $m->code, 'material_name' => $m->name, 'unit_of_measure' => $m->unit_of_measure,
                'tracking_type' => $m->tracking_type, 'component_kind' => 'material', 'material_revision' => $row['revision'],
                'quantity_per_unit' => $row['qty'], 'scrap_percentage' => 0, 'consumed_at' => 'during', 'step_number' => $row['step']];
        }, $materials);
    }

    public function changeRemaining(int $id, ProductRevision $revision, string $reason, User $actor): void
    {
        Execution::authorize($actor, Execution::ENGINEER);
        DB::transaction(function () use ($id, $revision, $reason, $actor) {
            $o = Execution::order($id, $actor);
            Execution::require($o->execution_release_id && in_array($o->status, ['ACCEPTED', 'IN_PROGRESS'], true)
                && DB::table('execution_cards')->where('work_order_id', $id)->count() < $o->planned_qty, '没有尚未上线的设备可换版。');
            $release = $this->release($o, $revision, $actor, $reason);
            $snapshot = app(WorkOrderService::class)->rebuildProcessSnapshot($o->product_type_id, [$revision->process_template_id], $revision->id);
            $snapshot['bom'] = $this->nativeBom(Execution::plan($release)['bom']);
            foreach ($o->batches as $batch) {
                $issued = DB::table('execution_cards')->where('batch_id', $batch->id)->count();
                if ($batch->target_qty > $issued) {
                    $batch->update(['target_qty' => $issued, 'status' => $issued === 0 ? 'CANCELLED' : ($batch->produced_qty >= $issued ? 'DONE' : 'IN_PROGRESS')]);
                }
            }
            $o->forceFill(['execution_release_id' => $release, 'product_revision_id' => $revision->id,
                'snapshot_version' => Execution::plan($release)['version'], 'process_snapshot' => $snapshot])->saveQuietly();
        });
    }
}
