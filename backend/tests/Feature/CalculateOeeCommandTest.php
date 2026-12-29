<?php

namespace Tests\Feature;

use App\Models\Batch;
use App\Models\Line;
use App\Models\OeeRecord;
use App\Models\Shift;
use App\Models\WorkOrder;
use App\Services\Production\OeeCalculationService;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class CalculateOeeCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_command_runs_for_all_active_lines(): void
    {
        Line::factory()->count(2)->create(['is_active' => true]);
        Line::factory()->create(['is_active' => false]);

        $this->assertSame(0, Artisan::call('oee:calculate', ['--date' => '2026-05-15']));
        $this->assertSame(2, OeeRecord::whereDate('record_date', '2026-05-15')->count());
    }

    public function test_command_respects_line_filter(): void
    {
        $target = Line::factory()->create();
        Line::factory()->create();

        $this->assertSame(0, Artisan::call('oee:calculate', [
            '--date' => '2026-05-15',
            '--line' => $target->id,
        ]));

        $this->assertSame(1, OeeRecord::whereDate('record_date', '2026-05-15')->count());
        $this->assertSame($target->id, OeeRecord::first()->line_id);
    }

    public function test_command_can_be_re_run_for_same_date(): void
    {
        Line::factory()->create();

        $this->assertSame(0, Artisan::call('oee:calculate', ['--date' => '2026-05-15']));
        $this->assertSame(0, Artisan::call('oee:calculate', ['--date' => '2026-05-15']));
        $this->assertSame(1, OeeRecord::count());
    }

    public function test_scheduled_run_counts_only_completed_nights_and_ignores_deleted_orders(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 16)->setTime(1, 0));
        $line = Line::factory()->create(['is_active' => true]);
        $shift = Shift::create(['line_id' => $line->id, 'code' => 'NIGHT', 'name' => '夜班',
            'start_time' => '22:00:00', 'end_time' => '06:00:00', 'is_active' => true, 'days_of_week' => range(1, 7)]);
        foreach ([false, true] as $deleted) {
            $order = WorkOrder::factory()->create(['line_id' => $line->id]);
            Batch::factory()->create(['work_order_id' => $order->id, 'status' => Batch::STATUS_DONE,
                'completed_at' => '2026-12-15 05:59:59', 'produced_qty' => 7, 'scrap_qty' => 0]);
            if ($deleted) {
                $order->delete();
            }
        }

        $this->artisan('oee:calculate')->assertSuccessful();
        $record = OeeRecord::where('shift_id', $shift->id)->sole();
        $this->assertSame('2026-12-14', $record->record_date->toDateString());
        $this->assertSame(7, (int) $record->total_produced);
        $this->artisan('oee:calculate', ['--date' => '2026-02-30'])->assertFailed();
    }

    public function test_daily_cache_is_partitioned_even_for_headless_tenant_contexts(): void
    {
        $context = app(TenantContext::class);
        $key = fn () => OeeCalculationService::dailyCacheKey();
        $keys = array_map(fn ($tenant) => $context->within($tenant, $key), [null, 1, 2]);
        $this->assertCount(3, array_unique($keys));
    }
}
