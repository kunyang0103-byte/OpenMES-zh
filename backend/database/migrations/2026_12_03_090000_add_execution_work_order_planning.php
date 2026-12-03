<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('execution_order_groups', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_key');
            $table->string('reference', 100);
            $table->char('fingerprint', 64);
            $table->string('warning', 255)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at');
            $table->unique(['tenant_key', 'reference']);
        });
        Schema::table('work_orders', function (Blueprint $table) {
            $table->foreignId('execution_order_group_id')->nullable()->constrained('execution_order_groups')->restrictOnDelete();
            $table->foreignId('execution_sales_line_id')->nullable()->constrained('execution_sales_lines')->restrictOnDelete();
        });
        Schema::create('execution_plan_adjustments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('work_order_id')->constrained()->restrictOnDelete();
            $table->string('request_key', 64);
            $table->unsignedInteger('prior_target');
            $table->unsignedInteger('new_target');
            $table->unsignedInteger('launched_slots');
            $table->boolean('cancel_remaining');
            $table->text('reason');
            $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at');
            $table->unique(['work_order_id', 'request_key']);
        });
        Schema::create('execution_scrap_decisions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('original_card_id')->unique()->constrained('execution_cards')->restrictOnDelete();
            $table->string('approval_reference', 150);
            $table->string('approved_by_name', 100);
            $table->date('approved_on');
            $table->text('reason');
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at');
            $table->foreignId('replacement_requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('replacement_requested_at')->nullable();
            $table->foreignId('replacement_card_id')->nullable()->unique()->constrained('execution_cards')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('execution_scrap_decisions');
        Schema::dropIfExists('execution_plan_adjustments');
        Schema::table('work_orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('execution_sales_line_id');
            $table->dropConstrainedForeignId('execution_order_group_id');
        });
        Schema::dropIfExists('execution_order_groups');
    }
};
