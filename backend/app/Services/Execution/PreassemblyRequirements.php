<?php

namespace App\Services\Execution;

use App\Models\ProductRevision;
use App\Models\Workstation;
use Illuminate\Support\Facades\DB;

class PreassemblyRequirements
{
    public function branch(array $feeder, ?int $tenant): array
    {
        $revision = ProductRevision::selectable()->where('revision_code', $feeder['revision'])
            ->whereHas('productType', fn ($q) => $q->where('tenant_id', $tenant)->where('code', $feeder['item_code'])->where('is_active', true))
            ->with('processTemplate.steps', 'productType')->first();
        $station = Workstation::whereKey($feeder['station'])->where('is_active', true)
            ->whereHas('line', fn ($q) => $q->where('is_active', true)->where('tenant_id', $tenant))->first();
        $bom = $revision ? DB::table('execution_boms')->where('product_revision_id', $revision->id)->first() : null;
        $recipe = $revision ? DB::table('execution_recipes')->where('product_revision_id', $revision->id)->whereNotNull('quality_by')->first() : null;
        $first = $revision?->processTemplate?->steps->sortBy('step_number')->first();
        Execution::require($revision && $revision->productType->code === $feeder['item_code'] && $revision->revision_code === $feeder['revision']
            && ($revision->productType->isCountedInPieces() || in_array($revision->productType->unit_of_measure, ['件', '套', '个', '台'], true))
            && $station && $bom && $recipe
            && $first && ! $first->variant_group && (int) $first->workstation_id === (int) $station->id,
            '预装件 '.$feeder['item_code'].' '.$feeder['revision'].' 须有按件生产的已发布 ERP BOM、质量已批准工艺及匹配的支线首工位。');
        $rules = json_decode($recipe->rules, true, 512, JSON_THROW_ON_ERROR);
        Execution::require(! collect($rules)->contains(fn ($rule) => ! empty($rule['traveler']['stock_feeders'])), '预装件支线不能再配置通用预装需求。');
        Execution::require(! collect($rules)->contains(fn ($rule) => $rule['traveler']['pack_to_stock'] ?? false), '预装支线应在交接位报交接，不走成品包装入库。');

        return [$revision, $station, json_decode($bom->materials, true, 512, JSON_THROW_ON_ERROR)];
    }

    /** Freeze branch identity and deduct the exact quantities accounted for by branch production. */
    public function split(array $bom, array $steps, ProductRevision $main): array
    {
        $direct = $bom;
        $moduleRows = [];
        foreach ($steps as $stepIndex => $step) {
            foreach ($step['traveler']['stock_feeders'] ?? [] as $feederIndex => $feeder) {
                [$branch, , $inputs] = $this->branch($feeder, $main->productType->tenant_id);
                Execution::require($branch->id !== $main->id, '整机版本不能作为自身的预装件。');
                Execution::require((int) $feeder['station'] !== $step['station'] && ! ($step['traveler']['pack_to_stock'] ?? false),
                    '预装支线应使用独立工位，并在包装入库前并入主线。');
                $expanded = ($feeder['bom_mode'] ?? 'module') === 'expanded';
                $rows = $expanded
                    ? $inputs
                    : [['code' => $feeder['item_code'], 'revision' => $feeder['revision'], 'qty' => 1]];
                $covered = [];
                foreach ($rows as $row) {
                    $qty = $this->milli($row['qty']) * (int) $feeder['quantity'];
                    $index = collect($direct)->search(fn ($item) => $item['code'] === $row['code'] && $item['revision'] === $row['revision']
                        && (int) $item['step'] === $step['number']);
                    Execution::require($index !== false && $this->milli($direct[$index]['qty']) >= $qty,
                        '预装件 '.$feeder['item_code'].' 的 '.$row['code'].' 与并入工序 ERP BOM 的版本或数量不符。');
                    $direct[$index]['qty'] = ($this->milli($direct[$index]['qty']) - $qty) / 1000;
                    if (! $expanded) {
                        $moduleRows[$index] = $row['code'];
                    }
                    $covered[] = ['code' => $row['code'], 'revision' => $row['revision'], 'qty' => $qty / 1000];
                }
                $steps[$stepIndex]['traveler']['stock_feeders'][$feederIndex] = [
                    ...$feeder, 'product_revision_id' => $branch->id, 'covered_bom' => $covered,
                ];
            }
        }
        foreach ($moduleRows as $index => $code) {
            Execution::require($this->milli($direct[$index]['qty']) === 0, '模组 '.$code.' 的通用预装应装数必须与 ERP 模组行完全一致。');
        }

        return [$steps, array_values(array_filter($direct, fn ($row) => $this->milli($row['qty']) > 0))];
    }

    public function slot(int $release, int $step, string $key): array
    {
        $current = Execution::step(Execution::plan($release), $step);
        $feeder = collect($current['traveler']['stock_feeders'] ?? [])->firstWhere('key', $key);
        Execution::require((bool) $feeder, '工单锁定版本中没有此通用预装需求。');

        return $feeder;
    }

    private function milli(float $quantity): int
    {
        return (int) round($quantity * 1000);
    }
}
