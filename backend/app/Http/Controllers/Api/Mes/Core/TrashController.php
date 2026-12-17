<?php

namespace App\Http\Controllers\Api\Mes\Core;

use App\Http\Controllers\Api\Mes\Concerns\RespondsWithMesJson;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Mes\Core\TrashRequest;
use App\Models\EngineeringDocument;
use App\Models\LinesideStocktake;
use App\Models\LinesideWarehouse;
use App\Models\User;
use App\Models\WorkstationType;
use App\Support\AccountRights;
use App\Support\SoftDeleteRegistry;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class TrashController extends Controller
{
    use RespondsWithMesJson;

    private const MAX_ROWS = 100;

    // 表名 => [中文名称, 归属列、父关系或特殊规则]。父关系逐层递归，包含已删除的祖先。
    private const TYPES = [
        'downtime_reasons' => ['停机原因', 'tenant_id'],
        'scrap_reasons' => ['报废原因', 'global'],
        'unit_aliases' => ['计量单位别名', 'tenant_id'],
        'cost_sources' => ['成本来源', 'global'],
        'workstation_types' => ['工位类型', 'tenant_key'],
        'subassemblies' => ['子装配件', 'optional'],
        'issue_types' => ['问题类型', 'tenant_id'],
        'issue_actions' => ['问题措施', 'issue'],
        'line_statuses' => ['产线状态', 'optional'],
        'lot_sequences' => ['发号规则', 'tenant_id'],
        'view_templates' => ['视图模板', 'global'],
        'label_templates' => ['标签模板', 'tenant_id'],
        'custom_field_definitions' => ['自定义字段', 'tenant_id'],
        'integration_configs' => ['集成配置', 'tenant_id'],
        'csv_import_mappings' => ['导入映射', 'user'],
        'shifts' => ['班次', 'optional'],
        'changeover_rules' => ['换线规则', 'tenant_id'],
        'inspection_plans' => ['检验计划', 'tenant_id'],
        'priority_rules' => ['优先级规则', 'global'],
        'product_revisions' => ['产品版本', 'productType'],
        'engineering_documents' => ['工程文档', 'entity'],
        'customers' => ['客户', 'global'],
        'companies' => ['公司', 'global'],
        'workers' => ['车间工人', 'tenant_id'],
        'employee_activities' => ['员工活动', 'tenant_id'],
        'users' => ['用户账号', 'tenant_id'],
        'product_types' => ['产品', 'tenant_id'],
        'process_templates' => ['工艺模板', 'tenant_id'],
        'template_steps' => ['工艺步骤', 'processTemplate'],
        'template_step_outputs' => ['步骤产出', 'processTemplate'],
        'template_step_media' => ['步骤媒体', 'processTemplate'],
        'template_step_checklist_items' => ['步骤检查项', 'processTemplate'],
        'batch_step_checklist_completions' => ['批次步骤检查记录', 'batchStep'],
        'batch_step_output_values' => ['批次步骤产出值', 'batchStep'],
        'batch_step_documents' => ['批次步骤文档', 'batchStep'],
        'bom_items' => ['物料清单明细', 'processTemplate'],
        'quality_check_templates' => ['质检模板', 'tenant_id'],
        'quality_control_triggers' => ['质控触发器', 'optional'],
        'quality_control_tasks' => ['质控任务', 'optional'],
        'process_template_photos' => ['工艺模板图片', 'processTemplate'],
        'process_segments' => ['工艺段', 'tenant_id'],
        'materials' => ['物料', 'tenant_id'],
        'material_lots' => ['物料批次', 'tenant_id'],
        'material_sublots' => ['物料子批次', 'parentLot'],
        'lines' => ['产线', 'tenant_id'],
        'lineside_warehouses' => ['线边仓', 'tenant_id'],
        'lineside_stocktakes' => ['线边仓盘点单', 'lineside_warehouse'],
        'lineside_stocktake_lines' => ['线边仓盘点明细', 'lineside_stocktake'],
        'workstations' => ['工位', 'tenant_id'],
        'workstation_devices' => ['工位设备', 'line'],
        'line_view_columns' => ['产线视图列', 'line'],
        'work_orders' => ['生产工单', 'tenant_id'],
        'work_order_eans' => ['工单条码', 'workOrder'],
        'batches' => ['生产批次', 'workOrder'],
        'batch_steps' => ['批次步骤', 'batch'],
        'batch_step_time_entries' => ['批次步骤工时', 'batchStep'],
        'rework_operations' => ['返工工序', 'workOrder'],
        'additional_costs' => ['附加成本', 'workOrder'],
        'scrap_entries' => ['报废记录', 'workOrder'],
        'work_order_shift_entries' => ['工单班次记录', 'workOrder'],
        'execution_shift_staffing' => ['班次配员', 'tenant_id'],
        'issues' => ['生产问题', 'workOrder'],
        'pallets' => ['托盘', 'tenant_id'],
        'shipments' => ['发运单', 'tenant_id'],
        'shipment_items' => ['发运明细', 'shipment'],
        'shipment_scans' => ['发运扫描记录', 'shipment'],
        'planning_insight_acknowledgements' => ['计划提醒确认', 'tenant_id'],
        'attachments' => ['附件', 'tenant_id'],
        'warehouses' => ['仓库', 'tenant_id'],
        'stock_documents' => ['库存单据', 'tenant_id'],
        'stock_document_lines' => ['库存单据明细', 'stockDocument'],
        'execution_material_vouchers' => ['领料凭证', 'tenant_id'],
        'execution_material_voucher_lines' => ['领料凭证明细', 'voucher'],
        'execution_bad_part_cases' => ['不良件记录', 'tenant_id'],
        'execution_defect_codes' => ['缺陷代码', 'tenant_id'],
        'tools' => ['工具', 'optional'],
        'maintenance_events' => ['维护事件', 'optional'],
        'maintenance_schedules' => ['维护计划', 'optional'],
        'machine_connections' => ['设备连接', 'tenant_id'],
        'modbus_connections' => ['Modbus 连接', 'connection'],
        'mqtt_connections' => ['MQTT 连接', 'machineConnection'],
        'opcua_connections' => ['OPC UA 连接', 'connection'],
        'machine_topics' => ['设备主题', 'machineConnection'],
        'topic_mappings' => ['主题映射', 'topic'],
        'machine_tags' => ['设备点位', 'connection'],
        'webhooks' => ['事件回调', 'tenant_id'],
        'api_keys' => ['接口密钥', 'tenant_id'],
    ];

    private const OPTIONAL_PARENTS = [
        'shifts' => ['line'],
        'line_statuses' => ['line'],
        'subassemblies' => ['productType'],
        'tools' => ['workstationType'],
        'maintenance_events' => ['line', 'workstation', 'tool', 'schedule'],
        'maintenance_schedules' => ['line', 'workstation', 'tool'],
        'quality_control_triggers' => ['template', 'line', 'workstation', 'productType'],
        'quality_control_tasks' => ['trigger', 'workOrder', 'batch', 'workstation', 'line', 'issue'],
    ];

    public function index(TrashRequest $request): JsonResponse
    {
        $selected = $request->validated('type');
        $term = trim((string) $request->validated('q'));
        $tenantId = $request->user()->tenant_id;
        $registry = SoftDeleteRegistry::all();
        abort_if($selected !== null && ! isset($registry[$selected]), 404);

        $counts = $labels = $items = [];
        foreach ($registry as $type => $class) {
            $labels[$type] = self::TYPES[$type][0] ?? '其他记录';
            $query = $this->owned($class::onlyTrashed(), $tenantId);
            $include = $selected === null || $selected === $type;
            if ($term === '') {
                $count = $query->count();
                if (! $count) {
                    continue;
                }
                $counts[$type] = $count;
                if (! $include) {
                    continue;
                }
            }

            // 先匹配再截取，避免搜索不到较早删除的记录。
            $rows = $query->with(['deletedBy' => fn ($user) => $user->select('id', 'name')->where('tenant_id', $tenantId)])
                ->orderByDesc('deleted_at')->orderByDesc('id')->lazy(self::MAX_ROWS);
            $matches = 0;
            foreach ($rows as $row) {
                $label = SoftDeleteRegistry::labelFor($row);
                $deletedBy = $row->deletedBy?->name;
                if ($term !== '' && mb_stripos($label, $term) === false && mb_stripos((string) $deletedBy, $term) === false) {
                    continue;
                }
                if ($term !== '') {
                    $counts[$type] = ($counts[$type] ?? 0) + 1;
                    if (! $include || $matches >= self::MAX_ROWS) {
                        continue;
                    }
                }
                $items[] = [
                    'type' => $type, 'type_label' => $labels[$type], 'id' => $row->getKey(),
                    'label' => $label, 'deleted_at' => $row->deleted_at?->toIso8601String(), 'deleted_by' => $deletedBy,
                ];
                if (++$matches >= self::MAX_ROWS && $term === '') {
                    break;
                }
            }
        }

        return $this->ok([
            'items' => collect($items)->sortByDesc('deleted_at')->take(self::MAX_ROWS)->values(),
            'counts' => (object) $counts, 'type_labels' => $labels, 'selected_type' => $selected,
        ]);
    }

    public function restore(TrashRequest $request, string $type, int $id): JsonResponse
    {
        $class = SoftDeleteRegistry::modelFor($type);
        abort_unless($class, 404);
        $actor = $request->user();

        try {
            DB::transaction(function () use ($class, $id, $actor) {
                $row = $this->owned($class::onlyTrashed(), $actor->tenant_id)
                    ->whereKey($id)->lockForUpdate()->firstOrFail();
                abort_if($row instanceof User && ! AccountRights::mayManage($actor, $row), 403);
                abort_if($row instanceof WorkstationType && ! $row->isOwnedBy($actor->tenant_id), 403);
                $this->checkCascade($row, $actor->tenant_id);
                $row->restore();
            }, 3);
        } catch (UniqueConstraintViolationException) {
            return $this->fail('', '恢复失败：当前已存在相同编码或名称的有效记录，请先处理冲突后再恢复。');
        }

        return $this->ok(['type' => $type, 'id' => $id], '已恢复该记录及随其删除的关联记录。');
    }

    // SoftDeletesWithAudit 按外键和删除时间级联，子表可能另有归属（如共享班次下的工单记录）。
    // 只检查将随本次操作恢复的记录，归属不符时整体回滚。
    private function checkCascade(Model $row, ?int $tenantId): void
    {
        foreach ($row->softDeleteCascades() as [$class, $foreignKey]) {
            $class::onlyTrashed()->where($foreignKey, $row->getKey())
                ->where('deleted_at', '>=', $row->deleted_at)->select('id', 'deleted_at')->lockForUpdate()
                ->chunkById(200, function ($children) use ($class, $tenantId) {
                    $owned = $this->owned($class::onlyTrashed(), $tenantId)->whereKey($children->modelKeys());
                    abort_unless($owned->count() === $children->count(), 404);
                    foreach ($children as $child) {
                        $this->checkCascade($child, $tenantId);
                    }
                });
        }
    }

    private function owned(Builder $query, ?int $tenantId): Builder
    {
        $table = $query->getModel()->getTable();
        $owner = self::TYPES[$table][1] ?? null;
        $parent = fn (Builder $related) => $this->owned($related->withTrashed(), $tenantId);

        // 这些明细同时存有租户列，父单和明细必须同时归属当前租户。
        if (in_array($table, ['shipment_items', 'shipment_scans', 'execution_material_voucher_lines'], true)) {
            $query->where('tenant_id', $tenantId);
        }

        return match ($owner) {
            'tenant_id' => $query->where('tenant_id', $tenantId),
            'lineside_warehouse' => $query->where('tenant_id', $tenantId)->whereIn('lineside_warehouse_id',
                LinesideWarehouse::withTrashed()->where('tenant_id', $tenantId)->select('id')),
            'lineside_stocktake' => $query->where('tenant_id', $tenantId)->whereIn('stocktake_id',
                $this->owned(LinesideStocktake::withTrashed(), $tenantId)->select('id')),
            'tenant_key' => $query->where('tenant_key', $tenantId ?? 0),
            'global' => $tenantId === null ? $query : $query->whereIn('id', []),
            'optional' => $this->optionalParents($query, self::OPTIONAL_PARENTS[$table], $tenantId),
            'entity' => $query->where(function (Builder $owners) use ($tenantId) {
                foreach (EngineeringDocument::ENTITY_TYPES as $key => $class) {
                    $ids = $this->owned($class::withTrashed(), $tenantId)->select('id');
                    $owners->orWhere(fn ($q) => $q->where('entity_type', $key)->whereIn('entity_id', $ids));
                }
            }),
            null => $query->whereIn('id', []), // 未审核归属的扩展表默认不可见。
            default => $query->whereHas($owner, $parent),
        };
    }

    // 有多个可选归属时，每个非空外键都必须匹配。只有单工厂可以管理无归属的记录。
    private function optionalParents(Builder $query, array $relations, ?int $tenantId): Builder
    {
        $keys = [];
        foreach ($relations as $relation) {
            $key = $query->getModel()->{$relation}()->getForeignKeyName();
            $keys[] = $key;
            $query->where(fn ($q) => $q->whereNull($key)->orWhereHas($relation,
                fn ($parent) => $this->owned($parent->withTrashed(), $tenantId)));
        }
        if ($tenantId !== null) {
            $query->where(function ($q) use ($keys) {
                foreach ($keys as $key) {
                    $q->orWhereNotNull($key);
                }
            });
        }

        return $query;
    }
}
