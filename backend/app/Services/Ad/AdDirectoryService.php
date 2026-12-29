<?php

namespace App\Services\Ad;

use App\Models\AdDirectoryConfig;
use App\Models\AdSyncRun;
use App\Models\AuditLog;
use App\Models\Line;
use App\Models\User;
use App\Models\Worker;
use App\Scopes\TenantScope;
use App\Services\Execution\StationBadgeAccess;
use App\Support\TenantContext;
use App\Support\WorkbenchPermissions;
use Closure;
use DomainException;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Throwable;

final class AdDirectoryService
{
    public function __construct(private readonly LdapTransportInterface $transport) {}

    private const POLICY_FIELDS = ['login_access_policy', 'allowed_dept_prefixes', 'default_workbench_login_enabled'];

    // A tenant with no saved settings must never read the platform's environment or private files.
    private const UNCONFIGURED = [
        'config_source' => 'unconfigured', 'is_enabled' => false, 'server' => '', 'port' => null, 'use_starttls' => false,
        'tls_server_name' => '', 'ca_file' => '', 'ca_cert_pem' => null, 'base_dn' => '', 'sync_base_dn' => '',
        'bind_dn' => '', 'bind_password' => null, 'strip_ou_prefix' => '', 'require_employee_id' => true,
        'auto_sync_enabled' => true, 'sync_cron' => '0 2 * * *', 'link_existing_by_employee_no' => true,
        'default_role_name' => 'Operator', 'default_workbench_permissions' => [], 'default_line_assignment' => 'none',
        'default_line_ids' => [], 'role_mapping_rules' => [], 'default_workbench_login_enabled' => true,
        'login_access_policy' => 'all', 'allowed_dept_prefixes' => [],
    ];

    private static function trimPath(string $path): string
    {
        return preg_replace('~\A[\s/]+|[\s/]+\z~u', '', $path) ?? '';
    }

    public static function normalizeDeptPrefixes(array $prefixes): array
    {
        if (! array_is_list($prefixes) || count($prefixes) > 200) {
            throw AdDirectoryException::unconfigured();
        }
        $paths = [];
        foreach ($prefixes as $prefix) {
            // Empty form strings may arrive as null after ConvertEmptyStringsToNull.
            if ($prefix === null) {
                continue;
            }
            if (! is_string($prefix) || str_contains($prefix, "\0") || mb_strlen($prefix) > 512) {
                throw AdDirectoryException::unconfigured();
            }
            $path = self::trimPath($prefix);
            if ($path !== '') {
                $paths[$path] = $path;
            }
        }

        return array_values($paths);
    }

    public static function deptMatchesWhitelist(?string $deptPath, array $prefixes): bool
    {
        $path = self::trimPath($deptPath ?? '');
        if ($path === '' || ! $prefixes) {
            return false;
        }
        foreach ($prefixes as $prefix) {
            if ($path === $prefix || str_starts_with($path, $prefix.'/')) {
                return true;
            }
        }

        return false;
    }

    public static function policyAllowsDept(?string $deptPath, array $settings): bool
    {
        return ($settings['login_access_policy'] ?? 'all') === 'dept_whitelist'
            ? self::deptMatchesWhitelist($deptPath, $settings['allowed_dept_prefixes'] ?? [])
            : (bool) ($settings['default_workbench_login_enabled'] ?? true);
    }

    public static function effectiveWorkbenchLogin(bool $adDisabled, ?string $deptPath, ?string $override, array $settings): bool
    {
        return ! $adDisabled && match ($override) {
            'allow' => true,
            'deny' => false,
            default => self::policyAllowsDept($deptPath, $settings),
        };
    }

    /** Ordered rules combine the department and title conditions. The first complete match wins. */
    public static function resolveRoleMapping(?string $deptPath, ?string $title, array $settings, array $allLineIds, array $validLineSet): array
    {
        $match = null;
        foreach ($settings['role_mapping_rules'] ?? [] as $rule) {
            $prefix = $rule['dept_prefix'] ?? '';
            $keywords = $rule['title_keywords'] ?? [];
            if ($prefix !== '' && ! self::deptMatchesWhitelist($deptPath, [$prefix])) {
                continue;
            }
            if ($keywords && (blank($title) || ! array_filter($keywords, fn ($keyword) => mb_stripos($title, $keyword) !== false))) {
                continue;
            }
            $match = $rule;
            break;
        }

        $lines = $match['line_ids'] ?? [];
        if (! $lines) {
            $lines = match ($settings['default_line_assignment'] ?? 'none') {
                'all_lines' => $allLineIds,
                'selected_lines' => $settings['default_line_ids'] ?? [],
                default => [],
            };
        }

        return [
            'rule_name' => $match['name'] ?? null,
            'role_name' => $match['role_name'] ?? $settings['default_role_name'] ?? 'Operator',
            'workbench_permissions' => $match === null ? ($settings['default_workbench_permissions'] ?? []) : ($match['workbench_permissions'] ?? []),
            // A deactivated explicit assignment must never widen to all lines.
            'line_ids' => array_values(array_filter($lines, fn ($id) => isset($validLineSet[$id]))),
        ];
    }

    public static function managedRights(User $user): array
    {
        return [
            'role_ids' => $user->roles->pluck('id')->sort()->values()->all(),
            'workbench_permissions' => $user->getDirectPermissions()->pluck('name')->intersect(WorkbenchPermissions::ALL)->sort()->values()->all(),
            'line_ids' => $user->lines->pluck('id')->sort()->values()->all(),
        ];
    }

    /** Load tenant references once for the entire sync or recalculation, never into Octane process state. */
    private function mappingApplier(?int $tenantId, array $settings): Closure
    {
        $policy = Arr::only($settings, AdConfigData::MAPPING_FIELDS);
        $lines = Line::where('tenant_id', $tenantId)->where('is_active', true)->orderBy('id')->pluck('id')->all();
        $valid = array_fill_keys($lines, true);
        $roles = Role::where('guard_name', 'web')->whereNotIn('name', ['Admin', 'After Sales'])->get()->keyBy('name');

        return function (User $user) use ($policy, $lines, $valid, $roles) {
            $resolved = self::resolveRoleMapping($user->ad_dept_path, $user->ad_title, $policy, $lines, $valid);
            $this->applyResolvedRights($user, $resolved, $roles);
        };
    }

    private function applyResolvedRights(User $user, array $resolved, Collection $rolesByName): void
    {
        if ($user->hasRole('Admin')) {
            return;
        }
        $role = $rolesByName->get($resolved['role_name']) ?? Role::findOrCreate('Operator', 'web');
        if ($user->roles->modelKeys() !== [$role->id]) {
            $user->syncRoles([$role]);
        }

        $managed = $user->getDirectPermissions()->whereIn('name', WorkbenchPermissions::ALL);
        $wanted = $resolved['workbench_permissions'];
        foreach ($managed->whereNotIn('name', $wanted) as $permission) {
            $user->revokePermissionTo($permission);
        }
        foreach (array_diff($wanted, $managed->pluck('name')->all()) as $grant) {
            $user->givePermissionTo(Permission::findOrCreate($grant, 'web'));
        }
        $user->lines()->sync($resolved['line_ids']);
        $user->ad_rights_customized = false;
        $user->ad_matched_rule = $resolved['rule_name'];
        if ($user->isDirty()) {
            $user->save();
        }
    }

    public function resetRights(User $target, array $settings): void
    {
        if ($target->hasRole('Admin')) {
            throw ValidationException::withMessages(['reset_rights_to_rules' => '管理员账号不能按规则自动分配权限。']);
        }
        $this->mappingApplier($target->tenant_id, $settings)($target);
    }

    public function applyRoleRules(User $actor, bool $includeCustomized): array
    {
        return DB::transaction(function () use ($actor, $includeCustomized) {
            $settings = $this->loginPolicy($actor->tenant_id, lock: true, withMappings: true);
            $counts = $this->recalculateRights($actor->tenant_id, $settings, $includeCustomized);
            AuditLog::create(['tenant_id' => $actor->tenant_id, 'user_id' => $actor->id, 'entity_type' => AdDirectoryConfig::class,
                'entity_id' => $this->record($actor->tenant_id)?->id, 'action' => 'ad_role_rules_applied',
                'after_state' => ['include_customized' => $includeCustomized, ...$counts]]);

            return $counts;
        }, 3);
    }

    private function recalculateRights(?int $tenantId, array $settings, bool $includeCustomized): array
    {
        $counts = ['applied_count' => 0, 'skipped_customized_count' => 0, 'skipped_admin_count' => 0];
        $apply = $this->mappingApplier($tenantId, $settings);
        $users = User::where('tenant_id', $tenantId)->where('auth_source', 'ad')->where('ad_disabled', false)
            ->with(['roles', 'permissions'])->lockForUpdate()->lazyById(200);
        foreach ($users as $user) {
            if ($user->hasRole('Admin')) {
                $counts['skipped_admin_count']++;
            } elseif ($user->ad_rights_customized && ! $includeCustomized) {
                $counts['skipped_customized_count']++;
            } else {
                $apply($user);
                $counts['applied_count']++;
            }
        }

        return $counts;
    }

    /** Take the config lock before the user lock, in the same order as saves and syncs. */
    public function loginPolicy(?int $tenantId, bool $lock = false, bool $withMappings = false): array
    {
        $fields = $withMappings ? [...self::POLICY_FIELDS, ...AdConfigData::MAPPING_FIELDS] : self::POLICY_FIELDS;
        $record = AdDirectoryConfig::withoutGlobalScope(TenantScope::class)
            ->where('tenant_key', $tenantId ?? 0)->where('tenant_id', $tenantId)
            ->when($lock, fn ($query) => $query->lockForUpdate())->first($fields);
        if ($record) {
            return AdConfigData::normalize($record->only($fields));
        }
        try {
            return Arr::only($this->defaults($tenantId), $fields);
        } catch (AdDirectoryException $error) {
            if ($withMappings) {
                throw $error;
            }

            // The administration page must remain usable even if the optional private file is unreadable.
            return ['login_access_policy' => 'dept_whitelist', 'allowed_dept_prefixes' => []];
        }
    }

    /** Apply either an explicit exception (including null) or a shortcut toggle to a locked AD user. */
    public function updateLoginAccess(User $actor, User $target, array $policy, array $data): void
    {
        abort_unless($actor->hasRole('Admin') && $target->isAdUser() && $actor->tenant_id === $target->tenant_id, 403);
        $explicit = array_key_exists('ad_login_override', $data);
        $field = $explicit ? 'ad_login_override' : 'workbench_login_enabled';
        $enabled = $explicit ? $data['ad_login_override'] === 'allow' : (bool) $data['workbench_login_enabled'];
        if ($explicit) {
            $override = $data['ad_login_override'];
        } else {
            $inherited = self::policyAllowsDept($target->ad_dept_path, $policy);
            $override = $enabled === $inherited ? null : ($enabled ? 'allow' : 'deny');
        }
        if ($target->ad_disabled && $enabled) {
            throw ValidationException::withMessages([$field => '该集团 AD 账号已停用，无法开启工作台登录。']);
        }
        $wantLogin = self::effectiveWorkbenchLogin($target->ad_disabled, $target->ad_dept_path, $override, $policy);
        if (! $wantLogin && $actor->is($target)) {
            throw ValidationException::withMessages([$field => '不能关闭自己的工作台登录。']);
        }
        $reason = $override === $target->ad_login_override ? $target->ad_login_override_reason : null;
        $target->ad_login_override = $override;
        $target->ad_login_override_reason = $override === null ? null
            : (array_key_exists('ad_login_override_reason', $data) ? $data['ad_login_override_reason'] : $reason);
        $this->saveLoginState($target, $wantLogin);
    }

    private function saveLoginState(User $user, bool $wantLogin, bool $revoke = false, bool $clearPinAndTerminals = false): void
    {
        $closing = $user->exists && $user->workbench_login_enabled && ! $wantLogin;
        $user->workbench_login_enabled = $wantLogin;
        if ($revoke || $closing || $clearPinAndTerminals) {
            $this->revoke($user, $clearPinAndTerminals);
        } else {
            $user->save();
        }
    }

    public function enabled(?int $tenantId = null): bool
    {
        try {
            return $this->record($tenantId)?->is_enabled ?? $this->defaults($tenantId)['is_enabled'];
        } catch (AdDirectoryException) {
            // A broken optional file must never prevent local administrators signing in.
            return false;
        }
    }

    private function record(?int $tenantId): ?AdDirectoryConfig
    {
        return AdDirectoryConfig::withoutGlobalScope(TenantScope::class)
            ->where('tenant_key', $tenantId ?? 0)->where('tenant_id', $tenantId)->first();
    }

    private function defaults(?int $tenantId): array
    {
        return $tenantId === null ? AdConfigData::defaults() : self::UNCONFIGURED;
    }

    /** @return array{array, array<string, true>} Values and the names of secrets that failed to decrypt. */
    private function readRecordAttributes(AdDirectoryConfig $record): array
    {
        $values = $record->only(AdConfigData::PUBLIC_FIELDS);
        $unreadable = [];
        foreach (['bind_password', 'ca_cert_pem'] as $field) {
            try {
                $values[$field] = $record->getAttribute($field);
            } catch (DecryptException) {
                $values[$field] = null;
                $unreadable[$field] = true;
            }
        }

        return [$values, $unreadable];
    }

    /** @return array{array, array<string, true>} */
    private function settings(?AdDirectoryConfig $record, ?int $tenantId): array
    {
        if (! $record) {
            return [$this->defaults($tenantId), []];
        }
        [$values, $unreadable] = $this->readRecordAttributes($record);
        $values = AdConfigData::normalize($values);
        $values['config_source'] = 'database';
        // A damaged credential is not an invitation to use the platform password or a different CA.
        if (! $unreadable && $tenantId === null && blank($values['bind_password'])) {
            $defaults = AdConfigData::defaults();
            if (AdConfigData::trustBoundary($values) === AdConfigData::trustBoundary($defaults)) {
                $values['bind_password'] = $defaults['bind_password'] ?? null;
            }
        }

        return [$values, $unreadable];
    }

    private function applyDraft(#[\SensitiveParameter] array $values, #[\SensitiveParameter] array $draft, array $unreadable, bool $testing): array
    {
        foreach (['bind_password', 'ca_cert_pem'] as $secret) {
            if (blank($draft[$secret] ?? null)) {
                unset($draft[$secret]);
            }
        }
        if ($draft['clear_ca_cert_pem'] ?? false) {
            $draft['ca_cert_pem'] = null;
        }
        foreach (['server', 'ca_file', 'tls_server_name', 'base_dn', 'sync_base_dn', 'bind_dn', 'strip_ou_prefix'] as $key) {
            if (array_key_exists($key, $draft)) {
                $draft[$key] ??= '';
            }
        }

        try {
            $settings = AdConfigData::normalize(array_replace($values, Arr::except($draft, ['clear_ca_cert_pem'])));
            $connecting = $testing || $settings['is_enabled'];
            // Check submitted targets even when disabled. Check stored targets before requesting a missing secret.
            $checkTarget = array_key_exists('server', $draft) || $unreadable
                || (filled($settings['server'] ?? null) && blank($settings['bind_password'] ?? null));
            if (filled($draft['server'] ?? null) || ($connecting && $checkTarget)) {
                [, $uriPort] = AdConfigData::parseServer($settings['server'] ?? '', $settings['use_starttls'] ?? false);
                if ($connecting && isset($uriPort, $settings['port']) && $uriPort !== $settings['port']) {
                    throw AdDirectoryException::unconfigured();
                }
            }
        } catch (AdDirectoryException $error) {
            if ($error->errorCode !== 'AD_UNCONFIGURED') {
                throw $error;
            }
            throw ValidationException::withMessages(['server' => '请检查集团 AD 服务器的加密协议、主机名和端口。']);
        }
        if ($connecting && isset($unreadable['bind_password']) && ! isset($draft['bind_password'])) {
            throw ValidationException::withMessages([
                'bind_password' => $testing
                    ? '已保存的只读服务账号密码无法解密，请重新填写后再测试连接。'
                    : '已保存的只读服务账号密码无法解密，请重新填写后再保存。',
            ]);
        }
        $replacingCa = isset($unreadable['ca_cert_pem']) && array_key_exists('ca_cert_pem', $draft);
        if ($connecting && isset($unreadable['ca_cert_pem']) && ! $replacingCa) {
            throw ValidationException::withMessages(['ca_cert_pem' => '已保存的 CA 证书无法解密，请重新填写或清空证书。']);
        }
        if (! isset($draft['bind_password']) && ($replacingCa || AdConfigData::trustBoundary($settings) !== AdConfigData::trustBoundary($values))) {
            if ($connecting) {
                throw ValidationException::withMessages([
                    'bind_password' => '修改服务器、端口、加密方式、证书或只读账号时，必须重新填写只读账号密码。',
                ]);
            }
            $settings['bind_password'] = null;
        }

        return $settings;
    }

    public function publicConfig(?int $tenantId): array
    {
        $record = $this->record($tenantId);
        try {
            [$values, $unreadable] = $this->settings($record, $tenantId);
        } catch (AdDirectoryException) {
            // Keep the administration page available. Never use this display fallback to connect.
            if ($record) {
                [$values, $unreadable] = $this->readRecordAttributes($record);
                $values['config_source'] = 'database';
            } else {
                $values = [...self::UNCONFIGURED, 'login_access_policy' => 'dept_whitelist'];
                $unreadable = [];
            }
        }

        return [
            ...Arr::only($values, AdConfigData::PUBLIC_FIELDS),
            'allowed_dept_prefixes' => $values['allowed_dept_prefixes'] ?? [],
            'default_workbench_permissions' => $values['default_workbench_permissions'] ?? [],
            'default_line_assignment' => $values['default_line_assignment'] ?? 'none',
            'default_line_ids' => $values['default_line_ids'] ?? [],
            'role_mapping_rules' => $values['role_mapping_rules'] ?? [],
            'config_source' => $values['config_source'],
            'has_bind_password' => filled($values['bind_password'] ?? null),
            'has_ca_cert_pem' => filled($values['ca_cert_pem'] ?? null),
            'credentials_unreadable' => (bool) $unreadable,
            'last_tested_at' => $record?->last_tested_at,
            'last_test_ok' => $record?->last_test_ok,
            'last_test_summary' => $record?->last_test_summary,
            'last_synced_at' => $record?->last_synced_at,
        ];
    }

    public function saveConfig(User $actor, #[\SensitiveParameter] array $draft): void
    {
        DB::transaction(function () use ($actor, $draft) {
            $record = AdDirectoryConfig::where('tenant_key', $actor->tenant_id ?? 0)->where('tenant_id', $actor->tenant_id)->lockForUpdate()->first()
                ?? new AdDirectoryConfig(['tenant_key' => $actor->tenant_id ?? 0, 'tenant_id' => $actor->tenant_id]);
            [$baseline, $unreadable] = $this->settings($record->exists ? $record : null, $actor->tenant_id);
            $settings = $this->applyDraft($baseline, $draft, $unreadable, testing: false);
            if ($settings['is_enabled']) {
                $this->validateConnection($settings);
            }
            if ($unreadable) {
                // Eloquent compares encrypted casts by decrypting both originals and replacements.
                // Drop broken originals from this locked instance before assigning any changes.
                $record->setRawAttributes(array_diff_key($record->getAttributes(), $unreadable), sync: true);
            }
            $record->fill(Arr::only($settings, AdConfigData::PUBLIC_FIELDS));
            if (filled($draft['bind_password'] ?? null) || blank($settings['bind_password'] ?? null)) {
                $record->bind_password = $settings['bind_password'] ?? null;
            }
            if (! $record->exists || filled($draft['ca_cert_pem'] ?? null) || ($draft['clear_ca_cert_pem'] ?? false)) {
                $record->ca_cert_pem = $settings['ca_cert_pem'] ?? null;
            }
            $record->updated_by_id = $actor->id;
            if ($record->isDirty()) {
                $record->last_tested_at = $record->last_test_ok = $record->last_test_summary = null;
            }
            $record->save();
            if ($record->wasRecentlyCreated || $record->wasChanged(self::POLICY_FIELDS)) {
                $inheriting = User::withoutGlobalScope(TenantScope::class)->where('tenant_id', $actor->tenant_id)
                    ->where('auth_source', 'ad')->where('ad_disabled', false)->whereNull('ad_login_override')
                    ->orderBy('id')->lockForUpdate()->get();
                foreach ($inheriting as $user) {
                    $wantLogin = self::policyAllowsDept($user->ad_dept_path, $settings);
                    if ($user->workbench_login_enabled !== $wantLogin && ($wantLogin || ! $user->is($actor))) {
                        $this->saveLoginState($user, $wantLogin);
                    }
                }
            }
            $mappingChanged = Arr::only($baseline, AdConfigData::MAPPING_FIELDS) !== Arr::only($settings, AdConfigData::MAPPING_FIELDS);
            $counts = $mappingChanged ? $this->recalculateRights($actor->tenant_id, $settings, false) : [];
            AuditLog::create([
                'tenant_id' => $actor->tenant_id, 'user_id' => $actor->id, 'entity_type' => AdDirectoryConfig::class,
                'entity_id' => $record->id, 'action' => 'ad_config_updated',
                'before_state' => Arr::only($baseline, AdConfigData::MAPPING_FIELDS),
                'after_state' => [...$record->only([...AdConfigData::FLAGS, ...AdConfigData::MAPPING_FIELDS,
                    'sync_cron', 'login_access_policy', 'allowed_dept_prefixes']), ...$counts],
            ]);
        }, 3);
    }

    private function validateConnection(#[\SensitiveParameter] array $settings): AdConfigData
    {
        try {
            return new AdConfigData($settings);
        } catch (AdDirectoryException $error) {
            if ($error->errorCode !== 'AD_UNCONFIGURED') {
                throw $error;
            }
            throw ValidationException::withMessages(['server' => '请检查加密协议、主机名、端口、CA 证书、目录根及只读账号和密码。']);
        }
    }

    private function readOrganization(?int $tenantId, ?AdDirectoryConfig $record, #[\SensitiveParameter] array $draft): array
    {
        [$baseline, $unreadable] = $this->settings($record, $tenantId);
        $settings = $this->applyDraft($baseline, $draft, $unreadable, testing: true);
        $config = $draft ? $this->validateConnection($settings) : new AdConfigData($settings);
        $snapshot = $this->transport->snapshot($config, countsOnly: true);
        $active = array_filter($snapshot['users'], static function (array $entry) use ($settings) {
            $status = (string) ($entry['userAccountControl'] ?? '');

            return (! $settings['require_employee_id'] || filled($entry['employeeID'] ?? null))
                && ctype_digit($status) && ! ((int) $status & 2);
        });

        return [$config, $settings['strip_ou_prefix'], $snapshot['ous'], $active];
    }

    public function browseOus(?int $tenantId, #[\SensitiveParameter] array $draft): array
    {
        try {
            [$config, $prefix, $ous, $active] = $this->readOrganization($tenantId, $this->record($tenantId), $draft);
            $items = [];
            foreach ($ous as $ou) {
                $dn = $ou['distinguishedName'];
                $path = LdapBerCodec::ouPath($dn);
                if ($path === '' || ! mb_check_encoding([$dn, $path], 'UTF-8') || str_contains($path, "\0")) {
                    throw new AdDirectoryException;
                }
                $items[$path] = [
                    'path' => LdapBerCodec::department($path, $prefix), 'dn' => $dn,
                    'direct_active_count' => 0, 'subtree_active_count' => 0,
                ];
            }
            // Count actual OU ancestors before removing display prefixes. Embedded slashes are escaped by ouPath.
            foreach ($active as $entry) {
                $path = LdapBerCodec::ouPath($entry['distinguishedName']);
                if (isset($items[$path])) {
                    $items[$path]['direct_active_count']++;
                }
                while ($path !== '') {
                    if (isset($items[$path])) {
                        $items[$path]['subtree_active_count']++;
                    }
                    $slash = strrpos($path, '/');
                    $path = $slash === false ? '' : substr($path, 0, $slash);
                }
            }
            usort($items, fn ($a, $b) => strcmp($a['path'], $b['path']) ?: strcmp($a['dn'], $b['dn']));

            return [
                'protocol' => $config->useStarttls ? 'starttls' : 'ldaps', 'sync_base_dn' => $config->syncBaseDn,
                'total_active_employees' => count($active), 'items' => $items,
            ];
        } catch (ValidationException|AdDirectoryException $error) {
            throw $error;
        } catch (Throwable) {
            throw new AdDirectoryException;
        }
    }

    public function testConnection(?int $tenantId, #[\SensitiveParameter] array $draft): array
    {
        $record = $this->record($tenantId);
        try {
            [$config, , $ous, $active] = $this->readOrganization($tenantId, $record, $draft);
            $summary = ['ok' => true, 'protocol' => $config->useStarttls ? 'starttls' : 'ldaps',
                'ou_count' => count($ous), 'sample_active_employees' => count($active),
                'message' => '集团 AD 连通性正常。', 'tested_at' => now()->toIso8601String()];

            return $summary;
        } catch (ValidationException $error) {
            throw $error;
        } catch (Throwable $error) {
            $failure = $error instanceof AdDirectoryException ? $error : new AdDirectoryException;
            $summary = ['ok' => false, 'message' => $failure->getMessage(), 'tested_at' => now()->toIso8601String()];
            throw $failure;
        } finally {
            if (! $draft && $record && isset($summary)) {
                // A connection test may finish after an administrator has replaced its configuration.
                DB::transaction(function () use ($record, $summary) {
                    $current = AdDirectoryConfig::whereKey($record->id)->lockForUpdate()->first();
                    $fields = [...AdConfigData::PUBLIC_FIELDS, 'bind_password', 'ca_cert_pem'];
                    if ($current && Arr::only($current->getRawOriginal(), $fields) === Arr::only($record->getRawOriginal(), $fields)) {
                        $current->update(['last_tested_at' => now(), 'last_test_ok' => $summary['ok'], 'last_test_summary' => $summary]);
                    }
                });
            }
        }
    }

    private function enabledSettings(?int $tenantId): array
    {
        $record = $this->record($tenantId);
        if ($record && ! $record->is_enabled) {
            throw AdDirectoryException::unconfigured();
        }
        [$settings, $unreadable] = $this->settings($record, $tenantId);
        if ($unreadable || ! $settings['is_enabled']) {
            throw AdDirectoryException::unconfigured();
        }

        return $settings;
    }

    public function authenticateByEmployeeNo(User $user, #[\SensitiveParameter] string $password): bool
    {
        try {
            if (! $user->isAdUser() || $password === '' || ! $user->canLoginWorkbench() || blank($user->employee_no)) {
                return false;
            }
            $config = new AdConfigData($this->enabledSettings($user->tenant_id));
            $entries = $this->transport->findEmployee($config, $user->employee_no);
            if (count($entries) !== 1) {
                return false;
            }
            $entry = $entries[0];
            if (! ctype_digit((string) ($entry['userAccountControl'] ?? '')) || ((int) $entry['userAccountControl'] & 2)
                || blank($entry['distinguishedName'] ?? null)
                || mb_strtolower($entry['employeeID'] ?? '') !== mb_strtolower($user->employee_no)
                || (filled($user->ad_account) && mb_strtolower($entry['sAMAccountName'] ?? '') !== mb_strtolower($user->ad_account))) {
                return false;
            }

            return $this->transport->bindUser($config, $entry['distinguishedName'], $password);
        } catch (AdDirectoryException $error) {
            throw $error;
        } catch (Throwable) {
            throw new AdDirectoryException;
        } finally {
            $password = '';
        }
    }

    public function syncDirectory(?int $tenantId, ?User $actor, string $trigger): AdSyncRun
    {
        $key = $tenantId ?? 0;
        $lock = Cache::lock("mes-ad-sync:{$key}", 180);
        if (! $lock->get()) {
            throw new DomainException('集团 AD 同步正在进行中，请稍后再试。');
        }
        try {
            return app(TenantContext::class)->within($tenantId, function () use ($tenantId, $actor, $trigger, $key, $lock) {
                $start = hrtime(true);
                $run = AdSyncRun::create(['tenant_id' => $tenantId, 'tenant_key' => $key, 'actor_id' => $actor?->id,
                    'trigger' => $trigger, 'status' => 'running', 'started_at' => now()]);
                try {
                    $settings = $this->enabledSettings($tenantId);
                    $snapshot = $this->transport->snapshot(new AdConfigData($settings));
                    $ous = [];
                    foreach ($snapshot['ous'] as $entry) {
                        $path = LdapBerCodec::ouPath($entry['distinguishedName']);
                        $guid = LdapBerCodec::guid($entry['objectGUID']);
                        if (isset($ous[$path]) && $ous[$path] !== $guid) {
                            throw new AdDirectoryException;
                        }
                        $ous[$path] = $guid;
                    }
                    if (! $lock->isOwnedByCurrentProcess()) {
                        throw new AdDirectoryException;
                    }

                    return DB::transaction(function () use ($run, $start, $settings, $snapshot, $ous, $lock) {
                        $record = AdDirectoryConfig::where('tenant_key', $run->tenant_key)->where('tenant_id', $run->tenant_id)->lockForUpdate()->first();
                        [$current, $unreadable] = $this->settings($record, $run->tenant_id);
                        if ($unreadable || $settings !== $current) {
                            throw new AdDirectoryException;
                        }
                        [$counts, $samples] = $this->applySnapshot($run, $settings, $snapshot['users'], $ous);
                        if (! $lock->isOwnedByCurrentProcess()) {
                            throw new AdDirectoryException;
                        }
                        $run->update([...$counts, 'status' => $counts['conflict_count'] ? 'partial' : 'succeeded',
                            'summary' => ['ou_count' => count($ous), ...$counts], 'error_samples' => $samples,
                            'finished_at' => now(), 'duration_ms' => (int) ((hrtime(true) - $start) / 1000000)]);
                        $record?->update(['last_synced_at' => now()]);
                        AuditLog::create(['tenant_id' => $run->tenant_id, 'user_id' => $run->actor_id,
                            'entity_type' => AdSyncRun::class, 'entity_id' => $run->id,
                            'action' => 'ad_directory_synced', 'after_state' => $counts]);

                        return $run;
                    }, 3);
                } catch (Throwable $error) {
                    $failure = $error instanceof AdDirectoryException ? $error : new AdDirectoryException;
                    $run->update(['status' => 'failed', 'error_message' => $failure->getMessage(), 'finished_at' => now(),
                        'duration_ms' => (int) ((hrtime(true) - $start) / 1000000)]);
                    throw $failure;
                }
            });
        } finally {
            $lock->release();
        }
    }

    private function applySnapshot(AdSyncRun $run, #[\SensitiveParameter] array $settings, array $entries, array $ous): array
    {
        $counts = array_fill_keys(['synced_count', 'created_count', 'updated_count', 'linked_count', 'disabled_count',
            'reenabled_count', 'skipped_non_employee_count', 'conflict_count'], 0);
        $samples = [];
        $users = User::withoutGlobalScope(TenantScope::class)->where('tenant_id', $run->tenant_id)
            ->orderBy('id')->lockForUpdate()->with(['roles', 'permissions'])->get()->keyBy('id');
        $workers = Worker::where('tenant_id', $run->tenant_id)->get(['id', 'code']);
        $workerCodes = $workers->pluck('code', 'id');
        $freeWorkers = $workers->pluck('id', 'code')->all();
        $keys = $links = [];
        // Keep the initial reservation set throughout the run, even if a previous row released its key.
        $reserved = User::withoutGlobalScope(TenantScope::class)->toBase()
            ->select(['id', 'username', 'employee_no', 'ad_account', 'email', 'worker_id'])->cursor();
        foreach ($reserved as $user) {
            foreach (['username', 'employee_no', 'ad_account', 'email'] as $field) {
                if (filled($user->{$field})) {
                    $keys[$field][mb_strtolower($user->{$field})][] = $user->id;
                }
            }
            if ($user->worker_id && isset($workerCodes[$user->worker_id])) {
                $code = $workerCodes[$user->worker_id];
                unset($freeWorkers[$code]);
                $links[mb_strtolower($code)][] = $user->id;
            }
        }

        $plan = $frequency = $claims = [];
        foreach ($entries as $entry) {
            $account = trim($entry['sAMAccountName'] ?? '');
            $no = trim($entry['employeeID'] ?? '');
            $disabled = (bool) ((int) ($entry['userAccountControl'] ?? 0) & 2);
            $accountKey = mb_strtolower($account);
            $matches = $keys['ad_account'][$accountKey] ?? [];
            $matchedAccount = $matches !== [];
            if ($accountKey !== '') {
                $frequency['account'][$accountKey] = 1 + ($frequency['account'][$accountKey] ?? 0);
            }
            if ($no === '' && $settings['require_employee_id']) {
                if (! $disabled || ! $matchedAccount) {
                    $counts['skipped_non_employee_count']++;
                    continue;
                }
            } elseif ($no === '') {
                $no = $account;
            }
            $numberKey = mb_strtolower($no);
            $mail = trim($entry['mail'] ?? '');
            $mailKey = mb_strtolower($mail);
            foreach (['number' => $numberKey, 'mail' => $mailKey] as $field => $value) {
                if ($value !== '') {
                    $frequency[$field][$value] = 1 + ($frequency[$field][$value] ?? 0);
                }
            }
            $owners = array_unique([...($keys['employee_no'][$numberKey] ?? []), ...($keys['username'][$numberKey] ?? [])]);
            if (! $matchedAccount && $settings['link_existing_by_employee_no']) {
                $matches = array_values(array_unique([...$owners, ...($links[$numberKey] ?? [])]));
            }
            $target = count($matches) === 1 ? $users->get($matches[0]) : null;
            if (! $matchedAccount && $target && ($target->auth_source !== 'local' || filled($target->ad_account)
                || ! $target->isUserAccount() || $target->hasRole('Admin'))) {
                // Keep the reservation as a conflict. An employee number cannot reassign a bound directory identity.
                $target = null;
            }
            if ($target) {
                $claims[$target->id] = 1 + ($claims[$target->id] ?? 0);
            }
            $plan[] = compact('entry', 'account', 'accountKey', 'no', 'numberKey', 'mail', 'mailKey', 'target',
                'matches', 'owners', 'disabled');
        }
        $apply = $this->mappingApplier($run->tenant_id, $settings);

        foreach ($plan as $row) {
            $target = $row['target'];
            $no = $row['no'];
            $disabled = $row['disabled'];
            $entry = $row['entry'];
            try {
                if ($row['account'] === '' || mb_strlen($row['account']) > 128 || mb_strlen($no) > 64
                    || ! ctype_digit((string) ($entry['userAccountControl'] ?? ''))
                    || ! mb_check_encoding($entry, 'UTF-8') || str_contains(implode('', $entry), "\0")) {
                    throw new DomainException('账号、工号或账号状态无效。');
                }
                if ($frequency['account'][$row['accountKey']] > 1 || ($frequency['number'][$row['numberKey']] ?? 0) > 1
                    || ($target && $claims[$target->id] > 1)) {
                    throw new DomainException('目录账号、工号或关联目标重复。');
                }
                if (($row['matches'] && ! $target) || array_diff($row['owners'], [$target?->id])
                    || (! $target && isset($keys['email'][$row['numberKey']]))
                    || ($target && (! $target->isUserAccount() || (! $target->isAdUser() && $target->hasRole('Admin'))
                        || ($disabled && $target->id === $run->actor_id)))) {
                    throw new DomainException('账号已占用或属于受保护的用户。');
                }
                if ($disabled && (! $target || ($no === '' && ! $target->isAdUser()))) {
                    continue;
                }
                if (! $target && mb_strlen($no) > 50) {
                    throw new DomainException('工号超过新账号长度上限。');
                }
                $mail = $row['mail'];
                if (! filter_var($mail, FILTER_VALIDATE_EMAIL) || mb_strlen($mail) > 255
                    || ($frequency['mail'][$row['mailKey']] ?? 0) > 1
                    || array_diff($keys['email'][$row['mailKey']] ?? [], [$target?->id])) {
                    $mail = null;
                }
                $new = ! $target;
                $link = $target && ! $target->isAdUser();
                $wasDisabled = (bool) $target?->ad_disabled;
                $profile = $no === '' ? [] : $this->profile($entry, $ous, $settings['strip_ou_prefix'], $row['account'], $no, $mail);
                // A concurrent unique-key collision must roll back just this employee, including on PostgreSQL.
                DB::transaction(function () use ($run, $settings, $freeWorkers, $apply, $no, $target, $new, $link, $disabled, $profile) {
                    $user = $target ?? new User([
                        'tenant_id' => $run->tenant_id, 'username' => $no, 'account_type' => 'user',
                        'worker_id' => $freeWorkers[$no] ?? null,
                    ]);
                    $user->fill($profile);
                    if ($new) {
                        $user->password = $this->randomAdPasswordHash();
                    }
                    if ($new || $link) {
                        $user->force_password_change = false;
                        $user->email_verified_at = now();
                    }
                    $user->last_ad_sync_at = now();
                    $user->ad_disabled = $disabled;
                    $wantLogin = self::effectiveWorkbenchLogin($disabled, $user->ad_dept_path, $user->ad_login_override, $settings);
                    if ($run->actor_id !== null && $user->id === $run->actor_id && $user->workbench_login_enabled) {
                        $wantLogin = true;
                    }
                    $this->saveLoginState($user, $wantLogin, revoke: $link, clearPinAndTerminals: $disabled);
                    if ($new || ! $user->ad_rights_customized) {
                        $apply($user);
                    }
                });
                $counts['synced_count']++;
                $counts[$new ? 'created_count' : ($link ? 'linked_count' : 'updated_count')]++;
                if ($disabled && ! $wasDisabled) {
                    $counts['disabled_count']++;
                } elseif (! $disabled && $wasDisabled) {
                    $counts['reenabled_count']++;
                }
            } catch (DomainException|UniqueConstraintViolationException $error) {
                $counts['conflict_count']++;
                if (count($samples) < 50) {
                    $samples[] = ['employee_no' => preg_match('/\A[a-z0-9_-]{5,64}\z/i', $no) ? substr($no, 0, 1).'***'.substr($no, -2) : '***',
                        'reason' => $error instanceof DomainException ? $error->getMessage() : '账号标识已被占用。'];
                }
            }
        }

        return [$counts, $samples];
    }

    private function profile(array $entry, array $ous, string $prefix, string $account, string $no, ?string $mail): array
    {
        $dn = $entry['distinguishedName'] ?? '';
        $path = LdapBerCodec::ouPath($dn);
        $manager = LdapBerCodec::dnValues($entry['manager'] ?? '', 'CN')[0] ?? '';
        if (! mb_check_encoding([$path, $manager], 'UTF-8') || str_contains($path.$manager, "\0")) {
            throw new DomainException('部门或主管信息格式无效。');
        }

        return [
            'auth_source' => 'ad', 'employee_no' => $no, 'ad_account' => $account,
            'name' => mb_substr(trim($entry['displayName'] ?? '') ?: (trim($entry['cn'] ?? '') ?: $account), 0, 128),
            'email' => $mail, 'ad_dn' => mb_substr($dn, 0, 512), 'ad_ou_guid' => $ous[$path] ?? null,
            'ad_dept_path' => mb_substr(LdapBerCodec::department($path, $prefix), 0, 512),
            'ad_company' => mb_substr($entry['company'] ?? '', 0, 128) ?: null,
            'ad_title' => mb_substr($entry['title'] ?? '', 0, 128) ?: null,
            'ad_manager_name' => mb_substr($manager, 0, 128) ?: null,
        ];
    }

    private function randomAdPasswordHash(): string
    {
        // AD users never authenticate with this high-entropy placeholder. It versions browser sessions.
        return Hash::driver('bcrypt')->make(Str::password(40), ['rounds' => 4]);
    }

    /** Call with the locked account. */
    public function revoke(User $user, bool $clearPinAndTerminals = false): void
    {
        $user->setRememberToken(null);
        if ($user->isAdUser()) {
            // AuthenticateSession and pending two-factor challenges both check the stored hash.
            $user->password = $this->randomAdPasswordHash();
        }
        if ($clearPinAndTerminals) {
            $user->pin = null;
        }
        $user->save();
        if ($clearPinAndTerminals) {
            app(StationBadgeAccess::class)->invalidateSessions($user);
        }
        $user->tokens()->delete();
        if (config('session.driver') === 'database') {
            DB::connection(config('session.connection'))->table(config('session.table', 'sessions'))->where('user_id', $user->id)->delete();
        }
    }
}
