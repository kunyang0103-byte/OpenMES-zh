<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('receiving_sampling_rules', function (Blueprint $t) {
            $t->id();
            $t->foreignId('material_id')->constrained();
            $t->string('revision', 80)->default('');
            $t->foreignId('inspection_plan_id')->constrained();
            $t->string('sip_ref', 120);
            $t->string('aql', 40);
            $t->json('bands');
            $t->boolean('photo_required');
            $t->foreignId('quality_by')->constrained('users');
            $t->timestamp('created_at');
            $t->index(['material_id', 'revision', 'id']);
        });
        Schema::create('receiving_samples', function (Blueprint $t) {
            $t->id();
            $t->foreignId('inspection_id')->unique()->constrained();
            $t->foreignId('rule_id')->constrained('receiving_sampling_rules');
            $t->unsignedInteger('required_qty');
            $t->unsignedInteger('accept_count');
            $t->unsignedInteger('reject_count');
            $t->unsignedInteger('sampled_qty')->nullable();
            $t->unsignedInteger('defective_qty')->nullable();
            $t->string('defect_category', 100)->nullable();
            $t->text('notes')->nullable();
            $t->string('evidence_path')->nullable();
            $t->string('evidence_sha256', 64)->nullable();
            $t->foreignId('recorded_by')->nullable()->constrained('users');
            $t->timestamp('recorded_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('receiving_samples');
        Schema::dropIfExists('receiving_sampling_rules');
    }
};
