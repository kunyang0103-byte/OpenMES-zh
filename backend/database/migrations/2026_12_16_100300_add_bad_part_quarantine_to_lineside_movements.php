<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const ORIGINAL_TYPES = [
        'receive_transfer', 'receive_supplement', 'consumable_backflush', 'component_bind', 'bind_restore',
        'return_to_warehouse', 'opening_balance', 'manual_consume', 'scrap_writeoff', 'stocktake_adjust',
    ];

    public function up(): void
    {
        $this->movementTypes([...self::ORIGINAL_TYPES, 'bad_part_quarantine']);
    }

    public function down(): void
    {
        if (DB::table('lineside_movements')->where('movement_type', 'bad_part_quarantine')->exists()) {
            throw new RuntimeException('仍有坏件隔离流水，无法回滚迁移。');
        }

        $this->movementTypes(self::ORIGINAL_TYPES);
    }

    private function movementTypes(array $types): void
    {
        if (DB::getDriverName() === 'pgsql') {
            $checks = DB::select(<<<'SQL'
                select c.conname from pg_constraint c
                join pg_attribute a on a.attrelid = c.conrelid and c.conkey = array[a.attnum]
                where c.conrelid = 'lineside_movements'::regclass
                  and c.contype = 'c' and a.attname = 'movement_type'
                SQL);
            $grammar = DB::connection()->getQueryGrammar();
            foreach ($checks as $check) {
                DB::statement('ALTER TABLE lineside_movements DROP CONSTRAINT '.$grammar->wrap($check->conname));
            }
            $values = implode("','", $types);
            DB::statement("ALTER TABLE lineside_movements ADD CONSTRAINT lineside_movements_movement_type_check CHECK (movement_type IN ('$values'))");

            return;
        }

        if (DB::getDriverName() === 'sqlite') {
            // SQLite can only toggle foreign keys outside the transaction.
            $rebuild = fn () => DB::transaction(fn () => $this->rebuildMovements($types));
            if (DB::scalar('PRAGMA foreign_keys')) {
                Schema::withoutForeignKeyConstraints($rebuild);
            } else {
                $rebuild();
            }
        }
    }

    private function rebuildMovements(array $types): void
    {
        Schema::create('lineside_movements_replacement', function (Blueprint $table) use ($types) {
            $table->id();
            $table->foreignId('tenant_id')->nullable()->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('tenant_key')->default(0);
            $table->foreignId('line_id')->constrained()->restrictOnDelete();
            $table->foreignId('lineside_warehouse_id')->constrained()->cascadeOnDelete();
            $table->foreignId('balance_id')->constrained('lineside_balances')->cascadeOnDelete();
            $table->foreignId('material_id')->constrained()->restrictOnDelete();
            $table->string('material_revision', 64)->nullable();
            $table->foreignId('material_lot_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('work_order_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('serial_unit_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedBigInteger('stocktake_id')->nullable();
            $table->string('project_ref', 100)->nullable();
            $table->enum('category', ['consumable', 'semi_finished', 'main_material']);
            $table->enum('movement_type', $types);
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
        });
        $columns = Schema::getColumnListing('lineside_movements');
        DB::table('lineside_movements_replacement')->insertUsing($columns, DB::table('lineside_movements')->select($columns));
        Schema::drop('lineside_movements');
        Schema::rename('lineside_movements_replacement', 'lineside_movements');
        Schema::table('lineside_movements', function (Blueprint $table) {
            $table->index('stocktake_id');
            $table->unique(['tenant_key', 'idempotency_key']);
            $table->index(['lineside_warehouse_id', 'id']);
            $table->index(['balance_id', 'id']);
            $table->index(['lineside_warehouse_id', 'project_ref', 'balance_id'], 'lineside_project_balances');
        });
    }
};
