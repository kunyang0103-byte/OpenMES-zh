<?php

namespace Tests\Feature\Api;

use App\Models\Batch;
use App\Models\ProductRevision;
use App\Models\SerialUnit;
use App\Models\User;
use App\Models\WorkOrder;
use App\Services\Execution\Execution;
use App\Services\Execution\StationActionSequence;
use App\Support\TimezoneRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class MesQualityAnalyticsTest extends TestCase
{
    use RefreshDatabase;

    private string $zone;

    protected function setUp(): void
    {
        parent::setUp();
        $this->zone = date_default_timezone_get();
        TimezoneRegistry::save('Asia/Shanghai');
        TimezoneRegistry::apply();
    }

    protected function tearDown(): void
    {
        TimezoneRegistry::flush();
        config(['app.timezone' => $this->zone]);
        date_default_timezone_set($this->zone);
        parent::tearDown();
    }

    private function card(): SerialUnit
    {
        $order = WorkOrder::factory()->create();
        $batch = Batch::factory()->create(['work_order_id' => $order->id]);
        $release = DB::table('execution_releases')->insertGetId([
            'work_order_id' => $order->id, 'product_revision_id' => ProductRevision::factory()->create(['product_type_id' => $order->product_type_id])->id,
            'version' => 1, 'plan' => '{}', 'created_at' => now(),
        ]);
        $keys = ['work_order_id' => $order->id, 'batch_id' => $batch->id];
        $unit = SerialUnit::factory()->create([...$keys, 'produced_at' => '2026-03-01 23:30:00']);
        DB::table('execution_cards')->insert([
            ...$keys, 'release_id' => $release, 'ordinal' => 1, 'serial_unit_id' => $unit->id,
            'created_at' => now(), 'fqc_at' => '2026-03-02 23:30:00', 'completed_at' => '2026-03-02 00:30:00',
        ]);

        return $unit;
    }

    public function test_shanghai_yield_uses_wall_clock_dates_and_counts_a_card_only_once(): void
    {
        $actor = User::factory()->create(['tenant_id' => null, 'account_type' => 'user'])->assignRole(Role::findOrCreate('Admin', 'web'));
        $unit = $this->card();
        $unit->history()->create(['result' => 'fail', 'processed_at' => now()]);
        foreach (['2026-03-01 23:30:00', '2026-03-02 00:30:00', '2026-03-03 00:00:00'] as $date) {
            SerialUnit::factory()->create(['work_order_id' => $unit->work_order_id,
                'status' => SerialUnit::STATUS_COMPLETED, 'produced_at' => $date]);
        }
        $url = '/api/mes/v1/quality/analytics/overview?from=2026-03-02&to=2026-03-02';
        $this->actingAs($actor)->getJson($url)->assertOk()->assertJsonPath('data.fpy.total_units', 2)
            ->assertJsonCount(1, 'data.fpy.daily_trend')->assertJsonPath('data.fpy.daily_trend.0.date', '2026-03-02')
            ->assertJsonPath('data.fpy.daily_trend.0.first_pass_units', 1)->assertJsonPath('data.fpy.daily_trend.0.defective_units', 1);
        $this->assertSame('Asia/Shanghai', date_default_timezone_get());
        DB::table('execution_cards')->where('serial_unit_id', $unit->id)->update(['fqc_at' => '2026-03-03 00:30:00']);
        $this->getJson($url)->assertOk()->assertJsonPath('data.fpy.total_units', 1)->assertJsonPath('data.fpy.defective_units', 0);
    }

    public function test_any_join_uses_the_actual_instant_of_the_utc_device_test(): void
    {
        $unit = $this->card();
        $card = Execution::card($unit);
        $join = ['id' => 'c', 'number' => 3, 'depends_on' => ['a', 'b'], 'join_mode' => 'any'];
        $plan = ['graph' => ['version' => 1], 'steps' => [
            ['id' => 'a', 'number' => 1, 'depends_on' => []], ['id' => 'b', 'number' => 2, 'depends_on' => []], $join,
        ]];
        DB::table('execution_passes')->insert(['card_id' => $card->id, 'step_no' => 2, 'cycle' => 1, 'finished_at' => '2026-03-02 00:30:00']);
        $sequence = app(StationActionSequence::class);
        $sequence->assertTestTime($unit, $card, $plan, $join, Carbon::parse('2026-03-01T16:30:00Z'));
        $this->expectException(ValidationException::class);
        $sequence->assertTestTime($unit, $card, $plan, $join, Carbon::parse('2026-03-01T16:29:59Z'));
    }
}
