<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('execution_route_versions', function (Blueprint $table) {
            $table->char('authored_quality_fingerprint', 64)->nullable();
        });

        Schema::create('mes_route_save_receipts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_key');
            $table->foreignId('product_revision_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('request_id', 64);
            $table->ulid('previous_token');
            $table->ulid('token');
            $table->timestamp('created_at');
            $table->unique(['tenant_key', 'product_revision_id', 'user_id', 'request_id'], 'mes_route_save_receipt_identity');
        });

        Schema::create('mes_bom_import_commits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('process_template_id')->constrained()->cascadeOnDelete();
            $table->ulid('preview_token')->unique();
            $table->char('receipt_key', 64)->unique();
            $table->char('digest', 64);
            $table->json('result');
            $table->timestamp('committed_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mes_bom_import_commits');
        Schema::dropIfExists('mes_route_save_receipts');
        Schema::table('execution_route_versions', fn (Blueprint $table) => $table->dropColumn('authored_quality_fingerprint'));
    }
};
