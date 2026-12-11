<?php

namespace App\Http\Requests\Api\Mes\Core;

use App\Services\Execution\Execution;

class QualificationRequest extends CoreRequest
{
    public function authorize(): bool
    {
        $actor = $this->user();
        if (! $actor || ! $actor->isUserAccount() || $actor->force_password_change) {
            return false;
        }

        if ($actor->hasRole('Admin') || ($actor->hasRole('Supervisor') && $this->routeIs('mes.core.settings.people'))) {
            return true;
        }

        return match ($this->route()?->getActionMethod()) {
            'saveQualification', 'deleteQualification' => Execution::can($actor, Execution::SUPERVISE),
            'approveQualification' => Execution::can($actor, Execution::ENGINEER) || Execution::can($actor, Execution::QUALITY),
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
            ],
            'saveQualification' => [
                'user_id' => 'required|integer|min:1',
                'workstation_id' => 'required|integer|min:1',
                'valid_until' => 'required|date_format:Y-m-d',
                'approve_critical' => 'sometimes|boolean',
            ],
            default => [],
        };
    }
}
