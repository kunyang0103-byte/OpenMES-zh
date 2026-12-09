<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ExecutionHotQueryIndexesTest extends TestCase
{
    use RefreshDatabase;

    public function test_execution_indexes_survive_a_migration_round_trip(): void
    {
        $migration = require database_path('migrations/2026_12_10_010000_add_execution_hot_query_indexes.php');
        $indexes = [
            'execution_reworks' => 'execution_reworks_open_card_index',
            'execution_stock_units' => 'execution_stock_units_stock_document_id_index',
            'execution_inspection_results' => 'execution_inspection_results_tenant_id_serial_unit_id_index',
        ];
        foreach ($indexes as $table => $index) {
            $this->assertTrue(Schema::hasIndex($table, $index));
        }
        $migration->down();
        foreach ($indexes as $table => $index) {
            $this->assertFalse(Schema::hasIndex($table, $index));
        }
        $migration->up();
        foreach ($indexes as $table => $index) {
            $this->assertTrue(Schema::hasIndex($table, $index));
        }
    }
}
