<?php

namespace App\Services\Execution;

use App\Models\AuditLog;
use App\Models\SerialUnit;
use App\Models\StationBadge;
use App\Models\StationTerminal;
use App\Models\User;
use App\Models\Worker;
use App\Models\Workstation;
use App\Scopes\TenantScope;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class StationBadgeAccess
{
    public const COOKIE = 'station_terminal';

    public const IDLE_MINUTES = 30;

    public const BINDING_DAYS = 90;

    private const SCAN_DEBOUNCE_MS = 1500;

    private const BADGE_ATTEMPTS_PER_MINUTE = 20;

    public const CODE_RULES = ['string', 'min:1', 'max:128', 'regex:/\A[^\p{C}]+\z/u'];

    public const CHECKER_GRANTS = [Execution::QUALITY, Execution::FINAL];

    public function __construct(private ShiftSupport $support, private ProductionTimeService $time) {}

    public function eligible(User $user): bool
    {
        return $this->operatorAccount($user) && $this->hasActiveWorker($user);
    }

    public function canMaterialSign(User $user): bool
    {
        return $this->materialSignerAccount($user) && $this->hasActiveWorker($user);
    }

    public function canEnterTerminal(User $user): bool
    {
        return $this->eligible($user) || $this->canMaterialSign($user);
    }

    public function hasLineAccess(User $actor, StationTerminal $terminal): bool
    {
        return $this->lineAccessEnd($actor, $terminal) > now()->timestamp;
    }

    public function canCountersign(User $user): bool
    {
        return $this->badgeAccount($user) && $this->hasActiveWorker($user);
    }

    public function canIssue(User $user): bool
    {
        return ($this->badgeAccount($user) || $this->materialSignerAccount($user) || $this->supervisorSignerAccount($user))
            && ($user->worker_id === null || $this->hasActiveWorker($user));
    }

    public function rosterStatus(User $user): array
    {
        $worker = $user->worker;
        $active = $worker && $worker->tenant_id === $user->tenant_id && $worker->is_active;
        $usable = $user->worker_id === null || $active;
        $operator = $this->operatorAccount($user);
        $checker = $this->badgeAccount($user);
        $signer = $this->materialSignerAccount($user);

        return [
            'badge_eligible' => ($checker || $signer || $this->supervisorSignerAccount($user)) && $usable,
            'can_operate_station' => $operator && $usable,
            'can_material_sign' => $signer && $usable,
            'can_countersign' => $checker && $usable,
        ];
    }

    public function rosterCandidates(Builder $users): Builder
    {
        $grants = fn (Builder $permissions) => $permissions->whereIn('name', [
            Execution::OPERATE, Execution::MATERIAL_SIGN, Execution::SUPERVISE, ...self::CHECKER_GRANTS,
        ]);

        return $users->where('account_type', 'user')->where('ad_disabled', false)
            ->whereDoesntHave('roles', fn (Builder $roles) => $roles->whereIn('name', ['Admin', 'Supervisor']))
            ->where(fn (Builder $people) => $people->whereHas('permissions', $grants)->orWhereHas('roles.permissions', $grants));
    }

    private function badgeAccount(User $user): bool
    {
        return $this->operatorAccount($user) || ($user->isUserAccount() && ! $user->ad_disabled
            && ! $user->hasAnyRole(['Admin', 'Supervisor'])
            && (Execution::can($user, Execution::QUALITY) || Execution::can($user, Execution::FINAL)));
    }

    // A supervisor's secondary badge alone cannot open a terminal session or sign a mutual inspection.
    private function supervisorSignerAccount(User $user): bool
    {
        return $user->isUserAccount() && ! $user->ad_disabled
            && ! $user->hasAnyRole(['Admin', 'Supervisor'])
            && Execution::can($user, Execution::SUPERVISE);
    }

    private function materialSignerAccount(User $user): bool
    {
        return $user->isUserAccount() && ! $user->ad_disabled
            && ! $user->hasAnyRole(['Admin', 'Supervisor'])
            && Execution::can($user, Execution::MATERIAL_SIGN);
    }

    private function operatorAccount(User $user): bool
    {
        return $user->isUserAccount() && ! $user->ad_disabled
            && ! $user->hasAnyRole(['Admin', 'Supervisor'])
            && Execution::can($user, Execution::OPERATE);
    }

    private function hasActiveWorker(User $user): bool
    {
        return $user->worker()->where('is_active', true)->where('tenant_id', $user->tenant_id)->exists();
    }

    public function stations(?int $tenantId): Builder
    {
        return Workstation::active()->whereHas('line', fn (Builder $line) => $line
            ->withoutGlobalScope(TenantScope::class)->where('tenant_id', $tenantId)->where('is_active', true));
    }

    public function binding(mixed $token): Builder
    {
        return StationTerminal::where('token_hash', $this->tokenHash($token))->whereNotNull('token_hash')
            ->where('bound_at', '>', now()->subDays(self::BINDING_DAYS));
    }

    public function station(StationTerminal $terminal): ?Workstation
    {
        $station = $this->stations($terminal->tenant_id)
            ->with(['line' => fn ($query) => $query->withoutGlobalScope(TenantScope::class)])
            ->find($terminal->workstation_id);
        $terminal->setRelation('workstation', $station);

        return $station;
    }

    public function bind(User $admin, int $stationId, mixed $browserToken, bool $replace = false, ?string $label = null, ?int $replaceTerminalId = null): string
    {
        $this->authorizeAdmin($admin);
        $label = trim($label ?? '');
        $token = bin2hex(random_bytes(32));

        DB::transaction(function () use ($admin, $stationId, $browserToken, $token, $replace, $label, $replaceTerminalId) {
            $this->stations($admin->tenant_id)->findOrFail($stationId);
            $existing = $this->binding($browserToken)->first();
            Execution::require(! $existing || ((int) $existing->workstation_id === $stationId && $existing->tenant_id === $admin->tenant_id),
                '此浏览器已绑定另一工位，请先解绑原工位。');
            Execution::require(! $existing || $replaceTerminalId === null || (int) $existing->id === $replaceTerminalId,
                '当前浏览器已绑定本工位的另一终端，请先解绑或直接替换本机绑定。');
            Execution::require(! $existing || $replace, '此浏览器已绑定本工位，如需刷新绑定请明确选择替换。');

            $binding = ['label' => $label === '' ? null : $label, 'token_hash' => $this->tokenHash($token), 'bound_at' => now()];
            $terminalId = $existing?->id ?? $replaceTerminalId;
            if ($terminalId === null) {
                Execution::require(! $replace || $this->tokenHash($browserToken) === null, '此浏览器的工位绑定已变化，请刷新后重试。');
                $terminal = StationTerminal::create($binding + [
                    'tenant_id' => $admin->tenant_id, 'workstation_id' => $stationId, 'revision' => 0,
                ]);
                $this->audit($terminal, 'terminal_bound', $admin->id);

                return;
            }

            $terminal = StationTerminal::where('tenant_id', $admin->tenant_id)->where('workstation_id', $stationId)
                ->lockForUpdate()->findOrFail($terminalId);
            Execution::require(! $existing || $terminal->token_hash === $existing->token_hash, '此浏览器的工位绑定已变化，请刷新后重试。');
            $this->close($terminal, 'terminal_replaced', bumpRevision: false);
            $terminal->update([
                ...$binding, 'revision' => $terminal->revision + 1,
                'last_badge_id' => null, 'last_badge_at' => null,
            ]);
            $this->audit($terminal, 'terminal_replaced', $admin->id);
        }, 3);

        return $token;
    }

    public function unbind(User $admin, int $stationId, ?int $terminalId = null): void
    {
        $this->authorizeAdmin($admin);
        DB::transaction(function () use ($admin, $stationId, $terminalId) {
            Workstation::withTrashed()->where('tenant_id', $admin->tenant_id)->findOrFail($stationId);
            $bindings = StationTerminal::where('tenant_id', $admin->tenant_id)->where('workstation_id', $stationId);
            $terminals = (clone $bindings)
                ->when($terminalId !== null, fn (Builder $query) => $query->whereKey($terminalId), fn (Builder $query) => $query->whereNotNull('token_hash'))
                ->orderBy('id')->lockForUpdate()->get();
            abort_if($terminals->isEmpty() && ($terminalId !== null || ! $bindings->exists()), 404);
            foreach ($terminals as $terminal) {
                $this->clearBinding($terminal, $admin);
            }
        }, 3);
    }

    public function unbindTerminal(User $admin, int $terminalId): StationTerminal
    {
        $this->authorizeAdmin($admin);

        return DB::transaction(function () use ($admin, $terminalId) {
            $terminal = StationTerminal::where('tenant_id', $admin->tenant_id)->lockForUpdate()->findOrFail($terminalId);
            $this->clearBinding($terminal, $admin);

            return $terminal;
        }, 3);
    }

    private function clearBinding(StationTerminal $terminal, User $admin): void
    {
        if ($terminal->token_hash === null) {
            return;
        }

        $this->close($terminal, 'terminal_unbound', bumpRevision: false);
        $terminal->update([
            'token_hash' => null, 'bound_at' => null, 'revision' => $terminal->revision + 1,
            'last_badge_id' => null, 'last_badge_at' => null,
        ]);
        $this->audit($terminal, 'terminal_unbound', $admin->id);
    }

    public function assign(User $admin, int $userId, string $code): void
    {
        $this->authorizeAdmin($admin);
        try {
            DB::transaction(function () use ($admin, $userId, $code) {
                $user = User::where('tenant_id', $admin->tenant_id)->lockForUpdate()->findOrFail($userId);
                Execution::require($this->canIssue($user), '此人员没有可用于工位作业、产线物料签收、互检签核或主管次签的账号。');
                if ($user->worker_id === null) {
                    $worker = new Worker([
                        'code' => 'MES-U'.$user->id.'-'.Str::ulid(),
                        'name' => $user->name,
                        'is_active' => true,
                    ]);
                    $worker->forceFill(['tenant_id' => $user->tenant_id])->save();
                    $user->worker()->associate($worker)->save();
                }
                $badge = StationBadge::firstOrCreate(['user_id' => $userId], [
                    'tenant_id' => $user->tenant_id, 'worker_id' => $user->worker_id,
                ]);
                $created = $badge->wasRecentlyCreated;
                $badge = StationBadge::lockForUpdate()->findOrFail($badge->id);
                $fingerprint = $this->fingerprint($user->tenant_id, $code);
                if ($badge->fingerprint === $fingerprint && $badge->worker_id === $user->worker_id) {
                    $badge->increment('issued_version');

                    return;
                }
                $replacing = $badge->fingerprint !== null;
                $badge->forceFill([
                    'issued_version' => $created ? 1 : $badge->issued_version + 1,
                    'tenant_id' => $user->tenant_id, 'worker_id' => $user->worker_id, 'fingerprint' => $fingerprint,
                ])->save();
                $this->closeUserTerminal($userId, 'badge_replaced');
                $this->audit($badge, $replacing ? 'badge_replaced' : 'badge_assigned', $admin->id, $userId);
            }, 3);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['badge_code' => '此工牌码已分配给其他员工。']);
        }
    }

    public function revoke(User $admin, int $userId): void
    {
        $this->authorizeAdmin($admin);
        DB::transaction(function () use ($admin, $userId) {
            $badge = StationBadge::where('tenant_id', $admin->tenant_id)->where('user_id', $userId)
                ->lockForUpdate()->firstOrFail();
            if ($badge->fingerprint !== null) {
                $badge->update(['fingerprint' => null]);
                $this->closeUserTerminal($userId, 'badge_revoked');
                $this->audit($badge, 'badge_revoked', $admin->id, $userId);
            }
        }, 3);
    }

    public function scan(mixed $token, string $code, string $intent, int $revision, ?Closure $isWorkCode = null, ?string $clientIp = null): array
    {
        $binding = $this->binding($token)->first();
        $rateKey = $clientIp === null ? null : 'station-badge:'.($binding?->token_hash ?? $clientIp);
        if (! $binding) {
            $this->countUnboundScan($rateKey);

            return [403, ['message' => '此浏览器尚未绑定工位。']];
        }

        try {
            return DB::transaction(function () use ($binding, $token, $code, $intent, $revision, $isWorkCode, $rateKey) {
                // Lock badge before terminals for assignment and transfer. Lock the destination and
                // any previous terminal in id order so two workers may switch in opposite directions.
                $badge = StationBadge::where('fingerprint', $this->fingerprint($binding->tenant_id, $code))
                    ->where('tenant_id', $binding->tenant_id)->lockForUpdate()->first();
                $terminals = StationTerminal::where(fn (Builder $query) => $query->whereKey($binding->id)
                    ->when($badge, fn (Builder $query) => $query->orWhere('active_user_id', $badge->user_id)))
                    ->orderBy('id')->lockForUpdate()->get();
                $terminal = $terminals->find($binding->id);
                $station = $terminal?->token_hash === $this->tokenHash($token) ? $this->station($terminal) : null;
                if (! $station) {
                    $this->countUnboundScan($rateKey);

                    return [403, ['message' => '此浏览器的工位绑定已失效。']];
                }

                $current = $this->currentUser($terminal);
                $actor = $badge ? $this->badgeUser($badge, $terminal->tenant_id) : null;
                $accessEnd = $actor ? $this->lineAccessEnd($actor, $terminal) : 0;
                if ($accessEnd <= now()->timestamp) {
                    $actor = null;
                }
                $limited = $rateKey !== null && RateLimiter::tooManyAttempts($rateKey, self::BADGE_ATTEMPTS_PER_MINUTE);
                // At the limit, give work codes the same response even when they also match a badge.
                $workScan = $current && $intent === 'auto' && (! $actor || $limited) && $isWorkCode && $isWorkCode($code, $current);
                if ($limited && ! $workScan) {
                    $this->rejectScanLimit($rateKey);
                }
                if (! $workScan && $rateKey !== null && (! $current || ! $actor || ($intent === 'leave' && $current->id !== $actor->id))) {
                    RateLimiter::hit($rateKey);
                }
                if (! $workScan && $intent === 'auto' && $actor && $terminal->last_badge_id === $badge->id
                    && now()->getTimestampMs() - $terminal->last_badge_at < self::SCAN_DEBOUNCE_MS) {
                    return [200, ['status' => 'debounced', ...$this->state($terminal, $current)]];
                }
                if ($terminal->revision !== $revision) {
                    return [409, ['message' => '工位人员已变化，请重新刷卡。', ...$this->state($terminal, $current)]];
                }
                if ($intent !== 'leave' && ! $workScan && $current && $actor && $actor->id !== $current->id
                    && $this->eligible($current) && ! $this->eligible($actor) && $this->canMaterialSign($actor)) {
                    return [409, [
                        'code' => 'STATION_OCCUPIED_USE_MATERIAL_SIGN',
                        'message' => '当前工位有装配员在岗，请点击顶部「物料签收」刷卡临时签收，以免顶掉在岗人员。',
                        ...$this->state($terminal, $current),
                    ]];
                }
                if ($intent === 'auto') {
                    if ($workScan || ! $actor) {
                        return [200, ['status' => 'not_badge', ...$this->state($terminal, $current)]];
                    }
                    $intent = $current?->id === $actor->id ? 'leave' : 'enter';
                    // Check the current operator's work scope before a different
                    // badge can take the bench. A choice has no side effects.
                    if ($isWorkCode === null || $isWorkCode($code, $current ?? $actor)
                        || ($current && $current->id !== $actor->id && $isWorkCode($code, $actor))) {
                        return [200, ['status' => 'choose', 'badge_intent' => $intent, ...$this->state($terminal, $current)]];
                    }
                }
                if (! $actor || ($intent === 'leave' && $current?->id !== $actor->id)) {
                    return [403, ['message' => '工牌无效或无权在此工位使用。']];
                }
                if ($intent === 'leave') {
                    $this->close($terminal, 'badge_leave');
                    $terminal->update(['last_badge_id' => $badge->id, 'last_badge_at' => now()->getTimestampMs()]);

                    return [200, ['status' => 'left', ...$this->state($terminal, null)]];
                }
                if ($actor->id !== $current?->id) {
                    foreach ($terminals as $prior) {
                        if ($prior->id !== $terminal->id) {
                            $this->close($prior, 'badge_transfer');
                        }
                    }
                    $this->close($terminal, 'badge_handover');
                    $terminal->fill([
                        'active_user_id' => $actor->id, 'session_id' => (string) Str::uuid(),
                        'opened_at' => now()->timestamp, 'last_activity_at' => now()->timestamp,
                        'revision' => $terminal->revision + 1,
                        'last_badge_id' => $badge->id, 'last_badge_at' => now()->getTimestampMs(),
                    ]);
                    $terminal->update(['expires_at' => $this->deadline($actor, $terminal, $accessEnd)]);
                    $this->audit($terminal, 'badge_enter', $actor->id, $actor->id);
                }

                return [200, ['status' => 'entered', ...$this->state($terminal, $actor)]];
            }, 3);
        } catch (UniqueConstraintViolationException) {
            return [409, ['message' => '工位人员已变化，请刷新后重新刷卡。']];
        }
    }

    private function countUnboundScan(?string $key): void
    {
        if ($key === null) {
            return;
        }
        if (RateLimiter::tooManyAttempts($key, self::BADGE_ATTEMPTS_PER_MINUTE)) {
            $this->rejectScanLimit($key);
        }
        RateLimiter::hit($key);
    }

    private function rejectScanLimit(string $key): never
    {
        throw new ThrottleRequestsException('操作过于频繁，请稍后再试。', null, ['Retry-After' => (string) RateLimiter::availableIn($key)]);
    }

    public function currentUser(StationTerminal $terminal, bool $persist = true): ?User
    {
        if ($terminal->active_user_id === null) {
            return null;
        }
        $badge = StationBadge::where('user_id', $terminal->active_user_id)
            ->where('tenant_id', $terminal->tenant_id)->whereNotNull('fingerprint')->first();
        $actor = $badge ? $this->badgeUser($badge, $terminal->tenant_id) : null;
        $accessEnd = $actor ? $this->lineAccessEnd($actor, $terminal) : 0;
        if ($accessEnd === 0) {
            $reason = $terminal->expires_at <= now()->timestamp ? 'badge_expired' : 'badge_invalidated';
            if ($persist) {
                $this->close($terminal, $reason, $terminal->expires_at);
            }

            return null;
        }
        // Legacy shift-end deadlines must never imply activity in the future.
        $terminal->last_activity_at = min(now()->timestamp,
            $terminal->last_activity_at ?? max($terminal->opened_at, $terminal->expires_at - self::IDLE_MINUTES * 60));
        $deadline = $this->deadline($actor, $terminal, $accessEnd);
        if ($deadline <= now()->timestamp) {
            if ($persist) {
                $this->close($terminal, 'badge_expired', $deadline);
            }

            return null;
        }
        if ($persist && ($deadline !== $terminal->expires_at || $terminal->isDirty('last_activity_at'))) {
            $terminal->update(['expires_at' => $deadline]);
        }

        return $actor;
    }

    public function refresh(StationTerminal $terminal, User $actor): void
    {
        $accessEnd = $this->lineAccessEnd($actor, $terminal);
        if ($accessEnd === 0) {
            $this->close($terminal, 'badge_invalidated', $terminal->expires_at);

            return;
        }
        $terminal->last_activity_at = now()->timestamp;
        $terminal->update(['expires_at' => $this->deadline($actor, $terminal, $accessEnd)]);
    }

    public function verifyMaterialSignerBadge(StationTerminal $terminal, string $code, ?string $clientIp = null): ?array
    {
        $rateKey = $clientIp === null ? null : 'station-badge:'.($terminal->token_hash ?? $clientIp);
        if ($rateKey !== null && RateLimiter::tooManyAttempts($rateKey, self::BADGE_ATTEMPTS_PER_MINUTE)) {
            $this->rejectScanLimit($rateKey);
        }

        $badge = StationBadge::where('fingerprint', $this->fingerprint($terminal->tenant_id, $code))
            ->where('tenant_id', $terminal->tenant_id)->first();
        $actor = $badge
            ? User::where('tenant_id', $terminal->tenant_id)->where('ad_disabled', false)->where('worker_id', $badge->worker_id)->find($badge->user_id)
            : null;
        if (! $actor || ! $this->canMaterialSign($actor) || ! $this->hasLineAccess($actor, $terminal)) {
            if ($rateKey !== null) {
                RateLimiter::hit($rateKey);
            }

            return null;
        }

        return ['user' => $actor, 'badge' => $badge];
    }

    public function state(?StationTerminal $terminal, ?User $worker): array
    {
        $station = $terminal?->workstation;

        return [
            'station' => $station ? [
                'id' => $station->id, 'code' => $station->code, 'name' => $station->name,
                'line_id' => $station->line_id, 'line_name' => $station->line?->name,
            ] : null,
            'terminal' => $terminal?->only('id', 'label'),
            'worker' => $worker ? [
                'id' => $worker->worker_id, 'user_id' => $worker->id, 'name' => $worker->name,
                'session_id' => $terminal->session_id, 'expires_at' => now()->setTimestamp($terminal->expires_at)->toIso8601String(),
                'can_operate' => $this->eligible($worker),
                'can_material_sign' => $this->canMaterialSign($worker),
                'can_supervise' => Execution::can($worker, Execution::SUPERVISE),
                'can_quality' => Execution::can($worker, Execution::QUALITY),
                'can_authorize_shortage' => UnitShortageService::canAuthorize($worker),
                'can_generate_sn' => LotSerialRegistry::canGenerateAtStation($worker),
            ] : null,
            'pending_material_sign_count' => $station && $worker
                ? app(TerminalMaterialSignService::class)->pendingCount($station, $worker)
                : null,
            'revision' => $station ? $terminal->revision : null,
        ];
    }

    public function expire(): void
    {
        // Recheck older sessions whose stored deadline may still be the end of the shift.
        $idleBefore = now()->timestamp - $this->activeIdleSeconds();
        StationTerminal::whereNotNull('active_user_id')
            ->where(fn ($q) => $q->where('expires_at', '<=', now()->timestamp)->orWhere('last_activity_at', '<=', $idleBefore)
                ->orWhere(fn ($legacy) => $legacy->whereNull('last_activity_at')->where('opened_at', '<=', $idleBefore)))
            ->eachById(fn (StationTerminal $candidate) => DB::transaction(function () use ($candidate, $idleBefore) {
                $terminal = StationTerminal::lockForUpdate()->find($candidate->id);
                if ($terminal?->active_user_id !== null
                    && ($terminal->expires_at <= now()->timestamp || ($terminal->last_activity_at ?? $terminal->opened_at) <= $idleBefore)) {
                    $terminal->last_activity_at ??= $terminal->opened_at;
                    if ($this->station($terminal)) {
                        $this->currentUser($terminal);
                    } else {
                        $this->close($terminal, 'badge_invalidated', $terminal->expires_at);
                    }
                }
            }, 3));
    }

    public function countSecondaryIdentification(StationTerminal $terminal): void
    {
        $key = 'secondary-identify:'.$terminal->id;
        $attempts = RateLimiter::hit($key, 60);
        $store = config('cache.limiter') ?: config('cache.default');
        if (config("cache.stores.$store.driver") === 'database'
            && DB::connection(config("cache.stores.$store.connection")) === DB::connection()) {
            $this->retainAttemptOnRollback($key);
        }
        if ($attempts > self::BADGE_ATTEMPTS_PER_MINUTE) {
            $this->rejectScanLimit($key);
        }
    }

    public function secondarySigner(StationTerminal $terminal, array $data): User
    {
        $identifying = ! isset($data['signer_id']);
        if ($identifying) {
            $this->countSecondaryIdentification($terminal);
        }
        $users = User::where('tenant_id', $terminal->tenant_id)->where('ad_disabled', false)->where('account_type', 'user');
        if ($identifying && $data['method'] === 'badge') {
            $signer = $this->signingUser($terminal->tenant_id, $data['badge_code'], secondary: true);
        } elseif ($identifying) {
            $signer = $users->where('username', $data['username'])->first();
        } else {
            $signer = $users->find($data['signer_id']);
        }
        abort_unless($signer && $signer->isUserAccount() && ! $signer->force_password_change
            && ($signer->worker_id === null || $this->hasActiveWorker($signer))
            && $this->hasLineAccess($signer, $terminal), 403, '次签人账号不可用或未获本产线授权。');
        abort_if((int) $terminal->active_user_id === $signer->id, 403, '次签人须与在岗主操作人不同。');
        Execution::authorize($signer, match ($data['kind']) {
            'ipqc' => Execution::QUALITY, 'supervisor' => Execution::SUPERVISE, 'fqc' => Execution::FINAL,
            'label_reprint' => Execution::can($signer, Execution::SUPERVISE) ? Execution::SUPERVISE : Execution::QUALITY,
        });
        if (! $identifying && $data['badge_id'] !== null) {
            $badge = $signer->stationBadge()->where('tenant_id', $terminal->tenant_id)->where('worker_id', $signer->worker_id)
                ->whereNotNull('fingerprint')->where('issued_version', $data['badge_issued_version'])->sharedLock()->find($data['badge_id']);
            abort_unless($badge, 409, '次签工牌已变更，请重新刷卡核验。');
            $signer->setRelation('stationBadge', $badge);
        }

        if (! $identifying) {
            // Match scan()'s badge-before-terminal order. Reject a transfer even if the desk is empty again.
            $locked = StationTerminal::where('tenant_id', $terminal->tenant_id)->where('token_hash', $terminal->token_hash)
                ->where('bound_at', '>', now()->subDays(self::BINDING_DAYS))->lockForUpdate()->find($terminal->id);
            abort_unless($locked && $locked->revision === $terminal->revision && $locked->session_id === $terminal->session_id
                && $locked->active_user_id === $terminal->active_user_id && $locked->workstation_id === $terminal->workstation_id
                && $this->station($locked) && (! $locked->active_user_id || $this->currentUser($locked, persist: false)),
                409, '终端或主操作人已变化，请重新核验身份。');
        }

        return $signer;
    }

    private function retainAttemptOnRollback(string $key): void
    {
        // A failed identification may roll back a service savepoint and then the command receipt.
        if (DB::transactionLevel() > 0) {
            DB::afterRollBack(function () use ($key) {
                RateLimiter::hit($key, 60);
                $this->retainAttemptOnRollback($key);
            });
        }
    }

    public function signingUser(?int $tenantId, string $code, bool $secondary = false): ?User
    {
        $badge = StationBadge::where('tenant_id', $tenantId)->where('fingerprint', $this->fingerprint($tenantId, $code))->first();

        if (! $badge) {
            return null;
        }
        $user = $secondary
            ? User::where('tenant_id', $tenantId)->where('ad_disabled', false)->where('worker_id', $badge->worker_id)->find($badge->user_id)
            : $this->badgeUser($badge, $tenantId, forSigning: true);

        return $user?->setRelation('stationBadge', $badge);
    }

    public function isPrivilegedBadgeHolder(?int $tenantId, string $code): bool
    {
        // Secondary identification checks the badge binding without authorizing a signature.
        $holder = $this->signingUser($tenantId, $code, secondary: true);

        return $holder && $holder->isUserAccount() && ! $holder->force_password_change
            && $holder->hasAnyRole(['Admin', 'Supervisor']) && $this->hasActiveWorker($holder);
    }

    private function badgeUser(StationBadge $badge, ?int $tenantId, bool $forSigning = false): ?User
    {
        $actor = User::where('tenant_id', $tenantId)->where('ad_disabled', false)->where('worker_id', $badge->worker_id)->find($badge->user_id);

        return $actor && ($forSigning ? $this->canCountersign($actor) : $this->canEnterTerminal($actor)) ? $actor : null;
    }

    private function deadline(User $actor, StationTerminal $terminal, int $accessEnd): int
    {
        $shiftEnd = $this->time->participationShiftEnd(
            $terminal->workstation_id, $actor, now()->setTimestamp($terminal->opened_at), now(),
        );

        $idleEnd = $terminal->last_activity_at + ($shiftEnd ? $this->activeIdleSeconds() : self::IDLE_MINUTES * 60);

        return min($shiftEnd?->timestamp ?? PHP_INT_MAX, $idleEnd, $accessEnd);
    }

    private function activeIdleSeconds(): int
    {
        return max(1, (int) config('station_terminal.active_job_idle_minutes', 120)) * 60;
    }

    private function pauseIdleRuns(StationTerminal $terminal, User $actor, Carbon $cutoff): void
    {
        // The scheduler may run late. A manual pause uses now(), which would overcount the idle tail.
        $participation = DB::table('execution_time_segments as s')
            ->join('execution_time_runs as r', 'r.id', '=', 's.run_id')
            ->join('execution_passes as p', 'p.id', '=', 'r.pass_id')
            ->join('execution_cards as c', 'c.id', '=', 'p.card_id')
            ->join('serial_units as u', 'u.id', '=', 'c.serial_unit_id')
            ->where('u.tenant_id', $actor->tenant_id)->where('r.workstation_id', $terminal->workstation_id)
            ->where('s.user_id', $actor->id)->where('s.started_at', '<=', $cutoff)->where('s.shift_ends_at', '>', $cutoff)
            ->whereNull('s.ended_at')->whereNull('s.superseded_at')->whereNull('p.finished_at')->whereNull('p.invalidated_at');
        $runs = DB::table('execution_time_runs')->where('state', 'active')
            ->whereIn('id', (clone $participation)->select('s.run_id'))->orderBy('id')->lockForUpdate()->get();
        foreach ($runs as $run) {
            $pass = (clone $participation)->where('r.id', $run->id)->first(['c.serial_unit_id', 'p.step_no', 'p.cycle']);
            if (! $pass) {
                continue;
            }
            $open = DB::table('execution_time_segments')->where('run_id', $run->id)->whereNull('ended_at')->whereNull('superseded_at');
            // Preserve a later join or a colleague still operating the same run from another terminal.
            if ((clone $open)->where('started_at', '>', $cutoff)->exists()
                || StationTerminal::where('tenant_id', $terminal->tenant_id)->where('workstation_id', $terminal->workstation_id)
                    ->where('expires_at', '>', $cutoff->timestamp)->whereNotNull('session_id')
                    ->whereIn('active_user_id', (clone $open)->where('user_id', '!=', $actor->id)->select('user_id'))->exists()) {
                continue;
            }
            DB::table('execution_time_runs')->where('id', $run->id)->update([
                'state' => 'paused', 'revision' => $run->revision + 1, 'updated_at' => $cutoff, 'handoff_note' => null,
            ]);
            $open->where(fn ($q) => $q->whereNull('user_id')->orWhere('user_id', '!=', $actor->id))
                ->update(['ended_at' => $cutoff, 'end_reason' => 'auto_paused_idle']);
            $unit = SerialUnit::withoutGlobalScope(TenantScope::class)->where('tenant_id', $actor->tenant_id)->findOrFail($pass->serial_unit_id);
            Execution::event($unit, $actor, 'production_time_auto_paused_idle', [
                'run' => $run->id, 'step' => $pass->step_no, 'cycle' => $pass->cycle, 'paused_at' => $cutoff->toIso8601String(),
            ], $terminal->workstation_id);
        }
    }

    private function lineAccessEnd(User $actor, StationTerminal $terminal): int
    {
        if ($actor->ad_disabled) {
            return 0;
        }
        $line = $terminal->workstation->line_id;
        if ($this->support->permanent($actor, $line)) {
            return PHP_INT_MAX;
        }
        $grant = $this->support->active($actor)->where('line_id', $line)->orderByDesc('expires_at')->first();

        return $grant ? $this->support->expiresAt($grant)->timestamp : 0;
    }

    /** Called while the account is locked. Serialize with badge scans before closing the sessions. */
    public function invalidateSessions(User $user): void
    {
        StationBadge::where('tenant_id', $user->tenant_id)->where('user_id', $user->id)->lockForUpdate()->first();
        $terminals = StationTerminal::where('tenant_id', $user->tenant_id)->where('active_user_id', $user->id)
            ->orderBy('id')->lockForUpdate()->get();
        foreach ($terminals as $terminal) {
            $this->close($terminal, 'badge_invalidated');
        }
    }

    private function closeUserTerminal(int $userId, string $reason): void
    {
        $terminal = StationTerminal::where('active_user_id', $userId)->lockForUpdate()->first();
        if ($terminal) {
            $this->close($terminal, $reason);
        }
    }

    private function close(StationTerminal $terminal, string $reason, ?int $cutoff = null, bool $bumpRevision = true): void
    {
        if ($terminal->active_user_id === null) {
            return;
        }
        $actor = User::withoutGlobalScope(TenantScope::class)->withTrashed()
            ->where('tenant_id', $terminal->tenant_id)->find($terminal->active_user_id);
        if ($actor) {
            $at = now()->startOfSecond();
            if ($cutoff !== null) {
                $at = $at->min(now()->setTimestamp($cutoff));
            }
            $idleEnd = $terminal->last_activity_at + $this->activeIdleSeconds();
            $idle = $terminal->last_activity_at !== null && $idleEnd <= $at->timestamp;
            if ($idle) {
                $at = now()->setTimestamp($idleEnd);
                $this->pauseIdleRuns($terminal, $actor, $at);
            }
            // leaveStation also signs the departing worker out of the crew.
            $this->time->leaveStation($terminal->workstation_id, $actor, $at, $idle ? 'auto_paused_idle' : $reason);
        }

        if ($terminal->session_id) {
            $session = hash('sha256', $terminal->session_id);
            $state = DB::table('station_terminal_step_state')->where('workstation_id', $terminal->workstation_id);
            (clone $state)->where('owner_session', $session)->update([
                'owner_user_id' => null, 'owner_session' => null, 'finish_requested_by' => null, 'finish_session' => null,
            ]);
            (clone $state)->where('finish_session', $session)->update(['finish_requested_by' => null, 'finish_session' => null]);
            (clone $state)->where('presented_session', $session)->update(['presented_session' => null, 'presented_by' => null]);
            DB::table('station_terminal_presentations')->where('workstation_id', $terminal->workstation_id)
                ->where('session_hash', $session)->delete();
        }

        $this->audit($terminal, $reason, $actor?->id, $terminal->active_user_id);
        $terminal->update([
            'active_user_id' => null, 'session_id' => null, 'opened_at' => null, 'expires_at' => null,
            'last_activity_at' => null,
            'last_badge_id' => null, 'last_badge_at' => null,
            'revision' => $terminal->revision + (int) $bumpRevision,
        ]);
    }

    private function tokenHash(mixed $token): ?string
    {
        return is_string($token) && preg_match('/\A[a-f0-9]{64}\z/', $token) ? hash('sha256', $token) : null;
    }

    private function fingerprint(?int $tenantId, string $code): string
    {
        return hash_hmac('sha256', 'station-badge|'.($tenantId ?? 'unassigned').'|'.$code, config('app.key'));
    }

    private function authorizeAdmin(User $admin): void
    {
        abort_unless(! $admin->isWorkstationAccount() && $admin->hasRole('Admin'), 403);
    }

    private function audit(StationBadge|StationTerminal $entity, string $action, ?int $actor, ?int $operator = null): void
    {
        AuditLog::create([
            'user_id' => $actor, 'entity_type' => $entity::class, 'entity_id' => $entity->id,
            'action' => $action, 'after_state' => ['operator_id' => $operator, 'tenant_id' => $entity->tenant_id],
        ]);
    }
}
