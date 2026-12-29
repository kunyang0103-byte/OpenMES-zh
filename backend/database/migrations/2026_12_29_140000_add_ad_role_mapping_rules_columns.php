<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ad_directory_configs', function (Blueprint $table) {
            $table->json('default_workbench_permissions')->nullable();
            $table->string('default_line_assignment', 24)->default('none');
            $table->json('default_line_ids')->nullable();
            $table->json('role_mapping_rules')->nullable();
        });
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('ad_rights_customized')->default(false);
            $table->string('ad_matched_rule', 100)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['ad_rights_customized', 'ad_matched_rule']);
        });
        Schema::table('ad_directory_configs', function (Blueprint $table) {
            $table->dropColumn(['default_workbench_permissions', 'default_line_assignment', 'default_line_ids', 'role_mapping_rules']);
        });
    }
};
