<?php

namespace App\Http\Controllers\Api\Mes\Core;

use App\Http\Controllers\Api\Mes\Concerns\RespondsWithMesJson;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Mes\Core\AccountPinRequest;
use App\Http\Requests\Api\Mes\Core\CertificationRequest;
use App\Http\Requests\Api\Mes\Core\QualificationRequest;
use App\Http\Requests\Api\Mes\Core\SettingsRequest;
use App\Models\AuditLog;
use App\Models\LabelTemplate;
use App\Models\Line;
use App\Models\StationBadge;
use App\Models\StationTerminal;
use App\Models\User;
use App\Models\Worker;
use App\Models\Workstation;
use App\Services\Execution\ErpSnapshotStatus;
use App\Services\Execution\Execution;
use App\Services\Execution\StationBadgeAccess;
use App\Services\Execution\UnitQualityService;
use App\Services\Traceability\ShippedUnitTrace;
use App\Support\AccountRights;
use App\Support\LoginPin;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

class SettingsController extends Controller
{
    use RespondsWithMesJson;

    public function __construct(private StationBadgeAccess $badges) {}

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
            ->get(['c.*', 'u.name as user_name', 'u.username']));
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

        return $this->ok(['items' => $items, 'users' => $users, 'workstations' => $workstations]);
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
            && ($actor->hasRole('Admin') || Execution::can($actor, Execution::SUPERVISE)), 403);

        return $this->usersInTenant($actor)->where('account_type', 'user');
    }

    public function accountPin(AccountPinRequest $request): JsonResponse
    {
        $actor = $request->user();
        if (! $request->isMethodSafe()) {
            $data = $request->validated();
            $actor = DB::transaction(function () use ($actor, $data) {
                $user = User::whereKey($actor->id)->lockForUpdate()->firstOrFail();
                if (! Hash::check($data['current_password'], $user->password)) {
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
        $bindings = $this->bindings($actor)->whereNotNull('token_hash')->get()->keyBy('workstation_id');
        $rows = $stations->get()->map(fn ($station) => $this->binding($station, $bindings->get($station->id)));
        $workers = $this->badgeRoster($actor)->get()->map(fn ($user) => $this->assignment($user));

        return $this->ok([
            'lines' => Line::where('tenant_id', $actor->tenant_id)->active()->orderBy('code')->orderBy('id')->get(['id', 'code', 'name']),
            'stations' => $rows, 'workers' => $workers,
            'this_browser_station' => $this->badges->binding($request->cookie(StationBadgeAccess::COOKIE))
                ->where('tenant_id', $actor->tenant_id)->value('workstation_id'),
        ]);
    }

    public function stationTerminals(SettingsRequest $request): JsonResponse
    {
        $page = $this->stations($request)->paginate($request->validated('per_page', 25));
        $bindings = $this->bindings($request->user())->whereIn('workstation_id', $page->getCollection()->modelKeys())
            ->get()->keyBy('workstation_id');

        return $this->page($page, fn ($station) => $this->binding($station, $bindings->get($station->id)));
    }

    public function bind(SettingsRequest $request, int $station): JsonResponse
    {
        $actor = $request->user();
        $target = $this->badges->stations($actor->tenant_id)->findOrFail($station);
        try {
            $token = $this->badges->bind($actor, $station, $request->cookie(StationBadgeAccess::COOKIE), $request->boolean('replace'));
        } catch (ValidationException $exception) {
            return $this->fail('STATE_CONFLICT', $exception->validator->errors()->first(), 409);
        }
        $binding = $this->binding($target, $this->bindings($actor)->where('workstation_id', $station)->firstOrFail());
        $locale = $request->session()->get('locale');
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        if ($locale) {
            $request->session()->put('locale', $locale);
        }

        return $this->ok([
            'station' => $binding['station'], 'redirect' => '/mes/terminal', 'binding' => $binding, 'terminal_url' => '/mes/terminal',
        ])->header('X-CSRF-TOKEN', $request->session()->token())->withCookie(cookie(
            name: StationBadgeAccess::COOKIE, value: $token, minutes: 60 * 24 * StationBadgeAccess::BINDING_DAYS,
            path: '/', secure: $request->isSecure() || (bool) config('session.secure'), httpOnly: true, sameSite: 'strict',
        ));
    }

    public function unbind(SettingsRequest $request, int $station): JsonResponse
    {
        $actor = $request->user();
        $target = Workstation::whereHas('line', fn ($line) => $line->where('tenant_id', $actor->tenant_id))->findOrFail($station);
        $isBrowser = $this->badges->binding($request->cookie(StationBadgeAccess::COOKIE))
            ->where('tenant_id', $actor->tenant_id)->where('workstation_id', $station)->exists();
        $this->badges->unbind($actor, $station);
        $result = $this->ok($this->binding($target, null));
        if ($isBrowser) {
            $result->withCookie(cookie()->forget(StationBadgeAccess::COOKIE, '/'));
        }

        return $result;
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
        if (isset($filters['line_id'])) {
            Line::where('tenant_id', $actor->tenant_id)->findOrFail($filters['line_id']);
            $query->whereHas('lines', fn ($lines) => $lines->where('lines.id', $filters['line_id']));
        }
        if (isset($filters['q'])) {
            $this->searchUsers($query, $filters['q']);
        }

        return $this->page($query->orderBy('username')->orderBy('id')->paginate($filters['per_page'] ?? 25), $this->userData(...));
    }

    public function showUser(SettingsRequest $request, int $user): JsonResponse
    {
        $actor = $request->user();
        $target = $this->usersInTenant($actor)->with($this->userRelations($actor))->findOrFail($user);
        $this->authorize('view', $target);

        return $this->ok($this->userData($target));
    }

    public function saveUser(SettingsRequest $request, ?int $user = null): JsonResponse
    {
        $actor = $request->user();
        $data = $request->validated();
        try {
            $target = DB::transaction(function () use ($actor, $data, $user) {
                $target = $user === null ? new User(['tenant_id' => $actor->tenant_id])
                    : $this->usersInTenant($actor)->lockForUpdate()->findOrFail($user);
                $this->authorize($user === null ? 'create' : 'update', $user === null ? User::class : $target);
                abort_unless(AccountRights::mayManage($actor, $target), 403);

                $profile = Arr::only($data, ['name', 'username', 'email', 'password', 'worker_id', 'account_type', 'force_password_change']);
                if (isset($profile['password'])) {
                    $profile['password'] = Hash::make($profile['password']);
                }
                $accountType = $data['account_type'] ?? $target->account_type;
                $station = array_key_exists('workstation_id', $data) ? $data['workstation_id'] : $target->workstation_id;
                if ($accountType === 'workstation') {
                    if (! $station) {
                        throw ValidationException::withMessages(['workstation_id' => 'Select an active workstation.']);
                    }
                    $this->badges->stations($actor->tenant_id)->findOrFail($station);
                    abort_unless(AccountRights::mayUseWorkstation($actor, $station), 403);
                } elseif (isset($data['workstation_id'])) {
                    throw ValidationException::withMessages(['workstation_id' => 'Only workstation accounts can be assigned a workstation.']);
                }
                $profile['workstation_id'] = $accountType === 'workstation' ? $station : null;
                if (isset($data['worker_id'])) {
                    Worker::where('tenant_id', $actor->tenant_id)->findOrFail($data['worker_id']);
                }
                if (isset($data['line_ids'])) {
                    $lines = Line::where('tenant_id', $actor->tenant_id)->whereKey($data['line_ids'])->pluck('id');
                    abort_unless($lines->count() === count($data['line_ids']), 404);
                }
                $roles = $this->selectedRoles($actor, $target, $accountType, $data);
                $grants = $data['execution_grants'] ?? $data['permissions'] ?? null;
                if ($accountType === 'workstation' && $grants) {
                    throw ValidationException::withMessages(['execution_grants' => 'Workstation accounts cannot hold personal grants.']);
                }
                $target->fill($profile)->save();
                if ($roles !== null) {
                    $target->syncRoles($roles);
                }
                if (isset($lines)) {
                    $target->lines()->sync($lines);
                }
                if ($accountType === 'workstation') {
                    $target->syncPermissions([]);
                } elseif ($grants !== null) {
                    $this->syncGrants($actor, $target, $grants);
                }

                return $target->load($this->userRelations($actor));
            }, 3);
        } catch (UniqueConstraintViolationException $exception) {
            if (User::where('username', $data['username'] ?? null)->withoutGlobalScopes()->whereNull('deleted_at')->exists()) {
                throw ValidationException::withMessages(['username' => 'This username is already in use.']);
            }
            if (User::where('email', $data['email'] ?? null)->withoutGlobalScopes()->whereNull('deleted_at')->exists()) {
                throw ValidationException::withMessages(['email' => 'This email address is already in use.']);
            }
            throw $exception;
        }

        return $this->ok($this->userData($target), status: $user === null ? 201 : 200);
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

    public function erpSync(SettingsRequest $request, ErpSnapshotStatus $status): JsonResponse
    {
        $tenant = $request->user()->tenant_id;
        $sync = DB::table('execution_erp_sync_states')->where('tenant_key', $tenant ?? 0)
            ->first(['purchase_at', 'bom_at', 'sales_at', 'last_success_at', 'failed_at']);
        $sources = collect(['purchase', 'bom', 'sales'])->mapWithKeys(function ($kind) use ($status, $tenant, $sync) {
            $warning = $status->warning($tenant, $kind);
            $column = $kind.'_at';

            return [$kind => [
                'condition' => $warning['condition'] ?? 'fresh',
                'snapshot_at' => $warning['snapshotAt'] ?? $this->iso($sync?->$column),
            ]];
        });

        return $this->ok([
            'sources' => $sources, 'last_success_at' => $this->iso($sync?->last_success_at), 'failed_at' => $this->iso($sync?->failed_at),
            'configured' => filled(config('execution.erp_snapshot_url')) && filled(config('execution.erp_read_token')),
            'max_age_hours' => max(1, (int) config('execution.erp_snapshot_max_age_hours', 24)),
            'latest_job' => null,
        ]);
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
            'worker_id', 'force_password_change', 'is_active', 'is_default', 'planned_qty', 'produced_qty',
            'planned_headcount', 'actual_headcount', 'crew_multiplier', 'target_output', 'size', 'barcode_format',
            'purpose', 'pattern', 'prefix', 'suffix', 'pad_size', 'next_number', 'reset_period', 'product_type_id'];
        $before = Arr::only($log->before_state ?? [], $fields);
        $after = Arr::only($log->after_state ?? [], $fields);
        $changes = [];
        foreach (array_keys($before + $after) as $field) {
            $old = $before[$field] ?? null;
            $new = $after[$field] ?? null;
            if ($old !== $new && (is_scalar($old) || $old === null) && (is_scalar($new) || $new === null)) {
                $changes[] = ['field' => $field, 'before' => $old, 'after' => $new];
            }
        }

        return $changes;
    }

    private function selectedRoles(User $actor, User $target, string $type, array $data): ?Collection
    {
        $ids = $data['role_ids'] ?? null;
        $names = $data['roles'] ?? (array_key_exists('role', $data) ? array_filter([$data['role']]) : null);
        $roles = Role::where('guard_name', 'web');
        if ($type === 'workstation') {
            $operator = (clone $roles)->where('name', 'Operator')->firstOrFail();
            if (($ids !== null && array_map('intval', $ids) !== [$operator->id]) || ($names !== null && array_values($names) !== ['Operator'])) {
                throw ValidationException::withMessages(['roles' => 'Workstation accounts must use the Operator role.']);
            }

            return collect([$operator]);
        }
        if ($ids === null && $names === null) {
            return null;
        }
        $selected = $ids !== null ? $roles->whereKey($ids)->get() : $roles->whereIn('name', $names)->get();
        abort_unless($selected->count() === count($ids ?? $names), 404);
        abort_unless($selected->every(fn (Role $role) => AccountRights::mayAssignRole($actor, $role->name, $target)), 403);
        if ($selected->count() > 1 && $selected->contains('name', ShippedUnitTrace::ROLE)) {
            throw ValidationException::withMessages(['roles' => 'After-Sales accounts must use a dedicated role.']);
        }

        return $selected;
    }

    private function syncGrants(User $actor, User $target, array $grants): void
    {
        $existing = $target->getDirectPermissions();
        $managed = $existing->whereIn('name', Execution::GRANTS)->pluck('name');
        foreach ($grants as $grant) {
            abort_unless(AccountRights::mayGrant($actor, $grant, $target), 403);
        }
        foreach ($managed->diff($grants) as $removed) {
            $target->revokePermissionTo($removed);
        }
        foreach (array_diff($grants, $managed->all()) as $grant) {
            $target->givePermissionTo(Permission::findOrCreate($grant, 'web'));
        }
    }

    private function userData(User $user): array
    {
        return [
            ...$user->only('id', 'name', 'username', 'email', 'account_type', 'workstation_id', 'worker_id'),
            'force_password_change' => (bool) $user->force_password_change, 'line_ids' => $user->lines->modelKeys(),
            'lines' => $user->lines->map(fn ($line) => $line->only('id', 'code', 'name'))->values(),
            'roles' => $user->roles->sortBy('name')->values()->map($this->roleData(...)),
            'execution_grants' => $user->getDirectPermissions()->pluck('name')->intersect(Execution::GRANTS)->sort()->values(),
            'last_login_at' => $user->last_login_at?->toIso8601String(),
        ];
    }

    private function roleData(Role $role): array
    {
        return [...$role->only('id', 'name'), 'permissions' => $role->permissions->pluck('name')->sort()->values()];
    }

    private function userRelations(User $actor): array
    {
        return ['roles.permissions', 'permissions', 'lines' => fn ($lines) => $lines->where('lines.tenant_id', $actor->tenant_id)->orderBy('lines.id')];
    }

    private function usersInTenant(User $actor): Builder
    {
        return User::where('users.tenant_id', $actor->tenant_id);
    }

    private function bindings(User $actor): Builder
    {
        return StationTerminal::where('tenant_id', $actor->tenant_id);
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

    private function binding(Workstation $station, ?StationTerminal $terminal): array
    {
        $bound = (bool) ($terminal?->token_hash && $terminal->bound_at?->gt(now()->subDays(StationBadgeAccess::BINDING_DAYS)));
        $activeWorker = $bound ? $this->badges->currentUser($terminal, persist: false) : null;

        return [
            'station' => [
                ...$station->only('id', 'line_id', 'code', 'name', 'is_active', 'workstation_type_id'),
                'capability_ids' => $station->executionCapabilities()->orderBy('workstation_types.id')->pluck('workstation_types.id'),
            ],
            'bound' => $bound, 'bound_at' => $terminal?->bound_at?->toIso8601String(),
            'expires_at' => $terminal?->bound_at?->copy()->addDays(StationBadgeAccess::BINDING_DAYS)->toIso8601String(),
            'active_worker' => $activeWorker?->only('id', 'name'),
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

    private function iso(?string $at): ?string
    {
        return $at ? Carbon::parse($at, 'UTC')->toIso8601String() : null;
    }
}
