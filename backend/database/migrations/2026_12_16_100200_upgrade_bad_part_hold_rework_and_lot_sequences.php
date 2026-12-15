<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const BAD_PART_REFERENCES = [
        'material_lot_id' => 'material_lots',
        'defect_code_id' => 'execution_defect_codes',
        'quarantine_disposed_by' => 'users',
        'quarantine_stock_document_id' => 'stock_documents',
    ];

    private const REWORK_REFERENCES = [
        'last_handover_from' => 'users',
        'reassigned_by' => 'users',
        'max_rework_override_by' => 'users',
    ];

    public function up(): void
    {
        $this->preservePartialIndexes(function () {
            Schema::table('execution_bad_part_cases', function (Blueprint $table) {
                $table->string('replacement_source_mode', 32)->nullable();
                $table->string('quarantine_disposition', 32)->nullable();
                $table->text('quarantine_disposition_notes')->nullable();
                $table->string('quarantine_disposition_ref', 120)->nullable();
                $table->timestamp('quarantine_disposed_at')->nullable();
                $this->addReferences($table, self::BAD_PART_REFERENCES);
                $table->unsignedBigInteger('serial_unit_id')->nullable()->change();
            });

            Schema::create('execution_bad_part_evidences', function (Blueprint $table) {
                $table->id();
                $table->foreignId('tenant_id')->nullable()->constrained()->restrictOnDelete();
                $table->foreignId('bad_part_case_id')->constrained('execution_bad_part_cases')->cascadeOnDelete();
                $table->string('storage_path', 255);
                $table->string('original_name', 255)->nullable();
                $table->string('mime_type', 80);
                $table->unsignedBigInteger('size_bytes');
                $table->string('sha256', 64);
                $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('uploaded_at');
                $table->timestamps();
                $table->index('bad_part_case_id');
            });

            Schema::table('execution_holds', function (Blueprint $table) {
                $table->foreignId('defect_code_id')->nullable()->constrained('execution_defect_codes')->nullOnDelete();
            });

            Schema::table('execution_reworks', function (Blueprint $table) {
                $table->unsignedInteger('handover_count')->default(0);
                $table->timestamp('last_handover_at')->nullable();
                $table->timestamp('reassigned_at')->nullable();
                $table->text('max_rework_override_reason')->nullable();
                $this->addReferences($table, self::REWORK_REFERENCES);
            });

            Schema::table('lot_sequences', function (Blueprint $table) {
                $table->foreignId('material_id')->nullable()->constrained('materials')->nullOnDelete();
            });
            DB::statement('CREATE UNIQUE INDEX lot_sequences_material_purpose_unique ON lot_sequences (material_id, purpose, tenant_id) WHERE deleted_at IS NULL AND material_id IS NOT NULL');
            // A NULL tenant does not collide in the three-column index.
            DB::statement('CREATE UNIQUE INDEX lot_sequences_material_standalone_unique ON lot_sequences (material_id, purpose) WHERE deleted_at IS NULL AND material_id IS NOT NULL AND tenant_id IS NULL');
        });
    }

    public function down(): void
    {
        if (DB::table('execution_bad_part_cases')->whereNull('serial_unit_id')->exists()) {
            throw new RuntimeException('仍有坏件记录未关联单件序列号，无法回滚开箱坏件迁移。');
        }

        $this->preservePartialIndexes(function () {
            DB::statement('DROP INDEX IF EXISTS lot_sequences_material_standalone_unique');
            DB::statement('DROP INDEX IF EXISTS lot_sequences_material_purpose_unique');
            Schema::table('lot_sequences', fn (Blueprint $table) => $table->dropConstrainedForeignId('material_id'));

            Schema::table('execution_reworks', function (Blueprint $table) {
                foreach (array_keys(self::REWORK_REFERENCES) as $column) {
                    $table->dropForeign([$column]);
                }
                $table->dropColumn([
                    ...array_keys(self::REWORK_REFERENCES),
                    'handover_count', 'last_handover_at', 'reassigned_at', 'max_rework_override_reason',
                ]);
            });

            Schema::table('execution_holds', fn (Blueprint $table) => $table->dropConstrainedForeignId('defect_code_id'));
            Schema::dropIfExists('execution_bad_part_evidences');

            Schema::table('execution_bad_part_cases', function (Blueprint $table) {
                foreach (array_keys(self::BAD_PART_REFERENCES) as $column) {
                    $table->dropForeign([$column]);
                }
                $table->unsignedBigInteger('serial_unit_id')->nullable(false)->change();
                $table->dropColumn([
                    ...array_keys(self::BAD_PART_REFERENCES),
                    'replacement_source_mode', 'quarantine_disposition', 'quarantine_disposition_notes',
                    'quarantine_disposition_ref', 'quarantine_disposed_at',
                ]);
            });
        });
    }

    private function addReferences(Blueprint $table, array $references): void
    {
        // Group the FK commands so SQLite only rebuilds each table once.
        foreach (array_keys($references) as $column) {
            $table->foreignId($column)->nullable();
        }
        foreach ($references as $column => $target) {
            $table->foreign($column)->references('id')->on($target)->nullOnDelete();
        }
    }

    private function preservePartialIndexes(Closure $changes): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            $changes();

            return;
        }

        // SQLite rebuilds lose WHERE clauses. Drop the indexes first so a closed
        // rework or a reused soft-deleted number cannot block the data copy.
        $rebuild = function () use ($changes) {
            $indexes = DB::table('sqlite_master')->where('type', 'index')->whereIn('name', [
                'bad_part_number_live_unique',
                'bad_part_number_standalone_live_unique',
                'execution_reworks_open_card_unique',
                'lot_sequences_product_purpose_unique',
            ])->pluck('sql', 'name');

            foreach ($indexes->keys() as $name) {
                DB::statement("DROP INDEX $name");
            }
            $changes();
            foreach ($indexes as $sql) {
                DB::statement($sql);
            }
        };

        // SQLite can only toggle foreign keys outside the transaction.
        if (DB::scalar('PRAGMA foreign_keys')) {
            Schema::withoutForeignKeyConstraints(fn () => DB::transaction($rebuild));
        } else {
            DB::transaction($rebuild);
        }
    }
};
