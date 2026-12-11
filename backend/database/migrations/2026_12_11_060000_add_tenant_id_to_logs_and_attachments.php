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
            Schema::table($table, function (Blueprint $blueprint) use ($table) {
                if (DB::getDriverName() === 'sqlite') {
                    $blueprint->unsignedBigInteger('tenant_id')->nullable();
                } else {
                    $blueprint->foreignId('tenant_id')->nullable()->constrained()->cascadeOnDelete();
                }
                $blueprint->index('tenant_id', "idx_{$table}_tenant_id");
            });
        }

        $this->backfillAttachments();
        $this->backfillLogs('audit_logs', 'user_id');
        $this->backfillLogs('event_logs', 'user_id');
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            Schema::table($table, function (Blueprint $blueprint) use ($table) {
                if (DB::getDriverName() !== 'sqlite') {
                    $blueprint->dropForeign(['tenant_id']);
                }
                $blueprint->dropIndex("idx_{$table}_tenant_id");
                $blueprint->dropColumn('tenant_id');
            });
        }
    }

    private function backfillAttachments(): void
    {
        DB::table('attachments')
            ->whereNull('tenant_id')
            ->where('entity_type', 'work_order')
            ->update([
                'tenant_id' => DB::raw('(SELECT tenant_id FROM work_orders WHERE work_orders.id = attachments.entity_id)'),
            ]);

        DB::table('attachments')
            ->whereNull('tenant_id')
            ->whereNotNull('uploaded_by_id')
            ->update([
                'tenant_id' => DB::raw('(SELECT tenant_id FROM users WHERE users.id = attachments.uploaded_by_id)'),
            ]);
    }

    private function backfillLogs(string $table, string $userColumn): void
    {
        DB::table($table)
            ->whereNull('tenant_id')
            ->whereNotNull($userColumn)
            ->update([
                'tenant_id' => DB::raw("(SELECT tenant_id FROM users WHERE users.id = {$table}.{$userColumn})"),
            ]);

        DB::table($table)
            ->whereNull('tenant_id')
            ->where('entity_type', 'App\\Models\\WorkOrder')
            ->whereNotNull('entity_id')
            ->update([
                'tenant_id' => DB::raw("(SELECT tenant_id FROM work_orders WHERE work_orders.id = {$table}.entity_id)"),
            ]);

        DB::table($table)
            ->whereNull('tenant_id')
            ->where('entity_type', 'App\\Models\\Line')
            ->whereNotNull('entity_id')
            ->update([
                'tenant_id' => DB::raw("(SELECT tenant_id FROM lines WHERE lines.id = {$table}.entity_id)"),
            ]);

        DB::table($table)
            ->whereNull('tenant_id')
            ->where('entity_type', 'App\\Models\\User')
            ->whereNotNull('entity_id')
            ->update([
                'tenant_id' => DB::raw("(SELECT tenant_id FROM users WHERE users.id = {$table}.entity_id)"),
            ]);
    }
};
