<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLES = ['product_types', 'lines', 'workstations'];

    public function up(): void
    {
        Schema::table('workstations', function (Blueprint $table) {
            $table->foreignId('tenant_id')->nullable()->constrained()->cascadeOnDelete();
        });

        DB::table('lines')->select('id', 'tenant_id')->whereNotNull('tenant_id')->chunkById(500, function ($lines) {
            foreach ($lines->groupBy('tenant_id') as $tenant => $tenantLines) {
                DB::table('workstations')->whereIn('line_id', $tenantLines->pluck('id'))->update(['tenant_id' => $tenant]);
            }
        });

        // Coalesce standalone rows into a single namespace, just as for capabilities.
        foreach (self::TABLES as $table) {
            DB::statement("DROP INDEX IF EXISTS {$table}_code_unique");
            DB::statement("CREATE UNIQUE INDEX {$table}_tenant_code_unique ON {$table} (COALESCE(tenant_id, 0), code) WHERE deleted_at IS NULL");
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            DB::statement("CREATE UNIQUE INDEX {$table}_code_unique ON {$table} (code) WHERE deleted_at IS NULL");
            DB::statement("DROP INDEX {$table}_tenant_code_unique");
        }

        Schema::table('workstations', fn (Blueprint $table) => $table->dropConstrainedForeignId('tenant_id'));
    }
};
