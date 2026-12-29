<?php

namespace App\Http\Controllers\Api\Mes\Core;

use App\Http\Controllers\Api\Mes\Concerns\RespondsWithMesJson;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Mes\Core\AdDirectoryRequest;
use App\Models\AdSyncRun;
use App\Models\AuditLog;
use App\Models\Line;
use App\Models\User;
use App\Services\Ad\AdDirectoryService;
use App\Support\AccountRights;
use App\Support\WorkbenchPermissions;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;

class AdDirectoryController extends Controller
{
    use RespondsWithMesJson;

    public function __construct(private readonly AdDirectoryService $directory) {}

    public function index(AdDirectoryRequest $request): JsonResponse
    {
        $actor = $request->user();

        return $this->ok([
            'config' => $this->directory->publicConfig($actor->tenant_id),
            'stats' => $this->stats($actor),
            'recent_runs' => $this->history($actor)->limit(10)->get(),
            'roles' => Role::where('guard_name', 'web')->whereIn('name', AccountRights::assignableRoles($actor))
                ->orderBy('name')->get(['id', 'name']),
            'lines' => Line::where('tenant_id', $actor->tenant_id)->orderBy('code')->get(['id', 'code', 'name', 'is_active']),
        ]);
    }

    public function save(AdDirectoryRequest $request): JsonResponse
    {
        $actor = $request->user();
        $this->directory->saveConfig($actor, $request->validated());

        return $this->ok(['config' => $this->directory->publicConfig($actor->tenant_id), 'stats' => $this->stats($actor)]);
    }

    public function test(AdDirectoryRequest $request): JsonResponse
    {
        return $this->ok($this->directory->testConnection($request->user()->tenant_id, $request->validated()));
    }

    public function browseOus(AdDirectoryRequest $request): JsonResponse
    {
        return $this->ok($this->directory->browseOus($request->user()->tenant_id, $request->validated()));
    }

    public function sync(AdDirectoryRequest $request): JsonResponse
    {
        $actor = $request->user();
        try {
            $run = $this->directory->syncDirectory($actor->tenant_id, $actor, 'manual');
        } catch (DomainException $error) {
            return $this->fail('AD_SYNC_IN_PROGRESS', $error->getMessage(), 409);
        }

        return $this->ok(['run' => $run, 'stats' => $this->stats($actor)]);
    }

    public function applyRoleRules(AdDirectoryRequest $request): JsonResponse
    {
        return $this->ok($this->directory->applyRoleRules($request->user(), $request->boolean('include_customized')));
    }

    public function users(AdDirectoryRequest $request): JsonResponse
    {
        $actor = $request->user();
        $data = $request->validated();
        $policy = $this->directory->loginPolicy($actor->tenant_id);
        $people = $this->people($actor);
        $departments = (clone $people)->whereNotNull('ad_dept_path')->distinct()->orderBy('ad_dept_path')->pluck('ad_dept_path');
        if (filled($data['q'] ?? null)) {
            $people->where(function (Builder $query) use ($data) {
                foreach (['name', 'employee_no', 'ad_account', 'ad_dept_path', 'ad_title', 'email'] as $field) {
                    $query->whereContains($field, $data['q'], 'or');
                }
            });
        }
        if (filled($data['dept'] ?? null)) {
            $people->where('ad_dept_path', $data['dept']);
        }
        $status = $data['status'] ?? 'all';
        if (in_array($status, ['whitelisted', 'outside_whitelist'], true)) {
            // Filter distinct paths using the same literal, case-sensitive segment comparison on both databases.
            $inside = $status === 'whitelisted';
            $paths = $departments->filter(fn ($path) => AdDirectoryService::policyAllowsDept($path, $policy) === $inside);
            $people->where(function (Builder $query) use ($inside, $paths) {
                $query->whereIn('ad_dept_path', $paths);
                if (! $inside) {
                    $query->orWhereNull('ad_dept_path');
                }
            });
            if ($policy['login_access_policy'] !== 'dept_whitelist') {
                $people->whereRaw('1 = 0');
            }
        }
        match ($status) {
            'override' => $people->whereNotNull('ad_login_override'),
            'active' => $people->where('ad_disabled', false),
            'ad_disabled' => $people->where('ad_disabled', true),
            'login_enabled' => $people->where('workbench_login_enabled', true)->where('ad_disabled', false),
            'login_disabled' => $people->where(fn ($q) => $q->where('workbench_login_enabled', false)->orWhere('ad_disabled', true)),
            default => null,
        };
        $page = $people->with(['roles', 'lines', 'permissions'])->orderBy('employee_no')->orderBy('id')->paginate($data['per_page'] ?? 25);

        return $this->ok(['items' => $page->getCollection()->map(fn (User $user) => $this->person($user, $policy)), 'departments' => $departments], meta: [
            'page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage(),
        ]);
    }

    public function update(AdDirectoryRequest $request, int $user): JsonResponse
    {
        $actor = $request->user();
        $data = $request->validated();
        $updated = DB::transaction(function () use ($actor, $user, $data) {
            $reset = $data['reset_rights_to_rules'] ?? false;
            $policy = $this->directory->loginPolicy($actor->tenant_id, lock: true, withMappings: $reset);
            $target = $this->people($actor)->lockForUpdate()->findOrFail($user);
            abort_unless(AccountRights::mayManage($actor, $target), 403);
            $before = $this->rights($target);
            if (array_key_exists('ad_login_override', $data) || isset($data['workbench_login_enabled'])) {
                $this->directory->updateLoginAccess($actor, $target, $policy, $data);
            }
            if ($reset) {
                $this->directory->resetRights($target, $policy);
            } elseif (array_intersect(['role_ids', 'roles', 'workbench_permissions', 'line_ids'], array_keys($data))) {
                $roles = WorkbenchPermissions::selectedRoles($actor, $target, 'user', $data);
                if ($roles !== null) {
                    $target->syncRoles($roles);
                }
                WorkbenchPermissions::syncGrants($actor, $target, $data['workbench_permissions'] ?? null);
                if (isset($data['line_ids'])) {
                    $ids = Line::where('tenant_id', $actor->tenant_id)->whereKey($data['line_ids'])->pluck('id');
                    abort_unless($ids->count() === count($data['line_ids']), 404);
                    $target->lines()->sync($ids);
                }
                $target->update(['ad_rights_customized' => true, 'ad_matched_rule' => null]);
            }
            $target->load(['roles', 'lines', 'permissions']);
            AuditLog::create(['tenant_id' => $actor->tenant_id, 'user_id' => $actor->id,
                'entity_type' => User::class, 'entity_id' => $target->id, 'action' => 'ad_user_updated',
                'before_state' => $before, 'after_state' => $this->rights($target)]);

            return $this->person($target, $policy);
        }, 3);

        return $this->ok(['user' => $updated]);
    }

    public function runs(AdDirectoryRequest $request): JsonResponse
    {
        return $this->page($this->history($request->user())->paginate($request->validated('per_page', 25)), fn ($run) => $run);
    }

    private function history(User $actor): Builder
    {
        return AdSyncRun::where('tenant_key', $actor->tenant_id ?? 0)->with('actor:id,name')->latest('id');
    }

    private function people(User $actor): Builder
    {
        return User::where('tenant_id', $actor->tenant_id)->where('auth_source', 'ad')->where('account_type', 'user');
    }

    private function stats(User $actor): array
    {
        $query = $this->people($actor);
        $total = (clone $query)->count();
        $disabled = (clone $query)->where('ad_disabled', true)->count();

        return ['total_ad_users' => $total, 'active_ad_users' => $total - $disabled, 'disabled_ad_users' => $disabled,
            'workbench_enabled_users' => (clone $query)->where('ad_disabled', false)->where('workbench_login_enabled', true)->count(),
            'department_count' => $query->distinct()->count('ad_dept_path')];
    }

    private function rights(User $user): array
    {
        return ['workbench_login_enabled' => $user->canLoginWorkbench(),
            'ad_login_override' => $user->ad_login_override, 'ad_login_override_reason' => $user->ad_login_override_reason,
            'ad_rights_customized' => $user->ad_rights_customized, 'ad_matched_rule' => $user->ad_matched_rule,
            ...AdDirectoryService::managedRights($user)];
    }

    private function person(User $user, array $policy): array
    {
        $whitelist = $policy['login_access_policy'] === 'dept_whitelist';
        $inside = $whitelist && AdDirectoryService::policyAllowsDept($user->ad_dept_path, $policy);

        return [
            'dept_whitelisted' => $inside,
            'login_policy_source' => match (true) {
                $user->ad_disabled => 'ad_disabled',
                $user->ad_login_override === 'allow' => 'override_allow',
                $user->ad_login_override === 'deny' => 'override_deny',
                ! $whitelist => 'all',
                $inside => 'whitelist',
                default => 'outside_whitelist',
            },
            ...$user->only(['id', 'name', 'username', 'employee_no', 'ad_account', 'email', 'ad_title', 'ad_company',
                'ad_manager_name', 'ad_dept_path', 'ad_disabled', 'last_ad_sync_at', 'auth_source']),
            ...$this->rights($user),
            'roles' => $user->getRoleNames(),
            'lines' => $user->lines->map(fn ($line) => $line->only('id', 'code', 'name')),
        ];
    }
}
