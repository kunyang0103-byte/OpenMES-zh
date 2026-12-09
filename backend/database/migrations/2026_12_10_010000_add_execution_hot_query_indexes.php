<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const OPEN_REWORKS = 'execution_reworks_open_card_index';

    public function up(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('CREATE INDEX '.self::OPEN_REWORKS.' ON execution_reworks (card_id) WHERE closed_at IS NULL');
        } else {
            Schema::table('execution_reworks', fn (Blueprint $table) => $table->index('card_id', self::OPEN_REWORKS));
        }

        Schema::table('execution_stock_units', fn (Blueprint $table) => $table->index('stock_document_id'));
        Schema::table('execution_inspection_results', fn (Blueprint $table) => $table->index(['tenant_id', 'serial_unit_id']));
    }

    public function down(): void
    {
        Schema::table('execution_inspection_results', fn (Blueprint $table) => $table->dropIndex(['tenant_id', 'serial_unit_id']));
        Schema::table('execution_stock_units', fn (Blueprint $table) => $table->dropIndex(['stock_document_id']));
        Schema::table('execution_reworks', fn (Blueprint $table) => $table->dropIndex(self::OPEN_REWORKS));
    }
};
