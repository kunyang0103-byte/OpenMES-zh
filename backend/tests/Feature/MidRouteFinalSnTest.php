<?php

namespace Tests\Feature;

use App\Models\SerialUnit;
use App\Models\StationTerminal;
use App\Models\User;
use App\Models\Worker;
use App\Services\Execution\Execution;
use App\Services\Execution\StationBadgeAccess;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\ProcessInspectionFixture;
use Tests\Support\SerialExecutionFixture;
use Tests\TestCase;

class MidRouteFinalSnTest extends TestCase
{
    use RefreshDatabase;

    public static function plans(): array
    {
        return ['linear route' => [false], 'graph route with physical rescan' => [true]];
    }

    #[DataProvider('plans')]
    public function test_binding_mid_route_preserves_the_psn_passes_component_and_audit_history(bool $rescan): void
    {
        $this->withoutVite();
        $this->travelTo(now()->setDate(2026, 12, 6)->setTime(10, 0));
        $this->seed(RolesAndPermissionsSeeder::class);
        $fixture = SerialExecutionFixture::install(ProcessInspectionFixture::PASSWORD);
        ProcessInspectionFixture::qualify($fixture);
        $design = ProcessInspectionFixture::design($fixture, [
            ['station' => 0, 'actions' => [['install', 'material_bind', []]]],
            ['station' => 1, 'actions' => [['bind_sn', 'bind_final_sn', ['rescan' => $rescan]]]],
            ['station' => 0, 'actions' => [['finish', 'finish_step', []]]],
        ], graph: $rescan);
        ProcessInspectionFixture::publish($fixture, $design);
        [$order, $lot] = ProcessInspectionFixture::order($fixture, 'FINAL-SN-ORDER', 2);
        [$first, $binding] = $fixture['stations'];
        $operator = $fixture['users']['operator'];
        $this->actingAs($operator, 'web');
        $root = '/operator/execution/';

        $units = [];
        foreach (['PSN-ONE', 'PSN-TWO'] as $psn) {
            $this->post($root.'launch', ['order_id' => $order->id, 'station_id' => $first->id, 'psn' => $psn])->assertRedirect()->assertSessionHasNoErrors();
            $unit = SerialUnit::where('psn', $psn)->sole();
            $this->assertNull($unit->serial_no);
            $context = ['step' => 2, 'station_id' => $binding->id, 'cycle' => 1, 'release' => $order->execution_release_id];
            $this->postJson($root.'process-inspection/'.$unit->id, [...$context, 'kind' => 'bind_final_sn', 'code' => 'FINAL-ONE'])->assertUnprocessable();
            $step = ['serial' => $psn, 'number' => 1, 'station_id' => $first->id];
            $this->post($root.'bind', [...$step, 'lot' => $lot->lot_number, 'quantity' => 1])->assertRedirect()->assertSessionHasNoErrors();
            $this->post($root.'finish', [...$step, 'checks' => []])->assertRedirect()->assertSessionHasNoErrors();
            $units[] = $unit;
        }
        [$unit, $other] = $units;
        $card = Execution::card($unit);
        $this->postJson($root.'finish', ['serial' => 'PSN-ONE', 'number' => 2, 'station_id' => $binding->id, 'checks' => []])->assertUnprocessable();
        $this->postJson($root.'label', ['serial' => 'PSN-ONE', 'station_id' => $first->id, 'sn' => 'LEGACY-BYPASS'])->assertUnprocessable();
        $context = ['step' => 2, 'station_id' => $binding->id, 'cycle' => 1, 'release' => $order->execution_release_id];

        if ($rescan) {
            $admin = User::factory()->admin()->create();
            $operator->update(['worker_id' => Worker::factory()->create()->id]);
            app(StationBadgeAccess::class)->assign($admin, $operator->id, '70000991');
            $cookie = bin2hex(random_bytes(32));
            StationTerminal::create(['workstation_id' => $binding->id, 'token_hash' => hash('sha256', $cookie), 'bound_at' => now()]);
            $this->actingAsGuest()->withCredentials()->withCookie(StationBadgeAccess::COOKIE, $cookie);
            $session = $this->postJson('/station-terminal/badge', ['code' => '70000991', 'revision' => 0, 'intent' => 'auto'])->assertOk()->json('worker.session_id');
            $headers = ['X-Station-Session' => $session];
            $this->postJson('/station-terminal/scan', ['code' => 'PSN-ONE', 'operation' => (string) Str::uuid()], $headers)->assertOk()
                ->assertJsonPath('job.next.kind', 'bind_final_sn');
            $focus = ['unit' => $unit->id, 'step' => 2, 'cycle' => 1, 'release' => $order->execution_release_id];
            $this->postJson('/station-terminal/action', [...$focus, 'kind' => 'bind_final_sn', 'code' => 'FINAL-ONE',
                'operation' => (string) Str::uuid()], $headers)->assertOk()->assertJsonPath('status', 'rescan_final_sn');
            $this->assertNull($unit->fresh()->serial_no);
            $this->postJson('/station-terminal/scan', [...$focus, 'code' => 'FINAL-WRONG', 'operation' => (string) Str::uuid()], $headers)->assertUnprocessable();
            $this->postJson('/station-terminal/scan', [...$focus, 'code' => 'FINAL-ONE', 'operation' => (string) Str::uuid()], $headers)->assertOk()
                ->assertJsonPath('job.next.kind', 'finish');
            $this->travel(2)->seconds();
            $this->postJson('/station-terminal/scan', ['code' => 'PSN-ONE', 'operation' => (string) Str::uuid()], $headers)->assertUnprocessable();
            $this->postJson('/station-terminal/scan', ['code' => 'FINAL-ONE', 'operation' => (string) Str::uuid()], $headers)->assertOk()
                ->assertJsonPath('status', 'completed');
            $this->actingAs($operator, 'web');
        } else {
            $this->postJson($root.'process-inspection/'.$unit->id, [...$context, 'kind' => 'bind_final_sn', 'code' => 'FINAL-ONE'])->assertOk()
                ->assertJsonPath('binding.pending_rescan', false);
            $this->postJson($root.'process-inspection/'.$unit->id, [...$context, 'kind' => 'bind_final_sn', 'code' => 'FINAL-TWO'])->assertUnprocessable();
            $this->post($root.'finish', ['serial' => 'FINAL-ONE', 'number' => 2, 'station_id' => $binding->id, 'checks' => []])
                ->assertRedirect()->assertSessionHasNoErrors();
        }
        $this->postJson($root.'process-inspection/'.$other->id, [...$context, 'kind' => 'bind_final_sn', 'code' => 'FINAL-ONE'])->assertUnprocessable();
        $this->assertNull($other->fresh()->serial_no);
        $this->post($root.'finish', ['serial' => 'FINAL-ONE', 'number' => 3, 'station_id' => $first->id, 'checks' => []])
            ->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame($unit->id, Execution::lookup('PSN-ONE', $operator)->id);
        $this->assertSame($unit->id, Execution::lookup('FINAL-ONE', $operator)->id);
        $this->assertSame($card->id, Execution::card($unit->fresh())->id);
        $this->assertSame([1, 2, 3], DB::table('execution_passes')->where('card_id', $card->id)->whereNotNull('finished_at')
            ->orderBy('step_no')->pluck('step_no')->all());
        $this->assertDatabaseHas('execution_identifiers', ['serial_unit_id' => $unit->id, 'identifier' => 'FINAL-ONE']);
        $this->assertDatabaseHas('serial_unit_components', ['serial_unit_id' => $unit->id, 'material_lot_id' => $lot->id]);
        $this->assertSame(1, $unit->history()->get()->where('parameters.event', 'final_sn_bound')->count());
        $this->assertSame('PSN-ONE', $unit->fresh()->psn);
        $this->assertNotNull($unit->fresh()->produced_at);
    }
}
