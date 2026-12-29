<?php

namespace Tests\Unit\Services\Ad;

use App\Services\Ad\AdConfigData;
use App\Services\Ad\AdDirectoryException;
use App\Services\Ad\AdDirectoryService;
use App\Services\Ad\LdapBerCodec as Ber;
use App\Services\Ad\NativeLdapTransport;
use InvalidArgumentException;
use Tests\TestCase;

class LdapBerCodecAndTransportTest extends TestCase
{
    private static ?string $certificate = null;

    private static function resolve(string $host): array
    {
        return $host === 'ad.example.invalid' ? ['198.51.100.10'] : [];
    }

    private function settings(): array
    {
        if (! self::$certificate) {
            $key = openssl_pkey_new(['private_key_bits' => 2048]);
            $csr = openssl_csr_new(['commonName' => 'ad.example.invalid'], $key);
            openssl_x509_export(openssl_csr_sign($csr, null, $key, 1), $pem);
            self::$certificate = $pem;
        }

        return ['server' => 'ldaps://ad.example.invalid', 'base_dn' => 'DC=example,DC=invalid',
            'bind_dn' => 'CN=Reader,DC=example,DC=invalid', 'bind_password' => bin2hex(random_bytes(20)),
            'ca_cert_pem' => self::$certificate];
    }

    public function test_ber_lengths_tags_numbers_and_truncation(): void
    {
        foreach ([0, 127, 128, 255, 256, 65536] as $size) {
            $text = str_repeat('X', $size);
            $reader = (new Ber(Ber::sequence(Ber::set(Ber::octet($text)), Ber::boolean(true))))->nested();
            $this->assertSame($text, $reader->nested(0x31)->read(4));
            $this->assertSame("\xff", $reader->read(1));
            $this->assertTrue($reader->done());
        }
        $stream = fopen('php://memory', 'w+b');
        fwrite($stream, "\x84\x01\x00\x00\x00");
        rewind($stream);
        $this->assertSame(16777216, Ber::decodeLength(fn ($n) => fread($stream, $n)));
        fclose($stream);
        foreach ([0, 1, 127, 128, 500, 65535, -1, -129] as $number) {
            $this->assertSame($number, (new Ber(Ber::integer($number)))->number());
        }
        $this->assertSame('020201f4', bin2hex(Ber::integer(500)));
        foreach (["\x04\x80", "\x04\x82\x01", "\x04\x02a", "\x31\x00"] as $bad) {
            try {
                (new Ber($bad))->read(4);
                $this->fail('不能接受截断、不定长或错误类型的消息。');
            } catch (InvalidArgumentException $error) {
                $this->assertNotEmpty($error->getMessage());
            }
        }
    }

    public function test_filter_and_dn_escaping_and_windows_guid(): void
    {
        $this->assertSame('E\2a\28\29\00\5c', Ber::escapeFilter("E*()\0\\"));
        $filter = Ber::filter('(&(|(cn=*)(employeeID=E\2a))(!(userAccountControl:1.2.840.113556.1.4.803:=2)))');
        $and = (new Ber($filter))->nested(0xA0);
        $or = $and->nested(0xA1);
        $this->assertSame('cn', $or->read(0x87));
        $this->assertSame(Ber::octet('employeeID').Ber::octet('E*'), $or->read(0xA3));
        $match = $and->nested(0xA2)->nested(0xA9);
        $this->assertSame('1.2.840.113556.1.4.803', $match->read(0x81));
        $this->assertSame('userAccountControl', $match->read(0x82));
        $this->assertSame('2', $match->read(0x83));
        $dn = 'CN=甲\,乙,OU=A\2CB/%,OU=制造,OU=集团,DC=example,DC=invalid';
        $this->assertSame(['甲,乙'], Ber::dnValues($dn, 'cn'));
        $path = Ber::ouPath($dn);
        $this->assertSame('集团/制造/A,B%2F%25', $path);
        $this->assertSame('制造/A,B%2F%25', Ber::department($path, 'yes'));
        $this->assertSame('A,B%2F%25', Ber::department($path, '集团/制造'));
        $this->assertSame('未分配部门', Ber::department('集团', '1'));
        $this->assertSame($path, Ber::department($path, '集'));
        $uuid = '00112233-4455-6677-8899-aabbccddeeff';
        $this->assertSame($uuid, Ber::guid(hex2bin('33221100554477668899aabbccddeeff')));
        $this->assertSame($uuid, Ber::guid('{'.strtoupper($uuid).'}'));
        $this->expectException(InvalidArgumentException::class);
        Ber::filter('(employeeID=E)(cn=*)');
    }

    public function test_configuration_rejects_downgrades_bad_hosts_ports_and_certificates(): void
    {
        $values = $this->settings();
        $this->assertSame(636, (new AdConfigData($values))->port);
        $file = tempnam(sys_get_temp_dir(), 'ad-ca-');
        try {
            file_put_contents($file, self::$certificate);
            $config = new AdConfigData(['ca_cert_pem' => null, 'ca_file' => $file, 'server' => 'ldaps://ad.example.invalid:65535'] + $values);
            $this->assertSame($file, $config->caFile);
            $this->assertSame(65535, $config->port);
        } finally {
            unlink($file);
        }
        $this->assertSame(389, (new AdConfigData(['server' => 'ldap://ad.example.invalid', 'use_starttls' => true] + $values))->port);
        foreach ([
            ['server' => 'ldap://ad.example.invalid'], ['use_starttls' => true], ['server' => 'https://ad.example.invalid'],
            ['server' => 'ldaps://a@ad.example.invalid'], ['server' => 'ldaps://ad.example.invalid/'],
            ['server' => 'ldaps://ad.example.invalid?q'], ['server' => 'ldaps://*.example.invalid'],
            ['server' => 'ldaps://ad.example.invalid:636', 'port' => 389], ['port' => 0], ['port' => 65536],
            ['tls_server_name' => '*.example.invalid'], ['bind_password' => ' '], ['bind_dn' => ' '], ['base_dn' => ''],
            ['ca_cert_pem' => '无效'], ['ca_cert_pem' => null, 'ca_file' => 'php://input'],
        ] as $override) {
            try {
                new AdConfigData($override + $values);
                $this->fail('无效目录配置不应生效。');
            } catch (AdDirectoryException $error) {
                $this->assertSame('AD_UNCONFIGURED', $error->errorCode);
            }
        }
    }

    public function test_directory_hosts_reject_local_and_metadata_targets_but_allow_private_networks(): void
    {
        $values = $this->settings();
        foreach (['localhost', 'Sub.LOCALHOST', '127.0.0.1', '127.1.2.3', '0.0.0.0', '0.1.2.3', '169.254.169.254',
            '169.254.0.1', '127.1', '0x7f000001', '2130706433', '0177.0.0.1'] as $host) {
            try {
                new AdConfigData(['server' => 'ldaps://'.$host] + $values);
                $this->fail('不应连接到本机、链路本地或非标准数字地址。');
            } catch (AdDirectoryException $error) {
                $this->assertSame('AD_UNCONFIGURED', $error->errorCode);
            }
        }
        foreach (['directory.example.invalid', '10.0', '172.16', '172.31', '192.168'] as $prefix) {
            $host = str_ends_with($prefix, '.invalid') ? $prefix : $prefix.'.0.1';
            $this->assertSame($host, (new AdConfigData(['server' => 'ldaps://'.$host] + $values))->host);
        }
    }

    public function test_blank_ports_use_protocol_defaults_and_numeric_strings_are_normalized(): void
    {
        foreach (['', '   '] as $blank) {
            config(['ad.port' => $blank]);
            $this->assertNull(AdConfigData::defaults()['port']);
            $this->assertSame(636, (new AdConfigData(['port' => $blank] + $this->settings()))->port);
            $this->assertSame(389, (new AdConfigData(['port' => $blank, 'server' => 'ldap://ad.example.invalid',
                'use_starttls' => true] + $this->settings()))->port);
        }
        $this->assertSame(65535, AdConfigData::normalize(['port' => '65535'])['port']);
    }

    public function test_private_files_must_be_absolute_regular_restricted_and_outside_repository(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'ad-conf-');
        $secret = tempnam(sys_get_temp_dir(), 'ad-secret-');
        try {
            $values = $this->settings();
            file_put_contents($secret, $values['bind_password']."\n");
            file_put_contents($file, json_encode(['AD_BIND_PASSWORD_FILE' => $secret, 'server' => $values['server'], 'AD_ENABLED' => true]));
            chmod($file, 0640);
            chmod($secret, 0400);
            config(['ad.config_path' => $file, 'ad.bind_password' => bin2hex(random_bytes(8))]);
            $this->assertTrue(AdConfigData::defaults()['is_enabled']);
            $this->assertSame($values['bind_password'], AdConfigData::defaults()['bind_password']);
            $this->assertSame('file', AdConfigData::defaults()['config_source']);
            file_put_contents($file, json_encode(['ldaps_uri' => $values['server']]));
            $this->assertSame($values['server'], AdConfigData::defaults()['server']);
            file_put_contents($file, json_encode(['AD_BIND_PASSWORD_FILE' => $secret]));
            symlink($file, $file.'.link');
            $large = tempnam(sys_get_temp_dir(), 'ad-conf-');
            file_put_contents($large, str_repeat(' ', 2097153));
            chmod($secret, 0644);
            foreach ([$large, $file, $file.'.link', 'relative.json', base_path('composer.json'), sys_get_temp_dir()] as $path) {
                config(['ad.config_path' => $path]);
                try {
                    AdConfigData::defaults();
                    $this->fail('私有文件权限校验失败。');
                } catch (AdDirectoryException $error) {
                    $this->assertSame('AD_FILE_PERMISSIONS', $error->errorCode);
                    $this->assertStringNotContainsString($path, $error->getMessage());
                }
            }
        } finally {
            if (isset($large)) {
                unlink($large);
            }
            @unlink($file.'.link');
            unlink($file);
            unlink($secret);
        }
    }

    private function response(int $id, int $tag, int $code = 0, ?string $cookie = null): string
    {
        $controls = $cookie === null ? '' : Ber::tlv(0xA0, Ber::sequence(Ber::octet('1.2.840.113556.1.4.319'),
            Ber::octet(Ber::sequence(Ber::integer(0), Ber::octet($cookie)))));

        return Ber::sequence(Ber::integer($id), Ber::tlv($tag, Ber::enumerated($code).Ber::octet('').Ber::octet('敏感诊断')), $controls);
    }

    private function pair(string $responses): array
    {
        [$client, $server] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        fwrite($server, $responses);
        stream_socket_shutdown($server, STREAM_SHUT_WR);

        return [$client, $server];
    }

    public function test_organization_requests_only_ou_and_employee_counting_attributes(): void
    {
        [$client, $server] = $this->pair($this->response(1, 0x61).$this->response(2, 0x65, 0, '')
            .$this->response(3, 0x65, 0, ''));
        try {
            $transport = new NativeLdapTransport(fn () => $client, fn () => true, self::resolve(...));
            $transport->snapshot(new AdConfigData($this->settings()), countsOnly: true);
            $wire = stream_get_contents($server);
            $this->assertStringContainsString(Ber::sequence(Ber::octet('distinguishedName'), Ber::octet('objectGUID')), $wire);
            $this->assertStringContainsString(Ber::sequence(Ber::octet('distinguishedName'), Ber::octet('employeeID'),
                Ber::octet('userAccountControl')), $wire);
            foreach (['displayName', 'mail', 'sAMAccountName', 'company', 'manager', 'title', 'cn'] as $attribute) {
                $this->assertStringNotContainsString(Ber::octet($attribute), $wire);
            }
        } finally {
            fclose($server);
        }
    }

    public function test_policy_configuration_normalizes_prefixes_and_enforces_literal_path_boundaries(): void
    {
        $prefix = '示例制造部/示例一厂';
        $policy = AdConfigData::normalize(['login_access_policy' => 'dept_whitelist', 'default_workbench_login_enabled' => false,
            'allowed_dept_prefixes' => [' /'.$prefix.'/ ', '', ' / ', '示例研发部', $prefix, '示例研发部/']]);
        $this->assertSame([$prefix, '示例研发部'], $policy['allowed_dept_prefixes']);
        $this->assertTrue(AdDirectoryService::policyAllowsDept(' /'.$prefix.'/', $policy));
        $this->assertTrue(AdDirectoryService::policyAllowsDept($prefix.'/装配', $policy));
        foreach ([null, '', '示例制造部', $prefix.'二车间', '示例研发部门'] as $path) {
            $this->assertFalse(AdDirectoryService::policyAllowsDept($path, $policy));
        }
        $this->assertFalse(AdDirectoryService::deptMatchesWhitelist($prefix, []));
        $this->assertFalse(AdDirectoryService::effectiveWorkbenchLogin(true, $prefix, 'allow', $policy));
        $this->assertFalse(AdDirectoryService::effectiveWorkbenchLogin(false, $prefix, 'deny', $policy));
        $this->assertTrue(AdDirectoryService::effectiveWorkbenchLogin(false, null, 'allow', $policy));
        $this->assertFalse(AdDirectoryService::policyAllowsDept($prefix, ['default_workbench_login_enabled' => false]));
        $this->assertTrue(AdDirectoryService::policyAllowsDept(null, []));
        $this->assertSame(AdConfigData::trustBoundary($this->settings()), AdConfigData::trustBoundary($policy + $this->settings()));
        config(['ad.login_access_policy' => 'dept_whitelist', 'ad.allowed_dept_prefixes' => json_encode([$prefix])]);
        $this->assertSame([$prefix], AdConfigData::defaults()['allowed_dept_prefixes']);
        foreach ([['login_access_policy' => 'custom'], ['allowed_dept_prefixes' => 'invalid'],
            ['allowed_dept_prefixes' => array_fill(0, 201, '示例研发部')], ['allowed_dept_prefixes' => [str_repeat('a', 513)]]] as $fields) {
            try {
                AdConfigData::normalize($fields);
                $this->fail('错误的白名单配置不应生效。');
            } catch (AdDirectoryException $error) {
                $this->assertSame('AD_UNCONFIGURED', $error->errorCode);
            }
        }
    }

    public function test_mapping_is_normalized_ordered_and_independent_of_the_ldap_trust_boundary(): void
    {
        $specific = ['name' => ' 工艺工程师 ', 'dept_prefix' => ' /制造部/ ', 'title_keywords' => [' 工艺 ', '', '工艺', 'Engineer'],
            'role_name' => 'Operator', 'workbench_permissions' => ['execution.engineer', 'execution.engineer'], 'line_ids' => [2, '2', 9]];
        $dept = ['name' => '生产主管', 'dept_prefix' => '制造部', 'role_name' => 'Supervisor'];
        $policy = AdConfigData::normalize(['role_mapping_rules' => [$specific, $dept], 'default_line_assignment' => 'selected_lines',
            'default_line_ids' => [1, 1, 8], 'default_role_name' => 'Operator', 'default_workbench_permissions' => ['view work orders']]);
        $this->assertSame(['工艺', 'Engineer'], $policy['role_mapping_rules'][0]['title_keywords']);
        $this->assertSame('制造部', $policy['role_mapping_rules'][0]['dept_prefix']);
        $this->assertSame([2, 9], $policy['role_mapping_rules'][0]['line_ids']);
        $this->assertSame(AdConfigData::trustBoundary($this->settings()), AdConfigData::trustBoundary($policy + $this->settings()));
        $match = fn ($path, $title, $settings) => AdDirectoryService::resolveRoleMapping($path, $title, $settings, [1, 2], [1 => true, 2 => true]);
        $this->assertSame(['rule_name' => '工艺工程师', 'role_name' => 'Operator', 'workbench_permissions' => ['execution.engineer'],
            'line_ids' => [2]], $match('制造部/示例一厂', 'Process ENGINEER', $policy));
        $this->assertSame('工艺工程师', $match('制造部', '高级工艺技术员', $policy)['rule_name']);
        $this->assertSame(['rule_name' => '生产主管', 'role_name' => 'Supervisor', 'workbench_permissions' => [],
            'line_ids' => [1]], $match('制造部', null, $policy));
        $this->assertSame(['rule_name' => null, 'role_name' => 'Operator', 'workbench_permissions' => ['view work orders'],
            'line_ids' => [1]], $match('制造部门', '工艺工程师', $policy));
        $this->assertSame([1, 2], $match(null, null, ['default_line_assignment' => 'all_lines'] + $policy)['line_ids']);
        $this->assertSame([], $match(null, null, ['default_line_assignment' => 'none'] + $policy)['line_ids']);
        config(['ad.role_mapping_rules' => json_encode([$specific, $dept]), 'ad.default_line_ids' => '[1,1,8]']);
        $this->assertSame($policy['role_mapping_rules'], AdConfigData::defaults()['role_mapping_rules']);
        $this->assertSame([1, 8], AdConfigData::defaults()['default_line_ids']);
    }

    public function test_invalid_external_role_mapping_configuration_cannot_grant_privileges(): void
    {
        $rule = ['name' => '生产主管', 'dept_prefix' => '制造部', 'role_name' => 'Supervisor'];
        $invalid = [['default_line_assignment' => 'unknown'], ['default_line_ids' => [-1]], ['default_workbench_permissions' => ['forbidden']],
            ['role_mapping_rules' => array_fill(0, 101, $rule)]];
        foreach ([['name' => ' '], ['name' => "a\0b"], ['dept_prefix' => '/', 'title_keywords' => [' ']], ['role_name' => 'Admin'],
            ['role_name' => 'After Sales'], ['title_keywords' => array_fill(0, 31, '工艺')], ['workbench_permissions' => ['forbidden']],
            ['line_ids' => [false]], ['unknown' => true]] as $field) {
            $invalid[] = ['role_mapping_rules' => [$field + $rule]];
        }
        foreach ($invalid as $settings) {
            try {
                AdConfigData::normalize($settings);
                $this->fail('无效角色映射不应生效。');
            } catch (AdDirectoryException $error) {
                $this->assertSame('AD_UNCONFIGURED', $error->errorCode);
            }
        }
    }

    public function test_starttls_wire_order_critical_paging_binary_cookie_referrals_and_cleanup(): void
    {
        $cookie = "\0next\xff";
        [$client, $server] = $this->pair($this->response(1, 0x78).$this->response(2, 0x61)
            .Ber::sequence(Ber::integer(3), Ber::tlv(0x73, Ber::octet('ldap://ad.example.invalid')))
            .$this->response(3, 0x65, 0, $cookie).$this->response(4, 0x65, 0, '')
            .Ber::sequence(Ber::integer(5), Ber::tlv(0x64, Ber::octet('CN=A').Ber::sequence(
                Ber::sequence(Ber::octet('employeeid'), Ber::set(Ber::octet('E1001'))))))
            .$this->response(5, 0x65, 0, ''));
        $config = new AdConfigData(['server' => 'ldap://ad.example.invalid', 'use_starttls' => true] + $this->settings());
        $transport = new NativeLdapTransport(function ($address, $context, $timeout) use ($client, &$ssl, &$mode, &$target) {
            $ssl = stream_context_get_options($context)['ssl'];
            $mode = fileperms($ssl['cafile']) & 0777;
            $target = [$address, $timeout];

            return $client;
        }, function () use ($server, &$before) {
            stream_set_blocking($server, false);
            $before = stream_get_contents($server);
            stream_set_blocking($server, true);

            return true;
        }, self::resolve(...));
        $result = $transport->snapshot($config);
        $after = stream_get_contents($server);
        fclose($server);
        $this->assertSame(['tcp://198.51.100.10:389', 5], $target);
        $this->assertTrue($ssl['verify_peer'] && $ssl['verify_peer_name']);
        $this->assertFalse($ssl['allow_self_signed']);
        $this->assertSame('ad.example.invalid', $ssl['peer_name']);
        $this->assertSame(0600, $mode);
        $this->assertFileDoesNotExist($ssl['cafile']);
        $this->assertSame(Ber::sequence(Ber::integer(1), Ber::tlv(0x77, Ber::tlv(0x80, '1.3.6.1.4.1.1466.20037'))), $before);
        $this->assertStringContainsString(Ber::integer(3).Ber::octet($config->bindDn).Ber::tlv(0x80, $config->bindPassword), $after);
        $this->assertSame(3, substr_count($after, Ber::octet('1.2.840.113556.1.4.319').Ber::boolean(true)));
        $this->assertStringContainsString(Ber::sequence(Ber::integer(500), Ber::octet($cookie)), $after);
        $this->assertStringEndsWith(Ber::sequence(Ber::integer(6), Ber::tlv(0x42, '')), $after);
        $this->assertSame('E1001', $result['users'][0]['employeeID']);
    }

    public function test_authentication_search_has_size_two_and_separate_bind_rejects_code_49(): void
    {
        $config = new AdConfigData($this->settings());
        [$search, $read] = $this->pair($this->response(1, 0x61).$this->response(2, 0x65));
        [$bind, $check] = $this->pair($this->response(1, 0x61, 49));
        $streams = [$search, $bind];
        $transport = new NativeLdapTransport(function () use (&$streams) {
            return array_shift($streams);
        }, fn () => true, self::resolve(...));
        $this->assertSame([], $transport->findEmployee($config, 'E1001*'));
        $this->assertFalse($transport->bindUser($config, 'CN=A', bin2hex(random_bytes(8))));
        $wire = stream_get_contents($read);
        $this->assertStringContainsString(Ber::enumerated(2).Ber::enumerated(0).Ber::integer(2), $wire);
        $this->assertStringContainsString(Ber::octet('employeeID').Ber::octet('E1001*'), $wire);
        $this->assertStringNotContainsString('1.2.840.113556.1.4.319', $wire);
        $this->assertStringContainsString(Ber::octet('CN=A'), stream_get_contents($check));
        fclose($read);
        fclose($check);
    }

    public function test_size_limit_exceeded_after_two_fragmented_entries_is_an_ambiguous_lookup(): void
    {
        $entry = fn ($dn) => Ber::sequence(Ber::integer(2), Ber::tlv(0x64, Ber::octet($dn).Ber::sequence()));
        $wire = $this->response(1, 0x61).$entry('CN=A').$entry('CN=B').$this->response(2, 0x65, 4);
        [$client, $server] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        stream_set_chunk_size($client, 1);
        foreach (str_split($wire) as $byte) {
            fwrite($server, $byte);
        }
        stream_socket_shutdown($server, STREAM_SHUT_WR);
        try {
            $transport = new NativeLdapTransport(fn () => $client, fn () => true, self::resolve(...));
            $entries = $transport->findEmployee(new AdConfigData($this->settings()), 'E1001');
            $this->assertSame(['CN=A', 'CN=B'], array_column($entries, 'distinguishedName'));
        } finally {
            fclose($server);
        }
    }

    public function test_size_limit_without_two_entries_and_excessive_referrals_fail_closed(): void
    {
        $reference = Ber::sequence(Ber::integer(2), Ber::tlv(0x73, Ber::octet('ldap://ad.example.invalid')));
        foreach ([$this->response(2, 0x65, 4), str_repeat($reference, 1001).$this->response(2, 0x65)] as $reply) {
            [$client, $server] = $this->pair($this->response(1, 0x61).$reply);
            try {
                (new NativeLdapTransport(fn () => $client, fn () => true, self::resolve(...)))->findEmployee(new AdConfigData($this->settings()), 'E1001');
                $this->fail('未拒绝异常查询。');
            } catch (AdDirectoryException $error) {
                $this->assertSame('AD_UNAVAILABLE', $error->errorCode);
            } finally {
                fclose($server);
            }
        }
    }

    public function test_starttls_rejection_never_sends_a_bind_or_leaves_a_certificate(): void
    {
        $config = new AdConfigData(['server' => 'ldap://ad.example.invalid', 'use_starttls' => true] + $this->settings());
        [$client, $server] = $this->pair($this->response(1, 0x78, 53));
        $upgrade = false;
        $transport = new NativeLdapTransport(function ($address, $context) use ($client, &$ca) {
            $ca = stream_context_get_options($context)['ssl']['cafile'];

            return $client;
        }, function () use (&$upgrade) {
            $upgrade = true;

            return true;
        }, self::resolve(...));
        try {
            $transport->snapshot($config);
            $this->fail('服务器拒绝加密升级后不能继续。');
        } catch (AdDirectoryException $error) {
            $this->assertSame('AD_UNAVAILABLE', $error->errorCode);
            $this->assertFalse($upgrade);
            $wire = stream_get_contents($server);
            $this->assertStringNotContainsString($config->bindPassword, $wire);
            $this->assertSame(Ber::sequence(Ber::integer(1), Ber::tlv(0x77, Ber::tlv(0x80, '1.3.6.1.4.1.1466.20037'))), $wire);
            $this->assertFileDoesNotExist($ca);
        } finally {
            fclose($server);
        }
    }

    public function test_failed_upgrade_wrong_id_incomplete_or_failed_page_are_sanitized_and_closed(): void
    {
        $config = new AdConfigData($this->settings());
        foreach ([
            [$this->response(1, 0x61), false], [$this->response(2, 0x61), true],
            [$this->response(1, 0x61, 49), true], [$this->response(1, 0x61).$this->response(2, 0x65), true],
            [$this->response(1, 0x61).$this->response(2, 0x65, 0, 'more').$this->response(3, 0x65, 4), true],
        ] as [$response, $upgrade]) {
            [$client, $server] = $this->pair($response);
            $transport = new NativeLdapTransport(fn () => $client, fn () => $upgrade, self::resolve(...));
            try {
                $transport->snapshot($config);
                $this->fail('不应接受失败或不完整的目录快照。');
            } catch (AdDirectoryException $error) {
                $this->assertSame('AD_UNAVAILABLE', $error->errorCode);
                $this->assertSame(503, $error->status);
                $this->assertStringNotContainsString('敏感诊断', $error->getMessage());
                $this->assertFalse(is_resource($client));
                if (! $upgrade) {
                    $this->assertStringNotContainsString($config->bindPassword, stream_get_contents($server));
                }
            } finally {
                fclose($server);
            }
        }
    }
}
