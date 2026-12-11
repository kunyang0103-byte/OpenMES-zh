<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('execution_lot_stop_lots', function (Blueprint $table) {
            $table->string('previous_status', 20)->nullable();
        });

        DB::statement(
            'CREATE UNIQUE INDEX IF NOT EXISTS uq_active_component_parent ON serial_unit_components (component_serial_unit_id) WHERE unbound_at IS NULL AND component_serial_unit_id IS NOT NULL'
        );

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE serial_unit_components DROP CONSTRAINT IF EXISTS chk_serial_unit_components_no_self');
            DB::statement(
                'ALTER TABLE serial_unit_components ADD CONSTRAINT chk_serial_unit_components_no_self CHECK (serial_unit_id <> component_serial_unit_id)'
            );

            DB::unprepared(<<<'SQL'
                CREATE OR REPLACE FUNCTION prevent_serial_unit_containment_cycle()
                RETURNS trigger AS $$
                DECLARE
                    new_parent_id BIGINT;
                    new_child_id BIGINT;
                    has_cycle BOOLEAN;
                BEGIN
                    IF TG_TABLE_NAME = 'serial_unit_components' THEN
                        IF NEW.unbound_at IS NOT NULL OR NEW.component_serial_unit_id IS NULL THEN
                            RETURN NEW;
                        END IF;
                        new_parent_id := NEW.serial_unit_id;
                        new_child_id := NEW.component_serial_unit_id;
                    ELSIF TG_TABLE_NAME = 'execution_preassembly_bindings' THEN
                        IF NEW.detached_at IS NOT NULL THEN
                            RETURN NEW;
                        END IF;

                        SELECT c.serial_unit_id INTO new_parent_id
                        FROM execution_cards c
                        WHERE c.id = NEW.card_id;

                        SELECT c.serial_unit_id INTO new_child_id
                        FROM execution_preassembly_parts p
                        JOIN execution_cards c ON c.id = p.source_card_id
                        WHERE p.id = NEW.preassembly_part_id;

                        IF new_parent_id IS NULL OR new_child_id IS NULL THEN
                            RETURN NEW;
                        END IF;
                    ELSE
                        RETURN NEW;
                    END IF;

                    IF new_parent_id = new_child_id THEN
                        RAISE EXCEPTION 'Serial unit % cannot contain itself.', new_parent_id
                            USING ERRCODE = 'check_violation';
                    END IF;

                    WITH RECURSIVE ancestors(unit_id, path) AS (
                        SELECT new_parent_id, ARRAY[new_parent_id]::BIGINT[]
                        UNION ALL
                        SELECT e.parent_id, a.path || e.parent_id
                        FROM ancestors a
                        JOIN (
                            SELECT suc.serial_unit_id AS parent_id, suc.component_serial_unit_id AS child_id
                            FROM serial_unit_components suc
                            WHERE suc.unbound_at IS NULL
                              AND suc.component_serial_unit_id IS NOT NULL
                              AND NOT (TG_TABLE_NAME = 'serial_unit_components' AND TG_OP = 'UPDATE' AND suc.id = NEW.id)
                            UNION ALL
                            SELECT dest_card.serial_unit_id AS parent_id, src_card.serial_unit_id AS child_id
                            FROM execution_preassembly_bindings epb
                            JOIN execution_preassembly_parts epp ON epp.id = epb.preassembly_part_id
                            JOIN execution_cards src_card ON src_card.id = epp.source_card_id
                            JOIN execution_cards dest_card ON dest_card.id = epb.card_id
                            WHERE epb.detached_at IS NULL
                              AND NOT (TG_TABLE_NAME = 'execution_preassembly_bindings' AND TG_OP = 'UPDATE' AND epb.id = NEW.id)
                        ) e ON e.child_id = a.unit_id
                        WHERE NOT (e.parent_id = ANY(a.path))
                    )
                    SELECT EXISTS (
                        SELECT 1 FROM ancestors WHERE unit_id = new_child_id
                    ) INTO has_cycle;

                    IF has_cycle THEN
                        RAISE EXCEPTION 'Serial unit containment cycle detected (% -> %).', new_parent_id, new_child_id
                            USING ERRCODE = 'check_violation';
                    END IF;

                    RETURN NEW;
                END;
                $$ LANGUAGE plpgsql;

                DROP TRIGGER IF EXISTS trg_serial_unit_components_cycle ON serial_unit_components;
                CREATE TRIGGER trg_serial_unit_components_cycle
                BEFORE INSERT OR UPDATE ON serial_unit_components
                FOR EACH ROW
                EXECUTE FUNCTION prevent_serial_unit_containment_cycle();

                DROP TRIGGER IF EXISTS trg_execution_preassembly_bindings_cycle ON execution_preassembly_bindings;
                CREATE TRIGGER trg_execution_preassembly_bindings_cycle
                BEFORE INSERT OR UPDATE ON execution_preassembly_bindings
                FOR EACH ROW
                EXECUTE FUNCTION prevent_serial_unit_containment_cycle();
                SQL);
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP TRIGGER IF EXISTS trg_execution_preassembly_bindings_cycle ON execution_preassembly_bindings');
            DB::statement('DROP TRIGGER IF EXISTS trg_serial_unit_components_cycle ON serial_unit_components');
            DB::statement('DROP FUNCTION IF EXISTS prevent_serial_unit_containment_cycle()');
            DB::statement('ALTER TABLE serial_unit_components DROP CONSTRAINT IF EXISTS chk_serial_unit_components_no_self');
        }

        DB::statement('DROP INDEX IF EXISTS uq_active_component_parent');

        Schema::table('execution_lot_stop_lots', function (Blueprint $table) {
            $table->dropColumn('previous_status');
        });
    }
};
