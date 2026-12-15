<?php

namespace App\Http\Requests\Execution;

use App\Services\Execution\InspectionDefinition;
use App\Services\Execution\ProcessInspectionService;
use App\Services\Execution\UnitProductionService;
use App\Support\UnitSerialisation;
use Illuminate\Foundation\Http\FormRequest;

class InspectionActionRequest extends FormRequest
{
    public static function terminalMutualRules(): array
    {
        return [
            'quality_method' => 'required|in:pin,password',
            'quality_credential' => 'required|string|max:512',
            'quality_challenge' => 'required|string|max:4096',
            'badge_code' => 'required|string|max:100',
        ];
    }

    public static function actionRules(string $kind): ?array
    {
        $id = 'required|integer|min:1';
        $key = ['required', 'string', 'regex:/^[a-z][a-z0-9_]{0,39}$/'];
        $action = ['action_id' => $key];
        $item = [...$action, 'item_id' => $key];

        return match ($kind) {
            'inspection_record' => [...$action, 'inspector_role' => 'sometimes|in:self,ipqc', 'items' => 'required|array|list|min:1|max:100',
                'items.*' => 'array:item_id,value,note', 'items.*.item_id' => [...$key, 'distinct:strict'],
                'items.*.value' => ['present', InspectionDefinition::exactDecimalRule(...)], 'items.*.note' => 'nullable|string|max:2000'],
            'inspection_photo' => [...$item, 'photo' => ProcessInspectionService::PHOTO_RULE],
            'inspection_invalidate_photo' => [...$item, 'evidence_id' => $id, 'reason' => 'required|string|max:1500'],
            'inspection_issue_token' => $item,
            'inspection_revoke_token' => ['token_id' => $id],
            'inspection_sign' => [...$action, 'role' => 'required|in:self,mutual,supervisor', 'quality_method' => 'sometimes|in:session,badge,password,pin',
                'signer_id' => 'sometimes|integer|min:1', 'quality_credential' => 'required_if:quality_method,password,pin|string|max:512',
                'badge_code' => 'required_if:quality_method,badge|string|max:100'],
            'inspection_ng_hold' => [
                'reason' => 'sometimes|nullable|string|max:1500',
                'defect_code_id' => 'sometimes|nullable|integer|min:1|max:9007199254740991',
            ],
            UnitProductionService::BIND_FINAL_SN => [
                'code' => ['required', 'string', 'max:'.UnitSerialisation::IDENTIFIER_MAX_LENGTH],
                'rescan' => ['sometimes', 'string', 'max:'.UnitSerialisation::IDENTIFIER_MAX_LENGTH],
            ],
            UnitProductionService::CANCEL_FINAL_SN => [],
            default => null,
        };
    }

    public function rules(): array
    {
        $id = 'required|integer|min:1';
        $kind = $this->input('kind');
        $rules = is_string($kind) ? self::actionRules($kind) : null;
        abort_if($rules === null, 404);

        return ['kind' => 'required|string', 'step' => $id, 'cycle' => $id, 'release' => $id, 'station_id' => $id, ...$rules];
    }
}
