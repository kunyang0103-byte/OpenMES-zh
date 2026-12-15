<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\ColumnDefinition;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const CHOICES = [
        'category' => ['consumable', 'semi_finished', 'main_material'],
        'movement_type' => ['receive_transfer', 'receive_supplement', 'consumable_backflush', 'component_bind', 'bind_restore',
            'return_to_warehouse', 'opening_balance', 'manual_consume', 'scrap_writeoff', 'stocktake_adjust'],
        'scope' => ['full', 'high_value', 'consumable', 'semi_finished', 'selected'],
        'status' => ['draft', 'confirmed', 'cancelled'],
        'disposition' => ['carry_forward', 'scrap_writeoff', 'suggest_return'],
    ];

    private array $checks = [];

    public function up(): void
    {
        Schema::create('lineside_warehouses', function (Blueprint $table) {
            $this->identity($table);
            $table->string('code', 64);
            $table->string('name', 160);
            $table->decimal('high_value_threshold', 18, 4)->default(500);
            $table->boolean('is_active')->default(true);
            $table->text('notes')->nullable();
            $this->audit($table);
        });
        DB::statement('CREATE UNIQUE INDEX lineside_active_line ON lineside_warehouses (tenant_key, line_id) WHERE deleted_at IS NULL');
        DB::statement('CREATE UNIQUE INDEX lineside_active_code ON lineside_warehouses (tenant_key, code) WHERE deleted_at IS NULL');

        Schema::create('lineside_balances', function (Blueprint $table) {
            $this->identity($table);
            $table->foreignId('lineside_warehouse_id')->constrained()->cascadeOnDelete();
            $table->foreignId('material_id')->constrained()->restrictOnDelete();
            $table->string('material_revision', 64)->nullable();
            $table->string('revision_key', 64)->default('');
            $this->choice($table, 'category');
            $table->string('uom', 32)->nullable();
            foreach (['on_hand_qty', 'total_received_qty', 'total_consumed_qty', 'total_returned_qty', 'total_adjusted_qty'] as $column) {
                $table->decimal($column, 18, 4)->default(0);
            }
            $table->boolean('is_high_value_override')->nullable();
            $table->string('last_project_ref', 100)->nullable();
            $table->timestamp('last_movement_at')->nullable();
            $table->timestamps();
            $table->unique(['lineside_warehouse_id', 'material_id', 'revision_key', 'category'], 'lineside_balance_identity');
        });

        Schema::create('lineside_movements', function (Blueprint $table) {
            $this->identity($table);
            $table->foreignId('lineside_warehouse_id')->constrained()->cascadeOnDelete();
            $table->foreignId('balance_id')->constrained('lineside_balances')->cascadeOnDelete();
            $table->foreignId('material_id')->constrained()->restrictOnDelete();
            $table->string('material_revision', 64)->nullable();
            $table->foreignId('material_lot_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('work_order_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('serial_unit_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedBigInteger('stocktake_id')->nullable()->index();
            $table->string('project_ref', 100)->nullable();
            $this->choice($table, 'category');
            $this->choice($table, 'movement_type', 32);
            $table->decimal('quantity_delta', 18, 4);
            $table->decimal('balance_after', 18, 4);
            $table->string('uom', 32)->nullable();
            $table->string('reference', 128)->nullable();
            $table->string('idempotency_key', 160);
            $table->char('payload_hash', 64)->nullable();
            $table->text('reason')->nullable();
            $table->foreignId('performed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('occurred_at');
            $table->timestamp('created_at');
            $table->unique(['tenant_key', 'idempotency_key']);
            $table->index(['lineside_warehouse_id', 'id']);
            $table->index(['balance_id', 'id']);
            $table->index(['lineside_warehouse_id', 'project_ref', 'balance_id'], 'lineside_project_balances');
        });

        Schema::create('lineside_stocktakes', function (Blueprint $table) {
            $this->identity($table);
            $table->foreignId('lineside_warehouse_id')->constrained()->restrictOnDelete();
            $table->string('stocktake_no', 64);
            $table->string('request_id', 100)->nullable();
            $table->char('request_hash', 64)->nullable();
            $this->choice($table, 'scope');
            $table->string('project_ref', 100)->nullable();
            $this->choice($table, 'status', 16)->default('draft');
            $table->unsignedInteger('count_version')->default(0);
            $table->text('notes')->nullable();
            $table->text('cancel_reason')->nullable();
            foreach (['created_by', 'confirmed_by', 'cancelled_by'] as $column) {
                $table->foreignId($column)->nullable()->constrained('users')->nullOnDelete();
            }
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->index(['lineside_warehouse_id', 'id']);
            $this->audit($table);
        });
        DB::statement('CREATE UNIQUE INDEX lineside_active_stocktake ON lineside_stocktakes (tenant_key, stocktake_no) WHERE deleted_at IS NULL');
        DB::statement('CREATE UNIQUE INDEX lineside_active_request ON lineside_stocktakes (tenant_key, request_id) WHERE deleted_at IS NULL AND request_id IS NOT NULL');

        Schema::create('lineside_stocktake_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('stocktake_id')->constrained('lineside_stocktakes')->cascadeOnDelete();
            $table->foreignId('balance_id')->constrained('lineside_balances')->restrictOnDelete();
            $table->foreignId('material_id')->constrained()->restrictOnDelete();
            $table->string('material_code', 128);
            $table->string('material_name');
            $table->string('material_revision', 64)->nullable();
            $this->choice($table, 'category');
            $table->string('uom', 32)->nullable();
            $table->decimal('unit_price', 18, 4)->nullable();
            $table->boolean('is_high_value')->default(false);
            $table->decimal('book_qty', 18, 4);
            $table->unsignedBigInteger('book_movement_id')->nullable();
            $table->decimal('book_qty_at_confirm', 18, 4)->nullable();
            $table->decimal('counted_qty', 18, 4)->nullable();
            $table->decimal('variance_qty', 18, 4)->nullable();
            $this->choice($table, 'disposition')->default('carry_forward');
            $table->text('notes')->nullable();
            $table->foreignId('counted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('counted_at')->nullable();
            $this->audit($table);
        });
        DB::statement('CREATE UNIQUE INDEX lineside_active_count ON lineside_stocktake_lines (stocktake_id, balance_id) WHERE deleted_at IS NULL');

        foreach ($this->checks as $check) {
            DB::statement($check);
        }
    }

    private function choice(Blueprint $table, string $name, int $length = 24): ColumnDefinition
    {
        // SQLite requires an inline check. PostgreSQL's enum grammar otherwise widens every column to 255.
        if (DB::getDriverName() !== 'pgsql') {
            return $table->enum($name, self::CHOICES[$name]);
        }
        $values = implode("','", self::CHOICES[$name]);
        $this->checks[] = "ALTER TABLE {$table->getTable()} ADD CHECK ($name IN ('$values'))";

        return $table->string($name, $length);
    }

    private function identity(Blueprint $table): void
    {
        $table->id();
        $table->foreignId('tenant_id')->nullable()->constrained()->restrictOnDelete();
        $table->unsignedBigInteger('tenant_key')->default(0);
        $table->foreignId('line_id')->constrained()->restrictOnDelete();
    }

    private function audit(Blueprint $table): void
    {
        $table->softDeletes();
        $table->foreignId('deleted_by_id')->nullable()->constrained('users')->nullOnDelete();
        $table->timestamps();
    }

    public function down(): void
    {
        Schema::dropIfExists('lineside_stocktake_lines');
        Schema::dropIfExists('lineside_stocktakes');
        Schema::dropIfExists('lineside_movements');
        Schema::dropIfExists('lineside_balances');
        Schema::dropIfExists('lineside_warehouses');
    }
};
