<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $pgsql = DB::getDriverName() === 'pgsql';
        Schema::table('materials', function (Blueprint $table) use ($pgsql) {
            $column = $pgsql ? $table->string('default_intake_mode', 20) : $table->enum('default_intake_mode', ['ordinary', 'quality']);
            $column->nullable()->after('tracking_type');
        });
        Schema::table('purchase_receipts', function (Blueprint $table) use ($pgsql) {
            $column = $pgsql ? $table->string('intake_mode', 20) : $table->enum('intake_mode', ['ordinary', 'quality']);
            $column->nullable()->after('intake_standard_id');
        });

        if ($pgsql) {
            DB::statement("ALTER TABLE materials ADD CONSTRAINT materials_default_intake_mode_check CHECK (default_intake_mode IS NULL OR default_intake_mode IN ('ordinary', 'quality'))");
            DB::statement("ALTER TABLE purchase_receipts ADD CONSTRAINT purchase_receipts_intake_mode_check CHECK (intake_mode IS NULL OR intake_mode IN ('ordinary', 'quality'))");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE purchase_receipts DROP CONSTRAINT IF EXISTS purchase_receipts_intake_mode_check');
            DB::statement('ALTER TABLE materials DROP CONSTRAINT IF EXISTS materials_default_intake_mode_check');
        }
        Schema::table('purchase_receipts', fn (Blueprint $table) => $table->dropColumn('intake_mode'));
        Schema::table('materials', fn (Blueprint $table) => $table->dropColumn('default_intake_mode'));

        if (DB::getDriverName() === 'sqlite') {
            // A SQLite table rebuild can lose the soft-delete predicate.
            $index = collect(DB::select('PRAGMA index_list(materials)'))->firstWhere('name', 'materials_code_tenant_id_unique');
            if (! $index?->partial || ! $index->unique) {
                DB::statement('DROP INDEX IF EXISTS materials_code_tenant_id_unique');
                DB::statement('CREATE UNIQUE INDEX materials_code_tenant_id_unique ON materials (code, tenant_id) WHERE deleted_at IS NULL');
            }
        }
    }
};
