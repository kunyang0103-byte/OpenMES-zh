<?php

namespace Tests\Feature\Web\Operator;

use App\Models\Batch;
use App\Models\Line;
use App\Models\ProductRevision;
use App\Models\SerialUnit;
use App\Models\Shift;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\Workstation;
use App\Services\Execution\Execution;
use App\Services\Execution\OperatorHandoff;
use App\Services\Execution\ShiftSupport;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class OperatorHandoffTest extends TestCase
{
    use RefreshDatabase;

    private Line $line;

    private Workstation $station;

    private User $outgoing;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->line = Line::factory()->create(['is_active' => true]);
        $this->station = Workstation::factory()->create(['line_id' => $this->line->id, 'is_active' => true]);
        $this->outgoing = User::factory()->operator()->create();
        $this->outgoing->lines()->attach($this->line);
    }

    private function leaveStation(): void
    {
        $this->actingAs($this->outgoing)->withSession(['unrelated_session_value' => 'private'])
            ->post('/operator/handoff', ['station_id' => $this->station->id])
            ->assertRedirect(route('login'))->assertSessionMissing('unrelated_session_value')
            ->assertSessionHas(OperatorHandoff::PENDING.'.station_id', $this->station->id);
        $this->assertGuest();
        $this->app['auth']->forgetGuards();
    }

    public function test_shared_station_discards_prior_session_and_only_restores_an_authorized_account(): void
    {
        config(['execution.default_ui' => 'legacy']);
        $incoming = User::factory()->operator()->create();
        $incoming->lines()->attach($this->line);
        $this->leaveStation();
        $this->get('/login')->assertHeader('Cache-Control', 'no-store, private')
            ->assertInertia(fn ($page) => $page->where('sharedStationLogin', true)->where('auth.user', null));
        $response = $this->post('/login', ['username' => $incoming->username, 'password' => 'password', 'remember' => true]);
        $response->assertRedirect(route('operator.handoff.resume'))->assertCookieMissing(auth()->getRecallerName());
        $this->assertAuthenticatedAs($incoming);
        $this->get('/operator/handoff/resume')->assertRedirect(route('operator.workstation', [
            'line' => $this->line->id, 'workstation' => $this->station->id,
        ]))->assertSessionMissing(OperatorHandoff::PENDING)->assertSessionMissing(OperatorHandoff::CONTEXT);
        $this->assertDatabaseCount('execution_passes', 0);
    }

    public function test_normal_two_factor_confirmation_remains_required_and_line_access_is_checked_again(): void
    {
        $incoming = User::factory()->operator()->create(['two_factor_enabled' => true,
            'two_factor_secret' => Crypt::encryptString('JBSWY3DPEHPK3PXP'),
            'two_factor_recovery_codes' => Crypt::encryptString(json_encode([Hash::make('synthetic-recovery-code')]))]);
        $this->leaveStation();
        $this->post('/login', ['username' => $incoming->username, 'password' => 'password'])
            ->assertRedirect(route('two-factor.challenge'));
        $this->assertGuest();
        $this->post('/2fa/challenge', ['recovery_code' => 'synthetic-recovery-code'])
            ->assertRedirect(route('operator.handoff.resume'));
        $this->assertAuthenticatedAs($incoming);
        $this->get('/operator/handoff/resume')->assertRedirect(route('operator.select-line'))
            ->assertSessionHas('warning')->assertSessionMissing('selected_workstation_id')
            ->assertSessionMissing(OperatorHandoff::PENDING);
    }

    public function test_handoff_keeps_the_unit_and_equipment_time_and_requires_a_new_qualified_person_to_scan(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 3)->setTime(9, 15));
        $incoming = User::factory()->operator()->create()->givePermissionTo(Execution::OPERATE);
        $this->outgoing->givePermissionTo(Execution::OPERATE);
        $manager = User::factory()->supervisor()->create()->givePermissionTo(Execution::SUPERVISE);
        $manager->lines()->attach($this->line);
        Shift::create(['line_id' => $this->line->id, 'name' => 'Day shift', 'start_time' => '06:00', 'end_time' => '18:00', 'is_active' => true]);
        app(ShiftSupport::class)->grant($manager, $this->line->id, $incoming->id, 'Fill an open station');
        $this->certifyHandoffOperator($this->outgoing, $manager);
        $revision = ProductRevision::factory()->released()->create();
        $order = WorkOrder::factory()->inProgress()->create(['line_id' => $this->line->id, 'product_type_id' => $revision->product_type_id,
            'product_revision_id' => $revision->id, 'planned_start_at' => null]);
        $plan = ['version' => 1, 'bom' => [], 'steps' => [
            ['number' => 1, 'station' => $this->station->id, 'name' => 'Assembly', 'critical' => true,
                'timed' => true, 'test' => false, 'ipqc_every' => 0, 'checks' => [], 'sop' => false,
                'required_certifications' => ['HANDOFF-ELEC']],
        ]];
        $release = DB::table('execution_releases')->insertGetId(['work_order_id' => $order->id, 'product_revision_id' => $revision->id,
            'version' => 1, 'plan' => Execution::json($plan), 'created_at' => now()]);
        DB::table('work_orders')->where('id', $order->id)->update(['execution_release_id' => $release]);
        $batch = Batch::factory()->inProgress()->create(['work_order_id' => $order->id]);
        $unit = SerialUnit::create(['psn' => 'SYNTHETIC-CURRENT-UNIT', 'work_order_id' => $order->id, 'batch_id' => $batch->id,
            'status' => SerialUnit::STATUS_IN_PRODUCTION]);
        DB::table('execution_cards')->insert(['serial_unit_id' => $unit->id, 'work_order_id' => $order->id, 'batch_id' => $batch->id,
            'release_id' => $release, 'ordinal' => 1]);

        $this->actingAs($this->outgoing)->post('/operator/execution/start', ['number' => 1, 'station_id' => $this->station->id,
            'serial' => $unit->psn])->assertSessionHasNoErrors();
        $this->travel(3)->minutes();
        $this->post('/operator/handoff', ['station_id' => $this->station->id])
            ->assertRedirect(route('login'));
        $this->assertGuest();
        $this->app['auth']->forgetGuards();
        $this->assertDatabaseHas('execution_time_segments', ['user_id' => $this->outgoing->id, 'end_reason' => 'leave']);
        $this->assertDatabaseHas('execution_time_segments', ['user_id' => null, 'ended_at' => null]);
        $this->assertDatabaseHas('execution_passes', ['started_by' => $this->outgoing->id, 'finished_at' => null]);
        $this->post('/login', ['username' => $incoming->username, 'password' => 'password'])->assertRedirect(route('operator.handoff.resume'));
        $this->get('/operator/handoff/resume')->assertRedirect(route('operator.work-order.traveler', ['workOrder' => $order->id,
            'unit' => $unit->id, 'line' => $this->line->id, 'workstation' => $this->station->id]));
        $this->assertDatabaseMissing('execution_time_segments', ['user_id' => $incoming->id]);
        $this->post('/operator/execution/start', ['number' => 1, 'station_id' => $this->station->id,
            'serial' => $unit->psn])->assertSessionHasErrors('execution');
        $this->post('/operator/handoff/take-over', ['serial' => 'WRONG-SCAN'])->assertSessionHasErrors('execution');
        $this->post('/operator/handoff/take-over', ['serial' => $unit->psn])->assertSessionHasErrors('execution');
        $this->assertDatabaseMissing('execution_time_segments', ['user_id' => $incoming->id]);

        $this->certifyHandoffOperator($incoming, $manager);
        $this->post('/operator/handoff/take-over', ['serial' => $unit->psn])->assertSessionHasNoErrors()
            ->assertSessionMissing(OperatorHandoff::CONTEXT);
        $this->assertDatabaseHas('execution_time_segments', ['user_id' => $incoming->id, 'ended_at' => null, 'source' => 'scan']);
        $this->assertDatabaseCount('execution_time_runs', 1);
    }

    private function certifyHandoffOperator(User $operator, User $verifier): void
    {
        DB::table('execution_user_certifications')->insert([
            'tenant_key' => $operator->tenant_id ?? 0, 'user_id' => $operator->id,
            'cert_code' => 'HANDOFF-ELEC', 'cert_name' => '交接电气作业证', 'valid_until' => today()->addDay()->toDateString(),
            'verified_by' => $verifier->id,
        ]);
    }
}
