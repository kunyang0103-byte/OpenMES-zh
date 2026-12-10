<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('execution_route_sop_media', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->nullable()->constrained();
            $table->foreignId('product_revision_id')->constrained('product_revisions');
            $table->string('step_id', 40);
            $table->string('caption', 200)->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->string('disk', 16)->default('local');
            $table->string('path');
            $table->string('mime_type', 32);
            $table->unsignedInteger('size_bytes');
            $table->char('sha256', 64);
            $table->string('original_name');
            $table->unsignedBigInteger('uploaded_by');
            $table->timestamps();
            $table->index(['tenant_id', 'product_revision_id', 'step_id'], 'route_sop_media_step_idx');
        });
        Schema::table('execution_holds', function (Blueprint $table) {
            $table->string('disposition_type', 32)->nullable();
            $table->string('concession_ref', 200)->nullable();
            $table->unsignedBigInteger('concession_approved_by')->nullable();
            $table->json('cascade_recheck_steps')->nullable();
        });
        Schema::table('execution_material_voucher_lines', function (Blueprint $table) {
            $table->string('supply_mode', 24)->default('factory_bind');
            $table->boolean('is_consumable')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('execution_material_voucher_lines', function (Blueprint $table) {
            $table->dropColumn(['supply_mode', 'is_consumable']);
        });
        Schema::table('execution_holds', function (Blueprint $table) {
            $table->dropColumn(['disposition_type', 'concession_ref', 'concession_approved_by', 'cascade_recheck_steps']);
        });
        Schema::dropIfExists('execution_route_sop_media');
    }
};
