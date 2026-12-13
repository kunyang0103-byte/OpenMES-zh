<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('work_orders', function (Blueprint $table) {
            $table->string('erp_project_no', 100)->nullable()->index();
        });
        Schema::create('work_order_erp_jobs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->nullable()->constrained('tenants')->nullOnDelete();
            $table->unsignedBigInteger('tenant_key')->default(0);
            $table->foreignId('work_order_id')->constrained('work_orders')->cascadeOnDelete();
            $table->string('erp_job_no', 100);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();
            $table->unique(['work_order_id', 'erp_job_no'], 'wo_erp_jobs_order_job_unique');
            $table->index(['tenant_key', 'erp_job_no'], 'wo_erp_jobs_tenant_job_idx');
        });
        Schema::table('execution_transfers', function (Blueprint $table) {
            $table->unsignedBigInteger('issued_by')->nullable()->change();
        });
        Schema::table('execution_transfers', function (Blueprint $table) {
            $table->string('issued_source', 16)->default('mes');
            $table->string('erp_external_key', 120)->nullable();
            $table->string('erp_transaction_id', 100)->nullable();
            $table->string('erp_job_no', 100)->nullable();
            $table->string('erp_project_no', 100)->nullable();
            $table->index(['work_order_id', 'erp_external_key'], 'exec_transfers_wo_erp_ext_idx');
        });
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE execution_transfers ADD CONSTRAINT chk_exec_transfers_issued_source CHECK (issued_source IN ('mes', 'erp'))");
        }
    }

    public function down(): void
    {
        if (DB::table('execution_transfers')->whereNull('issued_by')->exists()) {
            throw new RuntimeException('存在无人工发料人的交接记录，回滚前请先处理这些记录。');
        }
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE execution_transfers DROP CONSTRAINT IF EXISTS chk_exec_transfers_issued_source');
        }
        Schema::table('execution_transfers', function (Blueprint $table) {
            $table->dropIndex('exec_transfers_wo_erp_ext_idx');
            $table->dropColumn(['issued_source', 'erp_external_key', 'erp_transaction_id', 'erp_job_no', 'erp_project_no']);
        });
        Schema::table('execution_transfers', function (Blueprint $table) {
            $table->unsignedBigInteger('issued_by')->nullable(false)->change();
        });
        Schema::dropIfExists('work_order_erp_jobs');
        Schema::table('work_orders', function (Blueprint $table) {
            $table->dropIndex(['erp_project_no']);
            $table->dropColumn('erp_project_no');
        });
    }
};
