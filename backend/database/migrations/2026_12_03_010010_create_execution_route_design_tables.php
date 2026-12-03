<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('execution_action_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('process_segment_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('version');
            $table->json('definition');
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at');
            $table->unique(['process_segment_id', 'version']);
        });

        Schema::create('execution_operation_templates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('name', 120);
            $table->json('definition');
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at');
        });

        Schema::create('execution_route_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_revision_id')->constrained()->restrictOnDelete();
            // Version zero is the single editable draft. Positive versions are immutable.
            $table->unsignedInteger('version')->default(0);
            $table->foreignId('line_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('source', 12);
            $table->json('definition');
            $table->json('frozen')->nullable();
            $table->ulid('edit_token');
            $table->foreignId('edited_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('quality_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('quality_fingerprint', 64)->nullable();
            $table->timestamp('quality_at')->nullable();
            $table->foreignId('published_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('published_at')->nullable();
            $table->timestamps();
            $table->unique(['product_revision_id', 'version']);
            $table->index(['line_id', 'version']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('execution_route_versions');
        Schema::dropIfExists('execution_operation_templates');
        Schema::dropIfExists('execution_action_versions');
    }
};
