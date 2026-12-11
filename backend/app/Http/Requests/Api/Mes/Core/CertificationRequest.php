<?php

namespace App\Http\Requests\Api\Mes\Core;

use App\Services\Execution\Execution;

class CertificationRequest extends CoreRequest
{
    public function authorize(): bool
    {
        $actor = $this->user();

        return $actor
            && $actor->isUserAccount()
            && ! $actor->force_password_change
            && ($actor->hasAnyRole(['Admin', 'Supervisor']) || Execution::can($actor, Execution::SUPERVISE));
    }

    public function rules(): array
    {
        return match ($this->route()?->getActionMethod()) {
            'certifications' => ['user_id' => 'sometimes|integer|min:1'],
            'saveCertification' => [
                'user_id' => 'required|integer|min:1',
                'cert_code' => 'required|string|max:64',
                'cert_name' => 'required|string|max:100',
                'cert_no' => 'nullable|string|max:100',
                'valid_until' => 'required|date_format:Y-m-d',
            ],
            default => [],
        };
    }
}
