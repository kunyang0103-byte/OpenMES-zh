<?php

namespace App\Services\Execution;

use App\Models\Material;
use App\Models\ProductRevision;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\Workstation;
use App\Services\Execution\Testing\TestReportPolicy;
use App\Services\WorkOrder\WorkOrderService;
use Illuminate\Database\Query\Builder;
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
            $meta = app(RouteRequirements::class)->freeze($steps[$n]->config['traveler'] ?? [], (int) $steps[$n]->workstation->line_id);
            if ($meta) {
                $rules[$index]['traveler'] = $meta;
            }
            $report = $rule['test_report'] ?? null;
            unset($rules[$index]['test_report']);
            if ($report !== null) {
                Execution::require((bool) $rule['test'], '只能为测试工序配置报告与限值。');
                $rules[$index]['test_report'] = TestReportPolicy::freeze($report);
            }
        }
        Execution::require($checks !== [] && count($checks) === count(array_unique($checks)), '请填写不重复的 FQC 必检项。');
        DB::transaction(function () use ($revision, $rules, $checks, $actor) {
            ProductRevision::whereKey($revision->id)->lockForUpdate()->firstOrFail();
            Execution::require(! RouteDesignService::versions($revision->id)->exists(), '请在关联工艺模板中修改受控工艺路线。');
            $recipe = DB::table('execution_recipes')->where('product_revision_id', $revision->id)->lockForUpdate()->first();
            if ($recipe && json_decode($recipe->rules, true) == $rules && json_decode($recipe->fqc_checks, true) === array_values($checks)) {
                return;
            }
            DB::table('execution_recipes')->updateOrInsert(['product_revision_id' => $revision->id], [
                'rules' => Execution::json($rules), 'fqc_checks' => Execution::json(array_values($checks)),
                'configured_by' => $actor->id, 'quality_by' => null, 'updated_at' => now(),
            ]);
        });
    }

    public static function approvalFingerprint(object $recipe): string
    {
        return hash('sha256', Execution::json([$recipe->rules, $recipe->fqc_checks, $recipe->configured_by]));
    }

    public function approve(ProductRevision $revision, User $actor, ?string $reviewedRecipe = null): void
    {
        Execution::authorize($actor, Execution::QUALITY);
        Execution::require($revision->productType?->tenant_id === $actor->tenant_id, '产品不属于当前组织。');
        DB::transaction(function () use ($revision, $actor, $reviewedRecipe) {
            ProductRevision::whereKey($revision->id)->lockForUpdate()->firstOrFail();
            Execution::require(! RouteDesignService::versions($revision->id)->exists(), '请在关联工艺模板中审核受控工艺路线草稿。');
            $rule = DB::table('execution_recipes')->where('product_revision_id', $revision->id)->lockForUpdate()->firstOrFail();
            Execution::require(! $reviewedRecipe || hash_equals(self::approvalFingerprint($rule), $reviewedRecipe),
                '工艺规则已更新，请重新打开审核。');
            if ($rule->quality_by) {
                return;
            }
            Execution::require($rule->configured_by !== $actor->id, '工艺编制和质量确认须由不同人员操作。');
            DB::table('execution_recipes')->where('id', $rule->id)->update(['quality_by' => $actor->id, 'updated_at' => now()]);
        });
    }

    public static function managedProduct(?int $productId): bool
    {
        return $productId && self::managedProductIds()->where('product_type_id', $productId)->exists();
    }

    public static function managedRevisionIds(): Builder
    {
        return DB::table('execution_boms')->select('product_revision_id')
            ->union(DB::table('execution_route_versions')->where('version', '>', 0)->select('product_revision_id'));
    }

    public static function managedProductIds(): Builder
    {
        return DB::table('product_revisions')->whereIn('id', self::managedRevisionIds())->select('product_type_id');
    }

    /** A legacy pending batch is reusable only while its route is still unexecuted and matches the approved template. */
    public function reconcileAccepted(WorkOrder $order, ?User $actor, string $reason): WorkOrder
    {
        return DB::transaction(function () use ($order, $actor, $reason) {
            $locked = WorkOrder::lockForUpdate()->findOrFail($order->id);
            if ($locked->status !== WorkOrder::STATUS_ACCEPTED || $locked->execution_release_id || ! self::managedProduct($locked->product_type_id)) {
                return $locked;
            }
            $revision = $locked->productRevision()->first();
            Execution::require($locked->line_id && $revision?->product_type_id === $locked->product_type_id && $revision?->isReleased(),
                '请补齐受控工单的生产线及已发布产品版本后保存。');
            $workflow = app(WorkOrderService::class);
            $snapshot = $workflow->rebuildProcessSnapshot($locked->product_type_id, [$revision->process_template_id], $revision->id);
            ProductRevision::whereKey($revision->id)->lockForUpdate()->firstOrFail();
            $snapshot = $this->previewSnapshot($snapshot, $revision->id, $locked);
            Execution::require(! empty($snapshot['steps']), '所选版本没有可用的工艺路线。');
            Execution::require((float) $locked->produced_qty === 0.0 && ! $locked->serialUnits()->exists()
                && ! $locked->materialAllocations()->exists() && ! DB::table('stock_documents')->where('work_order_id', $locked->id)->where('status', 'posted')->exists(),
                '该工单已有实际生产或库存记录，请由工艺核对已执行范围后办理变更。');
            $expected = collect($snapshot['steps'])->keyBy('step_number');
            foreach ($locked->batches()->lockForUpdate()->get() as $batch) {
                $steps = $batch->steps()->lockForUpdate()->get();
                Execution::require($batch->status === 'PENDING' && (float) $batch->produced_qty === 0.0 && $steps->count() === $expected->count(),
                    '已有生产批次与所选版本或未开工状态不符，请由工艺核对。');
                foreach ($steps as $step) {
                    $row = $expected->get($step->step_number);
                    $untouched = in_array($step->status, ['PENDING', 'READY'], true) || ($step->status === 'SKIPPED' && $step->variant_group && ! $step->skip_reason);
                    Execution::require($row && $untouched && ! $step->started_at && ! $step->completed_at && ! $step->confirmed_at
                        && (float) $step->passed_qty === 0.0 && (float) $step->scrap_qty === 0.0 && (float) $step->rework_held_qty === 0.0
                        && $step->name === $row['name'] && (int) $step->workstation_id === (int) ($row['workstation_id'] ?? 0)
                        && $step->instruction === ($row['instruction'] ?? null) && (bool) $step->requires_confirmation === (bool) ($row['requires_confirmation'] ?? false)
                        && ($step->config ?? []) == ($row['config'] ?? []), '已有工序与发布版本不符或已经执行，请由工艺核对。');
                }
            }
            $locked->process_snapshot = $snapshot;
            $locked->execution_release_id = $this->release($locked, $revision, $actor, $reason);
            $locked->save();
            $workflow->syncBomSelection($locked, [$revision->process_template_id]);

            return $locked;
        });
    }

    public static function onlyManagedProducts(?int $tenant): bool
    {
        $active = \App\Models\ProductType::where('tenant_id', $tenant)->where('is_active', true);
        $managed = self::managedProductIds();

        return (clone $active)->exists() && ! $active->whereNotIn('id', $managed)->exists();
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

        return $this->persist($order, $revision, $actor, $reason, $this->prepare($order, $revision));
    }

    /** Resolve source records once when testing the same released revision against several lines. */
    public function preparationSource(ProductRevision $revision, ?array $orderSnapshot = null): array
    {
        $route = RouteDesignService::latest($revision->id);
        if ($route) {
            return ['route' => $route, 'frozen' => RouteDesignService::applicable($route), 'snapshot' => $orderSnapshot ?? $revision->processTemplate->toSnapshot()];
        }

        $erp = DB::table('execution_boms')->where('product_revision_id', $revision->id)->first();
        $rule = DB::table('execution_recipes')->where('product_revision_id', $revision->id)->whereNotNull('quality_by')->first();
        Execution::require($erp && $rule, '该版本缺 ERP 已发布 BOM 或质量已确认的工艺规则。');

        return ['route' => null, 'erp' => $erp, 'rule' => $rule, 'snapshot' => $revision->processTemplate->toSnapshot()];
    }

    /** Build and validate the release against the order's line without writing a release. */
    public function prepare(WorkOrder $order, ProductRevision $revision, ?array $source = null): array
    {
        $source ??= $this->preparationSource($revision, $order->process_snapshot);
        $route = $source['route'];
        if ($route) {
            $frozen = $source['frozen'];
            // Read both projections together so a concurrent master edit cannot split a release.
            $bomCount = count($frozen['bom']);
            $rows = $this->freezeBomTracking([...$frozen['bom'], ...($frozen['direct_bom'] ?? [])], $order->tenant_id);
            $frozen['bom'] = array_slice($rows, 0, $bomCount);
            if (isset($frozen['direct_bom'])) {
                $frozen['direct_bom'] = array_slice($rows, $bomCount);
            }
            $steps = RouteDesignService::assign($order, $frozen['steps']);
            $snapshot = $order->process_snapshot ?? $source['snapshot'];
            $order->process_snapshot = RouteDesignService::nativeSnapshot($snapshot, $frozen, $route, $steps);

            return $this->preparePreassembly($revision, [
                'route_title' => $frozen['title'], 'route_version' => (int) $route->version, 'route_version_id' => (int) $route->id,
                'bom_source' => $frozen['source'], 'bom_ref' => $frozen['source_ref'],
                'erp_ref' => $frozen['source'] === 'erp' ? $frozen['source_ref'] : null,
                'bom' => $frozen['bom'], 'steps' => $steps, 'fqc' => $frozen['fqc'],
                ...RouteRequirements::routeSop($frozen),
                ...(isset($frozen['end_mode']) ? ['end_mode' => $frozen['end_mode']] : []),
                ...(isset($frozen['graph']) ? ['graph' => $frozen['graph']] : []),
                ...(isset($frozen['direct_bom']) ? ['direct_bom' => $frozen['direct_bom']] : []),
            ]);
        }
        ['erp' => $erp, 'rule' => $rule, 'snapshot' => $snapshot] = $source;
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
                'ipqc_every' => (int) ($r['ipqc_every'] ?? 0), 'checks' => array_values($r['checks'] ?? []),
                'test_report' => $r['test_report'] ?? null];
        }
        usort($steps, fn ($a, $b) => $a['number'] <=> $b['number']);
        foreach ($steps as $i => $step) {
            if ($step['traveler']['pack_to_stock'] ?? false) {
                Execution::require($i > 0 && $i === count($steps) - 1 && ! $step['timed'] && ! $step['test'], '包装入库必须是质检之后的最后一道非计时工序。');
            }
        }
        $materials = json_decode($erp->materials, true, 512, JSON_THROW_ON_ERROR);
        Execution::require($steps !== [] && $materials !== [], 'ERP BOM 或工艺路线为空。');
        foreach ($materials as $m) {
            Execution::require(in_array($m['step'], array_column($steps, 'number'), true), 'ERP 物料没有对应的有效安装工序。');
        }
        $order->process_snapshot ??= $snapshot;

        return $this->preparePreassembly($revision, [
            'route_title' => $snapshot['template_name'], 'bom_source' => 'erp', 'bom_ref' => $erp->source_ref, 'erp_ref' => $erp->source_ref,
            'bom' => $this->freezeBomTracking($materials, $order->tenant_id), 'steps' => $steps,
            'fqc' => json_decode($rule->fqc_checks, true, 512, JSON_THROW_ON_ERROR),
        ]);
    }

    private function freezeBomTracking(array $rows, ?int $tenantId): array
    {
        $materials = Material::withTrashed()->where('tenant_id', $tenantId)->whereIn('id', array_column($rows, 'id'))
            ->get(['id', 'code', 'tracking_type'])->keyBy('id');

        return array_map(function (array $row) use ($materials) {
            $material = $materials->get($row['id']);
            $materialTracking = $material?->tracking_type ?? 'none';
            $explicitCapture = filled($row['capture_mode'] ?? null) ? (string) $row['capture_mode'] : null;
            if ($explicitCapture !== null && Execution::trackingRank($explicitCapture) > Execution::trackingRank($materialTracking)) {
                Execution::require(false, '物料 '.($row['code'] ?? $material?->code ?? $row['id']).' 主数据已不是'
                    .Execution::trackingLabel($explicitCapture).'件，请发布新工艺版本或修改物料主数据后再下达。');
            }
            $row['tracking_type'] = $materialTracking;
            $row['capture_mode'] = $explicitCapture ?? $materialTracking;

            return $row;
        }, $rows);
    }

    private function preparePreassembly(ProductRevision $revision, array $plan): array
    {
        if (! isset($plan['direct_bom']) && collect($plan['steps'])->contains(fn ($step) => ! empty($step['traveler']['stock_feeders']))) {
            [$plan['steps'], $plan['direct_bom']] = app(PreassemblyRequirements::class)->split($plan['bom'], $plan['steps'], $revision);
        }

        return $plan;
    }

    private function persist(WorkOrder $order, ProductRevision $revision, ?User $actor, string $reason, array $plan): int
    {
        $process = $order->process_snapshot;
        $process['bom'] = $this->nativeBom($plan['bom']);
        $order->process_snapshot = $process;
        $version = (int) DB::table('execution_releases')->where('work_order_id', $order->id)->max('version') + 1;
        $plan += ['version' => $version, 'revision' => $revision->revision_code];

        return DB::table('execution_releases')->insertGetId(['work_order_id' => $order->id, 'product_revision_id' => $revision->id,
            'version' => $version, 'plan' => Execution::json($plan), 'released_by' => $actor?->id, 'reason' => $reason, 'created_at' => now()]);
    }

    public function previewSnapshot(?array $snapshot, int $revisionId, ?WorkOrder $order = null): ?array
    {
        $route = RouteDesignService::latest($revisionId);
        if (! $route) {
            return $snapshot;
        }
        $design = RouteDesignService::applicable($route);
        $steps = $order ? RouteDesignService::assign($order, $design['steps']) : $design['steps'];
        $projected = RouteDesignService::nativeSnapshot($snapshot ?? [], $design, $route, $steps);
        $projected['bom'] = $this->nativeBom($design['bom']);

        return $projected;
    }

    private function nativeBom(array $materials): array
    {
        $master = Material::withTrashed()->whereIn('id', array_column($materials, 'id'))->get()->keyBy('id');

        return array_map(function ($row) use ($master) {
            $m = $master->get($row['id']);
            $materialTracking = $row['tracking_type'] ?? $m->tracking_type;
            $capture = $row['capture_mode'] ?? $materialTracking;

            return ['material_id' => $m->id, 'material_code' => $m->code, 'material_name' => $m->name, 'unit_of_measure' => $m->unit_of_measure,
                'tracking_type' => $capture, 'capture_mode' => $capture, 'material_tracking_type' => $materialTracking,
                'component_kind' => 'material', 'material_revision' => $row['revision'],
                'quantity_per_unit' => $row['qty'], 'scrap_percentage' => 0, 'consumed_at' => 'during', 'step_number' => $row['step'],
                ...(isset($row['issue_step']) ? ['issue_step_number' => (int) $row['issue_step']] : [])];
        }, $materials);
    }

    public function changeRemaining(int $id, ProductRevision $revision, string $reason, User $actor): void
    {
        Execution::authorize($actor, Execution::ENGINEER);
        DB::transaction(function () use ($id, $revision, $reason, $actor) {
            $o = Execution::order($id, $actor);
            Execution::require(! PreassemblyInventory::isBranchOrder($id), '预装批次已锁定支线版本，请另行下达新版本的预装批次。');
            Execution::require($o->execution_release_id && in_array($o->status, ['ACCEPTED', 'IN_PROGRESS'], true)
                && DB::table('execution_cards')->where('work_order_id', $id)->count() < $o->planned_qty, '没有尚未上线的设备可换版。');
            $snapshot = app(WorkOrderService::class)->rebuildProcessSnapshot($o->product_type_id, [$revision->process_template_id], $revision->id);
            $o->process_snapshot = $snapshot;
            $release = $this->release($o, $revision, $actor, $reason);
            foreach ($o->batches as $batch) {
                $issued = DB::table('execution_cards')->where('batch_id', $batch->id)->count();
                if ($batch->target_qty > $issued) {
                    $batch->update(['target_qty' => $issued, 'status' => $issued === 0 ? 'CANCELLED' : ($batch->produced_qty >= $issued ? 'DONE' : 'IN_PROGRESS')]);
                }
            }
            $o->forceFill(['execution_release_id' => $release, 'product_revision_id' => $revision->id,
                'snapshot_version' => Execution::plan($release)['version']])->saveQuietly();
        });
    }
}
