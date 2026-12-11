<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('CREATE SEQUENCE IF NOT EXISTS collection_sync_seq START 1 MINVALUE 1');
            DB::statement('ALTER TABLE webhook_deliveries DROP CONSTRAINT IF EXISTS webhook_deliveries_status_check');
            DB::statement(
                "ALTER TABLE webhook_deliveries ADD CONSTRAINT webhook_deliveries_status_check CHECK (status IN ('pending', 'delivering', 'success', 'failed'))"
            );
        } else {
            Schema::create('collection_sync_sequences', function (Blueprint $table) {
                $table->string('name', 64)->primary();
                $table->unsignedBigInteger('seq')->default(0);
            });

            DB::table('collection_sync_sequences')->insert([
                'name' => 'collection_sync_seq',
                'seq' => 0,
            ]);
        }

        Schema::table('webhook_deliveries', function (Blueprint $table) {
            $table->index(['status', 'updated_at'], 'webhook_deliveries_status_updated_at_index');
        });

        Schema::create('machine_signal_receipts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('machine_connection_id')->constrained('machine_connections')->cascadeOnDelete();
            $table->string('event_id', 160);
            $table->foreignId('machine_tag_id')->nullable()->constrained('machine_tags')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['machine_connection_id', 'event_id'], 'machine_signal_receipts_connection_event_unique');
            $table->index('created_at', 'machine_signal_receipts_created_at_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('machine_signal_receipts');

        Schema::table('webhook_deliveries', function (Blueprint $table) {
            $table->dropIndex('webhook_deliveries_status_updated_at_index');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE webhook_deliveries DROP CONSTRAINT IF EXISTS webhook_deliveries_status_check');
            DB::statement('DROP SEQUENCE IF EXISTS collection_sync_seq');
        } else {
            Schema::dropIfExists('collection_sync_sequences');
        }
    }
};
