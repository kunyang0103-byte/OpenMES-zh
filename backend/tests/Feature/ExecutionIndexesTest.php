<?php

namespace Tests\Feature;

use App\Models\Line;
use App\Models\Shift;
use App\Models\Workstation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ExecutionIndexesTest extends TestCase
{
    use RefreshDatabase;

    public function test_execution_indexes_are_idempotent_reversible_and_scans_are_postgres_only(): void
    {
        $migration = require database_path('migrations/2026_12_29_020000_index_execution_hot_paths.php');
        $migration->up();
        $this->assertTrue(Schema::hasIndex('execution_cards', 'mes_cards_order_completed'));
        $this->assertSame(DB::getDriverName() === 'pgsql', Schema::hasIndex('material_lots', 'mes_lot_scan'));
        $migration->down();
        $this->assertFalse(Schema::hasIndex('execution_cards', 'mes_cards_order_completed'));
        $this->assertFalse(Schema::hasIndex('material_lots', 'mes_lot_scan'));
        $migration->up();
        $this->assertTrue(Schema::hasIndex('lineside_movements', 'mes_movements_order'));
    }

    public function test_oee_keeps_last_calculation_and_rejects_each_nullable_duplicate(): void
    {
        $line = Line::factory()->create();
        $station = Workstation::factory()->create(['line_id' => $line->id]);
        $shift = Shift::create(['line_id' => $line->id, 'name' => '白班', 'code' => 'AM',
            'start_time' => '06:00:00', 'end_time' => '14:00:00', 'is_active' => true]);
        $migration = require database_path('migrations/2026_12_29_030000_enforce_oee_nullable_dimensions.php');
        $migration->down();
        $records = DB::table('oee_records');
        $day = ['record_date' => '2026-12-01', 'line_id' => $line->id];
        $records->insert($day + ['total_produced' => 9, 'updated_at' => now()]);
        $records->insert($day + ['total_produced' => 4, 'updated_at' => today()->subDay()]);
        $migration->up();
        $migration->up();
        $this->assertSame(9, (int) $records->sole()->total_produced);
        $this->assertSame(0, $records->insertOrIgnore($day));
        foreach ([['shift_id' => $shift->id], ['workstation_id' => $station->id],
            ['shift_id' => $shift->id, 'workstation_id' => $station->id]] as $dimensions) {
            $this->assertSame(1, $records->insertOrIgnore($day + $dimensions));
            $this->assertSame(0, $records->insertOrIgnore($day + $dimensions));
        }
        $this->assertSame(4, $records->count());
    }
}
