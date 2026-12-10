<?php

namespace App\Http\Requests\Api\Mes\Engineering;

use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class RevisionRequest extends EngineeringRequest
{
    public function rules(): array
    {
        $revision = $this->route('revision');
        $productId = $revision?->product_type_id ?? $this->route('product')->id;
        $template = [
            'nullable', 'integer', $this->activeTenantReference('process_templates')->where('product_type_id', $productId),
        ];
        if ($this->routeIs('mes.engineering.revisions.associate')) {
            $template[0] = 'required';

            return ['process_template_id' => $template];
        }

        return [
            'revision_code' => [
                ...$this->requiredOnCreateRules(), 'string', 'max:50', 'regex:/^[A-Za-z0-9.\-]+$/',
                Rule::unique('product_revisions', 'revision_code')->withoutTrashed()
                    ->where('product_type_id', $productId)->ignore($revision?->id),
            ],
            'process_template_id' => $template,
            'description' => 'nullable|string|max:255',
            'change_reason' => 'nullable|string|max:255',
            'external_ref' => 'nullable|string|max:255',
            'effective_from' => 'nullable|date_format:Y-m-d',
            'effective_to' => 'nullable|date_format:Y-m-d',
        ];
    }

    public function after(): array
    {
        return [...parent::after(), function (Validator $validator) {
            if ($validator->errors()->isNotEmpty() || $this->routeIs('mes.engineering.revisions.associate')) {
                return;
            }
            $revision = $this->route('revision');
            $data = $validator->validated();
            $from = array_key_exists('effective_from', $data) ? $data['effective_from'] : $revision?->effective_from?->toDateString();
            $to = array_key_exists('effective_to', $data) ? $data['effective_to'] : $revision?->effective_to?->toDateString();
            if ($from !== null && $to !== null && $from > $to) {
                $validator->errors()->add('effective_to', 'The effective end date must be on or after the start date.');
            }
        }];
    }
}
