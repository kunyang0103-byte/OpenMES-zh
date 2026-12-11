<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $this->changeWorkstation(true);

        Schema::create('execution_batch_launch_requests', function (Blueprint $table) {
            $table->foreignId('work_order_id')->constrained()->cascadeOnDelete();
            $table->uuid('request_key');
            $table->string('fingerprint', 64);
            $table->json('units');
            $table->unsignedInteger('launch_capacity');
            $table->primary(['work_order_id', 'request_key']);
        });
    }

    public function down(): void
    {
        if (DB::table('execution_unit_labels')->whereNull('workstation_id')->exists()) {
            throw new RuntimeException('请先为所有未绑定工位的设备标签完成工位回扫，再回滚贴标工位可选迁移。');
        }

        $this->changeWorkstation(false);
        Schema::dropIfExists('execution_batch_launch_requests');
    }

    private function changeWorkstation(bool $nullable): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE execution_unit_labels ALTER COLUMN workstation_id '.($nullable ? 'DROP NOT NULL' : 'SET NOT NULL'));

            return;
        }

        Schema::table('execution_unit_labels', fn (Blueprint $table) => $table->unsignedBigInteger('workstation_id')->nullable($nullable)->change());
    }
};
