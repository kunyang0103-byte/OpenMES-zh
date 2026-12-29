<?php

namespace App\Models;

use App\Models\Concerns\HasTenant;
use Illuminate\Database\Eloquent\Model;

class AdDirectoryConfig extends Model
{
    use HasTenant;

    protected $fillable = [
        'tenant_id', 'tenant_key', 'is_enabled', 'server', 'port', 'use_starttls', 'ca_file', 'ca_cert_pem',
        'tls_server_name', 'base_dn', 'sync_base_dn', 'bind_dn', 'bind_password', 'require_employee_id',
        'strip_ou_prefix', 'auto_sync_enabled', 'sync_cron', 'default_role_name', 'default_workbench_login_enabled',
        'login_access_policy', 'allowed_dept_prefixes', 'link_existing_by_employee_no', 'last_tested_at',
        'last_test_ok', 'last_test_summary', 'last_synced_at', 'updated_by_id',
        'default_workbench_permissions', 'default_line_assignment', 'default_line_ids', 'role_mapping_rules',
    ];

    protected $hidden = ['bind_password', 'ca_cert_pem'];

    protected function casts(): array
    {
        return [
            'bind_password' => 'encrypted',
            'ca_cert_pem' => 'encrypted',
            'is_enabled' => 'boolean',
            'use_starttls' => 'boolean',
            'require_employee_id' => 'boolean',
            'auto_sync_enabled' => 'boolean',
            'default_workbench_login_enabled' => 'boolean',
            'allowed_dept_prefixes' => 'array',
            'default_workbench_permissions' => 'array',
            'default_line_ids' => 'array',
            'role_mapping_rules' => 'array',
            'link_existing_by_employee_no' => 'boolean',
            'last_tested_at' => 'datetime',
            'last_test_ok' => 'boolean',
            'last_test_summary' => 'array',
            'last_synced_at' => 'datetime',
        ];
    }
}
