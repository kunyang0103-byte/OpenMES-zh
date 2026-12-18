<?php

namespace App\Services\Material;

use App\Models\BomItem;
use App\Models\Material;
use App\Models\ProcessTemplate;
use App\Models\ProductRevision;
use App\Models\TemplateStep;
use App\Models\Workstation;
use App\Services\Execution\RouteDesignService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TemplateBomSyncService
{
    private const PRIORITY = [
        BomItem::SUPPLY_SUPPLIER_PROVIDED => 1,
        BomItem::SUPPLY_FACTORY_CONSUMABLE => 2,
        BomItem::SUPPLY_FACTORY_BIND => 3,
    ];

    public function __construct(private readonly BomExplosionService $explosion) {}

    /** The caller holds the template row lock for the entire transaction. */
    public function syncFromSnapshot(
        ProcessTemplate $template,
        ProductRevision $revision,
        string $source,
        ?int $version = null,
        string $mode = 'merge',
        bool $allowEmpty = false,
    ): array {
        if ($revision->product_type_id !== $template->product_type_id || (int) $revision->process_template_id !== (int) $template->id) {
            throw ValidationException::withMessages(['revision_id' => '所选产品版本未关联当前工艺模板。']);
        }
        if (! in_array($source, ['erp', 'trial'], true)) {
            throw ValidationException::withMessages(['source' => '请选择 ERP 或试制路线快照。']);
        }
        if (! in_array($mode, ['merge', 'replace'], true)) {
            throw ValidationException::withMessages(['mode' => '请选择合并更新或全量覆盖物料行。']);
        }

        // Descending version order prefers a published route and falls back to draft zero.
        $routes = RouteDesignService::versions($revision->id)->where('source', $source)->where('version', '>=', 0)->latest('version');
        $sourceLabel = "产品版本 {$revision->revision_code} · ";
        if ($source === 'erp') {
            $record = DB::table('execution_boms')->where('product_revision_id', $revision->id)->first();
            if (! $record) {
                throw ValidationException::withMessages(['revision_id' => '所选产品版本没有 ERP BOM 快照。']);
            }
            $route = $routes->first();
            $definition = $route ? RouteDesignService::definition($route) : [];
            $routeSteps = $route && $route->version > 0 && $route->frozen
                ? (RouteDesignService::frozen($route)['steps'] ?? $definition['steps'] ?? [])
                : ($definition['steps'] ?? []);
            // Only the definition retains the ERP key when a route reassigns an installation step.
            $overrides = collect($definition['bom'] ?? [])->pluck('supply_mode', 'key');
            $rows = array_map(function (array $row) use ($overrides) {
                $key = 'm'.self::materialId($row).'_s'.($row['step'] ?? '');
                $override = $overrides->get($key);

                return filled($override) ? [...$row, 'supply_mode' => $override] : $row;
            }, json_decode($record->materials, true, 512, JSON_THROW_ON_ERROR));
            $resolvedVersion = null;
            $sourceLabel .= "ERP BOM（{$record->source_ref}）";
        } else {
            $route = $routes->when($version !== null, fn ($query) => $query->where('version', $version))->first();
            if (! $route) {
                throw ValidationException::withMessages(['version' => '所选产品版本没有试制路线 BOM。']);
            }
            ['steps' => $routeSteps, 'rows' => $rows] = self::trialSnapshot($route);
            $resolvedVersion = (int) $route->version;
            $sourceLabel .= $resolvedVersion === 0 ? '试制路线草稿' : "试制路线 V{$resolvedVersion}";
        }

        return $this->syncRows($template, $rows, $mode, $allowEmpty, $routeSteps) + [
            'source' => $source, 'revision_id' => $revision->id, 'version' => $resolvedVersion, 'source_label' => $sourceLabel,
        ];
    }

    /** Called inside the ERP snapshot import transaction. */
    public function syncFromErpRowsIfEmpty(ProcessTemplate $template, array $items): ?array
    {
        $template = ProcessTemplate::whereKey($template->id)->where('tenant_id', $template->tenant_id)->lockForUpdate()->first();
        if (! $template || $template->bomItems()->exists()) {
            return null;
        }

        return $this->syncRows($template, $items, 'merge', allowEmpty: true);
    }

    /** Reuse the same step resolution for the snapshot preview and the write. */
    public static function trialRows(object $route): array
    {
        return self::trialSnapshot($route)['rows'];
    }

    private static function trialSnapshot(object $route): array
    {
        $draft = (int) $route->version === 0;
        $snapshot = $draft ? RouteDesignService::definition($route) : RouteDesignService::frozen($route);
        $steps = collect($snapshot['steps'] ?? [])->keyBy($draft ? 'id' : 'number');

        $rows = array_map(function (array $row) use ($draft, $steps) {
            $key = $row[$draft ? 'step_id' : 'step'] ?? null;
            $step = $key === null ? null : $steps->get($key);
            $issueKey = $row[$draft ? 'issue_step_id' : 'issue_step'] ?? null;
            $issueStep = $issueKey === null ? null : $steps->get($issueKey);
            $issueNumber = $draft ? ($issueStep['number'] ?? $row['issue_step'] ?? null) : $issueKey;
            $stepNumber = $draft ? ($step['number'] ?? $row['step'] ?? null) : $key;
            // Published plans already encode binding by omission. Only draft rows follow live tracking.
            $mode = $row['supply_mode'] ?? null;

            return [
                ...$row,
                'step' => $stepNumber,
                'step_name' => $step['name'] ?? $row['step_name'] ?? null,
                ...($issueNumber !== null && $issueNumber !== $stepNumber ? [
                    'issue_step' => $issueNumber,
                    'issue_step_name' => $issueStep['name'] ?? null,
                ] : []),
                'supply_mode' => filled($mode) ? $mode : ($draft ? null : BomItem::SUPPLY_FACTORY_BIND),
            ];
        }, $snapshot['bom'] ?? []);

        return ['steps' => $snapshot['steps'] ?? [], 'rows' => $rows];
    }

    public static function materialId(array $row): ?int
    {
        $id = $row['id'] ?? $row['material_id'] ?? null;
        if (! is_int($id) && ! is_string($id)) {
            return null;
        }

        return filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: null;
    }

    /** The template lock serializes inserts. Existing steps, including manual edits, always win. */
    private function syncTemplateSteps(ProcessTemplate $template, array $routeSteps): array
    {
        $steps = $template->steps()->get(['id', 'step_number', 'name', 'kind', 'workstation_id'])->keyBy('step_number');
        $missing = [];
        foreach ($routeSteps as $step) {
            $number = (int) ($step['number'] ?? $step['step_number'] ?? 0);
            if ($number < 1 || $steps->has($number) || isset($missing[$number])) {
                continue;
            }
            $station = $step['station'] ?? $step['station_id'] ?? $step['workstation_id'] ?? null;
            $missing[$number] = [
                'step_number' => $number,
                'name' => trim($step['name'] ?? '') ?: "工序 {$number}",
                'kind' => TemplateStep::KIND_PRODUCTION,
                'workstation_id' => filter_var($station, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: null,
            ];
        }
        ksort($missing, SORT_NUMERIC);
        // Also mask inaccessible workstation IDs on legacy steps without writing back to those steps.
        $stationIds = array_filter([...$steps->pluck('workstation_id')->all(), ...array_column($missing, 'workstation_id')]);
        $stations = $stationIds ? Workstation::where('tenant_id', $template->tenant_id)
            ->whereHas('line', fn ($lines) => $lines->where('tenant_id', $template->tenant_id))
            ->whereIn('id', array_unique($stationIds))->orderBy('id')
            ->when($missing, fn ($query) => $query->sharedLock())->pluck('id', 'id') : collect();
        foreach ($missing as $number => $attributes) {
            $attributes['workstation_id'] = $stations->get($attributes['workstation_id']);
            // template_steps inherits tenant ownership through process_template_id.
            $steps->put($number, $template->steps()->create($attributes));
        }

        $byNumber = $steps->sortKeys()->map(fn (TemplateStep $step) => [
            ...$step->only('id', 'step_number', 'name', 'kind'),
            'workstation_id' => $stations->get($step->workstation_id),
        ]);

        return [$byNumber, count($missing)];
    }

    private function aggregate(ProcessTemplate $template, array $rows, Collection $materials, Collection $steps): array
    {
        $byName = $steps->groupBy(fn ($step) => self::normalizeName($step['name']))
            ->filter(fn ($group, $name) => $name !== '' && $group->count() === 1)
            ->map(fn ($group) => $group->first()['step_number']);

        $skipped = ['missing_material' => 0, 'cycle' => 0, 'zero_qty' => 0];
        $cycles = [];
        $items = [];
        foreach ($rows as $row) {
            $id = self::materialId($row);
            $material = $materials->get($id);
            if (! $material) {
                $skipped['missing_material']++;

                continue;
            }
            $cycles[$id] ??= $this->explosion->wouldCreateCycle($template, $material);
            if ($cycles[$id]) {
                $skipped['cycle']++;

                continue;
            }
            $automatic = blank($row['supply_mode'] ?? null);
            $rowMode = $automatic ? BomService::defaultSupplyMode($row['capture_mode'] ?? $material->tracking_type) : $row['supply_mode'];
            $qty = is_numeric($row['qty'] ?? null) ? (float) $row['qty'] : 0.0;
            $supplierQty = is_numeric($row['supplier_qty'] ?? null) ? (float) $row['supplier_qty'] : 0.0;
            if ($rowMode === BomItem::SUPPLY_SUPPLIER_PROVIDED && $qty <= 0 && $supplierQty > 0) {
                $qty = $supplierQty;
            }
            if ($qty <= 0) {
                $skipped['zero_qty']++;

                continue;
            }

            $items[$id] ??= [
                'quantity_per_unit' => 0, 'snapshot_steps' => [], 'supply_mode' => null, 'automatic' => true, 'sort_order' => count($items),
            ];
            $items[$id]['automatic'] = $items[$id]['automatic'] && $automatic;
            $items[$id]['quantity_per_unit'] += $qty;
            $number = (int) ($row['step'] ?? $byName->get(self::normalizeName($row['step_name'] ?? '')));
            if ($number > 0) {
                $items[$id]['snapshot_steps'][$number] ??= [
                    'step_number' => $number,
                    'step_name' => $row['step_name'] ?? $steps->get($number)['name'] ?? "工序 {$number}",
                    'qty' => 0,
                ];
                $items[$id]['snapshot_steps'][$number]['qty'] += $qty;
            }
            if ((self::PRIORITY[$rowMode] ?? 0) > (self::PRIORITY[$items[$id]['supply_mode']] ?? 0)) {
                $items[$id]['supply_mode'] = $rowMode;
            }
        }
        foreach ($items as $id => $fields) {
            // Leave automatic rows live and keep any existing engineer preset on a later sync.
            if ($fields['automatic']) {
                unset($items[$id]['supply_mode']);
            }
            unset($items[$id]['automatic']);
            $quantity = round($fields['quantity_per_unit'], 4);
            if ($quantity > 99999999.9999) {
                throw ValidationException::withMessages(['bom' => '同一物料的合计用量不能超过 99999999.9999。']);
            }
            $items[$id]['quantity_per_unit'] = max(0.0001, $quantity);
        }

        return [$items, $skipped];
    }

    private function syncRows(ProcessTemplate $template, array $rows, string $mode, bool $allowEmpty, array $routeSteps = []): array
    {
        [$steps, $stepsCreated] = $this->syncTemplateSteps($template, $routeSteps);
        $materialIds = array_unique(array_filter(array_map(self::materialId(...), $rows)));
        $materials = Material::where('tenant_id', $template->tenant_id)->whereIn('id', $materialIds)->get()->keyBy('id');
        [$items, $skipped] = $this->aggregate($template, $rows, $materials, $steps);
        if (! $items && ! $allowEmpty) {
            throw ValidationException::withMessages(['bom' => '所选快照中没有可同步的有效物料行。']);
        }

        $created = $updated = $removed = 0;
        $syncedIds = [];
        $stepMap = $steps->pluck('id', 'step_number');
        $existing = $template->bomItems()->whereNotNull('material_id')->get()->keyBy('material_id');
        foreach ($items as $id => $fields) {
            $item = $existing->get($id);
            $breakdown = $fields['snapshot_steps'];
            unset($fields['snapshot_steps']);
            $extra = $item?->extra_data ?? [];
            unset($extra['snapshot_steps']);
            $fields['template_step_id'] = count($breakdown) === 1 ? $stepMap->get(array_key_first($breakdown)) : null;
            if (count($breakdown) > 1) {
                ksort($breakdown, SORT_NUMERIC);
                $extra['snapshot_steps'] = array_map(fn ($step) => [
                    ...$step, 'qty' => round($step['qty'], 4),
                ], array_values($breakdown));
            }
            $fields['extra_data'] = $extra ?: null;
            if ($item) {
                $item->update($fields);
                $updated++;
            } else {
                $item = $template->bomItems()->create([
                    ...$fields, 'material_id' => $id, 'per' => BomItem::PER_UNIT,
                    'scrap_percentage' => $materials->get($id)->default_scrap_percentage ?? 0, 'consumed_at' => 'start',
                ]);
                $created++;
            }
            $syncedIds[] = $item->id;
        }
        if ($items && $mode === 'replace') {
            $stale = $existing->whereNull('product_type_id')->whereNotIn('material_id', array_keys($items));
            $stale->each->delete();
            $removed = $stale->count();
        }

        return compact('created', 'updated', 'removed', 'skipped') + [
            'synced_ids' => $syncedIds,
            'steps_created' => $stepsCreated,
            'steps' => $steps->values()->all(),
        ];
    }

    private static function normalizeName(string $name): string
    {
        return mb_strtolower(preg_replace('/[\s（）()·_-]+/u', '', $name));
    }
}
