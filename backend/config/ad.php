<?php

$read = static fn (string $name, mixed $default = null) => env('MES_AD_'.$name, env('AD_'.$name, $default));

return [
    'config_path' => $read('CONFIG_PATH', ''),
    'is_enabled' => $read('ENABLED', $read('IS_ENABLED', false)),
    'server' => $read('SERVER', $read('LDAPS_URI', '')),
    'port' => $read('PORT'),
    'use_starttls' => $read('USE_STARTTLS', false),
    'tls_server_name' => $read('TLS_SERVER_NAME', ''),
    'ca_file' => $read('CA_FILE', ''),
    'ca_cert_pem' => $read('CA_CERT_PEM'),
    'base_dn' => $read('BASE_DN', ''),
    'sync_base_dn' => $read('SYNC_BASE_DN', ''),
    'bind_dn' => $read('BIND_DN', ''),
    'bind_password' => $read('BIND_PASSWORD'),
    'bind_password_file' => $read('BIND_PASSWORD_FILE', ''),
    'require_employee_id' => $read('REQUIRE_EMPLOYEE_ID', true),
    'strip_ou_prefix' => $read('STRIP_OU_PREFIX', ''),
    'auto_sync_enabled' => $read('AUTO_SYNC_ENABLED', true),
    'sync_cron' => $read('SYNC_CRON', '0 2 * * *'),
    'default_role_name' => $read('DEFAULT_ROLE_NAME', 'Operator'),
    'default_workbench_permissions' => $read('DEFAULT_WORKBENCH_PERMISSIONS', []),
    'default_line_assignment' => $read('DEFAULT_LINE_ASSIGNMENT', 'none'),
    'default_line_ids' => $read('DEFAULT_LINE_IDS', []),
    'role_mapping_rules' => $read('ROLE_MAPPING_RULES', []),
    'default_workbench_login_enabled' => $read('DEFAULT_WORKBENCH_LOGIN_ENABLED', true),
    'login_access_policy' => $read('LOGIN_ACCESS_POLICY', 'all'),
    'allowed_dept_prefixes' => $read('ALLOWED_DEPT_PREFIXES', []),
    'link_existing_by_employee_no' => $read('LINK_EXISTING_BY_EMPLOYEE_NO', true),
];
