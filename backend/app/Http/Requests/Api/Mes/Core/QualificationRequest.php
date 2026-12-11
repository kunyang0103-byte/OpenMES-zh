<?php

namespace App\Http\Requests\Api\Mes\Core;

use App\Services\Execution\Execution;
use Illuminate\Validation\Rule;

class QualificationRequest extends CoreRequest
{
    public function authorize(): bool
    {
        $actor = $this->user();
        if (! $actor || ! $actor->isUserAccount() || $actor->force_password_change) {
            return false;
        }

        if ($actor->hasRole('Admin')) {
            return true;
        }

        return match ($this->route()?->getActionMethod()) {
            'saveQualification', 'deleteQualification', 'saveCapabilityQualification', 'deleteCapabilityQualification' => Execution::can($actor, Execution::SUPERVISE),
            'approveQualification', 'approveCapabilityQualification' => Execution::can($actor, Execution::ENGINEER) || Execution::can($actor, Execution::QUALITY),
            'qualifications', 'people' => Execution::can($actor, Execution::SUPERVISE)
                || Execution::can($actor, Execution::ENGINEER)
                || Execution::can($actor, Execution::QUALITY),
            default => false,
        };
    }

    public function rules(): array
    {
        return match ($this->route()?->getActionMethod()) {
            'qualifications' => [
                'workstation_id' => 'sometimes|integer|min:1',
                'user_id' => 'sometimes|integer|min:1',
                'line_id' => 'sometimes|integer|min:1',
                'capability_id' => 'sometimes|integer|min:1',
            ],
            'saveQualification' => [
                'user_id' => 'required|integer|min:1',
                'workstation_id' => 'required|integer|min:1',
                'valid_until' => 'required|date_format:Y-m-d',
                'approve_critical' => 'sometimes|boolean',
            ],
            'saveCapabilityQualification' => [
                'user_id' => 'required|integer|min:1',
                'workstation_type_id' => 'required|integer|min:1',
                'valid_until' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
                'approve_critical' => ['sometimes', 'boolean', Rule::prohibitedIf($this->boolean('approve_critical'))],
                'craft_ids' => 'sometimes|array|list|max:1000',
                'craft_ids.*' => 'integer|min:1|distinct',
            ],
            default => [],
        };
    }

    public function messages(): array
    {
        return ['approve_critical.prohibited' => '关键能力须由授权人和被授权人之外的人员另行确认。'];
    }
}
