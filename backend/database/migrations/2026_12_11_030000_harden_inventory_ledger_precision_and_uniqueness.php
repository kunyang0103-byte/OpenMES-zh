<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('stock_movements') && ! Schema::hasColumn('stock_movements', 'affects_global')) {
            Schema::table('stock_movements', function (Blueprint $table) {
                $table->boolean('affects_global')->default(true)->after('warehouse_id');
                $table->index(['material_id', 'affects_global'], 'stock_movements_material_affects_global_idx');
            });
        }

        if (Schema::hasTable('stock_documents')) {
            if (! Schema::hasColumn('stock_documents', 'source_key')) {
                Schema::table('stock_documents', function (Blueprint $table) {
                    $table->string('source_key', 191)->nullable()->after('pallet_id');
                });
            }

            if (Schema::hasColumn('stock_documents', 'pallet_id')) {
                DB::statement(
                    'CREATE UNIQUE INDEX IF NOT EXISTS stock_documents_pallet_type_active_unique '
                    .'ON stock_documents (pallet_id, type) '
                    ."WHERE deleted_at IS NULL AND pallet_id IS NOT NULL AND status <> 'cancelled'"
                );
            }

            DB::statement(
                'CREATE UNIQUE INDEX IF NOT EXISTS stock_documents_source_key_unique '
                .'ON stock_documents (COALESCE(tenant_id, 0), source_key) '
                ."WHERE deleted_at IS NULL AND source_key IS NOT NULL AND status <> 'cancelled'"
            );
        }

        if (Schema::hasTable('work_orders') && ! Schema::hasColumn('work_orders', 'consumption_mode')) {
            Schema::table('work_orders', function (Blueprint $table) {
                $table->string('consumption_mode', 32)->nullable();
            });
        }

        if (DB::getDriverName() === 'pgsql') {
            $this->applyPostgresqlConstraintsAndPrecision();
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql' && Schema::hasTable('work_orders')) {
            DB::statement('ALTER TABLE work_orders DROP CONSTRAINT IF EXISTS work_orders_consumption_mode_check');
        }

        if (Schema::hasTable('work_orders') && Schema::hasColumn('work_orders', 'consumption_mode')) {
            Schema::table('work_orders', function (Blueprint $table) {
                $table->dropColumn('consumption_mode');
            });
        }

        if (Schema::hasTable('stock_documents')) {
            DB::statement('DROP INDEX IF EXISTS stock_documents_pallet_type_active_unique');
            DB::statement('DROP INDEX IF EXISTS stock_documents_source_key_unique');

            if (Schema::hasColumn('stock_documents', 'source_key')) {
                Schema::table('stock_documents', function (Blueprint $table) {
                    $table->dropColumn('source_key');
                });
            }
        }

        if (Schema::hasTable('stock_movements') && Schema::hasColumn('stock_movements', 'affects_global')) {
            Schema::table('stock_movements', function (Blueprint $table) {
                $table->dropIndex('stock_movements_material_affects_global_idx');
                $table->dropColumn('affects_global');
            });
        }
    }

    private function applyPostgresqlConstraintsAndPrecision(): void
    {
        if (Schema::hasTable('work_orders') && Schema::hasColumn('work_orders', 'consumption_mode')) {
            DB::statement('ALTER TABLE work_orders DROP CONSTRAINT IF EXISTS work_orders_consumption_mode_check');
            DB::statement(
                'ALTER TABLE work_orders ADD CONSTRAINT work_orders_consumption_mode_check '
                ."CHECK (consumption_mode IS NULL OR consumption_mode IN ('allocation', 'backflush', 'execution_handoff'))"
            );
        }

        $precisionColumns = [
            'materials' => ['stock_quantity', 'reserved_quantity', 'min_stock_level'],
            'warehouse_stocks' => ['quantity'],
            'stock_document_lines' => ['quantity'],
            'stock_movements' => ['quantity', 'balance_after'],
            'material_lots' => ['quantity_received', 'quantity_available'],
            'execution_transfers' => ['quantity', 'returned_qty', 'received_qty', 'supplemented_qty', 'written_off_qty'],
            'execution_returns' => ['quantity'],
            'execution_transfer_adjustments' => ['quantity'],
            'execution_extra_requests' => ['quantity'],
            'execution_substitute_approvals' => ['primary_quantity', 'actual_quantity'],
        ];

        foreach ($precisionColumns as $table => $columns) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            foreach ($columns as $column) {
                if (! Schema::hasColumn($table, $column)) {
                    continue;
                }

                DB::statement(
                    sprintf(
                        'ALTER TABLE "%s" ALTER COLUMN "%s" TYPE numeric(18,4) USING ROUND("%s"::numeric, 4)',
                        $table,
                        $column,
                        $column
                    )
                );
            }
        }
    }
};
