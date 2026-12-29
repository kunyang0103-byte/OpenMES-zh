<?php

namespace App\Services\Ad;

use App\Support\WorkbenchPermissions;
use JsonException;
use Symfony\Component\HttpFoundation\IpUtils;

final readonly class AdConfigData
{
    private const SERVER = '~\A(ldaps?)://([a-z0-9.-]+|\[[a-f0-9:.]+\])(?::([0-9]{1,5}))?\z~i';

    public const FLAGS = ['is_enabled', 'use_starttls', 'require_employee_id', 'auto_sync_enabled',
        'default_workbench_login_enabled', 'link_existing_by_employee_no'];

    public const MAPPING_FIELDS = ['default_role_name', 'default_workbench_permissions', 'default_line_assignment',
        'default_line_ids', 'role_mapping_rules'];

    public const PUBLIC_FIELDS = [...self::FLAGS, ...self::MAPPING_FIELDS, 'server', 'port', 'tls_server_name', 'ca_file', 'base_dn',
        'sync_base_dn', 'bind_dn', 'strip_ou_prefix', 'sync_cron', 'login_access_policy', 'allowed_dept_prefixes'];

    public string $host;

    public int $port;

    public bool $useStarttls;

    public string $tlsServerName;

    public string $caFile;

    public ?string $caCertPem;

    public string $baseDn;

    public string $syncBaseDn;

    public string $bindDn;

    public string $bindPassword;

    public function __construct(#[\SensitiveParameter] array $settings)
    {
        $settings = self::normalize($settings);
        $this->useStarttls = $settings['use_starttls'] ?? false;
        [$this->host, $uriPort] = self::parseServer($settings['server'] ?? '', $this->useStarttls);
        $name = trim($settings['tls_server_name'] ?? '');
        $this->tlsServerName = self::host($name === '' ? $this->host : $name);
        $port = $settings['port'] ?? $uriPort ?? ($this->useStarttls ? 389 : 636);
        if (! ctype_digit((string) $port) || $port < 1 || $port > 65535 || ($uriPort !== null && $uriPort !== (int) $port)) {
            throw AdDirectoryException::unconfigured();
        }
        $this->port = (int) $port;
        $this->baseDn = trim($settings['base_dn'] ?? '');
        $this->syncBaseDn = trim($settings['sync_base_dn'] ?? '') ?: $this->baseDn;
        $this->bindDn = trim($settings['bind_dn'] ?? '');
        $this->bindPassword = $settings['bind_password'] ?? '';
        if (blank($this->bindPassword) || $this->baseDn === '' || $this->bindDn === '') {
            throw AdDirectoryException::unconfigured();
        }
        $this->caFile = trim($settings['ca_file'] ?? '');
        $this->caCertPem = trim($settings['ca_cert_pem'] ?? '') ?: null;
        $pem = $this->caCertPem;
        if ($pem === null && str_starts_with($this->caFile, '/') && is_file($this->caFile)) {
            $pem = @file_get_contents($this->caFile, false, null, 0, 2097152);
        }
        if ($pem && preg_match_all('/-----BEGIN CERTIFICATE-----.*?-----END CERTIFICATE-----/s', $pem, $certs)) {
            foreach ($certs[0] as $cert) {
                if (@openssl_x509_read($cert)) {
                    return;
                }
            }
        }
        throw AdDirectoryException::unconfigured();
    }

    /** Compare effective connection settings even for incomplete, disabled drafts. */
    public static function trustBoundary(#[\SensitiveParameter] array $settings): array
    {
        $uri = strtolower(trim($settings['server'] ?? ''));
        $starttls = $settings['use_starttls'] ?? false;
        $port = $settings['port'] ?? null;
        $host = '';
        if (preg_match(self::SERVER, $uri, $parts)) {
            $host = $parts[2];
            if (! isset($parts[3]) || $port === null || $port === (int) $parts[3]) {
                $uri = $parts[1].'://'.$host;
                $port ??= isset($parts[3]) ? (int) $parts[3] : null;
            }
        }
        $tlsName = strtolower(trim($settings['tls_server_name'] ?? ''));

        return [
            $uri, $port ?? ($starttls ? 389 : 636), $starttls, $tlsName === '' ? trim($host, '[]') : $tlsName,
            trim($settings['ca_file'] ?? ''), trim($settings['ca_cert_pem'] ?? ''), trim($settings['bind_dn'] ?? ''),
        ];
    }

    /** @return array{string, ?int} Validate even an incomplete draft without loading credentials or certificates. */
    public static function parseServer(string $server, bool $useStarttls): array
    {
        if (! preg_match(self::SERVER, trim($server), $parts) || strtolower($parts[1]) !== ($useStarttls ? 'ldap' : 'ldaps')) {
            throw AdDirectoryException::unconfigured();
        }
        $host = trim($parts[2], '[]');
        $port = isset($parts[3]) ? (int) $parts[3] : null;
        if (($host !== $parts[2] && ! filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6))
            || ($port !== null && ($port < 1 || $port > 65535))) {
            throw AdDirectoryException::unconfigured();
        }

        return [self::host($host), $port];
    }

    private static function host(string $host): string
    {
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            self::assertAllowedAddress($host);

            return $host;
        }

        // Reject local aliases and non-canonical numeric forms recognized by system resolvers.
        if (strlen($host) > 253 || str_ends_with($host, '.') || ! filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            || preg_match('/(?:^|\.)(?:localhost|localdomain|ip6-localhost|ip6-loopback)$/iD', $host)
            || preg_match('/^(?:0x[0-9a-f]+|[0-9]+)(?:\.(?:0x[0-9a-f]+|[0-9]+))*$/iD', $host)) {
            throw AdDirectoryException::unconfigured();
        }

        return $host;
    }

    public static function assertAllowedAddress(string $ip): void
    {
        if (! filter_var($ip, FILTER_VALIDATE_IP)) {
            throw AdDirectoryException::unconfigured();
        }
        if (IpUtils::checkIp($ip, '::ffff:0:0/96')) {
            $ip = inet_ntop(substr(inet_pton($ip), 12));
        }
        // Corporate domain controllers commonly use RFC 1918 networks. Block local and metadata targets only.
        if (IpUtils::checkIp($ip, [
            '0.0.0.0/8', '127.0.0.0/8', '169.254.0.0/16', '::/128', '::1/128', 'fe80::/10',
            '100.100.100.200', 'fd00:ec2::254',
        ])) {
            throw AdDirectoryException::unconfigured();
        }
    }

    public static function defaults(): array
    {
        $settings = config('ad');
        if (isset($settings['enabled'])) {
            $settings['is_enabled'] = $settings['enabled'];
            unset($settings['enabled']);
        }
        foreach (['allowed_dept_prefixes', 'default_workbench_permissions', 'default_line_ids', 'role_mapping_rules'] as $field) {
            if (! is_string($settings[$field] ?? null)) {
                continue;
            }
            $json = trim($settings[$field]);
            try {
                if ($json !== '' && ! str_starts_with($json, '[')) {
                    throw AdDirectoryException::unconfigured();
                }
                $settings[$field] = $json === '' ? [] : json_decode($json, true, 8, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                throw AdDirectoryException::unconfigured();
            }
        }
        $path = $settings['config_path'] ?? '';
        if (! is_string($path)) {
            throw AdDirectoryException::unconfigured();
        }
        if ($path !== '') {
            try {
                $file = json_decode(self::readPrivate($path), true, 8, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                throw AdDirectoryException::unconfigured();
            }
            if (! is_array($file) || array_is_list($file)) {
                throw AdDirectoryException::unconfigured();
            }
            $options = [];
            foreach ($file as $name => $value) {
                $key = preg_replace('/^(?:mes_)?ad_/', '', strtolower($name));
                $key = match ($key) {
                    'enabled' => 'is_enabled',
                    'ldaps_uri' => 'server',
                    default => $key,
                };
                if (! in_array($key, [...self::PUBLIC_FIELDS, 'ca_cert_pem', 'bind_password', 'bind_password_file'], true)
                    || array_key_exists($key, $options)) {
                    throw AdDirectoryException::unconfigured();
                }
                $options[$key] = $value;
            }
            if (array_key_exists('bind_password', $options) || array_key_exists('bind_password_file', $options)) {
                unset($settings['bind_password'], $settings['bind_password_file']);
            }
            $settings = array_replace($settings, $options);
        }
        $settings = self::normalize($settings);
        $settings['config_source'] = $path !== '' ? 'file' : (filled($settings['server'] ?? null) || ($settings['is_enabled'] ?? false) ? 'env' : 'unconfigured');

        return $settings;
    }

    public static function normalize(#[\SensitiveParameter] array $settings): array
    {
        foreach ($settings as $key => $value) {
            if ($key === 'allowed_dept_prefixes') {
                if ($value !== null && ! is_array($value)) {
                    throw AdDirectoryException::unconfigured();
                }
                $settings[$key] = AdDirectoryService::normalizeDeptPrefixes($value ?? []);
            } elseif ($key === 'default_workbench_permissions') {
                $settings[$key] = self::permissions($value ?? []);
            } elseif ($key === 'default_line_ids') {
                $settings[$key] = self::lineIds($value ?? []);
            } elseif ($key === 'role_mapping_rules') {
                $settings[$key] = array_map(self::mappingRule(...), self::items($value ?? [], 100));
            } elseif ($key === 'default_line_assignment') {
                if (! in_array($value, ['none', 'all_lines', 'selected_lines'], true)) {
                    throw AdDirectoryException::unconfigured();
                }
            } elseif ($key === 'login_access_policy') {
                if (! in_array($value, ['all', 'dept_whitelist'], true)) {
                    throw AdDirectoryException::unconfigured();
                }
            } elseif ($key === 'port' && is_string($value)) {
                $port = trim($value);
                if ($port !== '' && ! ctype_digit($port)) {
                    throw AdDirectoryException::unconfigured();
                }
                $settings[$key] = $port === '' ? null : (int) $port;
            } elseif (in_array($key, self::FLAGS, true)) {
                $settings[$key] = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                if ($settings[$key] === null) {
                    throw AdDirectoryException::unconfigured();
                }
            } elseif ($key === 'strip_ou_prefix' && is_bool($value)) {
                $settings[$key] = $value ? 'true' : '';
            } elseif ($value !== null && ! is_string($value) && ! ($key === 'port' && is_int($value))) {
                throw AdDirectoryException::unconfigured();
            } elseif (is_string($value) && str_contains($value, "\0")) {
                throw AdDirectoryException::unconfigured();
            }
        }
        if (filled($settings['bind_password_file'] ?? null)) {
            $settings['bind_password'] = rtrim(self::readPrivate($settings['bind_password_file']), "\r\n");
            unset($settings['bind_password_file']);
        }

        return $settings;
    }

    private static function items(mixed $values, int $limit): array
    {
        if (! is_array($values) || ! array_is_list($values) || count($values) > $limit) {
            throw AdDirectoryException::unconfigured();
        }

        return $values;
    }

    private static function permissions(mixed $values): array
    {
        foreach (self::items($values, 100) as $permission) {
            if (! in_array($permission, WorkbenchPermissions::ALL, true)) {
                throw AdDirectoryException::unconfigured();
            }
        }

        return array_values(array_unique($values));
    }

    private static function lineIds(mixed $values): array
    {
        $ids = [];
        foreach (self::items($values, 1000) as $id) {
            if ((! is_int($id) && ! is_string($id)) || ! filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])) {
                throw AdDirectoryException::unconfigured();
            }
            $ids[(int) $id] = true;
        }

        return array_keys($ids);
    }

    private static function ruleText(mixed $value, int $max): string
    {
        if (! is_string($value) || mb_strlen($value) > $max || str_contains($value, "\0")) {
            throw AdDirectoryException::unconfigured();
        }

        return trim($value);
    }

    private static function mappingRule(mixed $rule): array
    {
        if (! is_array($rule) || array_diff(array_keys($rule), ['name', 'dept_prefix', 'title_keywords', 'role_name', 'workbench_permissions', 'line_ids'])) {
            throw AdDirectoryException::unconfigured();
        }
        $name = self::ruleText($rule['name'] ?? '', 100);
        $role = self::ruleText($rule['role_name'] ?? '', 100);
        $dept = AdDirectoryService::normalizeDeptPrefixes([$rule['dept_prefix'] ?? ''])[0] ?? '';
        $keywords = [];
        foreach (self::items($rule['title_keywords'] ?? [], 30) as $value) {
            $keyword = self::ruleText($value ?? '', 100);
            if ($keyword !== '') {
                $keywords[] = $keyword;
            }
        }
        if ($name === '' || in_array($role, ['', 'Admin', 'After Sales'], true) || ($dept === '' && ! $keywords)) {
            throw AdDirectoryException::unconfigured();
        }

        return [
            'name' => $name, 'dept_prefix' => $dept, 'title_keywords' => array_values(array_unique($keywords)),
            'role_name' => $role, 'workbench_permissions' => self::permissions($rule['workbench_permissions'] ?? []),
            'line_ids' => self::lineIds($rule['line_ids'] ?? []),
        ];
    }

    private static function readPrivate(string $path): string
    {
        $failure = new AdDirectoryException(503, 'AD_FILE_PERMISSIONS', '集团 AD 私有配置文件位置或权限不符合要求。');
        if (! str_starts_with($path, '/') || str_contains($path, "\0")) {
            throw $failure;
        }
        clearstatcache(true, $path);
        $root = dirname(base_path());
        $realRoot = realpath($root);
        if ($realRoot === false || realpath($path) !== $path || str_starts_with($path, $root.'/')
            || str_starts_with($path, $realRoot.'/') || ! is_file($path) || is_link($path)) {
            throw $failure;
        }
        $handle = @fopen($path, 'rb');
        if (! $handle) {
            throw $failure;
        }
        try {
            clearstatcache(true, $path);
            $stat = fstat($handle);
            $entry = @lstat($path);
            if (! $stat || ! $entry || ($stat['mode'] & 0170000) !== 0100000 || ($entry['mode'] & 0170000) !== 0100000
                || $stat['dev'] !== $entry['dev'] || $stat['ino'] !== $entry['ino'] || realpath($path) !== $path
                || ! in_array($stat['mode'] & 07777, [0400, 0440, 0600, 0640], true) || $stat['size'] > 2097152) {
                throw $failure;
            }
            $contents = stream_get_contents($handle, 2097153);
            if ($contents === false || strlen($contents) > 2097152) {
                throw $failure;
            }

            return $contents;
        } finally {
            fclose($handle);
        }
    }
}
