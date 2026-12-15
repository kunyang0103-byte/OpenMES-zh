<?php

namespace App\Http\Controllers\Api\Mes\Core;

use App\Http\Controllers\Api\Mes\Concerns\RespondsWithMesJson;
use App\Http\Requests\Api\Mes\Core\LabelTemplateRequest;
use App\Models\LabelTemplate;
use App\Services\Packaging\LabelGenerator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class LabelTemplateController
{
    use RespondsWithMesJson;

    public function options(LabelTemplateRequest $request): JsonResponse
    {
        $translate = fn (string $label) => __($label, [], 'zh-CN');
        $types = array_keys(LabelTemplate::TYPES);

        return $this->ok([
            'types' => array_map($translate, LabelTemplate::TYPES),
            'sizes' => array_map($translate, LabelTemplate::SIZES),
            'barcode_formats' => array_map($translate, LabelTemplate::BARCODE_FORMATS),
            'available_fields' => array_map($translate, LabelTemplate::AVAILABLE_FIELDS),
            'fields_by_type' => array_combine($types, array_map(LabelTemplate::fieldsForType(...), $types)),
            'default_fields_by_type' => array_combine($types, array_map(LabelTemplate::defaultFieldsFor(...), $types)),
            'can_manage' => $request->canManage(),
        ]);
    }

    public function store(LabelTemplateRequest $request): JsonResponse
    {
        return $this->save($this->tenantId($request), null, $request->templateData());
    }

    public function update(LabelTemplateRequest $request, int $labelTemplate): JsonResponse
    {
        return $this->save($this->tenantId($request), $labelTemplate, $request->templateData());
    }

    public function setDefault(LabelTemplateRequest $request, int $labelTemplate): JsonResponse
    {
        return $this->save($this->tenantId($request), $labelTemplate, ['is_default' => true, 'is_active' => true]);
    }

    private function save(?int $tenantId, ?int $id, array $data): JsonResponse
    {
        return DB::transaction(function () use ($tenantId, $id, $data) {
            if ($id === null) {
                $this->lockType($tenantId, $data['type']);
                $template = new LabelTemplate(['tenant_id' => $tenantId, 'is_default' => false, 'is_active' => true]);
            } else {
                $template = $this->lockExisting($tenantId, $id)->findOrFail($id);
                if (isset($data['type']) && $template->type !== $data['type']) {
                    throw ValidationException::withMessages(['type' => '已有模板不能更改标签类型，请新建模板。']);
                }
                if ($template->is_default && ! ($data['is_default'] ?? true)) {
                    throw ValidationException::withMessages(['is_default' => '请先将其他模板设为默认。']);
                }
            }

            $template->fill($data);
            if ($template->is_default) {
                if (! ($data['is_active'] ?? true)) {
                    throw ValidationException::withMessages(['is_active' => '默认模板必须处于启用状态']);
                }
                $template->is_active = true;
                LabelTemplate::forScope($tenantId)->forType($template->type)
                    ->when($id !== null, fn ($query) => $query->whereKeyNot($id))
                    ->where('is_default', true)->update(['is_default' => false]);
            }
            $template->save();

            return $this->ok([
                ...$template->only('id', 'name', 'type', 'size', 'barcode_format', 'is_default', 'is_active'),
                'fields_config' => (object) $template->fields_config,
            ], status: $id === null ? 201 : 200);
        }, 3);
    }

    public function destroy(LabelTemplateRequest $request, int $labelTemplate): JsonResponse
    {
        $tenantId = $this->tenantId($request);

        return DB::transaction(function () use ($tenantId, $labelTemplate) {
            $templates = $this->lockExisting($tenantId, $labelTemplate);
            $template = $templates->findOrFail($labelTemplate);
            if ($templates->count() === 1) {
                throw ValidationException::withMessages(['type' => '每种标签类型至少需保留一个模板']);
            }
            if ($template->is_default) {
                throw ValidationException::withMessages(['is_default' => '请先将其他模板设为默认后再删除']);
            }
            $template->delete();

            return $this->ok(['id' => $labelTemplate, 'deleted' => true]);
        }, 3);
    }

    private function tenantId(LabelTemplateRequest $request): ?int
    {
        $tenantId = $request->user()->tenant_id;
        if ($tenantId === null) {
            LabelTemplate::ensureDefaultsForScope(null);
        }

        return $tenantId;
    }

    private function lockExisting(?int $tenantId, int $id): Collection
    {
        $type = LabelTemplate::forScope($tenantId)->findOrFail($id, ['type'])->type;

        return $this->lockType($tenantId, $type);
    }

    private function lockType(?int $tenantId, string $type): Collection
    {
        // PostgreSQL cannot lock an empty type on the first concurrent inserts.
        if (DB::getDriverName() === 'pgsql') {
            DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ['mes-label-templates:'.($tenantId ?? 'standalone').':'.$type]);
        }

        return LabelTemplate::forScope($tenantId)->forType($type)->orderBy('id')->lockForUpdate()->get();
    }

    public function preview(LabelTemplateRequest $request, int $labelTemplate, LabelGenerator $generator): Response
    {
        $template = LabelTemplate::forScope($this->tenantId($request))->findOrFail($labelTemplate);

        return $this->pdf($generator, $template);
    }

    public function previewDraft(LabelTemplateRequest $request, LabelGenerator $generator): Response
    {
        $data = $request->templateData();
        $data['name'] ??= '样张预览';

        return $this->pdf($generator, new LabelTemplate(['tenant_id' => $request->user()->tenant_id, ...$data]));
    }

    private function pdf(LabelGenerator $generator, LabelTemplate $template): Response
    {
        return $generator->pdfPreview($template)->stream('label-preview.pdf')
            ->header('Cache-Control', 'no-store, private');
    }
}
