<?php

namespace App\Services\Execution;

use App\Models\Material;
use App\Models\User;
use App\Models\WorkOrder;
use Brick\Math\BigRational;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class SubstituteApprovals
{
    public function register(WorkOrder $order, array $data, User $actor): void
    {
        Execution::authorize($actor, Execution::ENGINEER);
        $releaseId = (int) $order->execution_release_id;
        $release = $this->release($order, $releaseId);
        $plan = $this->plan($release);
        $line = $this->line($plan, (int) $data['step_no'], (int) $data['primary_material_id'], $data['primary_revision'] ?? null);
        Execution::require((bool) $line, '主料和版本必须属于该工序锁定的 BOM。');
        $actual = Material::where('tenant_id', $order->tenant_id)->where('code', $data['actual_material_code'])->where('is_active', true)->first();
        Execution::require((bool) $actual, '请先在工程物料主数据登记并启用替代料号。');
        $revision = $data['actual_revision'] ?? null;
        Execution::require($actual->id !== (int) $line['id'] || $revision !== $line['revision'], '替代料号及版本不能与主料完全相同。');
        $temporary = $data['scope'] === 'order';
        Execution::require(! $temporary || ! empty($data['valid_until']), '临时替代必须填写有效期截止日期。');
        $step = Execution::step($plan, (int) $data['step_no']);
        DB::table('execution_substitute_approvals')->insert([
            'tenant_id' => $order->tenant_id,
            'product_revision_id' => $release->product_revision_id,
            'temporary_release_id' => $temporary ? $releaseId : null,
            'plan_fingerprint' => $this->fingerprint($plan),
            'step_no' => (int) $data['step_no'],
            'primary_material_id' => $line['id'],
            'primary_revision' => $line['revision'],
            'actual_material_id' => $actual->id,
            'actual_revision' => $revision,
            'primary_quantity' => $data['primary_quantity'],
            'actual_quantity' => $data['actual_quantity'],
            'valid_from' => $data['valid_from'],
            'valid_until' => $data['valid_until'] ?? null,
            'reason' => $data['reason'],
            'engineering_reference' => $data['engineering_reference'],
            'engineering_by' => $actor->id,
            'requires_quality' => $step['critical'] || $data['requires_quality'],
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function confirmQuality(WorkOrder $order, int $approvalId, string $reference, User $actor): void
    {
        Execution::authorize($actor, Execution::QUALITY);
        $row = $this->scoped($order, (int) $order->execution_release_id)->where('id', $approvalId)->lockForUpdate()->firstOrFail();
        Execution::require($row->requires_quality && (int) $row->engineering_by !== $actor->id
            && ! $row->revoked_at && (! $row->valid_until || $row->valid_until >= today()->toDateString()),
            '须由另一位质量人员确认有效的关键替代记录。');
        if (! $row->quality_by) {
            DB::table('execution_substitute_approvals')->where('id', $approvalId)->update([
                'quality_by' => $actor->id, 'quality_reference' => $reference, 'quality_at' => now(), 'updated_at' => now(),
            ]);
        } else {
            Execution::require($row->quality_reference === $reference, '质量依据已记录，不能直接修改。');
        }
    }

    public function revoke(WorkOrder $order, int $approvalId, string $reason, User $actor): void
    {
        abort_unless(Execution::can($actor, Execution::ENGINEER) || Execution::can($actor, Execution::QUALITY), 403);
        $row = $this->scoped($order, (int) $order->execution_release_id)->where('id', $approvalId)->lockForUpdate()->firstOrFail();
        if (! $row->revoked_at) {
            DB::table('execution_substitute_approvals')->where('id', $approvalId)->update([
                'revoked_at' => now(), 'revoked_by' => $actor->id, 'revocation_reason' => $reason, 'updated_at' => now(),
            ]);
        }
    }

    public function list(WorkOrder $order, int $releaseId, bool $includeInactive = false): Collection
    {
        $release = $this->release($order, $releaseId);
        $plan = $this->plan($release);
        $steps = collect($plan['steps'] ?? [])->keyBy(fn (array $step) => (int) $step['number']);
        $rows = $this->scopedRelease($order, $release, $plan)->orderByDesc('id')->get();
        $materials = Material::withTrashed()->where('tenant_id', $order->tenant_id)->whereIn('id', $rows->pluck('actual_material_id')->merge($rows->pluck('primary_material_id')))
            ->get(['id', 'code', 'is_active', 'deleted_at'])->keyBy('id');

        return $rows->map(function ($row) use ($materials, $steps) {
            $primary = $materials->get($row->primary_material_id);
            $actual = $materials->get($row->actual_material_id);
            $step = $steps->get((int) $row->step_no);
            $row->usable = $this->active($row) && $actual?->is_active && ! $actual->trashed();
            $row->step_name = filled($step['name'] ?? null) ? trim((string) $step['name']) : null;
            $row->label = ($row->step_name ?? ('工序 '.$row->step_no)).' · '.$primary?->code.' '.($row->primary_revision ?? '无版号')
                .' → '.$actual?->code.' '.($row->actual_revision ?? '无版号')
                .' · '.(float) $row->primary_quantity.' : '.(float) $row->actual_quantity
                .' · '.($row->temporary_release_id ? '本工单' : '长期');

            return $row;
        })->filter(fn ($row) => $includeInactive || $row->usable)->values();
    }

    public function dispatchOptions(WorkOrder $order): Collection
    {
        $ongoing = DB::table('execution_cards as c')->join('serial_units as u', 'u.id', '=', 'c.serial_unit_id')
            ->where('c.work_order_id', $order->id)->whereNull('c.completed_at')
            ->whereNotIn('u.status', \App\Models\SerialUnit::TERMINAL_STATUSES)->select('c.release_id');
        $releases = DB::table('execution_releases')->where('work_order_id', $order->id)
            ->where(fn ($query) => $query->where('id', $order->execution_release_id)->orWhereIn('id', $ongoing))
            ->orderByDesc('version')->get(['id', 'version']);

        return $releases->flatMap(fn ($release) => $this->list($order, $release->id)->map(fn ($row) => [
            'value' => Execution::json(['approval_id' => $row->id, 'release_id' => $release->id]),
            'label' => '工单锁版 '.$release->version.' · '.$row->label,
        ]));
    }

    public function match(WorkOrder $order, int $releaseId, int $approvalId, int $actualId, ?string $revision, ?int $step = null): object
    {
        $row = $this->scoped($order, $releaseId)->where('id', $approvalId)->lockForUpdate()->first();
        Execution::require($row && $this->active($row),
            '替代批准未生效、已失效或超出工单锁定范围。请把差异原因交工艺按原渠道处理。');
        Execution::require((int) $row->actual_material_id === $actualId && $row->actual_revision === $revision
            && ($step === null || (int) $row->step_no === $step), '所扫实物料号、版本或工序与批准的替代范围不符。');
        Execution::require(Material::where('tenant_id', $order->tenant_id)->whereKey($actualId)->where('is_active', true)->exists(), '替代物料已停用。');

        return $row;
    }

    public function equivalent(object $approval, float $quantity): float
    {
        $equivalent = $this->project($approval, $quantity);
        $rounded = round($equivalent, 4);
        Execution::require(abs($equivalent - $rounded) < 0.0000001, '实物数量按批准比例折算后超出系统支持的四位小数，请按整组替代用量扫码。');

        return $rounded;
    }

    public function project(object $approval, float $quantity): float
    {
        return $quantity * (float) $approval->primary_quantity / (float) $approval->actual_quantity;
    }

    public function projectDecimilliunits(?object $approval, int $physicalDecimilliunits): BigRational
    {
        return $this->projectMilliunits($approval, $physicalDecimilliunits);
    }

    public function projectMilliunits(?object $approval, int $physicalMilliunits): BigRational
    {
        $quantity = BigRational::of($physicalMilliunits);

        return $approval === null ? $quantity : $quantity
            ->multipliedBy((string) $approval->primary_quantity)->dividedBy((string) $approval->actual_quantity)->simplified();
    }

    public function active(object $approval): bool
    {
        $date = today()->toDateString();

        return ! $approval->revoked_at && (! $approval->requires_quality || $approval->quality_by)
            && $approval->valid_from <= $date && (! $approval->valid_until || $approval->valid_until >= $date);
    }

    public function line(array $plan, int $step, int $materialId, ?string $revision): ?array
    {
        return collect(Execution::directBom($plan))->first(fn ($line) => $line['step'] === $step
            && (int) $line['id'] === $materialId && $line['revision'] === $revision);
    }

    public function permanentForPlan(?int $tenant, int $revisionId, array $plan): Collection
    {
        return DB::table('execution_substitute_approvals')->where('tenant_id', $tenant)
            ->where('product_revision_id', $revisionId)->whereNull('temporary_release_id')
            ->where('plan_fingerprint', $this->fingerprint($plan))
            ->whereIn('actual_material_id', Material::where('tenant_id', $tenant)->where('is_active', true)->select('id'))
            ->orderBy('id')->get()->filter($this->active(...));
    }

    private function scoped(WorkOrder $order, int $releaseId): Builder
    {
        $release = $this->release($order, $releaseId);

        return $this->scopedRelease($order, $release, $this->plan($release));
    }

    private function scopedRelease(WorkOrder $order, object $release, array $plan): Builder
    {
        return DB::table('execution_substitute_approvals')->where('tenant_id', $order->tenant_id)
            ->where('product_revision_id', $release->product_revision_id)
            ->where('plan_fingerprint', $this->fingerprint($plan))
            ->where(fn ($query) => $query->whereNull('temporary_release_id')->orWhere('temporary_release_id', $release->id));
    }

    private function release(WorkOrder $order, int $releaseId): object
    {
        return DB::table('execution_releases')->where('work_order_id', $order->id)->where('id', $releaseId)->firstOrFail();
    }

    private function plan(object $release): array
    {
        return json_decode($release->plan, true, 512, JSON_THROW_ON_ERROR);
    }

    private function fingerprint(array $plan): string
    {
        $lines = collect(Execution::directBom($plan))->map(fn ($line) => [
            (int) $line['step'], (int) $line['id'], $line['revision'], (float) $line['qty'],
        ])->sort()->values()->all();

        return hash('sha256', Execution::json([$plan['route_version_id'] ?? null, $plan['steps'],
            $plan['bom_source'] ?? null, $plan['bom_ref'] ?? $plan['erp_ref'] ?? null, $lines]));
    }
}
