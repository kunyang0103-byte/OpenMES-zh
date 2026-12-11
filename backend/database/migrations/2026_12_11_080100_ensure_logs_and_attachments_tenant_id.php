<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLES = [
        'attachments',
        'audit_logs',
        'event_logs',
    ];

    public function up(): void
    {
        foreach (self::TABLES as $table) {
            if (! Schema::hasTable($table) || Schema::hasColumn($table, 'tenant_id')) {
                continue;
            }

            Schema::table($table, function (Blueprint $blueprint) use ($table) {
                if (DB::getDriverName() === 'sqlite') {
                    $blueprint->unsignedBigInteger('tenant_id')->nullable();
                } else {
                    $blueprint->foreignId('tenant_id')->nullable()->constrained()->cascadeOnDelete();
                }
                $blueprint->index('tenant_id', "idx_{$table}_tenant_id");
            });

            if ($table === 'attachments') {
                DB::table('attachments')
                    ->whereNull('tenant_id')
                    ->where('entity_type', 'work_order')
                    ->update(['tenant_id' => DB::raw('(SELECT tenant_id FROM work_orders WHERE work_orders.id = attachments.entity_id)')]);
                DB::table('attachments')
                    ->whereNull('tenant_id')
                    ->whereNotNull('uploaded_by_id')
                    ->update(['tenant_id' => DB::raw('(SELECT tenant_id FROM users WHERE users.id = attachments.uploaded_by_id)')]);
            } else {
                DB::table($table)
                    ->whereNull('tenant_id')
                    ->whereNotNull('user_id')
                    ->update(['tenant_id' => DB::raw("(SELECT tenant_id FROM users WHERE users.id = {$table}.user_id)")]);
            }
        }
    }

    public function down(): void
    {
        // Forward safety net only; column ownership stays with 2026_12_11_060000.
    }
};
