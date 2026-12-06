<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private function location(Blueprint $table): void
    {
        $table->id();
        $table->foreignId('tenant_id')->nullable()->constrained();
        $table->foreignId('card_id')->constrained('execution_cards');
        $table->foreignId('serial_unit_id')->constrained();
        $table->unsignedInteger('step_no');
        $table->unsignedInteger('cycle');
        $table->string('action_id', 40);
    }

    public function up(): void
    {
        Schema::create('execution_inspection_results', function (Blueprint $table) {
            $this->location($table);
            $table->string('item_id', 40);
            $table->string('item_label', 200);
            $table->enum('item_type', ['numeric', 'boolean', 'enum', 'text']);
            $table->decimal('numeric_value', 18, 6)->nullable();
            $table->text('text_value')->nullable();
            $table->string('unit', 32)->nullable();
            $table->decimal('spec_min', 18, 6)->nullable();
            $table->decimal('spec_max', 18, 6)->nullable();
            $table->boolean('required');
            $table->enum('verdict', ['ok', 'ng', 'pending']);
            $table->text('note')->nullable();
            $table->unsignedBigInteger('recorded_by');
            $table->timestamp('recorded_at');
            $table->timestamp('invalidated_at')->nullable();
            $table->timestamps();
            $table->index(['tenant_id', 'card_id', 'step_no', 'cycle', 'action_id', 'item_id'], 'inspection_results_location');
            $table->unique(['card_id', 'step_no', 'cycle', 'action_id', 'item_id'], 'inspection_results_item');
        });

        Schema::create('execution_inspection_evidences', function (Blueprint $table) {
            $this->location($table);
            $table->string('item_id', 40);
            $table->string('disk', 16)->default('local');
            $table->string('path');
            $table->string('mime_type', 32);
            $table->unsignedInteger('size_bytes');
            $table->char('sha256', 64);
            $table->string('original_name');
            $table->unsignedBigInteger('uploaded_by')->nullable();
            $table->enum('source', ['terminal', 'web', 'mobile_qr']);
            $table->timestamp('uploaded_at');
            $table->timestamp('invalidated_at')->nullable();
            $table->timestamps();
            $table->index(['tenant_id', 'serial_unit_id', 'step_no', 'cycle', 'action_id', 'item_id'], 'inspection_evidence_location');
            $table->index(['card_id', 'step_no', 'cycle']);
        });

        Schema::create('execution_inspection_signatures', function (Blueprint $table) {
            $this->location($table);
            $table->enum('role_type', ['self', 'mutual']);
            $table->string('role_label', 100);
            $table->unsignedBigInteger('signer_id');
            $table->foreignId('station_id')->nullable()->constrained('workstations')->nullOnDelete();
            $table->enum('method', ['badge', 'password', 'pin', 'session']);
            $table->char('payload_digest', 64);
            $table->timestamp('signed_at');
            $table->timestamp('invalidated_at')->nullable();
            $table->timestamps();
            $table->index(['card_id', 'step_no', 'cycle', 'action_id'], 'inspection_signatures_location');
        });

        Schema::create('execution_photo_upload_tokens', function (Blueprint $table) {
            $this->location($table);
            $table->char('token_hash', 64)->unique();
            $table->string('item_id', 40);
            $table->foreignId('station_id')->nullable()->constrained('workstations')->nullOnDelete();
            $table->unsignedBigInteger('created_by');
            $table->unsignedInteger('max_uploads')->default(5);
            $table->unsignedInteger('uploads_count')->default(0);
            $table->timestamp('expires_at');
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
            $table->index(['card_id', 'step_no', 'cycle']);
        });

        Schema::table('execution_holds', function (Blueprint $table) {
            $table->unsignedInteger('inspection_cycle')->nullable();
            $table->json('inspection_failures')->nullable();
        });

        Schema::table('execution_reworks', function (Blueprint $table) {
            $table->foreignId('inspection_hold_id')->nullable()->constrained('execution_holds');
        });
    }

    public function down(): void
    {
        Schema::table('execution_reworks', fn (Blueprint $table) => $table->dropConstrainedForeignId('inspection_hold_id'));
        Schema::table('execution_holds', fn (Blueprint $table) => $table->dropColumn(['inspection_cycle', 'inspection_failures']));
        Schema::dropIfExists('execution_photo_upload_tokens');
        Schema::dropIfExists('execution_inspection_signatures');
        Schema::dropIfExists('execution_inspection_evidences');
        Schema::dropIfExists('execution_inspection_results');
    }
};
