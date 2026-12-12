<?php

namespace App\Http\Requests\Api\Mes\Core;

use App\Services\Execution\Execution;
use Illuminate\Validation\Rule;

class PersonnelCapabilityRequest extends CoreRequest
{
    public function authorize(): bool
    {
        $actor = $this->user();
        if (! $actor || $actor->isWorkstationAccount() || $actor->force_password_change) {
            return false;
        }
        if ($actor->hasRole('Admin')) {
            return true;
        }

        $supervisesWorkers = $actor->hasRole('Supervisor') || Execution::can($actor, Execution::SUPERVISE);

        return match ($this->route()?->getActionMethod()) {
            'crafts' => $supervisesWorkers || Execution::can($actor, Execution::ENGINEER)
                || Execution::can($actor, Execution::QUALITY),
            'saveCraft', 'deleteCraft' => $supervisesWorkers || Execution::can($actor, Execution::ENGINEER),
            'userCrafts', 'saveUserCrafts', 'batchUserCrafts' => $supervisesWorkers,
            'capabilityPacks' => Execution::can($actor, Execution::SUPERVISE),
            default => false,
        };
    }

    public function rules(): array
    {
        return match ($this->route()?->getActionMethod()) {
            'saveCraft' => [
                'name' => $this->route('craft') === null ? 'required|string|max:100' : 'sometimes|required|string|max:100',
                'description' => 'sometimes|nullable|string|max:255',
            ],
            'userCrafts' => [
                'user_id' => 'sometimes|integer|min:1',
                'line_id' => 'sometimes|integer|min:1',
                'craft_id' => 'sometimes|integer|min:1',
                'q' => 'sometimes|nullable|string|max:120',
            ],
            'saveUserCrafts' => ['craft_ids' => 'present|array|list|max:200', 'craft_ids.*' => 'integer|min:1|distinct'],
            'batchUserCrafts' => [
                'user_ids' => 'required|array|list|min:1|max:200',
                'user_ids.*' => 'integer|min:1|distinct',
                'mode' => 'required|in:add,replace,remove',
                'craft_ids' => 'sometimes|array|list|max:200',
                'craft_ids.*' => 'integer|min:1|distinct',
                'capability_pack_ids' => 'sometimes|array|list|max:50',
                'capability_pack_ids.*' => 'integer|min:1|distinct',
            ],
            'capabilityPacks' => ['active_only' => 'sometimes|in:0,1,true,false'],
            'saveCapabilityPack' => [
                'name' => $this->route('pack') === null ? 'required|string|max:100' : 'sometimes|required|string|max:100',
                'description' => 'sometimes|nullable|string|max:255',
                'role_ids' => 'sometimes|array|list|max:100|prohibits:role_names',
                'role_ids.*' => 'integer|min:1|distinct',
                'role_names' => 'sometimes|array|list|max:100|prohibits:role_ids',
                'role_names.*' => 'required|string|max:100|distinct',
                'execution_grants' => 'sometimes|array|list',
                'execution_grants.*' => ['string', 'distinct', Rule::in(Execution::GRANTS)],
                'craft_ids' => 'sometimes|array|list|max:200',
                'craft_ids.*' => 'integer|min:1|distinct',
                'is_active' => 'sometimes|boolean',
            ],
            default => [],
        };
    }

    public function attributes(): array
    {
        return [
            'name' => '名称', 'description' => '说明', 'user_id' => '人员', 'user_ids' => '人员列表', 'user_ids.*' => '人员',
            'line_id' => '产线', 'craft_id' => '小能力', 'craft_ids' => '小能力列表', 'craft_ids.*' => '小能力',
            'q' => '姓名或登录账号', 'mode' => '操作模式', 'capability_pack_ids' => '岗位能力包列表', 'capability_pack_ids.*' => '岗位能力包',
            'active_only' => '仅查看已启用', 'is_active' => '启用状态', 'role_ids' => '角色列表', 'role_ids.*' => '角色',
            'role_names' => '角色名称列表', 'role_names.*' => '角色名称', 'execution_grants' => '执行权限列表', 'execution_grants.*' => '执行权限',
        ];
    }
}
