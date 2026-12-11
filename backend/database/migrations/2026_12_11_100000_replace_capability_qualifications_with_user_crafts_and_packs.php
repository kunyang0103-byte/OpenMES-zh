<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('execution_capability_qualification_crafts');
        Schema::dropIfExists('execution_capability_qualifications');

        Schema::table('execution_crafts', function (Blueprint $table) {
            $table->string('description', 255)->nullable()->after('name');
        });

        Schema::create('execution_user_crafts', function (Blueprint $table) {
            $table->unsignedBigInteger('tenant_key')->default(0);
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('craft_id')->constrained('execution_crafts')->restrictOnDelete();
            $table->foreignId('assigned_by')->constrained('users');
            $table->timestamp('created_at')->useCurrent();
            $table->primary(['user_id', 'craft_id'], 'exec_user_crafts_pk');
            $table->index(['tenant_key', 'craft_id'], 'exec_user_crafts_tenant_craft_idx');
        });

        Schema::create('execution_capability_packs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_key')->default(0);
            $table->string('name', 100);
            $table->string('description', 255)->nullable();
            $table->json('role_names')->nullable();
            $table->json('execution_grants')->nullable();
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->constrained('users');
            $table->foreignId('updated_by')->nullable()->constrained('users');
            $table->timestamps();
            $table->unique(['tenant_key', 'name'], 'exec_cap_packs_tenant_name_unique');
            $table->index(['tenant_key', 'is_active'], 'exec_cap_packs_tenant_active_idx');
        });

        Schema::create('execution_capability_pack_crafts', function (Blueprint $table) {
            $table->foreignId('pack_id')->constrained('execution_capability_packs', indexName: 'exec_cap_pack_crafts_pack_fk')->cascadeOnDelete();
            $table->foreignId('craft_id')->constrained('execution_crafts', indexName: 'exec_cap_pack_crafts_craft_fk')->restrictOnDelete();
            $table->primary(['pack_id', 'craft_id'], 'exec_cap_pack_crafts_pk');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('execution_capability_pack_crafts');
        Schema::dropIfExists('execution_capability_packs');
        Schema::dropIfExists('execution_user_crafts');
        Schema::table('execution_crafts', fn (Blueprint $table) => $table->dropColumn('description'));

        Schema::create('execution_capability_qualifications', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_key')->default(0)->index();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('workstation_type_id')->constrained()->cascadeOnDelete();
            $table->foreignId('assigned_by')->constrained('users');
            $table->foreignId('approved_by')->nullable()->constrained('users');
            $table->date('valid_until');
            $table->timestamps();
            $table->unique(['tenant_key', 'user_id', 'workstation_type_id'], 'exec_cap_qual_unique');
            $table->index(['user_id', 'valid_until'], 'exec_cap_qual_user_valid_idx');
        });

        Schema::create('execution_capability_qualification_crafts', function (Blueprint $table) {
            $table->foreignId('capability_qualification_id')->constrained('execution_capability_qualifications', indexName: 'exec_cap_qual_crafts_qualification_fk')->cascadeOnDelete();
            $table->foreignId('craft_id')->constrained('execution_crafts', indexName: 'exec_cap_qual_crafts_craft_fk')->restrictOnDelete();
            $table->foreignId('assigned_by')->constrained('users', indexName: 'exec_cap_qual_crafts_assigner_fk');
            $table->timestamp('created_at');
            $table->primary(['capability_qualification_id', 'craft_id'], 'exec_cap_qual_crafts_pk');
        });
    }
};
