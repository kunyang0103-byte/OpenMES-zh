<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('execution_substitute_approvals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('product_revision_id')->constrained()->restrictOnDelete();
            $table->foreignId('temporary_release_id')->nullable()->constrained('execution_releases')->restrictOnDelete();
            $table->char('plan_fingerprint', 64);
            $table->unsignedInteger('step_no');
            $table->foreignId('primary_material_id')->constrained('materials')->restrictOnDelete();
            $table->string('primary_revision', 80)->nullable();
            $table->foreignId('actual_material_id')->constrained('materials')->restrictOnDelete();
            $table->string('actual_revision', 80)->nullable();
            $table->decimal('primary_quantity', 10, 3);
            $table->decimal('actual_quantity', 10, 3);
            $table->date('valid_from');
            $table->date('valid_until')->nullable();
            $table->text('reason');
            $table->string('engineering_reference', 150);
            $table->foreignId('engineering_by')->constrained('users')->restrictOnDelete();
            $table->boolean('requires_quality');
            $table->string('quality_reference', 150)->nullable();
            $table->foreignId('quality_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('quality_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->foreignId('revoked_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('revocation_reason')->nullable();
            $table->timestamps();
            $table->index(['tenant_id', 'product_revision_id', 'plan_fingerprint'], 'execution_substitute_scope');
        });
        Schema::table('execution_transfers', function (Blueprint $table) {
            $table->foreignId('substitute_approval_id')->nullable()->constrained('execution_substitute_approvals')->restrictOnDelete();
            $table->string('actual_revision', 80)->nullable();
        });
        Schema::table('serial_unit_components', function (Blueprint $table) {
            $table->foreignId('substitute_approval_id')->nullable()->constrained('execution_substitute_approvals')->restrictOnDelete();
            $table->string('actual_revision', 80)->nullable();
        });
    }

    public function down(): void
    {
        foreach (['execution_transfers', 'serial_unit_components'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropConstrainedForeignId('substitute_approval_id');
                $table->dropColumn('actual_revision');
            });
        }
        Schema::dropIfExists('execution_substitute_approvals');
    }
};
