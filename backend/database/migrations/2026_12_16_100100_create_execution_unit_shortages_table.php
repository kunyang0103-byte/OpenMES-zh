<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const CHOICES = [
        'kind' => ['missing_material', 'deferred_sn'],
        'status' => ['open', 'resolved', 'cancelled'],
    ];

    public function up(): void
    {
        $pgsql = DB::getDriverName() === 'pgsql';

        Schema::create('execution_unit_shortages', function (Blueprint $table) use ($pgsql) {
            $table->id();
            $table->foreignId('tenant_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('work_order_id')->constrained()->restrictOnDelete();
            $table->foreignId('serial_unit_id')->constrained()->restrictOnDelete();
            $table->foreignId('card_id')->constrained('execution_cards')->restrictOnDelete();
            $table->unsignedInteger('step_no');
            $table->unsignedInteger('cycle')->default(1);
            if ($pgsql) {
                $table->string('kind', 32);
            } else {
                $table->enum('kind', self::CHOICES['kind']);
            }
            $table->foreignId('material_id')->constrained()->restrictOnDelete();
            $table->string('material_code', 100);
            $table->string('material_revision', 80)->nullable();
            $table->decimal('qty_short', 18, 4);
            $table->decimal('qty_resolved', 18, 4)->default(0);
            $table->text('reason');
            if ($pgsql) {
                $table->string('status', 24)->default('open');
            } else {
                $table->enum('status', self::CHOICES['status'])->default('open');
            }
            $table->foreignId('authorized_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('authorized_at');
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->jsonb('resolution_binding_ids')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->text('cancel_reason')->nullable();
            $table->timestamps();
            $table->index(['work_order_id', 'status']);
            $table->index(['serial_unit_id', 'status']);
            $table->index(['card_id', 'step_no', 'material_id', 'status'], 'unit_shortages_card_step_material_status_idx');
        });

        if ($pgsql) {
            foreach (self::CHOICES as $column => $choices) {
                $values = implode("','", $choices);
                DB::statement("ALTER TABLE execution_unit_shortages ADD CHECK ($column IN ('$values'))");
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('execution_unit_shortages');
    }
};
