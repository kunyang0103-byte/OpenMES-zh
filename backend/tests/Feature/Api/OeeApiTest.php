<?php

namespace Tests\Feature\Api;

use App\Enums\DowntimeKind;
use App\Models\DowntimeReason;
use App\Models\Line;
use App\Models\OeeRecord;
use App\Models\ProductionDowntime;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Production\DowntimeService;
use App\Services\Production\ShiftMonitorService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class OeeApiTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected Line $line;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\RolesAndPermissionsSeeder::class);
        $this->user = User::factory()->create();
        $this->user->assignRole('Admin');
        $this->line = Line::factory()->create();
    }

    public function test_index_filters_by_line_and_date_range(): void
    {
        $otherLine = Line::factory()->create();
        OeeRecord::factory()->create(['line_id' => $this->line->id, 'record_date' => '2026-05-10']);
        OeeRecord::factory()->create(['line_id' => $this->line->id, 'record_date' => '2026-05-15']);
        OeeRecord::factory()->create(['line_id' => $otherLine->id, 'record_date' => '2026-05-15']);

        $response = $this->actingAs($this->user, 'sanctum')
            ->getJson('/api/v1/oee?line_id='.$this->line->id.'&date_from=2026-05-12&date_to=2026-05-20');

        $response->assertStatus(200);
        $data = $response->json('data');
        $this->assertCount(1, $data);
        $this->assertSame($this->line->id, $data[0]['line_id']);
    }

    public function test_show_returns_records_for_specific_line(): void
    {
        OeeRecord::factory()->create(['line_id' => $this->line->id, 'record_date' => today()->subDay()->toDateString()]);

        $response = $this->actingAs($this->user, 'sanctum')
            ->getJson('/api/v1/oee/'.$this->line->id.'?days=7');

        $response->assertStatus(200);
        $this->assertGreaterThanOrEqual(1, count($response->json('data')));
    }

    public function test_can_start_and_stop_downtime(): void
    {
        $reason = DowntimeReason::factory()->changeover()->create();

        $startResponse = $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/v1/downtimes', [
                'line_id' => $this->line->id,
                'downtime_reason_id' => $reason->id,
                'notes' => 'Tool change',
            ]);

        $startResponse->assertStatus(201);
        $downtimeId = $startResponse->json('data.id');

        $stopResponse = $this->actingAs($this->user, 'sanctum')
            ->patchJson('/api/v1/downtimes/'.$downtimeId);

        $stopResponse->assertStatus(200);
        $this->assertNotNull($stopResponse->json('data.ended_at'));

        // Cannot stop twice
        $secondStop = $this->actingAs($this->user, 'sanctum')
            ->patchJson('/api/v1/downtimes/'.$downtimeId);
        $secondStop->assertStatus(422);
    }

    public function test_downtime_reasons_endpoint_returns_kind(): void
    {
        DowntimeReason::factory()->planned()->create(['code' => 'lunch']);
        DowntimeReason::factory()->unplanned()->create(['code' => 'jam']);

        $response = $this->actingAs($this->user, 'sanctum')
            ->getJson('/api/v1/downtime-reasons');

        $response->assertStatus(200);
        $kinds = collect($response->json('data'))->pluck('kind')->all();
        $this->assertContains(DowntimeKind::Planned->value, $kinds);
        $this->assertContains(DowntimeKind::Unplanned->value, $kinds);
    }

    public function test_headless_downtime_aggregation_and_relations_exclude_foreign_reasons(): void
    {
        $tenant = Tenant::factory()->create();
        $foreignTenant = Tenant::factory()->create();
        $date = Carbon::parse('2026-12-07 10:00:00');
        $service = app(DowntimeService::class);
        $standaloneLoss = DowntimeReason::factory()->unplanned()->create();
        $standalonePlanned = DowntimeReason::factory()->planned()->create();
        $tenantLoss = DowntimeReason::factory()->unplanned()->create(['tenant_id' => $tenant->id]);
        $tenantPlanned = DowntimeReason::factory()->planned()->create(['tenant_id' => $tenant->id]);
        $foreignLoss = DowntimeReason::factory()->unplanned()->create(['tenant_id' => $foreignTenant->id]);
        $foreignPlanned = DowntimeReason::factory()->planned()->create(['tenant_id' => $foreignTenant->id]);
        $validIds = [];

        foreach ([
            [null, $standaloneLoss, $standalonePlanned, $tenantLoss, $tenantPlanned],
            [$tenant->id, $tenantLoss, $tenantPlanned, $foreignLoss, $foreignPlanned],
            [$foreignTenant->id, $foreignLoss, $foreignPlanned, $standaloneLoss, $standalonePlanned],
        ] as [$tenantId, $loss, $planned, $otherLoss, $otherPlanned]) {
            $line = Line::factory()->create(['tenant_id' => $tenantId]);
            $downtimes = ProductionDowntime::factory()->state([
                'line_id' => $line->id, 'tenant_id' => $tenantId, 'started_at' => $date, 'ended_at' => $date->copy()->addMinutes(15),
            ]);
            $valid = $downtimes->create(['downtime_reason_id' => $loss->id, 'duration_minutes' => 15]);
            $downtimes->create(['downtime_reason_id' => $planned->id, 'duration_minutes' => 10]);
            $legacy = $downtimes->create(['downtime_reason_id' => $loss->id, 'duration_minutes' => 45]);
            $legacyPlanned = $downtimes->create(['downtime_reason_id' => $planned->id, 'duration_minutes' => 60]);
            DB::table('production_downtimes')->where('id', $legacy->id)->update(['downtime_reason_id' => $otherLoss->id]);
            DB::table('production_downtimes')->where('id', $legacyPlanned->id)->update(['downtime_reason_id' => $otherPlanned->id]);

            $this->assertNull($legacy->fresh()->reason);
            $this->assertSame(15, $service->getLossMinutes($line->id, $date));
            $this->assertSame(10, $service->getPlannedMinutes($line->id, $date));
            $breakdown = $service->getByReason($line->id, $date->copy(), $date->copy());
            $this->assertSame([$loss->code, $planned->code], array_column($breakdown, 'code'));
            $this->assertSame([15, 10], array_column($breakdown, 'total_minutes'));
            $validIds[$valid->id] = $loss->id;
            $validIds[$legacy->id] = null;
        }

        // Both a valid link and a mismatched link reference each reason in this eager load.
        $loaded = ProductionDowntime::with('reason:id,name')->findMany(array_keys($validIds))->keyBy('id');
        foreach ($validIds as $id => $reasonId) {
            $this->assertSame($reasonId, $loaded[$id]->reason?->id);
        }
    }

    public function test_reasons_and_assignments_are_isolated_in_both_directions(): void
    {
        $tenant = Tenant::factory()->create();
        $tenantUser = User::factory()->admin()->create(['tenant_id' => $tenant->id]);
        $tenantLine = Line::factory()->create(['tenant_id' => $tenant->id]);
        $standaloneReason = DowntimeReason::factory()->create();
        $tenantReason = DowntimeReason::factory()->create(['tenant_id' => $tenant->id]);

        foreach ([
            [$this->user, $this->line, $standaloneReason, $tenantReason],
            [$tenantUser, $tenantLine, $tenantReason, $standaloneReason],
        ] as [$actor, $line, $own, $foreign]) {
            $this->actingAs($actor, 'sanctum')->getJson('/api/v1/downtime-reasons')
                ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $own->id);
            $groups = collect(app(ShiftMonitorService::class)->reasonGroups($actor));
            $this->assertSame([$own->id], $groups->pluck('items')->flatten(1)->pluck('id')->all());

            $this->postJson('/api/v1/downtimes', ['line_id' => $line->id, 'downtime_reason_id' => $foreign->id])
                ->assertUnprocessable()->assertJsonValidationErrors('downtime_reason_id');
            $id = $this->postJson('/api/v1/downtimes', ['line_id' => $line->id, 'downtime_reason_id' => $own->id])
                ->assertCreated()->assertJsonPath('data.reason.id', $own->id)->json('data.id');

            // Older databases can already contain a mismatched reason link.
            DB::table('production_downtimes')->where('id', $id)->update(['downtime_reason_id' => $foreign->id]);
            $this->assertNull(ProductionDowntime::findOrFail($id)->reason);
            $this->getJson('/api/v1/downtimes?lean=true')->assertOk()->assertJsonPath('data.0.reason', null);
        }
    }
}
