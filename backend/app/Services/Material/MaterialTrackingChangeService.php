<?php

namespace App\Services\Material;

use App\Models\AuditLog;
use App\Models\Material;
use App\Models\MaterialAllocation;
use App\Models\MaterialLot;
use App\Models\MaterialSublot;
use App\Models\MaterialTrackingChange;
use App\Models\SerialUnit;
use App\Models\User;
use App\Models\WorkOrder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

class MaterialTrackingChangeService
{
    private const RANK = ['none' => 0, 'batch' => 1, 'serial' => 2];

    private const LABELS = ['none' => '无需追溯', 'batch' => '批次', 'serial' => '序列号'];

    private const SOURCES = [
        'manual' => '手动修改', 'batch' => '批量修改', 'erp_import' => 'ERP 主数据导入',
        'admin' => '管理后台', 'api_v1' => 'V1 接口',
    ];

    private const WARNINGS = [
        'active_lots_count' => '在库批次',
        'available_sublots_count' => '可用子批次',
        'serial_units_count' => '序列号记录',
        'open_voucher_lines_count' => '未结发料单行',
        'running_batch_allocations_count' => '在制批次分配',
        'pending_receipts_count' => '待上架收货记录',
        'draft_routes_count' => '引用物料的工艺草稿',
        'published_routes_exceeding_target_count' => '采集要求高于目标的已发布工艺',
    ];

    /** Set only on a short-lived copy for a single locked batch. */
    private array $lockedBatchImpacts = [];

    public function historyItem(MaterialTrackingChange $change): array
    {
        return [
            ...$change->only('id', 'material_id', 'from_type', 'to_type', 'reason', 'source', 'impact', 'performed_by'),
            'from_label' => self::LABELS[$change->from_type] ?? ($change->from_type === 'lot' ? '批次' : '历史追溯方式'),
            'to_label' => self::LABELS[$change->to_type],
            'source_label' => self::SOURCES[$change->source],
            'performed_at' => $change->performed_at->toISOString(),
            'performer_name' => $change->performer?->name,
        ];
    }

    public function impact(Material $material, string $toType): array
    {
        return $this->lockedBatchImpacts[$material->id] ?? $this->impacts(collect([$material]), $toType)[0];
    }

    public function batchImpact(Collection $materials, string $toType): array
    {
        $changed = $materials->filter(fn (Material $row) => $row->tracking_type !== $toType);
        $items = $this->impacts($changed, $toType);
        $totals = array_fill_keys(array_keys(self::WARNINGS), 0);
        $totals['active_lots_qty'] = 0.0;
        $hasImpact = false;
        foreach ($items as $item) {
            $hasImpact = $hasImpact || $item['has_impact'];
            foreach ($totals as $key => $value) {
                $totals[$key] += $item['counts'][$key];
            }
        }
        $totals['active_lots_qty'] = round($totals['active_lots_qty'], 4);

        return [
            'to_type' => $toType, 'affected_count' => count($items), 'has_impact' => $hasImpact,
            'totals' => $totals, 'items' => $items,
        ];
    }

    /** Aggregate a whole selection at once, including a single pass over the tenant's route JSON. */
    private function impacts(Collection $materials, string $toType): array
    {
        if ($materials->isEmpty()) {
            return [];
        }
        $tenantId = $materials->first()->tenant_id;
        if ($materials->contains(fn (Material $row) => $row->tenant_id !== $tenantId)) {
            throw new LogicException('只能同时检查同一组织的物料。');
        }
        $ids = $materials->pluck('id');
        $lots = MaterialLot::where('tenant_id', $tenantId)->whereIn('material_id', $ids)
            ->whereNotIn('status', [MaterialLot::STATUS_CONSUMED, MaterialLot::STATUS_REJECTED, MaterialLot::STATUS_EXPIRED])
            ->where('quantity_available', '>', 0)
            ->selectRaw('material_id, count(*) as cnt, sum(quantity_available) as qty')
            ->groupBy('material_id')->get()->keyBy('material_id');

        $sublots = MaterialSublot::join('material_lots as lot', 'lot.id', '=', 'material_sublots.parent_lot_id')
            ->where('lot.tenant_id', $tenantId)->whereIn('lot.material_id', $ids)->whereNull('lot.deleted_at')
            ->where('material_sublots.status', MaterialSublot::STATUS_AVAILABLE)
            ->selectRaw('lot.material_id, count(*) as cnt')->groupBy('lot.material_id')->pluck('cnt', 'material_id');

        $units = SerialUnit::where('tenant_id', $tenantId)->whereIn('material_id', $ids)
            ->selectRaw('material_id, status, count(*) as cnt')->groupBy('material_id', 'status')
            ->orderBy('status')->get()->groupBy('material_id');

        $lines = DB::table('execution_material_voucher_lines as l')
            ->join('execution_material_vouchers as v', 'v.id', '=', 'l.voucher_id')
            ->join('work_orders as wo', 'wo.id', '=', 'v.work_order_id')
            ->where('l.tenant_id', $tenantId)->where('v.tenant_id', $tenantId)->where('wo.tenant_id', $tenantId)
            ->whereIn('l.material_id', $ids)
            ->whereNull('l.deleted_at')->whereNull('v.deleted_at')->whereNull('wo.deleted_at')
            ->whereNotIn('v.status', ['closed', 'cancelled'])->whereNotIn('wo.status', WorkOrder::TERMINAL_STATUSES)
            ->selectRaw('l.material_id, count(*) as cnt')->groupBy('l.material_id')->pluck('cnt', 'material_id');

        $allocations = MaterialAllocation::heldByRunningBatches()->where('tenant_id', $tenantId)
            ->whereIn('material_id', $ids)->selectRaw('material_id, count(*) as cnt')
            ->groupBy('material_id')->pluck('cnt', 'material_id');

        $receipts = DB::table('purchase_receipts as pr')
            ->join('purchase_order_lines as pol', 'pol.id', '=', 'pr.purchase_order_line_id')
            ->where('pr.tenant_id', $tenantId)->where('pol.tenant_id', $tenantId)
            ->whereNull('pr.put_away_at')->whereIn('pol.material_id', $ids)
            ->selectRaw('pol.material_id, count(*) as cnt')->groupBy('pol.material_id')->pluck('cnt', 'material_id');

        [$drafts, $published] = $this->routeCounts($tenantId, $ids, $toType);
        $results = [];
        foreach ($materials as $material) {
            $id = $material->id;
            $byStatus = $units->get($id, collect())->pluck('cnt', 'status')->map(fn ($n) => (int) $n)->all();
            $counts = [
                'active_lots_count' => (int) ($lots[$id]->cnt ?? 0),
                'active_lots_qty' => round((float) ($lots[$id]->qty ?? 0), 4),
                'available_sublots_count' => (int) ($sublots[$id] ?? 0),
                'serial_units_count' => array_sum($byStatus),
                'serial_units_by_status' => $byStatus,
                'open_voucher_lines_count' => (int) ($lines[$id] ?? 0),
                'running_batch_allocations_count' => (int) ($allocations[$id] ?? 0),
                'pending_receipts_count' => (int) ($receipts[$id] ?? 0),
                'draft_routes_count' => $drafts[$id] ?? 0,
                'published_routes_exceeding_target_count' => $published[$id] ?? 0,
            ];
            $items = [];
            foreach (self::WARNINGS as $key => $label) {
                if ($counts[$key] > 0) {
                    $items[] = ['key' => $key, 'label' => $label, 'count' => $counts[$key], 'level' => 'warning'];
                }
            }
            $results[] = [
                'material_id' => $id, 'material_code' => $material->code, 'material_name' => $material->name,
                'from_type' => $material->tracking_type, 'to_type' => $toType,
                'changed' => $material->tracking_type !== $toType, 'has_impact' => $items !== [],
                'counts' => $counts, 'items' => $items,
            ];
        }

        return $results;
    }

    private function routeCounts(?int $tenantId, Collection $ids, string $toType): array
    {
        $wanted = $ids->flip();
        $drafts = $published = [];
        $routes = DB::table('execution_route_versions as rv')
            ->join('product_revisions as r', 'r.id', '=', 'rv.product_revision_id')
            ->join('product_types as p', 'p.id', '=', 'r.product_type_id')
            ->leftJoin('execution_boms as b', fn ($join) => $join->on('b.product_revision_id', '=', 'r.id')
                ->where('rv.version', 0)->where('rv.source', 'erp'))
            ->where('p.tenant_id', $tenantId)->whereNull('p.deleted_at')->whereNull('r.deleted_at')
            ->where(function ($query) use ($toType) {
                $query->where('rv.version', 0);
                if ($toType !== 'serial') {
                    $query->orWhere(fn ($versions) => $versions->where('rv.version', '>', 0)
                        ->whereNotExists(fn ($newer) => $newer->select('id')->from('execution_route_versions as newer')
                            ->whereColumn('newer.product_revision_id', 'rv.product_revision_id')
                            ->whereColumn('newer.version', '>', 'rv.version')));
                }
            })
            ->select('rv.version', 'b.materials')
            ->selectRaw('case when rv.version = 0 then rv.definition else rv.frozen end as payload')
            ->cursor();

        foreach ($routes as $route) {
            $draft = (int) $route->version === 0;
            $bom = json_decode($route->payload ?? '{}', true, flags: JSON_THROW_ON_ERROR)['bom'] ?? [];
            if ($draft && $route->materials !== null) {
                $bom = array_merge($bom, json_decode($route->materials, true, flags: JSON_THROW_ON_ERROR));
            }
            // A material can occur at multiple steps, but each route counts only once.
            $seen = [];
            foreach ($bom as $row) {
                $id = (int) ($row['id'] ?? 0);
                if ($draft && preg_match('/^m([0-9]+)_s/', $row['key'] ?? '', $match)) {
                    $id = (int) $match[1];
                }
                if (! $wanted->has($id) || isset($seen[$id])) {
                    continue;
                }
                if ($draft) {
                    $drafts[$id] = ($drafts[$id] ?? 0) + 1;
                } elseif ((self::RANK[$row['capture_mode'] ?? ''] ?? 0) > self::RANK[$toType]) {
                    $published[$id] = ($published[$id] ?? 0) + 1;
                } else {
                    continue;
                }
                $seen[$id] = true;
            }
        }

        return [$drafts, $published];
    }

    /** Check all locked rows before the first save and reuse that exact snapshot in each ledger entry. */
    public function changeBatch(Collection $locked, string $toType, string $reason, User $actor, bool $confirmed): void
    {
        $impact = $this->batchImpact($locked, $toType);
        $this->requireConfirmation($impact, $confirmed, 'confirm_impact');

        // Never retain another transaction's preflight on the injected service (including under Octane).
        $batch = clone $this;
        $batch->lockedBatchImpacts = array_column($impact['items'], null, 'material_id');
        foreach ($locked as $material) {
            $batch->change(
                $material, $toType, $reason, 'batch', $actor,
                requireConfirmIfImpacted: true, confirmed: $confirmed, reasonErrorKey: 'reason',
            );
        }
    }

    private function requireConfirmation(array $impact, bool $confirmed, string $key): void
    {
        if ($impact['has_impact'] && ! $confirmed) {
            throw ValidationException::withMessages([$key => '该物料有在库或在制影响，请确认后再提交。']);
        }
    }

    /** The caller owns the transaction and must lock the material before comparing its current type. */
    public function change(
        Material $locked,
        string $toType,
        string $reason,
        string $source,
        ?User $actor,
        bool $requireConfirmIfImpacted = false,
        bool $confirmed = false,
        string $confirmErrorKey = 'confirm_impact',
        string $reasonErrorKey = 'tracking_reason',
    ): ?MaterialTrackingChange {
        if ($locked->tracking_type === $toType) {
            return null;
        }
        $reason = trim($reason);
        if ($reason === '') {
            throw ValidationException::withMessages([$reasonErrorKey => '修改追溯方式须填写原因。']);
        }
        if (DB::transactionLevel() === 0) {
            throw new LogicException('请在事务中锁定物料后修改追溯方式。');
        }
        $impact = $this->impact($locked, $toType);
        if ($requireConfirmIfImpacted) {
            $this->requireConfirmation($impact, $confirmed, $confirmErrorKey);
        }
        $from = $locked->tracking_type;
        $locked->tracking_type = $toType;
        $locked->save();

        $change = MaterialTrackingChange::create([
            'tenant_id' => $locked->tenant_id, 'material_id' => $locked->id,
            'from_type' => $from, 'to_type' => $toType, 'reason' => $reason,
            'source' => $source, 'impact' => $impact,
            'performed_by' => $actor?->id, 'performed_at' => now(),
        ]);
        AuditLog::create([
            'tenant_id' => $locked->tenant_id, 'user_id' => $actor?->id,
            'action' => 'material.tracking_type_changed', 'entity_type' => Material::class, 'entity_id' => $locked->id,
            'before_state' => ['tracking_type' => $from],
            'after_state' => ['tracking_type' => $toType, 'reason' => $reason, 'source' => $source, 'impact' => $impact['counts']],
        ]);

        return $change;
    }
}
