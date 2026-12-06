<?php

namespace App\Http\Requests\Api\Mes\Core;

use App\Models\LabelTemplate;
use App\Services\Execution\Execution;
use App\Services\Execution\StationBadgeAccess;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class SettingsRequest extends CoreRequest
{
    public function authorize(): bool
    {
        $actor = $this->user();

        return $actor && ! $actor->isWorkstationAccount() && $actor->hasRole('Admin');
    }

    public function rules(): array
    {
        return match ($this->route()->getName()) {
            'mes.core.settings.terminals', 'mes.core.settings.station-terminals' => [
                ...$this->pageRules(), 'line_id' => 'sometimes|integer|min:1', 'bound' => 'sometimes|in:0,1,true,false',
            ],
            'mes.core.settings.user-badges' => [
                ...$this->pageRules(), 'assigned' => 'sometimes|in:0,1,true,false',
            ],
            'mes.core.settings.bind', 'mes.core.settings.station-bind' => ['replace' => 'sometimes|boolean'],
            'mes.core.settings.badge', 'mes.core.settings.user-badge' => [
                'badge_code' => ['required_without:generate', 'prohibits:generate', ...StationBadgeAccess::CODE_RULES],
                'generate' => ['sometimes', 'accepted'],
            ],
            'mes.core.settings.users' => [
                ...$this->pageRules(), 'account_type' => 'sometimes|in:user,workstation',
                'role' => 'sometimes|string|max:100', 'line_id' => 'sometimes|integer|min:1',
            ],
            'mes.core.settings.user-create', 'mes.core.settings.user-update' => $this->profileRules(),
            'mes.core.settings.user-roles' => [
                'role_ids' => 'present|array|list|max:100', 'role_ids.*' => 'integer|min:1|distinct',
            ],
            'mes.core.settings.label-templates' => [
                ...$this->pageRules(), 'type' => ['sometimes', Rule::in(array_keys(LabelTemplate::TYPES))],
                'is_active' => 'sometimes|in:0,1,true,false',
            ],
            'mes.core.settings.audit-logs' => [
                ...$this->pageRules(), 'entity_type' => 'sometimes|string|max:100',
                'entity_id' => 'sometimes|integer|min:1', 'user_id' => 'sometimes|integer|min:1',
                'action' => 'sometimes|in:created,updated,deleted',
                'start_date' => 'sometimes|date_format:Y-m-d',
                'end_date' => 'sometimes|date_format:Y-m-d|after_or_equal:start_date',
            ],
            'mes.core.settings.roles' => $this->pageRules(),
            default => [],
        };
    }

    private function profileRules(): array
    {
        $create = $this->routeIs('mes.core.settings.user-create');
        $required = $create ? ['required'] : ['sometimes', 'required'];
        $username = Rule::unique('users')->withoutTrashed();
        $email = Rule::unique('users')->withoutTrashed();
        if (! $create) {
            $id = (int) $this->route('user');
            $username->ignore($id);
            $email->ignore($id);
        }

        return [
            'name' => [...$required, 'string', 'max:255'],
            'username' => [...$required, 'string', 'max:255', $username],
            'email' => [...$required, 'string', 'email', 'max:255', $email],
            'account_type' => [...$required, 'in:user,workstation'],
            ...($create ? ['password' => ['required', 'string', 'max:512', Password::defaults()]] : []),
            'workstation_id' => 'nullable|integer|min:1',
            'worker_id' => 'nullable|integer|min:1',
            'line_ids' => 'sometimes|array|list|max:1000',
            'line_ids.*' => 'integer|min:1|distinct',
            'force_password_change' => 'sometimes|boolean',
            'role_ids' => 'sometimes|array|list|max:100|prohibits:roles,role',
            'role_ids.*' => 'integer|min:1|distinct',
            'roles' => 'sometimes|array|list|max:100|prohibits:role_ids,role',
            'roles.*' => 'string|max:100|distinct',
            'role' => 'sometimes|nullable|string|max:100|prohibits:role_ids,roles',
            'execution_grants' => 'sometimes|array|list|prohibits:permissions',
            'execution_grants.*' => ['string', 'distinct', Rule::in(Execution::GRANTS)],
            'permissions' => 'sometimes|array|list|prohibits:execution_grants',
            'permissions.*' => ['string', 'distinct', Rule::in(Execution::GRANTS)],
        ];
    }
}
