<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('auth_source', 16)->default('local');
            $table->string('employee_no', 64)->nullable();
            $table->string('ad_account', 128)->nullable();
            $table->string('ad_dn', 512)->nullable();
            $table->string('ad_ou_guid', 64)->nullable();
            $table->string('ad_dept_path', 512)->nullable();
            $table->string('ad_company', 128)->nullable();
            $table->string('ad_title', 128)->nullable();
            $table->string('ad_manager_name', 128)->nullable();
            $table->boolean('ad_disabled')->default(false);
            $table->string('ad_login_override', 16)->nullable();
            $table->string('ad_login_override_reason', 255)->nullable();
            $table->timestamp('last_ad_sync_at')->nullable();
            $table->index(['tenant_id', 'auth_source'], 'idx_users_auth_source_tenant');
        });
        DB::statement('CREATE UNIQUE INDEX users_employee_no_unique ON users (employee_no) WHERE employee_no IS NOT NULL AND deleted_at IS NULL');
        DB::statement('CREATE UNIQUE INDEX users_ad_account_unique ON users (ad_account) WHERE ad_account IS NOT NULL AND deleted_at IS NULL');

        Schema::create('ad_directory_configs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->nullable()->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('tenant_key')->unique();
            $table->boolean('is_enabled')->default(false);
            $table->string('server')->default('');
            // PostgreSQL smallint is signed and cannot represent ports 32768..65535.
            if (DB::getDriverName() === 'pgsql') {
                $table->unsignedInteger('port')->nullable();
            } else {
                $table->unsignedSmallInteger('port')->nullable();
            }
            $table->boolean('use_starttls')->default(false);
            $table->string('ca_file', 512)->default('');
            $table->text('ca_cert_pem')->nullable();
            $table->string('tls_server_name')->default('');
            $table->string('base_dn', 512)->default('');
            $table->string('sync_base_dn', 512)->default('');
            $table->string('bind_dn', 512)->default('');
            $table->text('bind_password')->nullable();
            $table->boolean('require_employee_id')->default(true);
            $table->string('strip_ou_prefix')->default('');
            $table->boolean('auto_sync_enabled')->default(true);
            $table->string('sync_cron', 64)->default('0 2 * * *');
            $table->string('default_role_name', 100)->default('Operator');
            $table->boolean('default_workbench_login_enabled')->default(true);
            $table->string('login_access_policy', 24)->default('all');
            $table->json('allowed_dept_prefixes')->nullable();
            $table->boolean('link_existing_by_employee_no')->default(true);
            $table->timestamp('last_tested_at')->nullable();
            $table->boolean('last_test_ok')->nullable();
            $table->json('last_test_summary')->nullable();
            $table->timestamp('last_synced_at')->nullable();
            $table->foreignId('updated_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('ad_sync_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->nullable()->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('tenant_key');
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('trigger', 24);
            $table->string('status', 24);
            foreach (['synced', 'created', 'updated', 'linked', 'disabled', 'reenabled', 'skipped_non_employee', 'conflict'] as $counter) {
                $table->integer($counter.'_count')->default(0);
            }
            $table->json('summary')->nullable();
            $table->json('error_samples')->nullable();
            $table->string('error_message', 500)->nullable();
            $table->timestamp('started_at');
            $table->timestamp('finished_at')->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->timestamps();
            $table->index(['tenant_key', 'started_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ad_sync_runs');
        Schema::dropIfExists('ad_directory_configs');
        DB::statement('DROP INDEX IF EXISTS users_employee_no_unique');
        DB::statement('DROP INDEX IF EXISTS users_ad_account_unique');
        DB::statement('DROP INDEX IF EXISTS idx_users_auth_source_tenant');
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['auth_source', 'employee_no', 'ad_account', 'ad_dn', 'ad_ou_guid', 'ad_dept_path',
                'ad_company', 'ad_title', 'ad_manager_name', 'ad_disabled', 'ad_login_override', 'ad_login_override_reason', 'last_ad_sync_at']);
        });
    }
};
