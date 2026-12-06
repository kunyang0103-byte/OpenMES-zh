<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('execution_shift_staffing', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->date('business_date');
            $table->foreignId('shift_id')->nullable()->constrained()->nullOnDelete();
            $table->string('shift_name', 64)->default("\u{767D}\u{73ED}");
            $table->foreignId('line_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('planned_headcount')->default(0);
            $table->unsignedInteger('actual_headcount')->default(0);
            $table->decimal('crew_multiplier', 7, 3)->default(1);
            $table->unsignedInteger('target_output')->nullable();
            $table->text('notes')->nullable();
            $table->enum('source', ['manual', 'json_import'])->default('manual');
            $table->string('template_name', 128)->nullable();
            $table->json('raw_payload')->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->softDeletes();
            $table->foreignId('deleted_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        DB::statement('CREATE UNIQUE INDEX execution_shift_staffing_active_unique
            ON execution_shift_staffing (tenant_id, business_date, line_id, shift_name) WHERE deleted_at IS NULL');
    }

    public function down(): void
    {
        Schema::dropIfExists('execution_shift_staffing');
    }
};
