<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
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

    public function down(): void
    {
        Schema::dropIfExists('execution_capability_qualification_crafts');
        Schema::dropIfExists('execution_capability_qualifications');
    }
};
