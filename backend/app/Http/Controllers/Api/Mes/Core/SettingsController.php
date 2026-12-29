<?php

namespace App\Http\Controllers\Api\Mes\Core;

use App\Http\Controllers\Api\Mes\Concerns\RespondsWithMesJson;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Mes\Core\AccountPinRequest;
use App\Http\Requests\Api\Mes\Core\CertificationRequest;
use App\Http\Requests\Api\Mes\Core\PersonnelCapabilityRequest;
use App\Http\Requests\Api\Mes\Core\QualificationRequest;
use App\Http\Requests\Api\Mes\Core\SettingsRequest;
use App\Models\AuditLog;
use App\Models\ExecutionErpSyncRun;
use App\Models\LabelTemplate;
use App\Models\Line;
use App\Models\StationBadge;
use App\Models\StationTerminal;
use App\Models\User;
use App\Models\Worker;
use App\Models\Workstation;
use App\Services\Ad\AdDirectoryService;
use App\Services\Auth\CredentialAuthenticator;
use App\Services\Erp\ErpReadSyncService;
use App\Services\Execution\Execution;
use App\Services\Execution\PersonnelCapabilities;
use App\Services\Execution\StationBadgeAccess;
use App\Services\Execution\StationCrafts;
use App\Services\Execution\UnitQualityService;
use App\Support\AccountRights;
use App\Support\LoginPin;
use App\Support\WorkbenchPermissions;
use Carbon\Carbon;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;

class SettingsController extends Controller
{
    use RespondsWithMesJson;

    public function __construct(private StationBadgeAccess $badges, private PersonnelCapabilities $capabilities) {}

    public function certifications(CertificationRequest $request): JsonResponse
    {
        $actor = $request->user();
        $people = $this->certificationUsers($actor);
        $data = $request->validated();
        if (isset($data['user_id'])) {
            $people->whereKey($data['user_id'])->firstOrFail();
        }

        return $this->ok(DB::table('execution_user_certifications as c')
            ->join('users as u', 'u.id', '=', 'c.user_id')
            ->where('c.tenant_key', $actor->tenant_id ?? 0)
            ->whereIn('c.user_id', $people->select('users.id'))
            ->orderBy('c.user_id')
            ->orderBy('c.cert_code')
            ->get(['c.*', 'u.name as user_name', 'u.username']), meta: ['factory_date' => now()->toDateString()]);
    }

    public function people(QualificationRequest $request): JsonResponse
    {
        $actor = $request->user();

        return $this->ok(
            $this->usersInTenant($actor)
                ->where('account_type', 'user')
                ->orderBy('name')
                ->orderBy('id')
                ->get(['id', 'name', 'username'])
        );
    }

    public function qualifications(QualificationRequest $request): JsonResponse
    {
        $actor = $request->user();
        $filters = $request->validated();
        if (isset($filters['user_id'])) {
            $this->usersInTenant($actor)->where('account_type', 'user')->findOrFail($filters['user_id']);
        }
        if (isset($filters['workstation_id'])) {
            Workstation::whereHas('line', fn ($line) => $line->where('tenant_id', $actor->tenant_id))->findOrFail($filters['workstation_id']);
        }
        if (isset($filters['line_id'])) {
            Line::where('tenant_id', $actor->tenant_id)->findOrFail($filters['line_id']);
        }

        $items = DB::table('execution_qualifications as q')
            ->join('users as u', 'u.id', '=', 'q.user_id')
            ->join('workstations as w', 'w.id', '=', 'q.workstation_id')
            ->join('lines as l', 'l.id', '=', 'w.line_id')
            ->leftJoin('users as ab', 'ab.id', '=', 'q.assigned_by')
            ->leftJoin('users as ap', 'ap.id', '=', 'q.approved_by')
            ->where('u.tenant_id', $actor->tenant_id)
            ->where('l.tenant_id', $actor->tenant_id)
            ->when($filters['user_id'] ?? null, fn ($q, $id) => $q->where('q.user_id', $id))
            ->when($filters['workstation_id'] ?? null, fn ($q, $id) => $q->where('q.workstation_id', $id))
            ->when($filters['line_id'] ?? null, fn ($q, $id) => $q->where('w.line_id', $id))
            ->orderBy('l.code')->orderBy('w.code')->orderBy('u.name')->orderBy('q.id')
            ->get([
                'q.id', 'q.user_id', 'q.workstation_id', 'q.assigned_by', 'q.approved_by', 'q.valid_until', 'q.updated_at',
                'u.name as user_name', 'u.username',
                'w.code as workstation_code', 'w.name as workstation_name', 'w.line_id',
                'l.code as line_code', 'l.name as line_name',
                'ab.name as assigned_by_name', 'ap.name as approved_by_name',
            ]);

        $users = $this->usersInTenant($actor)->where('account_type', 'user')
            ->with(['lines' => fn ($lines) => $lines->where('lines.tenant_id', $actor->tenant_id)->orderBy('lines.id')])
            ->orderBy('name')->orderBy('id')->get(['id', 'name', 'username'])
            ->map(fn (User $u) => [
                'id' => $u->id, 'name' => $u->name, 'username' => $u->username, 'line_ids' => $u->lines->modelKeys(),
            ])->values();

        $workstations = Workstation::active()->whereHas('line', fn ($q) => $q->where('tenant_id', $actor->tenant_id)->where('is_active', true))
            ->with('line:id,code,name')->orderBy('line_id')->orderBy('code')->orderBy('id')
            ->get(['id', 'line_id', 'code', 'name'])
            ->map(fn (Workstation $w) => [
                'id' => $w->id, 'code' => $w->code, 'name' => $w->name, 'line_id' => $w->line_id,
                'line_code' => $w->line?->code, 'line_name' => $w->line?->name,
            ])->values();

        return $this->ok([
            'items' => $items, 'users' => $users, 'workstations' => $workstations,
            'crafts' => StationCrafts::options($actor),
        ]);
    }

    public function saveQualification(QualificationRequest $request, UnitQualityService $quality): JsonResponse
    {
        $actor = $request->user();
        $data = $request->validated();
        $person = $this->usersInTenant($actor)->where('account_type', 'user')->findOrFail($data['user_id']);
        $station = Workstation::active()->whereHas('line', fn ($line) => $line->where('tenant_id', $actor->tenant_id)->where('is_active', true))
            ->findOrFail($data['workstation_id']);

        $row = DB::transaction(function () use ($quality, $person, $station, $data, $actor) {
            $quality->assign($person, $station, $data['valid_until'], $actor);
            $id = DB::table('execution_qualifications')->where(['user_id' => $person->id, 'workstation_id' => $station->id])->value('id');
            if (($data['approve_critical'] ?? false) && (Execution::can($actor, Execution::ENGINEER) || Execution::can($actor, Execution::QUALITY))) {
                $quality->certify((int) $id, $actor);
            }

            return DB::table('execution_qualifications')->where('id', $id)->first();
        });

        return $this->ok($row);
    }

    public function approveQualification(QualificationRequest $request, int $qualification, UnitQualityService $quality): JsonResponse
    {
        $actor = $request->user();
        $exists = DB::table('execution_qualifications as q')
            ->join('users as u', 'u.id', '=', 'q.user_id')
            ->join('workstations as w', 'w.id', '=', 'q.workstation_id')
            ->join('lines as l', 'l.id', '=', 'w.line_id')
            ->where('q.id', $qualification)
            ->where('u.tenant_id', $actor->tenant_id)
            ->where('l.tenant_id', $actor->tenant_id)
            ->exists();
        abort_unless($exists, 404);

        DB::transaction(fn () => $quality->certify($qualification, $actor));

        return $this->ok(DB::table('execution_qualifications')->where('id', $qualification)->first());
    }

    public function deleteQualification(QualificationRequest $request, int $qualification): JsonResponse
    {
        $actor = $request->user();
        $owned = DB::table('execution_qualifications as q')
            ->join('users as u', 'u.id', '=', 'q.user_id')
            ->join('workstations as w', 'w.id', '=', 'q.workstation_id')
            ->join('lines as l', 'l.id', '=', 'w.line_id')
            ->where('q.id', $qualification)
            ->where('u.tenant_id', $actor->tenant_id)
            ->where('l.tenant_id', $actor->tenant_id)
            ->exists();
        abort_unless($owned, 404);

        DB::table('execution_qualifications')->where('id', $qualification)->delete();

        return $this->ok(['id' => $qualification]);
    }

    public function crafts(PersonnelCapabilityRequest $request): JsonResponse
    {
        return $this->ok(['items' => $this->capabilities->craftsList($request->user())]);
    }

    public function saveCraft(PersonnelCapabilityRequest $request, ?int $craft = null): JsonResponse
    {
        $actor = $request->user();
        $data = $request->validated();
        $item = $craft === null ? $this->capabilities->createCraft($actor, $data['name'], $data['description'] ?? null)
            : $this->capabilities->updateCraft($actor, $craft, $data);

        return $this->ok($item, status: $craft === null ? 201 : 200);
    }

    public function deleteCraft(PersonnelCapabilityRequest $request, int $craft): JsonResponse
    {
        $this->capabilities->deleteCraft($request->user(), $craft);

        return $this->ok(['id' => $craft]);
    }

    public function userCrafts(PersonnelCapabilityRequest $request): JsonResponse
    {
        return $this->ok($this->capabilities->userCraftsIndex($request->user(), $request->validated()));
    }

    public function saveUserCrafts(PersonnelCapabilityRequest $request, int $user): JsonResponse
    {
        $actor = $request->user();
        $person = $this->usersInTenant($actor)->findOrFail($user);

        return $this->ok($this->capabilities->syncUserCrafts($actor, $person, $request->validated('craft_ids')));
    }

    public function batchUserCrafts(PersonnelCapabilityRequest $request): JsonResponse
    {
        $data = $request->validated();

        return $this->ok($this->capabilities->batchSyncUserCrafts(
            $request->user(), $data['user_ids'], $data['mode'], $data['craft_ids'] ?? [], $data['capability_pack_ids'] ?? [],
        ));
    }

    public function capabilityPacks(PersonnelCapabilityRequest $request): JsonResponse
    {
        return $this->ok($this->capabilities->packsIndex($request->user(), $request->boolean('active_only')));
    }

    public function saveCapabilityPack(PersonnelCapabilityRequest $request, ?int $pack = null): JsonResponse
    {
        $item = $this->capabilities->savePack($request->user(), $pack, $request->validated());

        return $this->ok($item, status: $pack === null ? 201 : 200);
    }

    public function deleteCapabilityPack(PersonnelCapabilityRequest $request, int $pack): JsonResponse
    {
        $this->capabilities->deletePack($request->user(), $pack);

        return $this->ok(['id' => $pack]);
    }

    public function saveCertification(CertificationRequest $request): JsonResponse
    {
        $actor = $request->user();
        $people = $this->certificationUsers($actor);
        $data = $request->validated();
        $certification = DB::transaction(function () use ($actor, $people, $data) {
            $target = $people->whereKey($data['user_id'])->lockForUpdate()->firstOrFail();
            $key = ['tenant_key' => $actor->tenant_id ?? 0, 'user_id' => $target->id, 'cert_code' => $data['cert_code']];
            $certifications = DB::table('execution_user_certifications');
            $certifications->upsert([[...$key, 'cert_name' => $data['cert_name'], 'cert_no' => $data['cert_no'] ?? null,
                'valid_until' => $data['valid_until'], 'verified_by' => $actor->id, 'created_at' => now(), 'updated_at' => now(),
            ]], array_keys($key), ['cert_name', 'cert_no', 'valid_until', 'verified_by', 'updated_at']);

            return $certifications->where($key)->firstOrFail();
        });

        return $this->ok($certification);
    }

    public function deleteCertification(CertificationRequest $request, int $id): JsonResponse
    {
        $actor = $request->user();
        $people = $this->certificationUsers($actor);
        $deleted = DB::table('execution_user_certifications')->where(['tenant_key' => $actor->tenant_id ?? 0, 'id' => $id])
            ->whereIn('user_id', $people->select('users.id'))->delete();
        abort_unless($deleted, 404);

        return $this->ok(['id' => $id]);
    }

    private function certificationUsers(User $actor): Builder
    {
        abort_unless($actor->isUserAccount() && ! $actor->force_password_change
            && ($actor->hasAnyRole(['Admin', 'Supervisor']) || Execution::can($actor, Execution::SUPERVISE)), 403);

        return $this->usersInTenant($actor)->where('account_type', 'user');
    }

    public function accountPin(AccountPinRequest $request): JsonResponse
    {
        $actor = $request->user();
        if (! $request->isMethodSafe()) {
            $data = $request->validated();
            $credentials = app(CredentialAuthenticator::class);
            if (! $credentials->verifyPassword($actor, $data['current_password'])) {
                throw ValidationException::withMessages(['current_password' => '当前密码错误。']);
            }
            $actor = DB::transaction(function () use ($actor, $data, $credentials) {
                $user = User::whereKey($actor->id)->lockForUpdate()->firstOrFail();
                if (! $credentials->stillValid($actor, $user)) {
                    throw ValidationException::withMessages(['current_password' => '当前密码错误。']);
                }

                if (array_key_exists('pin_login_enabled', $data)) {
                    LoginPin::setEnabled((bool) $data['pin_login_enabled']);
                } else {
                    $user->update(['pin' => $data['pin'] === null ? null : Hash::make($data['pin'])]);
                }

                return $user;
            }, 3);
        }

        return $this->ok(['has_pin' => $actor->pin !== null, 'pin_login_enabled' => LoginPin::enabled()]);
    }

    public function terminals(SettingsRequest $request): JsonResponse
    {
        $actor = $request->user();
        $stations = $this->stations($request);
        $browser = $this->browserTerminal($request);
        $bindings = $this->activeBindings($actor)->get()->groupBy('workstation_id');
        $rows = $stations->get()->map(fn ($station) => $this->binding($station, $bindings->get($station->id, collect()), $browser?->id));

        return $this->ok($this->terminalRoster($actor, $rows, $browser));
    }

    public function stationTerminals(SettingsRequest $request): JsonResponse
    {
        $page = $this->stations($request)->paginate($request->validated('per_page', 25));
        $actor = $request->user();
        $browser = $this->browserTerminal($request);
        $bindings = $this->activeBindings($actor)->whereIn('workstation_id', $page->getCollection()->modelKeys())
            ->get()->groupBy('workstation_id');
        $rows = $page->getCollection()->mapWithKeys(fn ($station) => [
            $station->id => $this->binding($station, $bindings->get($station->id, collect()), $browser?->id),
        ]);
        $response = $this->page($page, fn ($station) => $rows->get($station->id));

        return $response->setData($response->getData(true) + $this->terminalRoster($actor, $rows->values(), $browser));
    }

    public function bind(SettingsRequest $request, int $station): JsonResponse
    {
        $actor = $request->user();
        $target = $this->badges->stations($actor->tenant_id)->findOrFail($station);
        try {
            $token = $this->badges->bind($actor, $station, $request->cookie(StationBadgeAccess::COOKIE), $request->boolean('replace'),
                $request->validated('label'), $request->integer('replace_terminal_id') ?: null);
        } catch (ValidationException $exception) {
            return $this->fail('STATE_CONFLICT', $exception->validator->errors()->first(), 409);
        }
        $terminal = $this->badges->binding($token)->firstOrFail();
        $binding = $this->binding($target, $this->activeBindings($actor)->where('workstation_id', $station)->get(), $terminal->id);
        $locale = $request->session()->get('locale');
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        if ($locale) {
            $request->session()->put('locale', $locale);
        }

        return $this->ok([
            'station' => $binding['station'], 'redirect' => '/mes/terminal', 'binding' => $binding, 'terminal_url' => '/mes/terminal',
            'terminal' => $terminal->only('id', 'label'),
        ])->header('X-CSRF-TOKEN', $request->session()->token())->withCookie(cookie(
            name: StationBadgeAccess::COOKIE, value: $token, minutes: 60 * 24 * StationBadgeAccess::BINDING_DAYS,
            path: config('session.path', '/') ?: '/', secure: $request->isSecure() || (bool) config('session.secure'), httpOnly: true, sameSite: 'strict',
        ));
    }

    public function unbind(SettingsRequest $request, int $station): JsonResponse
    {
        $actor = $request->user();
        $target = Workstation::whereHas('line', fn ($line) => $line->where('tenant_id', $actor->tenant_id))->findOrFail($station);
        $terminalId = $request->integer('terminal_id') ?: null;
        $browser = $this->browserTerminal($request);
        $this->badges->unbind($actor, $station, $terminalId);
        $result = $this->ok($this->binding($target, $this->activeBindings($actor)->where('workstation_id', $station)->get(), $browser?->id));
        if ($browser?->workstation_id === $station && ($terminalId === null || $browser->id === $terminalId)) {
            $result->withCookie(cookie()->forget(StationBadgeAccess::COOKIE, config('session.path', '/') ?: '/'));
        }

        return $result;
    }

    public function unbindTerminal(SettingsRequest $request, int $terminal): JsonResponse
    {
        $browser = $this->browserTerminal($request);
        $binding = $this->badges->unbindTerminal($request->user(), $terminal);
        $result = $this->ok($binding->only('id', 'workstation_id', 'label'));

        return $browser?->id === $binding->id
            ? $result->withCookie(cookie()->forget(StationBadgeAccess::COOKIE, config('session.path', '/') ?: '/'))
            : $result;
    }

    public function badges(SettingsRequest $request): JsonResponse
    {
        $filters = $request->validated();
        $actor = $request->user();
        $query = $this->badgeRoster($actor);
        if (isset($filters['q'])) {
            $this->searchUsers($query, $filters['q']);
        }
        if (isset($filters['assigned'])) {
            $assigned = $this->assignedBadges($actor)->select('user_id');
            $request->boolean('assigned') ? $query->whereIn('users.id', $assigned) : $query->whereNotIn('users.id', $assigned);
        }

        return $this->page($query->paginate($filters['per_page'] ?? 25), fn (User $user) => $this->assignment($user));
    }

    public function assignBadge(SettingsRequest $request, int $user): JsonResponse
    {
        $target = $this->usersInTenant($request->user())->findOrFail($user);
        $generate = $request->boolean('generate');
        $code = $generate ? 'MES-'.strtoupper(bin2hex(random_bytes(16))) : $request->validated('badge_code');
        $this->badges->assign($request->user(), $user, $code);

        return $this->ok([
            'assignment' => $this->assignment($target->refresh()), 'generated_code' => $generate ? $code : null, 'issued_code' => $generate ? $code : null,
        ]);
    }

    public function revokeBadge(SettingsRequest $request, int $user): JsonResponse
    {
        $target = $this->usersInTenant($request->user())->findOrFail($user);
        $this->badges->revoke($request->user(), $user);

        return $this->ok($this->assignment($target));
    }

    public function users(SettingsRequest $request): JsonResponse
    {
        $this->authorize('viewAny', User::class);
        $filters = $request->validated();
        $actor = $request->user();
        $query = $this->usersInTenant($actor)->with($this->userRelations($actor));
        if (isset($filters['role'])) {
            $query->whereHas('roles', fn ($roles) => $roles->where('name', $filters['role']));
        }
        if (isset($filters['account_type'])) {
            $query->where('account_type', $filters['account_type']);
        }
        $accessMode = $filters['access_mode'] ?? 'all';
        if ($accessMode === 'workstation') {
            $query->where('account_type', 'workstation');
        } elseif ($accessMode !== 'all') {
            $query->where('account_type', 'user')->where('workbench_login_enabled', $accessMode === 'workbench');
        }
        if (isset($filters['line_id'])) {
            Line::where('tenant_id', $actor->tenant_id)->findOrFail($filters['line_id']);
            $query->whereHas('lines', fn ($lines) => $lines->where('lines.id', $filters['line_id']));
        }
        if (isset($filters['q'])) {
            $this->searchUsers($query, $filters['q']);
        }

        $page = $query->orderBy('username')->orderBy('id')->paginate($filters['per_page'] ?? 25);
        $crafts = $this->capabilities->craftsForUsers($actor, $page->getCollection()->modelKeys());

        return $this->page($page, fn (User $user) => $this->userData($user, $crafts->get($user->id, collect())));
    }

    public function showUser(SettingsRequest $request, int $user): JsonResponse
    {
        $actor = $request->user();
        $target = $this->usersInTenant($actor)->with($this->userRelations($actor))->findOrFail($user);
        $this->authorize('view', $target);

        $crafts = $this->capabilities->craftsForUsers($actor, [$target->id]);

        return $this->ok($this->userData($target, $crafts->get($target->id, collect())));
    }

    public function saveUser(SettingsRequest $request, ?int $user = null): JsonResponse
    {
        $actor = $request->user();
        $data = $request->validated();
        try {
            $target = DB::transaction(function () use ($actor, $data, $user) {
                $policy = isset($data['workbench_login_enabled']) && $user !== null
                    ? app(AdDirectoryService::class)->loginPolicy($actor->tenant_id, lock: true) : null;
                $target = $user === null ? null : $this->usersInTenant($actor)->lockForUpdate()->findOrFail($user);
                $this->authorize($target === null ? 'create' : 'update', $target ?? User::class);

                return $this->persistUser($actor, $target, $data, $policy);
            }, 3);
        } catch (UniqueConstraintViolationException $exception) {
            throw $this->userUniqueError($exception, $data, $user);
        }

        $crafts = $this->capabilities->craftsForUsers($actor, [$target->id]);

        return $this->ok($this->userData($target, $crafts->get($target->id, collect())), status: $user === null ? 201 : 200);
    }

    public function batchCreateUsers(SettingsRequest $request): JsonResponse
    {
        $this->authorize('create', User::class);
        $actor = $request->user();
        $data = $request->validated();
        $defaults = Arr::except($data, ['users', 'default_password']) + ['account_type' => 'user', 'force_password_change' => true];
        if ($defaults['account_type'] === 'workstation') {
            $this->validateWorkstationCapabilities($defaults);
        }
        $index = 0;
        $profile = [];
        try {
            $users = DB::transaction(function () use ($actor, $data, $defaults, &$index, &$profile) {
                $users = [];
                foreach ($data['users'] as $index => $row) {
                    $inherited = $defaults;
                    foreach ([['role_ids', 'roles', 'role'], ['workbench_permissions', 'execution_grants', 'permissions']] as $choices) {
                        if (Arr::only($row, $choices) !== []) {
                            $inherited = Arr::except($inherited, $choices);
                        }
                    }
                    if ($defaults['account_type'] !== 'workstation' && ($row['account_type'] ?? null) === 'workstation') {
                        $inherited = Arr::except($inherited, ['craft_ids', 'capability_pack_ids']);
                    }
                    $profile = $row + $inherited;
                    $profile['password'] ??= $data['default_password'];
                    if ($defaults['account_type'] === 'workstation' && ($row['account_type'] ?? null) === 'user'
                        && ! array_key_exists('workstation_id', $row)) {
                        unset($profile['workstation_id']);
                    }
                    $users[] = $this->persistUser($actor, null, $profile);
                }

                return $users;
            }, 3);
        } catch (UniqueConstraintViolationException $exception) {
            $error = $this->userUniqueError($exception, $profile);
            throw $error instanceof ValidationException ? $this->batchRowError($index, $error) : $error;
        } catch (ValidationException $exception) {
            throw $this->batchRowError($index, $exception);
        }

        $crafts = $this->capabilities->craftsForUsers($actor, array_map(fn (User $user) => $user->id, $users));
        $items = array_map(fn (User $user) => $this->userData($user, $crafts->get($user->id, collect())), $users);

        return $this->ok(['created_count' => count($users), 'users' => $items], status: 201);
    }

    private function batchRowError(int $index, ValidationException $exception): ValidationException
    {
        $errors = [];
        foreach ($exception->errors() as $field => $messages) {
            $errors["users.$index.$field"] = $messages;
        }

        return ValidationException::withMessages($errors);
    }

    private function userUniqueError(UniqueConstraintViolationException $exception, array $data, ?int $userId = null): UniqueConstraintViolationException|ValidationException
    {
        foreach (['username' => '此登录账号已被使用。', 'email' => '此邮箱已被使用。'] as $field => $message) {
            if (filled($data[$field] ?? null) && User::withoutGlobalScopes()->whereNull('deleted_at')
                ->where($field, $data[$field])->when($userId, fn ($users) => $users->whereKeyNot($userId))->exists()) {
                return ValidationException::withMessages([$field => $message]);
            }
        }

        return $exception;
    }

    private function persistUser(User $actor, ?User $target, array $data, ?array $policy = null): User
    {
        $target ??= new User(['tenant_id' => $actor->tenant_id]);
        abort_unless(AccountRights::mayManage($actor, $target), 403);
        $target->assertAdAccountChanges($data);
        $profile = Arr::only($data, ['name', 'username', 'email', 'worker_id', 'account_type', 'force_password_change', 'workbench_login_enabled']);
        if (! $target->exists) {
            $profile['email'] = $data['email'] ?? null;
        }
        if (isset($data['password'])) {
            $profile['password'] = Hash::make($data['password']);
        }
        $accountType = $data['account_type'] ?? $target->account_type;
        if ($accountType === 'workstation') {
            if (! (bool) ($data['workbench_login_enabled'] ?? true)) {
                throw ValidationException::withMessages(['workbench_login_enabled' => '工位账号必须允许密码登录工作台。']);
            }
            if (! $target->canLoginWorkbench() && ! isset($data['password'])) {
                throw ValidationException::withMessages(['password' => '请为工位账号设置初始密码。']);
            }
            $profile['workbench_login_enabled'] = true;
        }
        $disableLogin = $target->canLoginWorkbench() && ! (bool) ($data['workbench_login_enabled'] ?? true);
        if ($disableLogin) {
            if ($target->is($actor)) {
                throw ValidationException::withMessages(['workbench_login_enabled' => '不能关闭自己的工作台登录。']);
            }
            $profile['pin'] = null;
        }
        if ($target->isAdUser() && isset($data['workbench_login_enabled'])) {
            app(AdDirectoryService::class)->updateLoginAccess($actor, $target, $policy, $data);
            unset($profile['workbench_login_enabled']);
        } elseif ($target->exists && ($disableLogin || isset($profile['password']))) {
            $target->setRememberToken(null);
            $target->tokens()->delete();
        }
        $station = array_key_exists('workstation_id', $data) ? $data['workstation_id'] : $target->workstation_id;
        if ($accountType === 'workstation') {
            $this->validateWorkstationCapabilities($data);
            if (! $station) {
                throw ValidationException::withMessages(['workstation_id' => '请选择已启用的工位。']);
            }
            $this->badges->stations($actor->tenant_id)->findOrFail($station);
            abort_unless(AccountRights::mayUseWorkstation($actor, $station), 403);
        } elseif (isset($data['workstation_id'])) {
            throw ValidationException::withMessages(['workstation_id' => '仅工位账号可以绑定固定工位。']);
        }
        $profile['workstation_id'] = $accountType === 'workstation' ? $station : null;
        if (isset($data['worker_id'])) {
            Worker::where('tenant_id', $actor->tenant_id)->findOrFail($data['worker_id']);
        }
        if (isset($data['line_ids'])) {
            $lines = Line::where('tenant_id', $actor->tenant_id)->whereKey($data['line_ids'])->pluck('id');
            abort_unless($lines->count() === count($data['line_ids']), 404);
        }
        $pack = $this->capabilities->resolvePacksForUser($actor, $data['capability_pack_ids'] ?? []);
        $roles = WorkbenchPermissions::selectedRoles($actor, $target, $accountType, $data, $pack['role_names']);
        $grantField = match (true) {
            isset($data['workbench_permissions']) => 'workbench_permissions',
            isset($data['execution_grants']) => 'execution_grants',
            isset($data['permissions']) => 'permissions',
            default => 'execution_grants',
        };
        $grants = $data[$grantField] ?? null;
        if ($accountType === 'workstation' && $grants) {
            throw ValidationException::withMessages([$grantField => '工位账号不能持有个人工作台权限。']);
        }
        if ($pack['execution_grants'] !== []) {
            $grants ??= $target->exists ? $target->getDirectPermissions()->pluck('name')->intersect(Execution::GRANTS)->all() : [];
            $grants = array_values(array_unique([...$grants, ...$pack['execution_grants']]));
        }
        if ($accountType === 'workstation' && $target->exists && ! $target->isWorkstationAccount()) {
            $this->capabilities->syncUserCrafts($actor, $target, []);
        }
        $checkRights = $target->exists && $target->isAdUser() && ($roles !== null || $grants !== null || isset($lines));
        $previousRights = $checkRights ? AdDirectoryService::managedRights($target) : null;
        $target->fill($profile)->save();
        if ($roles !== null) {
            $target->syncRoles($roles);
        }
        if (isset($lines)) {
            $target->lines()->sync($lines);
        }
        if ($accountType === 'workstation') {
            $target->syncPermissions([]);
        } else {
            WorkbenchPermissions::syncGrants($actor, $target, $grants, $grantField,
                $grantField === 'workbench_permissions' ? WorkbenchPermissions::ALL : Execution::GRANTS);
        }
        if ($checkRights && $previousRights !== AdDirectoryService::managedRights($target->load(['roles', 'lines', 'permissions']))) {
            $target->update(['ad_rights_customized' => true, 'ad_matched_rule' => null]);
        }
        if ($accountType === 'user' && (array_key_exists('craft_ids', $data) || $pack['craft_ids'] !== [])) {
            $craftIds = $data['craft_ids'] ?? StationCrafts::personalCraftIds($target)->all();
            $this->capabilities->syncUserCrafts($actor, $target, array_values(array_unique([...$craftIds, ...$pack['craft_ids']])));
        }

        return $target->load($this->userRelations($actor));
    }

    private function validateWorkstationCapabilities(array $data): void
    {
        foreach (['craft_ids', 'capability_pack_ids'] as $field) {
            if (! empty($data[$field])) {
                throw ValidationException::withMessages([$field => '工位账号不能持有个人小能力或能力包。']);
            }
        }
    }

    public function roles(SettingsRequest $request): JsonResponse
    {
        $query = Role::with('permissions')->where('guard_name', 'web');
        if ($q = $request->validated('q')) {
            $query->whereLike('name', '%'.$q.'%');
        }

        return $this->page($query->orderBy('name')->orderBy('id')->paginate($request->validated('per_page', 25)), $this->roleData(...));
    }

    public function labelTemplates(SettingsRequest $request): JsonResponse
    {
        $filters = $request->validated();
        $tenantId = $request->user()->tenant_id;
        if ($tenantId === null) {
            LabelTemplate::ensureDefaultsForScope(null);
        }

        $query = LabelTemplate::forScope($tenantId);
        if (isset($filters['type'])) {
            $query->where('type', $filters['type']);
        }
        if (isset($filters['is_active'])) {
            $query->where('is_active', $request->boolean('is_active'));
        }
        if (isset($filters['q'])) {
            $query->whereLike('name', '%'.$filters['q'].'%');
        }

        return $this->page($query->orderByDesc('is_default')->orderBy('name')->orderBy('id')->paginate($filters['per_page'] ?? 25),
            fn (LabelTemplate $label) => [
                ...$label->only('id', 'name', 'type', 'size', 'barcode_format', 'is_default', 'is_active'),
                'fields_config' => (object) ($label->fields_config ?? []),
            ]);
    }

    public function erpSync(SettingsRequest $request, ErpReadSyncService $sync): JsonResponse
    {
        return $this->ok($sync->overview($request->user()->tenant_id));
    }

    public function triggerErpSync(SettingsRequest $request, ErpReadSyncService $sync): JsonResponse
    {
        $actor = $request->user();
        try {
            $run = $sync->sync(tenant: $actor->tenant_id, scope: $request->validated('source', 'all'),
                trigger: 'manual', triggeredBy: $actor->id);
        } catch (DomainException $e) {
            if ($e->getCode() !== 409) {
                throw $e;
            }

            return $this->fail('STATE_CONFLICT', $e->getMessage(), 409);
        }

        return $this->ok($sync->presentRun($run, includeSamples: true));
    }

    public function erpSyncJob(SettingsRequest $request, string $run, ErpReadSyncService $sync): JsonResponse
    {
        $row = ExecutionErpSyncRun::where('tenant_key', $request->user()->tenant_id ?? 0)->findOrFail((int) $run);

        return $this->ok($sync->presentRun($row, includeSamples: true));
    }

    public function auditLogs(SettingsRequest $request): JsonResponse
    {
        $actor = $request->user();
        $filters = $request->validated();
        $users = $this->usersInTenant($actor)->withTrashed();
        $query = AuditLog::whereIn('user_id', (clone $users)->select('id'))->with([
            'user' => fn ($relation) => $relation->withTrashed()->where('tenant_id', $actor->tenant_id)->select('id', 'name'),
        ]);
        foreach (Arr::only($filters, ['entity_type', 'entity_id', 'user_id', 'action']) as $field => $value) {
            $query->where($field, $value);
        }
        if (isset($filters['q'])) {
            $needle = '%'.$filters['q'].'%';
            $actors = $this->searchUsers($users, $filters['q'])->select('id');
            $query->where(fn ($logs) => $logs->whereLike('entity_type', $needle)->orWhereLike('action', $needle)->orWhereIn('user_id', $actors));
        }
        if (isset($filters['start_date'])) {
            $query->where('created_at', '>=', Carbon::parse($filters['start_date'])->startOfDay());
        }
        if (isset($filters['end_date'])) {
            $query->where('created_at', '<', Carbon::parse($filters['end_date'])->addDay()->startOfDay());
        }

        return $this->page($query->latest('created_at')->latest('id')->paginate($filters['per_page'] ?? 25),
            fn (AuditLog $log) => [
                ...$log->only('id', 'entity_type', 'entity_id', 'action'),
                'user' => $log->user?->only('id', 'name'),
                'created_at' => $log->created_at?->toIso8601String(),
                'changes' => $this->auditChanges($log),
            ]);
    }

    private function auditChanges(AuditLog $log): array
    {
        $fields = ['name', 'username', 'status', 'state', 'account_type', 'workstation_id', 'line_id',
            'worker_id', 'force_password_change', 'workbench_login_enabled', 'is_active', 'is_default', 'planned_qty', 'produced_qty',
            'login_access_policy', 'allowed_dept_prefixes', 'ad_login_override', 'ad_login_override_reason',
            'planned_headcount', 'actual_headcount', 'crew_multiplier', 'target_output', 'size', 'barcode_format',
            'purpose', 'pattern', 'prefix', 'suffix', 'pad_size', 'next_number', 'reset_period', 'product_type_id'];
        if (str_starts_with($log->action, 'ad_')) {
            $fields = [...$fields, 'default_role_name', 'default_workbench_permissions', 'default_line_assignment', 'default_line_ids',
                'role_mapping_rules', 'ad_rights_customized', 'ad_matched_rule', 'workbench_permissions', 'role_ids', 'line_ids',
                'include_customized', 'applied_count', 'skipped_customized_count', 'skipped_admin_count'];
        }
        if ($log->entity_type === 'execution_route_version') {
            $fields = [...$fields, 'scopes', 'fields', 'steps', 'step_order'];
        }
        $before = Arr::only($log->before_state ?? [], $fields);
        $after = Arr::only($log->after_state ?? [], $fields);
        $changes = [];
        foreach (array_keys($before + $after) as $field) {
            $old = $before[$field] ?? null;
            $new = $after[$field] ?? null;
            if ($old === $new) {
                continue;
            }
            $old = $this->auditSummary($field, $old);
            $new = $this->auditSummary($field, $new);
            if ($old !== $new) {
                $changes[] = ['field' => $field, 'before' => $old, 'after' => $new];
            }
        }

        return $changes;
    }

    private function auditSummary(string $field, mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (in_array($field, ['allowed_dept_prefixes', 'default_workbench_permissions', 'default_line_ids', 'workbench_permissions', 'role_ids', 'line_ids'], true)
            && array_is_list($value) && ! array_filter($value, 'is_array')) {
            return implode('、', $value);
        }

        return (string) json_encode($this->redactAuditFields($value), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    private function redactAuditFields(array $items): array
    {
        foreach ($items as $key => $item) {
            if (preg_match('/password|secret|token|credential|private_key|api_key|ca_cert|badge_code|authorization|passphrase|recovery_code|(^|_)pin($|_)/i', (string) $key)) {
                unset($items[$key]);
            } elseif (is_array($item)) {
                $items[$key] = $this->redactAuditFields($item);
            }
        }

        return $items;
    }

    private function userData(User $user, Collection $crafts): array
    {
        $directPermissions = $user->getDirectPermissions()->pluck('name')->sort();

        return [
            ...$user->only('id', 'name', 'username', 'email', 'account_type', 'workstation_id', 'worker_id', 'auth_source', 'ad_disabled', 'ad_login_override',
                'ad_rights_customized', 'ad_matched_rule'),
            'workbench_login_enabled' => $user->canLoginWorkbench(),
            'badge_assigned' => $user->stationBadge !== null,
            'force_password_change' => (bool) $user->force_password_change, 'line_ids' => $user->lines->modelKeys(),
            'lines' => $user->lines->map(fn ($line) => $line->only('id', 'code', 'name'))->values(),
            'craft_ids' => $crafts->pluck('id'), 'crafts' => $crafts,
            'roles' => $user->roles->sortBy('name')->values()->map($this->roleData(...)),
            'execution_grants' => $directPermissions->intersect(Execution::GRANTS)->values(),
            'workbench_permissions' => $directPermissions->intersect(WorkbenchPermissions::ALL)->values(),
            'effective_permissions' => $user->getAllPermissions()->pluck('name')
                ->intersect(WorkbenchPermissions::ALL)->unique()->sort()->values(),
            'last_login_at' => $user->last_login_at?->toIso8601String(),
        ];
    }

    private function roleData(Role $role): array
    {
        return [...$role->only('id', 'name'), 'permissions' => $role->permissions->pluck('name')->sort()->values()];
    }

    private function userRelations(User $actor): array
    {
        return [
            'roles.permissions', 'permissions',
            'lines' => fn ($lines) => $lines->where('lines.tenant_id', $actor->tenant_id)->orderBy('lines.id'),
            'stationBadge' => fn ($badges) => $badges->where('tenant_id', $actor->tenant_id)->whereNotNull('fingerprint')->select('id', 'user_id'),
        ];
    }

    private function usersInTenant(User $actor): Builder
    {
        return User::where('users.tenant_id', $actor->tenant_id);
    }

    private function bindings(User $actor): Builder
    {
        return StationTerminal::where('tenant_id', $actor->tenant_id);
    }

    private function activeBindings(User $actor): Builder
    {
        return $this->bindings($actor)->whereNotNull('token_hash')
            ->where('bound_at', '>', now()->subDays(StationBadgeAccess::BINDING_DAYS))->orderBy('id');
    }

    private function browserTerminal(SettingsRequest $request): ?StationTerminal
    {
        return $this->badges->binding($request->cookie(StationBadgeAccess::COOKIE))
            ->where('tenant_id', $request->user()->tenant_id)->first();
    }

    private function terminalRoster(User $actor, Collection $stations, ?StationTerminal $browser): array
    {
        return [
            'lines' => Line::where('tenant_id', $actor->tenant_id)->active()->orderBy('code')->orderBy('id')->get(['id', 'code', 'name']),
            'stations' => $stations,
            'workers' => $this->badgeRoster($actor)->get()->map(fn ($user) => $this->assignment($user)),
            'this_browser_station' => $browser?->workstation_id,
            'this_browser_terminal_id' => $browser?->id,
        ];
    }

    private function stations(SettingsRequest $request): Builder
    {
        $actor = $request->user();
        $filters = $request->validated();
        $query = $this->badges->stations($actor->tenant_id)->orderBy('code')->orderBy('id');
        if (isset($filters['line_id'])) {
            Line::where('tenant_id', $actor->tenant_id)->findOrFail($filters['line_id']);
            $query->where('line_id', $filters['line_id']);
        }
        if (isset($filters['q'])) {
            $needle = '%'.$filters['q'].'%';
            $query->where(fn ($stations) => $stations->whereLike('code', $needle)->orWhereLike('name', $needle));
        }
        if (isset($filters['bound'])) {
            $bound = $this->bindings($actor)->whereNotNull('token_hash')->where('bound_at', '>', now()->subDays(StationBadgeAccess::BINDING_DAYS))
                ->select('workstation_id');
            $request->boolean('bound') ? $query->whereIn('id', $bound) : $query->whereNotIn('id', $bound);
        }

        return $query;
    }

    private function binding(Workstation $station, Collection $bindings, ?int $browserId): array
    {
        $terminals = $bindings->map(fn (StationTerminal $terminal) => [
            ...$terminal->only('id', 'label'),
            'bound_at' => $terminal->bound_at->toIso8601String(),
            'expires_at' => $terminal->bound_at->copy()->addDays(StationBadgeAccess::BINDING_DAYS)->toIso8601String(),
            'active_worker' => $this->badges->currentUser($terminal, persist: false)?->only('id', 'name'),
            'is_this_browser' => $terminal->id === $browserId,
        ])->values();
        $first = $terminals->firstWhere('is_this_browser', true) ?? $terminals->first();

        return [
            'station' => [
                ...$station->only('id', 'line_id', 'code', 'name', 'is_active', 'workstation_type_id', 'execution_capacity'),
                'capability_ids' => $station->executionCapabilities()->orderBy('workstation_types.id')->pluck('workstation_types.id'),
            ],
            'bound' => $first !== null, 'bound_at' => $first['bound_at'] ?? null,
            'expires_at' => $first['expires_at'] ?? null, 'active_worker' => $first['active_worker'] ?? null,
            'bound_count' => $terminals->count(), 'terminals' => $terminals,
        ];
    }

    private function badgeRoster(User $actor): Builder
    {
        return $this->usersInTenant($actor)->with(['worker' => fn ($worker) => $worker->where('tenant_id', $actor->tenant_id)])
            ->where(fn ($users) => $users->whereIn('id', $this->assignedBadges($actor)->select('user_id'))
                ->orWhere($this->badges->rosterCandidates(...)))
            ->orderBy('name')->orderBy('id');
    }

    private function assignedBadges(User $actor): Builder
    {
        return StationBadge::where('tenant_id', $actor->tenant_id)->whereNotNull('fingerprint');
    }

    private function assignment(User $user): array
    {
        $canCountersign = $this->badges->canCountersign($user);

        return [
            'user_id' => $user->id, 'name' => $user->name, 'username' => $user->username,
            'personnel_code' => $user->worker()->where('tenant_id', $user->tenant_id)->value('code'),
            'eligible' => $this->badges->canIssue($user),
            'can_operate_station' => $this->badges->eligible($user),
            'can_material_sign' => $this->badges->canMaterialSign($user),
            'can_countersign' => $canCountersign,
            'assigned' => $this->assignedBadges($user)->where('user_id', $user->id)->exists(),
        ];
    }

    private function searchUsers(Builder $query, string $search): Builder
    {
        $needle = '%'.$search.'%';

        return $query->where(fn ($users) => $users->whereLike('name', $needle)->orWhereLike('username', $needle)->orWhereLike('email', $needle));
    }
}
