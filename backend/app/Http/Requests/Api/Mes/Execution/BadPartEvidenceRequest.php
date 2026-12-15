<?php

namespace App\Http\Requests\Api\Mes\Execution;

use App\Services\Execution\BadPartWorkflowService;
use App\Services\Execution\Execution;
use App\Services\Execution\ProcessInspectionService;
use App\Support\InspectionPermissions;
use Illuminate\Foundation\Http\FormRequest;

class BadPartEvidenceRequest extends FormRequest
{
    public function authorize(): bool
    {
        $actor = $this->user();
        if (! $actor?->isUserAccount() || $actor->force_password_change) {
            return false;
        }
        if ($this->attributes->has('stationTerminal')) {
            return Execution::can($actor, Execution::OPERATE);
        }

        return BadPartWorkflowService::canCancel($actor) || $actor->hasRole('Admin')
            || ($this->isMethodSafe() && Execution::can($actor, InspectionPermissions::RECEIVE));
    }

    protected function prepareForValidation(): void
    {
        if ($this->files->has('file') && ! $this->files->has('photo')) {
            $this->files->set('photo', $this->files->get('file'));
        }
        if ($this->route('badPartEvidence') !== null) {
            $this->merge(['evidence_id' => $this->route('badPartEvidence')]);
        }
    }

    public function rules(): array
    {
        return match ($this->method()) {
            'POST' => ['photo' => ProcessInspectionService::PHOTO_RULE],
            'DELETE' => ['evidence_id' => 'required|integer|min:1|max:9007199254740991'],
            default => [],
        };
    }

    public function messages(): array
    {
        return [
            'photo.*' => '请上传不超过 10 MB 的 JPEG、PNG 或 WebP 坏件照片。',
            'evidence_id.*' => '请选择要删除的坏件照片。',
        ];
    }
}
