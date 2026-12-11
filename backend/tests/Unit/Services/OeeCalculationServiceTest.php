<?php

namespace Tests\Unit\Services;

use App\Enums\DowntimeKind;
use App\Models\DowntimeReason;
use App\Models\Line;
use App\Models\ProductionDowntime;
use App\Models\Shift;
use App\Services\Production\OeeCalculationService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OeeCalculationServiceTest extends TestCase
{
    use RefreshDatabase;

    private OeeCalculationService $service;

    private Line $line;

    private Carbon $date;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = app(OeeCalculationService::class);
        $this->line = Line::factory()->create();
        $this->date = Carbon::parse('2026-05-15');
    }

    private function logDowntime(DowntimeKind $kind, int $minutes): ProductionDowntime
    {
        $reason = DowntimeReason::factory()->create(['kind' => $kind->value]);

        return ProductionDowntime::factory()->create([
            'line_id' => $this->line->id,
            'downtime_reason_id' => $reason->id,
            'started_at' => $this->date->copy()->setTime(10, 0),
            'ended_at' => $this->date->copy()->setTime(10, 0)->addMinutes($minutes),
            'duration_minutes' => $minutes,
        ]);
    }

    public function test_calculates_oee_for_normal_scenario(): void
    {
        // No downtimes, no batches — falls back to default 480 min planned, 0 produced.
        // Add a small unplanned downtime to make availability meaningful.
        $this->logDowntime(DowntimeKind::Unplanned, 60);

        $record = $this->service->calculateForDate($this->line, $this->date);

        $this->assertNotNull($record);
        $this->assertSame(480, $record->planned_minutes);
        $this->assertSame(420, $record->operating_minutes);
        $this->assertSame(60, $record->downtime_minutes);
        // A = 420/480 = 87.5%
        $this->assertEqualsWithDelta(87.5, (float) $record->availability_pct, 0.01);
    }

    public function test_changeover_counts_as_availability_loss(): void
    {
        $this->logDowntime(DowntimeKind::Changeover, 90);

        $record = $this->service->calculateForDate($this->line, $this->date);

        $this->assertNotNull($record);
        $this->assertSame(90, $record->downtime_minutes, 'changeover should be included in loss minutes');
        // A = (480-90)/480 = 81.25%
        $this->assertEqualsWithDelta(81.25, (float) $record->availability_pct, 0.01);
    }

    public function test_planned_downtime_subtracted_from_planned_time(): void
    {
        $this->logDowntime(DowntimeKind::Planned, 30);
        $this->logDowntime(DowntimeKind::Unplanned, 30);

        $record = $this->service->calculateForDate($this->line, $this->date);

        $this->assertNotNull($record);
        // Net planned = 480 - 30 (planned) = 450
        $this->assertSame(450, $record->planned_minutes);
        // Operating = 450 - 30 (unplanned) = 420
        $this->assertSame(420, $record->operating_minutes);
        // A = 420/450 ≈ 93.33%
        $this->assertEqualsWithDelta(93.33, (float) $record->availability_pct, 0.01);
    }

    public function test_no_downtime_means_full_availability(): void
    {
        $record = $this->service->calculateForDate($this->line, $this->date);

        $this->assertNotNull($record);
        $this->assertSame(0, $record->downtime_minutes);
        $this->assertEqualsWithDelta(100.0, (float) $record->availability_pct, 0.01);
    }

    public function test_zero_production_returns_null_quality_and_oee(): void
    {
        // No batches recorded → total_produced = 0
        $record = $this->service->calculateForDate($this->line, $this->date);

        $this->assertNotNull($record);
        $this->assertEquals(0, $record->total_produced);
        $this->assertNull($record->quality_pct);
        $this->assertNull($record->oee_pct);
    }

    public function test_calculate_all_skips_lines_with_zero_planned(): void
    {
        // A shift shorter than one full minute yields 0 planned minutes without
        // triggering the overnight wrap guard (end > start, diffInMinutes == 0).
        $zeroShift = Shift::create([
            'name' => 'Zero Planned Shift',
            'code' => 'ZERO',
            'start_time' => '08:00:00',
            'end_time' => '08:00:30',
            'line_id' => $this->line->id,
            'is_active' => true,
        ]);

        $activeLine = Line::factory()->create(['is_active' => true]);

        $this->assertNull($this->service->calculateForDate($this->line, $this->date, $zeroShift));
        $this->assertNull($this->service->calculateForDate($this->line, $this->date));

        $records = $this->service->calculateAll($this->date);

        $this->assertCount(1, $records);
        $this->assertSame($activeLine->id, $records[0]->line_id);
        $this->assertDatabaseMissing('oee_records', [
            'line_id' => $this->line->id,
            'record_date' => $this->date->toDateString(),
        ]);
        $this->assertDatabaseHas('oee_records', [
            'line_id' => $activeLine->id,
            'record_date' => $this->date->toDateString(),
            'planned_minutes' => 480,
        ]);
    }

    public function test_zero_net_planned_after_planned_downtime_returns_null_availability_and_oee(): void
    {
        $this->logDowntime(DowntimeKind::Planned, 480);

        $record = $this->service->calculateForDate($this->line, $this->date);

        $this->assertNotNull($record);
        $this->assertSame(0, $record->planned_minutes);
        $this->assertSame(0, $record->operating_minutes);
        $this->assertNull($record->availability_pct);
        $this->assertNull($record->oee_pct);
    }

    public function test_get_loss_minutes_includes_unplanned_and_changeover_only(): void
    {
        $this->logDowntime(DowntimeKind::Planned, 100);
        $this->logDowntime(DowntimeKind::Unplanned, 40);
        $this->logDowntime(DowntimeKind::Changeover, 20);

        $loss = app(\App\Services\Production\DowntimeService::class)
            ->getLossMinutes($this->line->id, $this->date);

        $this->assertSame(60, $loss, 'loss = unplanned + changeover, never planned');
    }

    public function test_get_planned_minutes_includes_planned_only(): void
    {
        $this->logDowntime(DowntimeKind::Planned, 100);
        $this->logDowntime(DowntimeKind::Unplanned, 40);
        $this->logDowntime(DowntimeKind::Changeover, 20);

        $planned = app(\App\Services\Production\DowntimeService::class)
            ->getPlannedMinutes($this->line->id, $this->date);

        $this->assertSame(100, $planned);
    }

    public function test_get_by_reason_returns_kind_metadata(): void
    {
        $this->logDowntime(DowntimeKind::Changeover, 25);
        $this->logDowntime(DowntimeKind::Unplanned, 10);

        $byReason = app(\App\Services\Production\DowntimeService::class)
            ->getByReason($this->line->id, $this->date->copy()->startOfDay(), $this->date->copy()->endOfDay());

        $this->assertCount(2, $byReason);
        foreach ($byReason as $item) {
            $this->assertArrayHasKey('kind', $item);
            $this->assertArrayHasKey('kind_label', $item);
            $this->assertArrayHasKey('kind_color', $item);
            $this->assertArrayHasKey('is_loss', $item);
            $this->assertTrue($item['is_loss'], 'unplanned/changeover both count as loss');
        }

        // Sorted by total_minutes desc
        $this->assertSame(25, $byReason[0]['total_minutes']);
        $this->assertSame('changeover', $byReason[0]['kind']);
    }
}
