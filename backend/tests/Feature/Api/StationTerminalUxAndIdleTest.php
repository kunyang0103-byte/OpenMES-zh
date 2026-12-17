<?php

namespace Tests\Feature\Api;

use App\Models\LabelTemplate;
use App\Models\SerialUnit;
use App\Models\StationTerminal;
use App\Models\Tenant;
use App\Services\Execution\Execution;
use App\Services\Execution\MaterialVoucherService;
use App\Services\Execution\StationBadgeAccess;
use App\Services\Execution\UnitProductionService;
use App\Services\Execution\UnitQualitySignature;
use App\Services\Execution\UnitShortageService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\TestWith;
use Spatie\Permission\Models\Role;
use Tests\Support\ProcessInspectionFixture;
use Tests\Support\StationExecutionFixture;
use Tests\TestCase;

class StationTerminalUxAndIdleTest extends TestCase
{
    use StationExecutionFixture;

    #[TestWith(['operator', false])]
    #[TestWith(['supervisor', true])]
    #[TestWith(['quality', true])]
    public function test_badge_state_exposes_shortage_and_serial_generation_authority(string $role, bool $authorized): void
    {
        $worker = $this->fixture['users'][$role];
        $worker->givePermissionTo(Execution::OPERATE);
        $this->enterStation($worker);
        $state = app(StationBadgeAccess::class)->state(StationTerminal::sole(), $worker);
        $this->assertSame($authorized, $state['worker']['can_authorize_shortage']);
        $this->assertSame($authorized, $state['worker']['can_generate_sn']);
    }

    #[TestWith([120, false])]
    #[TestWith([45, true])]
    public function test_late_badge_expiry_clips_both_personal_and_machine_time_to_last_activity(int $minutes, bool $oldDeadline): void
    {
        if ($oldDeadline) {
            config(['station_terminal.active_job_idle_minutes' => $minutes]);
        }
        $this->assertSame($minutes, (int) config('station_terminal.active_job_idle_minutes', 120));
        [$unit] = $this->signedAssembly();
        $this->getJson('/station-terminal/work')->assertForbidden();
        $this->startUnit($unit);
        $terminal = StationTerminal::sole();
        $run = DB::table('execution_time_runs')->where('state', 'active')->sole();
        $deadline = now()->setTimestamp($terminal->last_activity_at)->addMinutes($minutes);
        $this->assertTrue($deadline->lt(Carbon::parse($run->shift_ends_at)));
        $this->assertSame($deadline->timestamp, $terminal->expires_at);
        $this->travelTo($deadline->copy()->subSecond());
        $access = app(StationBadgeAccess::class);
        $this->assertSame($this->operator->id, $access->currentUser($terminal->refresh())->id);
        if ($oldDeadline) {
            $terminal->update(['expires_at' => Carbon::parse($run->shift_ends_at)->timestamp]);
        }
        $this->travelTo($deadline->copy()->addMinutes(37));
        $access->expire();
        $access->expire();
        $this->assertNull($terminal->refresh()->session_id);
        $this->assertNull($terminal->active_user_id);
        $this->scan($unit->serial_no)->assertUnauthorized();
        $this->assertDatabaseHas('execution_time_runs', ['id' => $run->id, 'state' => 'paused', 'updated_at' => $deadline]);
        foreach ([$this->operator->id, null] as $person) {
            $this->assertDatabaseHas('execution_time_segments', [
                'run_id' => $run->id, 'user_id' => $person, 'ended_at' => $deadline, 'end_reason' => 'auto_paused_idle',
            ]);
        }
        $event = $unit->history()->where('parameters->event', 'production_time_auto_paused_idle')->sole();
        $this->assertSame($run->id, $event->parameters['run']);
        $this->assertSame($deadline->timestamp, Carbon::parse($event->parameters['paused_at'])->timestamp);
        $this->assertDatabaseHas('audit_logs', [
            'entity_type' => StationTerminal::class, 'entity_id' => $terminal->id, 'user_id' => $this->operator->id, 'action' => 'badge_expired',
        ]);
    }

    private function cancel(array $focus, string $operation, string $reason = '扫错设备'): TestResponse
    {
        return $this->postJson('/station-terminal/action', [
            ...$focus, 'kind' => 'cancel_misscan', 'operation' => $operation, 'reason' => $reason,
        ], $this->headers);
    }

    public function test_immediate_misscan_return_releases_claim_and_clock_exactly_once(): void
    {
        [$unit] = $this->signedAssembly($this->assemblyDesign(claimable: true));
        $focus = $this->startUnit($unit);
        $card = Execution::card($unit);
        $this->assertDatabaseHas('execution_station_claims', ['card_id' => $card->id, 'step_no' => 1, 'claimed_by' => $this->operator->id]);
        $operation = (string) Str::uuid();
        $this->cancel($focus, $operation)->assertOk()->assertJsonPath('status', 'misscan_cancelled')->assertJsonPath('job', null);
        $this->cancel($focus, $operation)->assertOk()->assertJsonPath('replayed', true);
        $this->cancel($focus, $operation, '不同原因')->assertConflict();
        $this->assertDatabaseMissing('execution_station_claims', ['card_id' => $card->id, 'step_no' => 1]);
        $this->assertDatabaseHas('execution_passes', ['card_id' => $card->id, 'started_at' => null, 'finished_at' => null]);
        $this->assertDatabaseHas('execution_time_runs', ['state' => 'returned']);
        $this->assertSame(1, $unit->history()->where('parameters->event', 'station_returned')->count());
        $this->travel(3)->seconds();
        $this->scan($unit->serial_no)->assertOk()->assertJsonPath('status', 'started');
    }

    #[TestWith(['component'])]
    #[TestWith(['manual'])]
    #[TestWith(['test'])]
    #[TestWith(['bad_part'])]
    public function test_misscan_cannot_erase_existing_work(string $progress): void
    {
        $design = $this->assemblyDesign([['inspect', 'check_item', ['label' => '外观合格']]], claimable: true);
        if ($progress === 'manual') {
            $actions = &$design['steps'][0]['actions'];
            [$actions[1], $actions[2]] = [$actions[2], $actions[1]];
        }
        [$unit, $lot] = $this->signedAssembly($design);
        $focus = $this->startUnit($unit);
        $step = ['card_id' => Execution::card($unit)->id, 'step_no' => $focus['step'], 'cycle' => $focus['cycle']];
        if ($progress === 'component') {
            $this->scan($lot->lot_number, $focus)->assertOk()->assertJsonPath('status', 'material_saved');
        } elseif ($progress === 'manual') {
            $this->postJson('/station-terminal/action', [
                ...$focus, 'operation' => (string) Str::uuid(), 'kind' => 'manual', 'checks' => ['inspect'],
            ], $this->headers)->assertOk()->assertJsonPath('status', 'recorded');
        } elseif ($progress === 'test') {
            DB::table('execution_test_tasks')->insert([
                ...$step, 'id' => (string) Str::uuid(), 'workstation_id' => $this->station->id,
                'tester_id' => $this->fixture['users']['tester']->id, 'opened_at' => now(),
            ]);
        } else {
            DB::table('execution_bad_part_cases')->insert([
                ...$step, 'case_no' => 'MISSCAN-BP', 'tenant_id' => $unit->tenant_id, 'work_order_id' => $unit->work_order_id,
                'serial_unit_id' => $unit->id, 'defect_reason' => '外壳裂纹', 'reported_by' => $this->operator->id, 'reported_at' => now(),
            ]);
        }
        $this->cancel($focus, (string) Str::uuid())->assertUnprocessable()->assertJsonValidationErrors('execution');
        $this->assertDatabaseHas('execution_station_claims', [...$step, 'claimed_by' => $this->operator->id, 'released_at' => null]);
        $this->assertDatabaseHas('execution_time_runs', ['state' => 'active']);
        $this->assertFalse($unit->history()->where('parameters->event', 'station_returned')->exists());
    }

    #[TestWith(['readable', null])]
    #[TestWith(['unreadable', 'quality'])]
    #[TestWith(['unreadable', 'supervisor'])]
    public function test_inline_reprint_enforces_signer_and_stable_receipt_for_the_bound_session(string $mode, ?string $role): void
    {
        [$unit] = $this->signedAssembly();
        LabelTemplate::ensureDefaultsForScope($unit->tenant_id);
        $this->enterStation();
        $payload = [
            'unit_id' => $unit->id, 'operation' => (string) Str::uuid(), 'mode' => $mode, 'reason' => '标签磨损',
        ];
        if ($role !== null) {
            $payload['evidence'] = '已核对装配卡与机架号';
            $this->inline('label-reprint', $payload)->assertUnprocessable()->assertJsonValidationErrors(['badge_code', 'quality_credential']);
            $payload += $this->secondary($role);
        } else {
            $this->inline('label-reprint', $payload + ['scan' => 'WRONG-SN'])->assertUnprocessable();
            $payload['scan'] = $unit->serial_no;
        }
        $foreign = SerialUnit::factory()->create(['tenant_id' => Tenant::factory()->create()->id]);
        $this->inline('label-reprint', [...$payload, 'unit_id' => $foreign->id])->assertNotFound();
        $receipt = $this->inline('label-reprint', $payload)->assertOk()->assertJsonPath('data.unit_id', $unit->id)->json('data');
        $this->inline('label-reprint', $payload)->assertOk()->assertJsonPath('data', $receipt);
        $this->inline('label-reprint', [...$payload, 'reason' => '改动'])->assertConflict();
        $this->assertSame($this->fixture['users'][$role ?? 'operator']->id, $unit->history()->findOrFail($receipt['receipt_id'])->operator_id);
        $this->assertSame(1, $unit->history()->where('parameters->event', 'terminal_label_reprint')->count());
        $pdf = $this->get($receipt['document_url'], $this->headers)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $pdf->getContent());
        $this->getJson($receipt['document_url'], ['X-Station-Session' => 'stale'])->assertConflict();
    }

    public function test_previous_cycle_shortage_remains_visible_for_cancellation_without_crediting_the_new_cycle(): void
    {
        [$unit] = $this->signedAssembly();
        $card = Execution::card($unit);
        $plan = Execution::plan($card->release_id);
        $production = app(UnitProductionService::class);
        $shortages = app(UnitShortageService::class);
        $item = $production->materialProgress($unit, $plan, 1)[0];
        $shortage = $shortages->authorize($unit, 1, $item['id'], $item['revision'], 1, 'missing_material', '等待到货', $this->fixture['users']['supervisor']);
        $this->assertEquals(1, $production->materialProgress($unit, $plan, 1)[0]['authorized_short_qty']);
        DB::table('execution_cards')->where('id', $card->id)->update(['cycle' => 2, 'operation_cycles' => Execution::json([1 => 2])]);
        $item = $production->materialProgress($unit, $plan, 1)[0];
        $this->assertEquals(0, $item['authorized_short_qty']);
        $this->assertSame($shortage->id, $item['open_shortages'][0]['id']);
        $this->assertTrue($item['open_shortages'][0]['previous_cycle']);
        $this->actingAs($this->admin, 'web')->getJson('/api/mes/v1/orders')->assertOk()
            ->assertJsonPath('data.0.open_shortages_count', 1)->assertJsonPath('data.0.open_shortages_units', 1);
        $shortages->cancel($shortage, '上轮作废', $this->fixture['users']['supervisor']);
        $this->assertSame([], $production->materialProgress($unit, $plan, 1)[0]['open_shortages']);
    }

    public function test_badge_only_signature_lists_pin_and_returns_the_mutual_signer_name(): void
    {
        $this->enterStation();
        $this->secondary('quality');
        $signer = $this->fixture['users']['quality']->refresh()->forceFill(['workbench_login_enabled' => false]);
        $signatures = app(UnitQualitySignature::class);
        $challenge = $signatures->prepareTerminalInspection(StationTerminal::sole(), $this->operator, $signer, ['role' => 'mutual']);
        $this->assertSame($signer->name, $challenge['signer_name']);
        $this->assertSame(['pin'], $challenge['methods']);
        $request = Request::create('/');
        $request->setLaravelSession($this->app['session']->driver());
        $request->setUserResolver(fn () => $signer);
        $this->assertSame(['pin'], $signatures->prepare($request, $signer, ['action' => 'fqc'], [])['methods']);
    }

    public function test_custom_operate_role_can_cancel_only_a_current_pending_sn_through_the_traveler(): void
    {
        $design = ProcessInspectionFixture::design($this->fixture, [
            ['station' => 0, 'actions' => [['install', 'material_bind', []]]],
            ['station' => 1, 'actions' => [['bind_sn', 'bind_final_sn', ['rescan' => true]]]],
            ['station' => 0, 'actions' => [['finish', 'finish_step', []]]],
        ], graph: true);
        ProcessInspectionFixture::publish($this->fixture, $design);
        [$order, $lot] = ProcessInspectionFixture::order($this->fixture, 'WO-PENDING-SN');
        $unit = app(UnitProductionService::class)->launch($order, 'PSN-PENDING', $this->operator, $this->station->id);
        $this->actingAs($this->operator, 'web');
        $base = '/api/mes/v1/orders';
        $step = ['unit_id' => $unit->id, 'station_id' => $this->station->id, 'step' => 1];
        $this->postJson($base.'/execution/bind', $step + ['lot' => $lot->lot_number, 'quantity' => 1])->assertOk();
        $this->postJson($base.'/execution/finish', $step + ['checks' => []])->assertOk();
        $focus = ['cycle' => 1, 'step' => 2, 'station_id' => $this->fixture['stations'][1]->id, 'release' => $order->execution_release_id];
        $path = $base.'/units/'.$unit->id;
        $this->postJson($path.'/bind-final-sn', $focus + ['code' => 'SN-PENDING'])->assertOk()->assertJsonPath('data.pending_rescan', true);
        $url = $path.'/label-cancel';
        $body = $focus + ['kind' => UnitProductionService::CANCEL_FINAL_SN];
        $this->operator->syncRoles([Role::findOrCreate('Custom line operator', 'web')]);
        $this->operator->syncPermissions([]);
        $this->postJson($url, $body)->assertForbidden();
        $this->operator->givePermissionTo(Execution::OPERATE);
        $this->postJson($url, ['station_id' => null] + $body)->assertUnprocessable()->assertJsonValidationErrors('station_id');
        $this->postJson($url, ['cycle' => 2] + $body)->assertConflict();
        $this->assertDatabaseHas('execution_identifiers', ['identifier' => 'SN-PENDING', 'reserved_step_no' => 2]);
        $headers = ['Idempotency-Key' => (string) Str::uuid()];
        $this->postJson($url, $body, $headers)->assertOk();
        $this->postJson($url, $body, $headers)->assertOk();
        $this->assertDatabaseMissing('execution_identifiers', ['identifier' => 'SN-PENDING']);
        $this->asForeignUser(Execution::OPERATE)->postJson($url, $body)->assertNotFound();
    }

    public function test_material_sign_replays_the_receipt_without_persisting_the_bearer_session(): void
    {
        $order = $this->createOrder($this->assemblyDesign());
        $voucher = $this->releaseVoucher($order);
        $lot = $this->stockLot('RECEIPT-LOT', stockQuantity: 1);
        app(MaterialVoucherService::class)->issueLine($voucher, $voucher->lines()->sole(),
            ['lot' => $lot->lot_number, 'quantity' => 1], $this->fixture['users']['receiving']);
        $this->operator->givePermissionTo(Execution::MATERIAL_SIGN);
        $this->enterStation();
        $url = '/station-terminal/material-sign/scan';
        $payload = ['code' => $lot->lot_number, 'operation' => (string) Str::uuid()];
        $this->postJson($url, $payload, $this->headers)->assertOk()->assertJsonPath('status', 'signed');
        $this->postJson($url, $payload, $this->headers)->assertOk()->assertJsonPath('replayed', true);
        $this->postJson($url, ['code' => 'OTHER'] + $payload, $this->headers)->assertConflict();
        $session = $this->headers['X-Station-Session'];
        $this->assertDatabaseHas('station_terminal_work_receipts', [
            'operation_id' => $payload['operation'], 'worker_session' => hash('sha256', $session),
        ]);
        $this->assertDatabaseMissing('station_terminal_work_receipts', ['worker_session' => $session]);
    }

    public function test_unsigned_issue_blocks_start_and_the_desk_preserves_the_same_diagnosis(): void
    {
        $order = $this->createOrder($this->assemblyDesign());
        $unit = app(UnitProductionService::class)->batchLaunch($order, 1, $this->operator, serials: ['UNSIGNED-UNIT'])->sole();
        $voucher = $this->releaseVoucher($order);
        $lot = $this->stockLot('UNSIGNED-LOT', stockQuantity: 1);
        app(MaterialVoucherService::class)->issueLine($voucher, $voucher->lines()->sole(),
            ['lot' => $lot->lot_number, 'quantity' => 1], $this->fixture['users']['receiving']);
        $this->enterStation();
        $diagnosis = $this->scan($unit->serial_no)->assertUnprocessable()->assertJsonValidationErrors('execution')
            ->assertJsonPath('shortage_diagnosis.has_pending_sign', true)
            ->assertJsonPath('shortage_diagnosis.items.0.status', 'awaiting_line_sign')->json('shortage_diagnosis');
        $this->assertGreaterThan(0, $diagnosis['pending_sign_count']);
        $this->getJson('/station-terminal/work?unit='.$unit->id, $this->headers)->assertOk()
            ->assertJsonPath('job.shortage_diagnosis', $diagnosis);
        $this->assertDatabaseMissing('execution_passes', ['card_id' => Execution::card($unit)->id]);
    }
}
