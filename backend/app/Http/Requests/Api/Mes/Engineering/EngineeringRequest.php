<?php

namespace App\Http\Requests\Api\Mes\Engineering;

use App\Models\Material;
use App\Models\Workstation;
use App\Services\Execution\StandardActions;
use App\Services\Execution\StationCrafts;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;
use Illuminate\Validation\Rules\Unique;
use Illuminate\Validation\Validator;

abstract class EngineeringRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // EngineeringEndpoint authenticates and checks the route grant.
    }

    public function after(): array
    {
        return [function (Validator $validator) {
            foreach (array_diff(array_keys($this->all()), array_keys($this->rules())) as $field) {
                $validator->errors()->add($field, 'This field is not accepted.');
            }
            if (($this->isMethod('PATCH') || $this->isMethod('PUT')) && $this->all() === []) {
                $validator->errors()->add('_', 'Supply at least one field to update.');
            }
        }];
    }

    protected function requiredOnCreate(): string
    {
        return implode('|', $this->requiredOnCreateRules());
    }

    /**
     * @return list<string>
     */
    protected function requiredOnCreateRules(): array
    {
        return $this->isMethod('POST') ? ['required'] : ['sometimes', 'required'];
    }

    protected function uniqueCode(string $table, ?int $id = null): Unique
    {
        return Rule::unique($table, 'code')->where('tenant_id', $this->user()->tenant_id)->withoutTrashed()->ignore($id);
    }

    protected function activeTenantReference(string $table): Exists
    {
        return Rule::exists($table, 'id')->withoutTrashed()
            ->where('tenant_id', $this->user()->tenant_id)->where('is_active', true);
    }

    protected function checkRouteReferences(Validator $validator, array $steps, string $stepPath, array $bom = []): void
    {
        $actor = $this->user();
        $references = ['stations' => [], 'actions' => [], 'crafts' => [], 'materials' => []];
        foreach ($steps as $index => $step) {
            $path = $stepPath.($stepPath === 'step' ? '' : '.'.$index);
            $references['stations'][$path.'.station_id'] = $step['station_id'] ?? null;
            $references['crafts'][$path.'.craft_id'] = $step['craft_id'] ?? null;
            foreach ($step['actions'] ?? [] as $actionIndex => $action) {
                $actionPath = $path.'.actions.'.$actionIndex;
                $references['actions'][$actionPath.'.action_version_id'] = $action['action_version_id'] ?? null;
                foreach (['dual_sign', 'parallel_preassembly'] as $kind) {
                    foreach ($action[$kind] ?? [] as $taskIndex => $task) {
                        $references['stations'][$actionPath.'.'.$kind.'.'.$taskIndex.'.station'] = $task['station'] ?? null;
                    }
                }
            }
        }
        foreach ($bom as $index => $row) {
            $references['materials']['design.bom.'.$index.'.id'] = $row['id'] ?? null;
        }
        foreach ($references as $kind => $fields) {
            $fields = array_filter($fields, fn ($id) => $id !== null);
            if ($fields === []) {
                continue;
            }
            $ids = array_unique(array_values($fields));
            $allowed = match ($kind) {
                'stations' => Workstation::whereIn('id', $ids)
                    ->whereHas('line', fn ($lines) => $lines->where('tenant_id', $actor->tenant_id))->pluck('id'),
                'actions' => app(StandardActions::class)->versions($actor)->pluck('id'),
                'crafts' => StationCrafts::options($actor)->pluck('id'),
                'materials' => Material::where('tenant_id', $actor->tenant_id)->whereIn('id', $ids)->pluck('id'),
            };
            foreach ($fields as $path => $id) {
                if (! $allowed->contains((int) $id)) {
                    $validator->errors()->add($path, 'Select a valid reference in this organization.');
                }
            }
        }
    }
}
