<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLE = 'execution_unit_shortages';

    private const LEGACY = ['open', 'resolved', 'cancelled'];

    private const STATES = ['pending', ...self::LEGACY, 'rejected'];

    private const REQUEST_FIELDS = ['requested_by', 'requested_at', 'rejected_by', 'rejected_at', 'reject_reason'];

    public function up(): void
    {
        $this->changeWorkflow(true);
    }

    public function down(): void
    {
        $this->changeWorkflow(false);
    }

    private function changeWorkflow(bool $enable): void
    {
        DB::transaction(function () use ($enable) {
            if (! $enable) {
                // Never fabricate an authorizer for a request. Its events remain in unit_step_history.
                DB::table(self::TABLE)->whereIn('status', ['pending', 'rejected'])
                    ->orWhere(fn ($q) => $q->where('status', 'cancelled')->whereNull('authorized_by'))->delete();
            }
            if (DB::getDriverName() === 'sqlite') {
                $this->rebuildSqlite($enable);

                return;
            }

            $checks = DB::select("SELECT c.conname FROM pg_constraint c
                JOIN pg_attribute a ON a.attrelid = c.conrelid AND a.attnum = ANY(c.conkey)
                WHERE c.contype = 'c' AND c.conrelid = 'execution_unit_shortages'::regclass AND a.attname = 'status'");
            foreach ($checks as $check) {
                $name = str_replace('"', '""', $check->conname);
                DB::statement('ALTER TABLE execution_unit_shortages DROP CONSTRAINT "'.$name.'"');
            }
            $states = implode("','", $enable ? self::STATES : self::LEGACY);
            DB::statement("ALTER TABLE execution_unit_shortages ADD CONSTRAINT execution_unit_shortages_status_check CHECK (status IN ('$states'))");
            $mode = $enable ? 'DROP' : 'SET';
            DB::statement("ALTER TABLE execution_unit_shortages ALTER COLUMN authorized_by $mode NOT NULL, ALTER COLUMN authorized_at $mode NOT NULL");
            Schema::table(self::TABLE, function (Blueprint $table) use ($enable) {
                if ($enable) {
                    $this->addRequestFields($table);
                    $table->index(['tenant_id', 'status']);
                } else {
                    $table->dropIndex(['tenant_id', 'status']);
                    $table->dropColumn(self::REQUEST_FIELDS);
                }
            });
        });
    }

    private function addRequestFields(Blueprint $table): void
    {
        $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
        $table->timestamp('requested_at')->nullable();
        $table->foreignId('rejected_by')->nullable()->constrained('users')->nullOnDelete();
        $table->timestamp('rejected_at')->nullable();
        $table->text('reject_reason')->nullable();
    }

    private function rebuildSqlite(bool $enable): void
    {
        // Keep historical identifiers reserved even if the newest requests were removed on rollback.
        $sequence = DB::table('sqlite_sequence')->where('name', self::TABLE)->value('seq');
        $temp = 'execution_unit_shortages_rebuild';
        Schema::create($temp, function (Blueprint $table) use ($enable) {
            $table->id();
            $table->foreignId('tenant_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('work_order_id')->constrained()->restrictOnDelete();
            $table->foreignId('serial_unit_id')->constrained()->restrictOnDelete();
            $table->foreignId('card_id')->constrained('execution_cards')->restrictOnDelete();
            $table->unsignedInteger('step_no');
            $table->unsignedInteger('cycle')->default(1);
            $table->enum('kind', ['missing_material', 'deferred_sn']);
            $table->foreignId('material_id')->constrained()->restrictOnDelete();
            $table->string('material_code', 100);
            $table->string('material_revision', 80)->nullable();
            $table->decimal('qty_short', 18, 4);
            $table->decimal('qty_resolved', 18, 4)->default(0);
            $table->text('reason');
            $table->enum('status', $enable ? self::STATES : self::LEGACY)->default('open');
            $table->foreignId('authorized_by')->nullable($enable)->constrained('users')->restrictOnDelete();
            $table->timestamp('authorized_at')->nullable($enable);
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->jsonb('resolution_binding_ids')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->text('cancel_reason')->nullable();
            $table->timestamps();
            if ($enable) {
                $this->addRequestFields($table);
            }
        });
        $columns = array_values(array_diff(Schema::getColumnListing(self::TABLE), self::REQUEST_FIELDS));
        DB::table($temp)->insertUsing($columns, DB::table(self::TABLE)->select($columns));
        Schema::drop(self::TABLE);
        Schema::rename($temp, self::TABLE);
        if ($sequence !== null) {
            DB::table('sqlite_sequence')->updateOrInsert(['name' => self::TABLE], ['seq' => $sequence]);
        }
        Schema::table(self::TABLE, function (Blueprint $table) use ($enable) {
            $table->index(['work_order_id', 'status']);
            $table->index(['serial_unit_id', 'status']);
            $table->index(['card_id', 'step_no', 'material_id', 'status'], 'unit_shortages_card_step_material_status_idx');
            if ($enable) {
                $table->index(['tenant_id', 'status']);
            }
        });
    }
};
