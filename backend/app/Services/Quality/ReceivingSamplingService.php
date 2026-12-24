<?php

namespace App\Services\Quality;

use App\Models\Inspection;
use App\Models\InspectionPlan;
use App\Models\Material;
use App\Models\User;
use App\Services\Execution\Execution;
use App\Services\Media\ImageSanitizer;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class ReceivingSamplingService
{
    public function publish(Material $material, InspectionPlan $plan, string $revision, string $sip, string $aql, array $bands, bool $photo, User $actor): void
    {
        Execution::authorize($actor, Execution::QUALITY);
        Execution::require($material->tenant_id === $actor->tenant_id && $plan->material_id === $material->id && $plan->is_active && $plan->published_at, '请选择该物料已发布的检验方案。');
        usort($bands, fn ($a, $b) => $a['min'] <=> $b['min']);
        $next = 1;
        foreach ($bands as $band) {
            Execution::require((int) $band['min'] === $next && $band['max'] >= $band['min'] && $band['size'] <= $band['min']
                && $band['accept'] < $band['reject'] && $band['reject'] <= $band['size'], '批量范围须连续，样本数不能超过该档最小批量，且 Ac < Re ≤ 样本数。');
            $next = (int) $band['max'] + 1;
        }
        DB::table('receiving_sampling_rules')->insert(['material_id' => $material->id, 'revision' => $revision, 'inspection_plan_id' => $plan->id, 'sip_ref' => $sip,
            'aql' => $aql, 'bands' => Execution::json($bands), 'photo_required' => $photo, 'quality_by' => $actor->id, 'created_at' => now()]);
    }

    public function rule(int $material, string $revision, float $quantity): ?array
    {
        $q = DB::table('receiving_sampling_rules')->where('material_id', $material);
        if (! (clone $q)->exists()) {
            return null;
        }
        $rule = $q->where('revision', $revision)->latest('id')->first();
        Execution::require($rule && $quantity === floor($quantity), '该物料需要匹配版本和整件批量的 SIP 抽样规则。');
        $band = collect(json_decode($rule->bands, true))->first(fn ($b) => $quantity >= $b['min'] && $quantity <= $b['max']);
        Execution::require((bool) $band, '实收批量没有匹配的抽样档位。');

        return ['rule' => $rule, 'band' => $band];
    }

    public function attach(Inspection $inspection, array $spec): void
    {
        $band = $spec['band'];
        DB::table('receiving_samples')->insert(['inspection_id' => $inspection->id, 'rule_id' => $spec['rule']->id,
            'required_qty' => $band['size'], 'accept_count' => $band['accept'], 'reject_count' => $band['reject']]);
    }

    public function sample(int $inspection): ?object
    {
        return DB::table('receiving_samples as s')->join('receiving_sampling_rules as r', 'r.id', '=', 's.rule_id')
            ->where('s.inspection_id', $inspection)->first(['s.*', 'r.sip_ref', 'r.aql', 'r.photo_required']);
    }

    public function record(Inspection $inspection, array $data, ?UploadedFile $photo, User $actor): void
    {
        abort_unless($actor->can('recordResult', $inspection) && $actor->tenant_id === $inspection->tenant_id, 403);
        $sanitized = null;
        if ($photo) {
            try {
                $sanitized = app(ImageSanitizer::class)->sanitize($photo->getRealPath());
            } catch (InvalidArgumentException) {
                throw ValidationException::withMessages(['photo' => '照片无法解码或尺寸超限，请更换 JPEG、PNG 或 WebP 照片。']);
            }
        }
        $new = null;
        try {
            DB::transaction(function () use ($inspection, $data, $sanitized, $actor, &$new) {
                $inspection = Inspection::lockForUpdate()->findOrFail($inspection->id);
                $s = $this->sample($inspection->id);
                Execution::require($s && $inspection->isPending(), '该检验已结束或没有抽样要求。');
                Execution::require((int) $data['sampled_qty'] === $s->required_qty && $data['defective_qty'] <= $data['sampled_qty']
                    && ($data['defective_qty'] == 0 || filled($data['defect_category'] ?? null)), '请按锁定的样本数量录入，并给不良件填写类别。');
                Execution::require(! $s->photo_required || $sanitized !== null || $s->evidence_path, '本方案要求上传原始照片。');
                $patch = ['sampled_qty' => $data['sampled_qty'], 'defective_qty' => $data['defective_qty'], 'defect_category' => $data['defect_category'] ?? null,
                    'notes' => $data['notes'] ?? null, 'recorded_by' => $actor->id, 'recorded_at' => now()];
                if ($sanitized !== null) {
                    $new = 'iqc-evidence/'.($actor->tenant_id ?? 0).'/'.Str::ulid().'.'.$sanitized['extension'];
                    Execution::require(Storage::disk('local')->put($new, $sanitized['bytes']), '检验照片保存失败。');
                    $patch['evidence_path'] = $new;
                    $patch['evidence_sha256'] = hash('sha256', $sanitized['bytes']);
                }
                DB::table('receiving_samples')->where('id', $s->id)->update($patch);
                if ($new && $s->evidence_path) {
                    DB::afterCommit(fn () => Storage::disk('local')->delete($s->evidence_path));
                }
            });
        } catch (\Throwable $e) {
            if ($new) {
                Storage::disk('local')->delete($new);
            }
            throw $e;
        }
    }

    public function apply(int $inspection, string $verdict): string
    {
        $s = $this->sample($inspection);
        if (! $s) {
            return $verdict;
        }
        Execution::require($s->recorded_at && $s->sampled_qty === $s->required_qty, '请先完成 SIP 抽样记录。');
        if ($s->defective_qty >= $s->reject_count || $verdict === Inspection::STATUS_FAIL) {
            return Inspection::STATUS_FAIL;
        }

        return $s->defective_qty > $s->accept_count ? Inspection::STATUS_CONDITIONAL : $verdict;
    }
}
