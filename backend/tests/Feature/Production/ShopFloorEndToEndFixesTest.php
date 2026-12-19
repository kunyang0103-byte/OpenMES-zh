<?php

namespace Tests\Feature\Production;

use App\Models\Batch;
use App\Models\BatchStep;
use App\Models\Line;
use App\Models\ReceivingLocation;
use App\Models\SerialUnit;
use App\Models\StationTerminal;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WorkOrder;
use App\Models\Workstation;
use App\Services\Execution\Execution;
use App\Services\Execution\InspectionDefinition;
use App\Services\Execution\ProcessInspectionService;
use App\Services\Execution\StationActionSequence;
use App\Services\Execution\StationBadgeAccess;
use App\Services\Execution\UnitQualityService;
use App\Support\LoginPin;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Cache\RateLimiter as CacheRateLimiter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\TestWith;
use Spatie\Permission\Models\Role;
use Tests\Support\ProcessInspectionFixture;
use Tests\Support\SerialExecutionFixture;
use Tests\TestCase;

class ShopFloorEndToEndFixesTest extends TestCase
{
    use RefreshDatabase;

    private const BADGE = '70003101';

    private const PACK = '/station-terminal/inline/packaging';

    private const SECONDARY = '/station-terminal/inline/secondary-sign';

    private const MUTUAL = '/station-terminal/inline/inspection/sign/challenge';

    private const SETTINGS = '/api/mes/v1/settings';

    private const ITEMS = [['item_id' => 'voltage', 'value' => '220']];

    private array $fixture;

    private Workstation $station;

    private User $admin;

    private User $operator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(now()->setDate(2026, 12, 10)->setTime(10, 0));
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->fixture = SerialExecutionFixture::install(ProcessInspectionFixture::PASSWORD);
        $this->station = $this->fixture['stations'][0];
        $this->station->update(['execution_capacity' => 4]);
        $this->admin = User::factory()->admin()->create(['account_type' => 'user']);
        $this->operator = $this->fixture['users']['operator'];
        $this->issue($this->operator, self::BADGE);
    }

    public function test_non_timed_packaging_survives_refresh_and_requires_sealing_and_rescan_before_storage(): void
    {
        [$unit] = $this->packUnits('PACK-ONE');
        $bin = $this->finishedBin();
        $headers = $this->enter();
        $focus = $this->startPacking($unit, $headers);
        $this->getJson('/station-terminal/work', $headers)->assertOk()->assertJsonPath('job.unit', $unit->id)
            ->assertJsonPath('job.mine', true)->assertJsonPath('job.active', true)->assertJsonPath('job.fqc_status', 'released');
        $this->assertDatabaseCount('execution_time_runs', 0);
        $this->assertDatabaseCount('execution_time_segments', 0);
        $carton = $this->openCarton($focus, $headers);
        $this->pack($unit, $carton, $focus, $headers);
        $this->travel(3)->seconds();
        $this->scan($unit->serial_no, $headers)->assertOk()->assertJsonPath('status', 'not_ready')
            ->assertJsonPath('job.finish_requested', false)->assertJsonPath('blockers.0', '待包装封箱或封托');
        $this->postJson(self::PACK."/cartons/$carton/close", compact('focus'), $headers)->assertOk();
        $this->postJson(self::PACK.'/put-away', ['focus' => $focus, 'bin' => $bin, 'carton_id' => $carton], $headers)
            ->assertUnprocessable();
        $this->scan($unit->serial_no, $headers)->assertOk()->assertJsonPath('status', 'pending')
            ->assertJsonPath('job.next.kind', 'store')->assertJsonPath('job.finish_requested', true);
        $this->sendAction($focus + ['kind' => 'cancel_finish'], $headers)->assertOk()
            ->assertJsonPath('status', 'finish_cancelled')->assertJsonPath('job.finish_requested', false);
        $this->scan($bin, $headers, $focus)->assertUnprocessable();
        $this->scan($unit->serial_no, $headers)->assertOk()->assertJsonPath('job.next.kind', 'store');
        $operation = (string) Str::uuid();
        $this->scan($bin, $headers, $focus + compact('operation'))->assertOk()->assertJsonPath('status', 'completed');
        $this->scan($bin, $headers, $focus + compact('operation'))->assertOk()->assertJsonPath('replayed', true);
        $this->assertSame(SerialUnit::STATUS_COMPLETED, $unit->refresh()->status);
        $this->assertDatabaseCount('execution_stock_units', 1);
        $this->assertDatabaseHas('execution_stock_units', ['card_id' => Execution::card($unit)->id,
            'location_id' => ReceivingLocation::where('code', $bin)->sole()->id]);
        $this->assertDatabaseHas('execution_passes', ['card_id' => Execution::card($unit)->id, 'finished_by' => $this->operator->id]);
    }

    public function test_sealed_carton_guides_next_scan_until_the_carton_joins_an_open_pallet(): void
    {
        [$one, $two] = $this->packUnits('PACK-FIRST', 'PACK-NEXT');
        $headers = $this->enter();
        $focus = $this->startPacking($one, $headers);
        $this->scan($two->serial_no, $headers)->assertUnprocessable()
            ->assertJsonPath('errors.execution.0', '当前工位人员已有在制设备，请扫描当前设备实物编号。');
        $carton = $this->openCarton($focus, $headers);
        $this->pack($one, $carton, $focus, $headers);
        $this->postJson(self::PACK."/cartons/$carton/close", compact('focus'), $headers)->assertOk();
        $this->scan($two->serial_no, $headers)->assertUnprocessable()->assertJsonPath('errors.execution.0',
            '当前外箱已封箱，暂不能直接扫入下一台。如需多箱合托，请先开新托盘并点击「本箱上托」后再扫下一台；如需直接入库，请先扫码入库。');
        $this->assertDatabaseMissing('execution_passes', ['card_id' => Execution::card($two)->id]);
        $pallet = $this->postJson(self::PACK.'/pallets', compact('focus'), $headers)->assertCreated()->json('data.container.id');
        $this->postJson(self::PACK."/cartons/$carton/pallet", ['focus' => $focus, 'pallet_id' => $pallet], $headers)->assertOk();
        $this->startPacking($two, $headers);
    }

    public function test_two_terminals_keep_distinct_packaging_owners_and_presentations_and_reject_stale_requests(): void
    {
        [$one, $two] = $this->packUnits('PACK-A', 'PACK-B');
        $other = $this->worker('70003102');
        $token = $this->pair($this->station);
        $first = $this->badge(self::BADGE);
        $operation = (string) Str::uuid();
        $focus = $this->startPacking($one, $first, compact('operation'));
        $secondToken = $this->pair($this->station);
        $second = $this->badge($other->username);
        $denied = $this->scan($one->serial_no, $second)->assertUnprocessable()->assertJsonValidationErrors('execution');
        $this->assertStringContainsString('另一终端', $denied->json('errors.execution.0'));
        $this->postJson(self::PACK.'/cartons', ['focus' => $focus, 'code' => 'CTN-DENIED'], $second)->assertForbidden();
        $this->startPacking($two, $second);
        $this->assertDatabaseCount('station_terminal_presentations', 2);
        foreach ([[$one, $this->operator, $token, $first], [$two, $other, $secondToken, $second]] as [$unit, $actor, $cookie, $headers]) {
            $hash = hash('sha256', $headers['X-Station-Session']);
            $key = ['card_id' => Execution::card($unit)->id, 'workstation_id' => $this->station->id];
            $this->assertDatabaseHas('station_terminal_presentations', $key + ['user_id' => $actor->id, 'session_hash' => $hash]);
            $this->assertDatabaseHas('station_terminal_step_state', $key + ['owner_user_id' => $actor->id, 'owner_session' => $hash]);
            $this->withCookie(StationBadgeAccess::COOKIE, $cookie)->getJson('/station-terminal/work', $headers)
                ->assertOk()->assertJsonPath('job.unit', $unit->id)->assertJsonPath('job.mine', true);
        }
        $this->travel(3)->seconds();
        $this->withCookie(StationBadgeAccess::COOKIE, $token)->postJson('/station-terminal/badge',
            ['code' => self::BADGE, 'revision' => 1, 'intent' => 'auto'])->assertOk()->assertJsonPath('status', 'left');
        $this->assertDatabaseHas('station_terminal_step_state', [
            'card_id' => Execution::card($one)->id, 'owner_user_id' => null, 'owner_session' => null,
        ]);
        $this->scan($one->serial_no, $first, compact('operation'))->assertUnauthorized();
        $this->assertDatabaseMissing('station_terminal_presentations', ['card_id' => Execution::card($one)->id]);
        $this->assertDatabaseHas('station_terminal_presentations', ['card_id' => Execution::card($two)->id]);
        $replacement = $this->worker('70003103');
        $new = $this->badge($replacement->username, 2);
        $this->scan($one->serial_no, $first, compact('operation'))->assertConflict();
        $this->startPacking($one, $new);
        $this->assertDatabaseHas('station_terminal_step_state', ['card_id' => Execution::card($one)->id,
            'owner_session' => hash('sha256', $new['X-Station-Session']), 'owner_user_id' => $replacement->id]);
    }

    public function test_packaging_and_both_secondary_terminal_states_return_the_frozen_fqc_checklist(): void
    {
        $final = $this->signer('fqc');
        $packing = $this->step(2, [$this->action('pack_to_stock')], ['timed' => false, 'traveler' => ['pack_to_stock' => true]]);
        [$unit] = $this->units(['PACK-PENDING'], $this->step(1), following: [$packing]);
        $headers = $this->enter();
        $this->scan($unit->serial_no, $headers)->assertOk()->assertJsonPath('status', 'started');
        $this->travel(3)->seconds();
        $this->scan($unit->serial_no, $headers)->assertOk()->assertJsonPath('status', 'completed');

        $card = Execution::card($unit);
        $focus = ['unit' => $unit->id, 'release' => $card->release_id, 'step' => 2, 'cycle' => Execution::stepCycle($card, 2)];
        $this->getJson('/station-terminal/work?'.http_build_query($focus), $headers)->assertOk()
            ->assertJsonPath('job.step', 2)->assertJsonPath('job.needs_fqc', true)->assertJsonPath('job.checks', ['外观']);
        $identity = $this->identity($unit, 'fqc', $final) + ['release' => $card->release_id];
        $this->postJson(self::SECONDARY.'/identify', $identity, $headers)->assertOk()->assertJsonPath('checks', ['外观']);

        $this->pair($this->station);
        $idle = $this->postJson(self::SECONDARY.'/identify', $identity)->assertOk()->assertJsonPath('checks', ['外观']);
        $request = ['unit_id' => $unit->id, 'challenge' => $idle->json('challenge'), 'quality_method' => 'password',
            'quality_credential' => ProcessInspectionFixture::PASSWORD];
        $this->executeSecondary($request + ['checks' => []], [])->assertUnprocessable();
        $this->executeSecondary($request + ['checks' => $idle->json('checks')], [])->assertOk()->assertJsonPath('kind', 'fqc');
        $this->assertSame($final->id, Execution::card($unit)->fqc_by);
    }

    #[TestWith(['badge'])]
    #[TestWith(['username'])]
    public function test_inline_fqc_at_separate_packing_station_preserves_operator_session(string $method): void
    {
        $final = $this->signer('fqc');
        $this->operator->syncPermissions([Execution::OPERATE]);
        $this->assertFalse(Execution::can($this->operator, Execution::FINAL));
        [$unit, $packing] = $this->splitPackingRoute();
        $this->finishInspectionStep($unit);
        $headers = $this->enter($packing);
        $scan = $this->scan($unit->serial_no, $headers)->assertOk()->assertJsonPath('status', 'started')
            ->assertJsonPath('job.mode', 'work')->assertJsonPath('job.step', 2)->assertJsonPath('job.mine', true)
            ->assertJsonPath('job.needs_fqc', true)->assertJsonPath('job.can_fqc', false)->assertJsonPath('job.checks', ['外观']);
        $session = $headers['X-Station-Session'];
        $owner = ['workstation_id' => $packing->id, 'card_id' => Execution::card($unit)->id, 'step_no' => 2,
            'owner_user_id' => $this->operator->id, 'owner_session' => hash('sha256', $session)];
        $this->assertDatabaseHas('station_terminal_step_state', $owner);

        $identity = $this->identity($unit, 'fqc', $final);
        if ($method === 'badge') {
            $this->issue($final, '70003113');
            $identity = ['unit_id' => $unit->id, 'kind' => 'fqc', 'method' => 'badge', 'badge_code' => '70003113'];
        }
        $request = $this->challenge($identity + Arr::only($scan->json('job'), ['step', 'cycle', 'release']), $headers);
        $this->executeSecondary($request, $headers)->assertUnprocessable();
        $this->assertNull(Execution::card($unit)->fqc_at);
        $request['checks'] = $scan->json('job.checks');
        $this->executeSecondary($request, $headers)->assertOk()->assertJsonPath('kind', 'fqc')->assertJsonPath('signer_id', $final->id);
        $this->executeSecondary(['operation' => (string) Str::uuid()] + $request, $headers)->assertConflict();
        $this->assertDatabaseCount('execution_signatures', 1);
        $card = Execution::card($unit);
        $this->assertSame($final->id, $card->fqc_by);
        $this->assertNotNull($card->fqc_at);
        $this->assertDatabaseHas('station_terminals', ['workstation_id' => $packing->id, 'session_id' => $session,
            'active_user_id' => $this->operator->id]);
        $this->assertDatabaseHas('station_terminal_step_state', $owner);
        $this->getJson('/station-terminal/work', $headers)->assertOk()->assertJsonPath('job.unit', $unit->id)
            ->assertJsonPath('job.step', 2)->assertJsonPath('job.mine', true)->assertJsonPath('job.needs_fqc', false);
    }

    public function test_fqc_still_signs_at_inspection_station_when_packing_is_elsewhere(): void
    {
        $final = $this->signer('fqc');
        [$unit] = $this->splitPackingRoute();
        $headers = $this->finishInspectionStep($unit);
        $request = $this->challenge($this->identity($unit, 'fqc', $final) + ['step' => 1], $headers);
        $this->executeSecondary($request + ['checks' => ['外观']], $headers)->assertOk()->assertJsonPath('kind', 'fqc');
        $this->assertSame($final->id, Execution::card($unit)->fqc_by);
    }

    public function test_fqc_at_ready_unclaimed_packing_candidate_does_not_claim_packing(): void
    {
        $final = $this->signer('fqc');
        [$unit, , $alternate] = $this->splitPackingRoute();
        $this->finishInspectionStep($unit);
        $this->pair($alternate);
        $request = $this->challenge($this->identity($unit, 'fqc', $final) + ['step' => 2], []);
        $this->executeSecondary($request + ['checks' => ['外观']], [])->assertOk()->assertJsonPath('kind', 'fqc');
        $this->assertSame($final->id, Execution::card($unit)->fqc_by);
        $this->assertDatabaseMissing('execution_station_claims', ['card_id' => Execution::card($unit)->id, 'step_no' => 2]);
    }

    public function test_fqc_rejects_premature_unrelated_and_unassigned_signers_at_split_stations(): void
    {
        $final = $this->signer('fqc');
        [$unit, $packing] = $this->splitPackingRoute();
        $identity = $this->identity($unit, 'fqc', $final);
        $this->pair($packing);
        $this->postJson(self::SECONDARY.'/identify', $identity)->assertUnprocessable();
        $this->finishInspectionStep($unit);
        $this->pair(Workstation::factory()->create(['line_id' => $this->station->line_id]));
        $this->postJson(self::SECONDARY.'/identify', $identity)->assertUnprocessable();
        $this->pair($packing);
        $final->lines()->detach();
        $this->postJson(self::SECONDARY.'/identify', $identity)->assertForbidden();
        $this->assertNull(Execution::card($unit)->fqc_at);
    }

    public function test_packing_claim_blocks_fqc_identification_and_pending_challenge_at_other_candidate(): void
    {
        $final = $this->signer('fqc');
        [$unit, $packing, $alternate] = $this->splitPackingRoute();
        $this->finishInspectionStep($unit);
        $token = $this->pair($alternate);
        $identity = $this->identity($unit, 'fqc', $final);
        $request = $this->challenge($identity, []);
        $this->startPacking($unit, $this->enter($packing));
        $this->withCookie(StationBadgeAccess::COOKIE, $token);
        $this->postJson(self::SECONDARY.'/identify', $identity)->assertUnprocessable();
        $this->executeSecondary($request + ['checks' => ['外观']], [])->assertUnprocessable();
        $this->assertDatabaseCount('execution_signatures', 0);
        $this->assertNull(Execution::card($unit)->fqc_at);
    }

    public function test_one_revoked_fqc_blocks_every_unit_in_the_sealed_carton(): void
    {
        [$one, $two] = $this->packUnits('PACK-REVOKED', 'PACK-RELEASED');
        $headers = $this->enter();
        $first = $this->startPacking($one, $headers);
        $carton = $this->openCarton($first, $headers);
        $this->pack($one, $carton, $first, $headers);
        $focus = $this->startPacking($two, $headers);
        $this->pack($two, $carton, $focus, $headers);
        $this->postJson(self::PACK."/cartons/$carton/close", compact('focus'), $headers)->assertOk();
        $this->scan($two->serial_no, $headers)->assertOk()->assertJsonPath('job.next.kind', 'store');
        DB::table('execution_cards')->where('serial_unit_id', $one->id)->update(['fqc_at' => null, 'fqc_by' => null]);
        $error = $this->scan($this->finishedBin(), $headers, $focus)->assertUnprocessable()->json('errors.execution.0');
        $this->assertStringContainsString($one->serial_no, $error);
        $this->assertDatabaseCount('execution_stock_units', 0);
        foreach ([$one, $two] as $unit) {
            $card = Execution::card($unit);
            $this->assertNull($card->completed_at);
            $this->assertDatabaseHas('execution_passes', ['card_id' => $card->id, 'finished_at' => null]);
            $this->assertSame($carton, $unit->refresh()->carton_id);
        }
    }

    public function test_batch_launch_continuation_binds_order_station_session_and_expiry_then_confirms_only_scanned_label(): void
    {
        $order = $this->order([
            $this->step(1, [$this->action('order_preparation', 'tools', ['text' => '核对工装'])], ['timed' => false]),
            $this->step(2, [$this->action('unit_label_confirm'), $this->action('timed_operation'), $this->action('finish_step')]),
        ], 2, accepted: true);
        $created = $this->actingAs($this->fixture['users']['pmc'], 'web')
            ->postJson("/api/mes/v1/orders/$order->id/units/batch-launch", ['quantity' => 2])->assertCreated()->assertJsonCount(2, 'data.units');
        $serial = $created->json('data.units.0.sn');
        $wrong = $this->enter($this->fixture['stations'][1]);
        $prompt = $this->scan($serial, $wrong)->assertOk()->assertJsonPath('status', 'preparation_required')
            ->assertJsonPath('preparation.station_allowed', false)->assertJsonPath('preparation.required_station_names.0', $this->station->name);
        $error = $this->sendAction($this->preparation($prompt), $wrong)->assertUnprocessable()->json('errors.execution.0');
        $this->assertStringContainsString($this->station->name, $error);

        $peer = $this->worker('70003104');
        $token = $this->pair($this->station);
        $headers = $this->badge(self::BADGE);
        $action = $this->preparation($this->scan($serial, $headers));
        $other = $this->enter(badge: $peer->username);
        $this->sendAction($action, $other)->assertUnprocessable()->assertJsonValidationErrors('execution');
        $this->withCookie(StationBadgeAccess::COOKIE, $token);
        $this->sendAction(['continuation_token' => 'invalid'] + $action, $headers)->assertUnprocessable();
        $this->sendAction(['order_id' => $order->id + 1] + $action, $headers)->assertUnprocessable();
        $this->travel(180)->seconds();
        $this->sendAction($action, $headers)->assertUnprocessable()->assertJsonValidationErrors('execution');
        $this->assertDatabaseCount('execution_order_preparations', 0);
        $this->assertDatabaseCount('execution_passes', 0);
        $this->assertDatabaseHas('execution_unit_labels', ['serial_no' => $serial, 'confirmed_at' => null]);

        $fresh = $this->preparation($this->scan($serial, $headers));
        $this->sendAction($fresh, $headers)->assertOk()->assertJsonPath('status', 'started')
            ->assertJsonPath('job.unit', $created->json('data.unit_ids.0'))->assertJsonPath('job.step', 2)->assertJsonPath('job.mine', true);
        $this->sendAction($fresh, $headers)->assertUnprocessable()->assertJsonValidationErrors('execution');
        $this->assertDatabaseHas('execution_order_preparations', ['release_id' => $order->execution_release_id,
            'action_key' => 'tools', 'workstation_id' => $this->station->id, 'performed_by' => $this->operator->id]);
        $this->assertDatabaseHas('execution_unit_labels', ['serial_no' => $serial, 'confirmed_by' => $this->operator->id]);
        $this->assertDatabaseHas('execution_unit_labels', ['serial_no' => $created->json('data.units.1.sn'), 'confirmed_at' => null]);
        $this->assertDatabaseCount('execution_order_preparations', 1);
        $this->assertDatabaseCount('execution_passes', 1);
    }

    public function test_untimed_label_preparation_survives_another_units_open_labor_segment(): void
    {
        $active = $this->unit('IN-PROGRESS', $this->step(1));
        $order = $this->order([
            $this->step(1, [$this->action('order_preparation', 'tools', ['text' => '核对工装'])], ['timed' => false]),
            $this->step(2, [$this->action('unit_label_confirm'), $this->action('finish_step')], ['timed' => false]),
        ], 1, accepted: true);
        $serial = $this->actingAs($this->fixture['users']['pmc'], 'web')
            ->postJson("/api/mes/v1/orders/$order->id/units/batch-launch", ['quantity' => 1])->assertCreated()->json('data.units.0.sn');
        $headers = $this->enter();
        $this->scan($active->serial_no, $headers)->assertOk()->assertJsonPath('status', 'started');
        $segment = $this->activeSegment();
        $action = $this->preparation($this->scan($serial, $headers));
        $this->sendAction($action, $headers)->assertOk()->assertJsonPath('status', 'recorded');
        $this->assertDatabaseHas('execution_order_preparations', ['release_id' => $order->execution_release_id,
            'action_key' => 'tools', 'performed_by' => $this->operator->id]);
        $this->assertDatabaseHas('execution_unit_labels', ['serial_no' => $serial, 'confirmed_at' => null]);
        $this->assertStillWorking($segment, $headers, $active);

        $this->travel(3)->seconds();
        $this->scan($active->serial_no, $headers)->assertOk()->assertJsonPath('status', 'completed');
        $this->scan($serial, $headers)->assertOk()->assertJsonPath('status', 'started')->assertJsonPath('job.mine', true);
        $this->assertDatabaseHas('execution_unit_labels', ['serial_no' => $serial, 'confirmed_by' => $this->operator->id]);
        $this->assertDatabaseCount('execution_order_preparations', 1);
    }

    private function preparation(TestResponse $response): array
    {
        $response->assertOk()->assertJsonPath('status', 'preparation_required')->assertJsonPath('preparation.id', 'tools');
        $this->assertNotEmpty($response->json('continuation_token'));

        return ['kind' => 'preparation', 'preparation' => $response->json('preparation.id'),
            ...Arr::only($response->json(), ['order_id', 'release', 'continuation_token'])];
    }

    public function test_independent_ipqc_supervisor_and_fqc_sign_without_electrical_certificate_or_interrupting_primary_labor(): void
    {
        $quality = $this->signer('quality');
        $supervisor = $this->signer('supervisor');
        $final = $this->signer('fqc');
        $this->issue($quality, '70003105');
        $unit = $this->inspectionUnit('SIGN-01', independent: true);
        $headers = $this->enter();
        $this->scan($unit->serial_no, $headers)->assertUnprocessable()->assertJsonValidationErrors('execution');
        $this->assertDatabaseCount('execution_passes', 0);
        $this->certify($this->operator);
        $focus = $this->startInspection($unit, $headers);
        $segment = $this->activeSegment();
        $this->record($focus, $headers)->assertOk();
        $this->travel(3)->seconds();
        $early = $this->scan($unit->serial_no, $headers)->assertOk()->assertJsonPath('status', 'not_ready')
            ->assertJsonPath('job.finish_requested', false);
        $this->assertContains('待 IPQC 复核', $early->json('blockers'));
        $this->assertContains('待主管签核', $early->json('blockers'));
        $this->operator->givePermissionTo(Execution::QUALITY);
        $identity = ['kind' => 'ipqc', 'unit_id' => $unit->id, 'method' => 'badge', 'badge_code' => '70003105'];
        $this->postJson(self::SECONDARY.'/identify', ['badge_code' => self::BADGE] + $identity, $headers)->assertForbidden();
        $stale = $this->challenge($identity, $headers) + ['items' => self::ITEMS];
        $this->record($focus, $headers, '221')->assertOk();
        $this->executeSecondary($stale, $headers)->assertConflict();
        $ipqc = $this->challenge($identity, $headers) + ['items' => self::ITEMS];
        $this->executeSecondary(['quality_credential' => 'invalid'] + $ipqc, $headers)->assertUnprocessable()
            ->assertJsonValidationErrors('quality_credential');
        $this->executeSecondary($ipqc, $headers)->assertOk()->assertJsonPath('status', 'signed')->assertJsonPath('signer_id', $quality->id);
        $this->executeSecondary($ipqc, $headers)->assertOk()->assertJsonPath('signer_id', $quality->id);
        $this->executeSecondary(['operation' => (string) Str::uuid()] + $ipqc, $headers)->assertConflict();
        $this->assertDatabaseHas(ProcessInspectionService::RESULTS, [
            'inspector_role' => 'ipqc', 'recorded_by' => $quality->id, 'item_id' => 'voltage',
        ]);
        $this->assertStillWorking($segment, $headers, $unit);

        $approval = $this->challenge($this->identity($unit, 'supervisor', $supervisor), $headers);
        $this->executeSecondary($approval, $headers)->assertOk()->assertJsonPath('signer_id', $supervisor->id);
        $this->assertDatabaseHas(ProcessInspectionService::SIGNATURES, ['role_type' => 'supervisor', 'signer_id' => $supervisor->id, 'method' => 'password']);
        $this->assertStillWorking($segment, $headers, $unit);
        $this->sendAction($focus + ['kind' => 'inspection_sign', 'role' => 'self'], $headers)->assertOk()
            ->assertJsonPath('job.next.kind', 'finish')->assertJsonPath('job.finish_requested', false);
        $this->scan($unit->serial_no, $headers)->assertOk()->assertJsonPath('status', 'completed');

        // FQC requires a finished pass. The operator is already timing the next unit.
        $next = $this->unit('SIGN-02', $this->step(1));
        $this->scan($next->serial_no, $headers)->assertOk()->assertJsonPath('status', 'started');
        $nextSegment = $this->activeSegment();
        $release = $this->challenge($this->identity($unit, 'fqc', $final), $headers);
        $this->executeSecondary($release + ['checks' => []], $headers)->assertUnprocessable();
        $this->executeSecondary($release + ['checks' => ['外观']], $headers)->assertOk()->assertJsonPath('kind', 'fqc');
        $this->assertSame($final->id, Execution::card($unit)->fqc_by);
        $this->assertStillWorking($nextSegment, $headers, $next);
        $this->assertDatabaseCount('execution_signatures', 3);
        $events = $unit->history()->where('parameters->event', 'terminal_secondary_signed')->get();
        $this->assertCount(3, $events);
        foreach ($events as $event) {
            $this->assertSame($this->operator->id, $event->parameters['primary_operator_id']);
        }
        foreach ([$quality, $supervisor, $final] as $signer) {
            $this->assertDatabaseMissing('execution_user_certifications', ['user_id' => $signer->id]);
        }
    }

    public function test_secondary_badge_reissue_invalidates_the_challenge_before_charging_attempts(): void
    {
        $quality = $this->signer('quality');
        $this->issue($quality, '70003112');
        $this->certify($this->operator);
        $unit = $this->inspectionUnit('REISSUE-90', independent: true);
        $headers = $this->enter();
        $this->record($this->startInspection($unit, $headers), $headers)->assertOk();
        $identity = ['kind' => 'ipqc', 'unit_id' => $unit->id, 'method' => 'badge', 'badge_code' => '70003112'];
        $pending = $this->challenge($identity, $headers) + ['items' => self::ITEMS];
        $this->issue($quality, '70003112');
        $this->executeSecondary(['quality_credential' => 'wrong'] + $pending, $headers)->assertConflict();
        $this->executeSecondary($pending, $headers)->assertConflict();
        $this->assertSame(0, RateLimiter::attempts('quality-signature:'.$quality->id));
        $this->assertDatabaseCount('execution_signatures', 0);
        $this->executeSecondary($this->challenge($identity, $headers) + ['items' => self::ITEMS], $headers)->assertOk();
    }

    public function test_secondary_attempts_survive_rejected_requests_with_database_cache(): void
    {
        $quality = $this->signer('quality');
        $this->certify($this->operator);
        $unit = $this->inspectionUnit('LIMIT-90', independent: true);
        $headers = $this->enter();
        $this->record($this->startInspection($unit, $headers), $headers)->assertOk();
        $terminal = StationTerminal::where('session_id', $headers['X-Station-Session'])->sole();
        config(['cache.default' => 'database']);
        $limiter = new CacheRateLimiter(Cache::store('database'));
        $limiter->for('station-badge-ingress', RateLimiter::limiter('station-badge-ingress'));
        RateLimiter::swap($limiter);

        $identity = $this->identity($unit, 'ipqc', $quality);
        $this->postJson(self::SECONDARY.'/identify', ['username' => 'unknown'] + $identity, $headers)->assertForbidden();
        $this->assertSame(1, RateLimiter::attempts('secondary-identify:'.$terminal->id));
        $pending = $this->challenge($identity, $headers) + ['items' => self::ITEMS];
        $key = 'quality-signature:'.$quality->id;
        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->executeSecondary(['quality_credential' => 'wrong'] + $pending, $headers)->assertUnprocessable()
                ->assertJsonValidationErrors('quality_credential');
            $this->assertSame($attempt, RateLimiter::attempts($key));
        }
        $this->executeSecondary(['quality_credential' => 'wrong'] + $pending, $headers)->assertStatus(429);
        $this->assertSame(2, RateLimiter::attempts('secondary-identify:'.$terminal->id));
        $this->assertDatabaseCount('execution_signatures', 0);
    }

    public function test_step_90_patrol_inspection_does_not_require_operator_certification(): void
    {
        $quality = $this->signer('quality');
        $this->certify($this->operator);
        $unit = $this->inspectionUnit('PATROL-90', independent: true);
        $this->startInspection($unit, $this->enter());

        $this->assertDatabaseMissing('execution_user_certifications', ['user_id' => $quality->id]);
        app(UnitQualityService::class)->ipqc($unit, 90, true, false, '现场复核通过', $quality, $this->station->id);
        $this->assertDatabaseHas('execution_ipqc', ['card_id' => Execution::card($unit)->id, 'step_no' => 90,
            'inspector_id' => $quality->id, 'passed' => true]);
    }

    public function test_step_90_web_ipqc_and_supervisor_receipts_replay_without_operator_certification(): void
    {
        $quality = $this->signer('quality');
        $supervisor = $this->signer('supervisor');
        $this->certify($this->operator);
        $unit = $this->inspectionUnit('WEB-90', independent: true);
        $headers = $this->enter();
        $focus = $this->startInspection($unit, $headers);
        $this->record($focus, $headers)->assertOk();
        $this->assertSame(90, $focus['step']);
        $base = "/api/mes/v1/orders/units/$unit->id/inspection";
        foreach ([
            [$quality, 'record', ['inspector_role' => 'ipqc', 'items' => self::ITEMS]],
            [$supervisor, 'sign', ['role' => 'supervisor']],
        ] as [$signer, $command, $fields]) {
            $this->guest();
            $this->assertDatabaseMissing('execution_user_certifications', ['user_id' => $signer->id]);
            $payload = $fields + $focus + ['station_id' => $this->station->id, 'operation' => (string) Str::uuid()];
            $first = $this->actingAs($signer, 'web')->postJson("$base/$command", $payload)->assertOk();
            $this->postJson("$base/$command", $payload)->assertOk()->assertExactJson($first->json());
        }
        $this->assertSame(1, DB::table(ProcessInspectionService::RESULTS)->where('inspector_role', 'ipqc')->where('recorded_by', $quality->id)->count());
        $this->assertSame(1, DB::table(ProcessInspectionService::SIGNATURES)->where('role_type', 'supervisor')->where('signer_id', $supervisor->id)->count());
    }

    public function test_idle_terminal_signing_rechecks_primary_context_role_line_and_tenant(): void
    {
        $quality = $this->signer('quality');
        $this->certify($this->operator);
        $unit = $this->inspectionUnit('EMPTY-01', independent: true);
        $headers = $this->enter();
        $this->record($this->startInspection($unit, $headers), $headers)->assertOk();
        $this->pair($this->station);
        $identity = $this->identity($unit, 'ipqc', $quality);
        $this->postJson(self::SECONDARY.'/identify', $this->identity($unit, 'ipqc', $this->signer('fqc')))->assertForbidden();
        $foreign = User::factory()->for(Tenant::factory())->create(['account_type' => 'user']);
        $foreign->givePermissionTo(Execution::QUALITY);
        $this->postJson(self::SECONDARY.'/identify', $this->identity($unit, 'ipqc', $foreign))->assertForbidden();
        $otherLine = Line::factory()->create(['tenant_id' => null, 'is_active' => true]);
        $quality->lines()->sync([$otherLine->id]);
        $this->postJson(self::SECONDARY.'/identify', $identity)->assertForbidden();
        $quality->lines()->sync([$this->station->line_id]);
        $this->postJson(self::SECONDARY.'/identify', ['unit_id' => $unit->id + 1000] + $identity)->assertNotFound();
        $this->postJson(self::SECONDARY.'/identify', ['release' => Execution::card($unit)->release_id + 1] + $identity)
            ->assertConflict();
        $stale = $this->challenge($identity, []) + ['items' => self::ITEMS];
        $peer = $this->worker('70003106');
        $entered = $this->badge($peer->username);
        $this->executeSecondary($stale, $entered)->assertConflict();
        $this->assertDatabaseCount('execution_signatures', 0);

        $this->pair($this->station);
        $this->executeSecondary($this->challenge($identity, []) + ['items' => self::ITEMS], [])
            ->assertOk()->assertJsonPath('status', 'signed')->assertJsonPath('signer_id', $quality->id);
        $this->getJson('/station-terminal/session')->assertOk()->assertJsonPath('worker', null);
        $event = $unit->history()->where('parameters->event', 'terminal_secondary_signed')->sole();
        $this->assertNull($event->parameters['primary_operator_id']);
    }

    public function test_badge_only_mutual_checker_needs_certificate_and_pin_and_reissue_invalidates_old_challenge(): void
    {
        LoginPin::setEnabled(true);
        $checker = $this->worker('70003107', ['pin' => '0426']);
        $withoutPin = $this->worker('70003108');
        $this->assertFalse($checker->canLoginWorkbench());
        $this->postJson('/api/mes/v1/auth/pin', ['username' => $checker->username, 'pin' => '0426'])->assertUnauthorized();
        $this->assertGuest('web');
        $this->certify($this->operator);
        $this->certify($withoutPin);
        $unit = $this->inspectionUnit('MUTUAL-01', mutual: true);
        $headers = $this->enter();
        $focus = $this->startInspection($unit, $headers);
        $this->record($focus, $headers)->assertOk();
        $this->sendAction($focus + ['kind' => 'inspection_sign', 'role' => 'self'], $headers)->assertOk();
        $request = $focus + ['role' => 'mutual', 'badge_code' => $checker->username];
        $missing = $this->postJson(self::MUTUAL, ['badge_code' => $withoutPin->username] + $request, $headers)
            ->assertUnprocessable()->assertJsonValidationErrors('quality_method');
        $this->assertStringContainsString('尚未设置车间签名 PIN', $missing->json('errors.quality_method.0'));
        $unqualified = $this->postJson(self::MUTUAL, $request, $headers)->assertUnprocessable();
        $this->assertStringContainsString('电工证', $unqualified->json('errors.execution.0'));
        $this->certify($checker);
        $old = $this->postJson(self::MUTUAL, $request, $headers)->assertOk()->assertJsonPath('data.methods', ['pin']);
        $badge = $checker->stationBadge()->sole();
        $this->issue($checker, '70003109');
        $this->assertSame($badge->issued_version + 1, $badge->fresh()->issued_version);
        $this->postJson(self::MUTUAL, $request, $headers)->assertUnprocessable()->assertJsonValidationErrors('badge_code');
        $request['badge_code'] = '70003109';
        $sign = $request + ['kind' => 'inspection_sign', 'quality_method' => 'pin', 'quality_credential' => '0426', 'signer_id' => $checker->id];
        $this->sendAction($sign + ['quality_challenge' => $old->json('data.challenge')], $headers)->assertConflict();
        $challenge = $this->postJson(self::MUTUAL, $request, $headers)->assertOk()->json('data.challenge');
        $sign += ['quality_challenge' => $challenge, 'operation' => (string) Str::uuid()];
        $this->sendAction(['quality_credential' => '9999'] + $sign, $headers)->assertUnprocessable();
        $this->sendAction($sign, $headers)->assertOk()->assertJsonPath('job.next.kind', 'finish');
        $this->sendAction($sign, $headers)->assertOk()->assertJsonPath('replayed', true);
        $this->assertDatabaseHas(ProcessInspectionService::SIGNATURES, [
            'role_type' => 'mutual', 'method' => 'pin', 'signer_id' => $checker->id,
            'badge_id' => $badge->id, 'badge_issued_version' => $badge->issued_version + 1,
        ]);
        $event = $unit->history()->where('parameters->event', 'inspection_signed')->where('parameters->role', 'mutual')->sole();
        $this->assertSame($badge->id, $event->parameters['badge_id']);
        $this->assertSame($badge->issued_version + 1, $event->parameters['badge_issued_version']);
    }

    public function test_step_90_requires_a_current_certified_guardian_even_when_an_assistant_is_present(): void
    {
        $peer = $this->worker('70003110');
        $this->certify($this->operator);
        $unit = $this->inspectionUnit('GUARD-90', supervised: true);
        $headers = $this->enter();
        $focus = $this->startInspection($unit, $headers);
        $this->assertSame(90, $focus['step']);
        $this->record($focus, $headers)->assertUnprocessable()->assertJsonValidationErrors('execution');
        $member = $focus + ['method' => 'badge', 'badge_code' => $peer->username, 'role' => 'guardian'];
        $denied = $this->postJson('/station-terminal/crew-checkin', $member, $headers)->assertUnprocessable();
        $this->assertStringContainsString('电工证', $denied->json('errors.execution.0'));
        $this->certify($peer);
        $this->postJson('/station-terminal/crew-checkin', ['role' => 'assistant'] + $member, $headers)->assertOk()
            ->assertJsonPath('crew_checkins.0.role', 'assistant');
        $blocked = $this->record($focus, $headers)->assertUnprocessable();
        $this->assertStringContainsString('监护人', $blocked->json('errors.execution.0'));
        $this->assertDatabaseCount(ProcessInspectionService::RESULTS, 0);
        $checkout = $focus + ['user_id' => $peer->id];
        $this->travel(1)->minutes();
        $this->postJson('/station-terminal/crew-checkout', $checkout, $headers)->assertOk();
        $this->postJson('/station-terminal/crew-checkin', $member, $headers)->assertOk()->assertJsonPath('crew_checkins.0.role', 'guardian');
        $this->record($focus, $headers)->assertOk()->assertJsonPath('job.next.kind', 'finish');
        $this->travel(1)->minutes();
        $this->postJson('/station-terminal/crew-checkout', $checkout, $headers)->assertOk()->assertJsonPath('job.next.kind', 'wait');
        $this->record($focus, $headers, '221')->assertUnprocessable();
        $this->scan($unit->serial_no, $headers)->assertOk()->assertJsonPath('status', 'not_ready')->assertJsonPath('job.finish_requested', false);
        $this->assertDatabaseHas('execution_passes', ['card_id' => Execution::card($unit)->id, 'finished_at' => null]);
        $this->postJson('/station-terminal/crew-checkin', $member, $headers)->assertOk();
        $this->scan($unit->serial_no, $headers)->assertOk()->assertJsonPath('status', 'completed');
    }

    public function test_first_scan_displays_instruction_and_early_scan_never_queues_completion(): void
    {
        $step = $this->step(1, [
            $this->action('instruction', 'read', ['text' => '核对方向']),
            $this->action('timed_operation'),
            $this->action('check_item', 'fixture', ['label' => '夹具已固定']),
            $this->action('finish_step'),
        ]);
        $unit = $this->unit('SCAN-01', $step);
        $card = Execution::card($unit);
        $headers = $this->enter();
        $start = $this->scan($unit->serial_no, $headers)->assertOk()->assertJsonPath('status', 'started')
            ->assertJsonPath('job.next.kind', 'manual')->assertJsonPath('job.next.fields.0.id', 'fixture');
        $record = app(StationActionSequence::class)->record($card, $step);
        $this->assertTrue($record['action_records']['read']['auto_displayed']);
        $this->assertSame($this->operator->id, $record['action_records']['read']['performed_by']);
        $this->assertNotEmpty($record['timed_action_at']);
        $this->travel(3)->seconds();
        $operation = (string) Str::uuid();
        $early = $this->scan($unit->serial_no, $headers, compact('operation'))->assertOk()->assertJsonPath('status', 'not_ready')
            ->assertJsonPath('job.finish_requested', false);
        $this->assertNotEmpty($early->json('blockers'));
        $this->assertDatabaseHas('station_terminal_step_state', ['card_id' => $card->id, 'finish_requested_by' => null, 'finish_session' => null]);
        $focus = $this->focus($start);
        $this->sendAction($focus + ['kind' => 'manual', 'checks' => ['unknown']], $headers)->assertUnprocessable();
        $this->sendAction($focus + ['kind' => 'manual', 'checks' => ['fixture']], $headers)->assertOk()
            ->assertJsonPath('status', 'recorded')->assertJsonPath('job.next.kind', 'finish');
        $this->scan($unit->serial_no, $headers, compact('operation'))->assertOk()->assertJsonPath('status', 'not_ready')
            ->assertJsonPath('replayed', true)->assertJsonPath('job.finish_requested', false);
        $this->assertDatabaseHas('execution_passes', ['card_id' => $card->id, 'finished_at' => null]);
        $this->scan($unit->serial_no, $headers)->assertOk()->assertJsonPath('status', 'completed');
        $this->assertDatabaseHas('execution_passes', ['card_id' => $card->id, 'finished_by' => $this->operator->id]);
    }

    public function test_sop_thumbnail_reads_are_private_session_scoped_and_do_not_lock_or_refresh_the_terminal(): void
    {
        Storage::fake('local');
        $bytes = UploadedFile::fake()->image('fixture.png', 640, 320)->get();
        $path = 'execution-sop-media/fixture.png';
        Storage::disk('local')->put($path, $bytes);
        $row = ['product_revision_id' => $this->fixture['revisions']['A']->id, 'step_id' => 'step_1', 'path' => $path,
            'mime_type' => 'image/png', 'size_bytes' => strlen($bytes), 'sha256' => hash('sha256', $bytes),
            'original_name' => 'fixture.png', 'caption' => '装配方向', 'uploaded_by' => $this->admin->id];
        $media = DB::table('execution_route_sop_media')->insertGetId($row);
        Storage::disk('local')->put('execution-sop-media/other.png', $bytes);
        $other = DB::table('execution_route_sop_media')->insertGetId(['tenant_id' => Tenant::factory()->create()->id,
            'path' => 'execution-sop-media/other.png'] + $row);
        $unit = $this->unit('SOP-01', $this->step(1, extra: ['sop_media_ids' => [$media, $other]]));
        $url = "/station-terminal/sop-media/$media?order=$unit->work_order_id&unit=$unit->id&step=1&thumb=1";
        $this->getJson($url)->assertForbidden();
        $this->pair($this->station);
        $this->getJson($url)->assertUnauthorized();
        $headers = $this->badge(self::BADGE);
        $this->getJson($url, ['X-Station-Session' => 'expired'])->assertConflict();
        $this->getJson(str_replace('thumb=1', 'thumb=2', $url), $headers)->assertUnprocessable()->assertJsonValidationErrors('thumb');
        $this->getJson(str_replace('step=1', 'step=2', $url), $headers)->assertNotFound();
        $this->getJson(str_replace("/$media?", "/$other?", $url), $headers)->assertNotFound();
        $terminal = StationTerminal::where('session_id', $headers['X-Station-Session'])->sole();
        $this->travel(1)->minutes();
        $depth = DB::transactionLevel();
        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            if (str_contains($query->sql, 'station_terminals')) {
                $queries[] = [$query->sql, $query->connection->transactionLevel()];
            }
        });
        $response = $this->get($url, $headers)->assertOk()->assertHeader('Content-Type', 'image/png')
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->assertNotEmpty($queries);
        foreach ($queries as [$sql, $level]) {
            $this->assertSame($depth, $level);
            $this->assertDoesNotMatchRegularExpression('/for update|for share|^update /i', $sql);
        }
        $this->assertSame([320, 160], array_slice(getimagesizefromstring($response->streamedContent()), 0, 2));
        $this->assertSame($terminal->last_activity_at, $terminal->fresh()->last_activity_at);
        $this->travelTo(now()->setTimestamp($terminal->expires_at + 1));
        $this->getJson($url, $headers)->assertUnauthorized();
    }

    public function test_shift_segments_reference_the_pass_and_settings_expose_effective_grants_and_active_signers(): void
    {
        $this->getJson(self::SETTINGS.'/workers')->assertUnauthorized();
        $this->getJson(self::SETTINGS.'/users')->assertUnauthorized();
        $peer = $this->worker('70003111', ['pin' => '0345', 'can_material_sign' => true]);
        $peer->assignRole(Role::findOrCreate('ShiftInspector', 'web')->givePermissionTo(Execution::QUALITY));
        $unit = $this->unit('REPORT-01', $this->step(1));
        $headers = $this->enter();
        $this->scan($unit->serial_no, $headers)->assertOk()->assertJsonPath('status', 'started');
        $this->travel(2)->minutes();
        $this->scan($unit->serial_no, $headers)->assertOk()->assertJsonPath('status', 'completed');
        $pass = DB::table('execution_passes')->where('card_id', Execution::card($unit)->id)->sole();
        $report = '/api/mes/v1/reports/shift-time';
        $this->actingAs($this->admin, 'web')->getJson($report)->assertUnprocessable()->assertJsonValidationErrors('line_id');
        $filter = ['line_id' => $this->station->line_id, 'business_date' => today()->toDateString()];
        $shifts = $this->getJson($report.'?'.http_build_query($filter))->assertOk()->json('data.shifts');
        $segments = collect($shifts)->pluck('segments')->collapse()->where('serial_no', $unit->serial_no);
        $this->assertCount(2, $segments);
        foreach ($segments as $segment) {
            $this->assertSame($pass->id, $segment['pass_id']);
        }
        $roster = self::SETTINGS.'/workers?q='.$peer->username;
        $this->getJson($roster)->assertOk()->assertJsonPath('data.items.0.has_pin', true)
            ->assertJsonMissingPath('data.items.0.pin')->assertJsonPath('data.lines.0.id', $this->station->line_id)
            ->assertJsonPath('data.lines.0.material_signer_count', 2);
        $permissions = $this->getJson(self::SETTINGS.'/users?q='.$peer->username)->assertOk()->assertJsonPath('data.0.id', $peer->id)
            ->json('data.0.effective_permissions');
        $this->assertContains(Execution::OPERATE, $permissions);
        $this->assertContains(Execution::MATERIAL_SIGN, $permissions);
        $this->assertContains(Execution::QUALITY, $permissions);
        $this->assertNotContains(Execution::SUPERVISE, $permissions);
        app(StationBadgeAccess::class)->revoke($this->admin, $peer->id);
        $this->getJson($roster)->assertOk()->assertJsonPath('data.lines.0.material_signer_count', 1);
        $this->guest();
        $this->actingAs($this->operator, 'web')->getJson($roster)->assertForbidden();
    }

    private function identity(SerialUnit $unit, string $kind, User $signer): array
    {
        return ['unit_id' => $unit->id, 'kind' => $kind, 'method' => 'username', 'username' => $signer->username];
    }

    private function signer(string $role): User
    {
        $signer = $this->fixture['users'][$role];
        $signer->removeRole('Operator');
        $this->assertFalse(Execution::can($signer, Execution::OPERATE));

        return $signer;
    }

    private function challenge(array $identity, array $headers): array
    {
        $challenge = $this->postJson(self::SECONDARY.'/identify', $identity, $headers)->assertOk()->json('challenge');
        $this->assertNotEmpty($challenge);

        return ['unit_id' => $identity['unit_id'], 'challenge' => $challenge, 'operation' => (string) Str::uuid(),
            'quality_method' => 'password', 'quality_credential' => ProcessInspectionFixture::PASSWORD];
    }

    private function executeSecondary(array $payload, array $headers): TestResponse
    {
        return $this->postJson(self::SECONDARY.'/execute', $payload, $headers);
    }

    private function activeSegment(): int
    {
        return DB::table('execution_time_segments')->where('user_id', $this->operator->id)->whereNull('ended_at')->sole()->id;
    }

    private function assertStillWorking(int $segment, array $headers, SerialUnit $unit): void
    {
        $this->assertSame($segment, $this->activeSegment());
        $this->assertDatabaseHas('station_terminals', ['session_id' => $headers['X-Station-Session'], 'active_user_id' => $this->operator->id]);
        $this->getJson('/station-terminal/work', $headers)->assertOk()->assertJsonPath('job.mine', true)
            ->assertJsonPath('job.unit', $unit->id);
    }

    private function certify(User $user): void
    {
        DB::table('execution_user_certifications')->insert([
            'tenant_key' => $user->tenant_id ?? 0, 'user_id' => $user->id, 'cert_code' => 'ELEC',
            'cert_name' => '电工证', 'valid_until' => today()->addMonth()->toDateString(),
        ]);
    }

    private function inspectionUnit(string $serial, bool $independent = false, bool $mutual = false, bool $supervised = false): SerialUnit
    {
        $sheet = InspectionDefinition::freeze([
            'title' => '电压检查', 'sign_policy' => $mutual ? 'both' : ($independent ? 'self' : 'none'),
            'mutual_reauth' => $mutual, 'supervisor_sign' => $independent,
            'items' => [['id' => 'voltage', 'label' => '电压', 'type' => 'numeric', 'min' => '210', 'max' => '230',
                'required' => true, 'ipqc_verify' => $independent]],
        ]);

        return $this->unit($serial, $this->step(90, [
            $this->action('timed_operation'), $this->action('inspection_sheet', 'electrical', $sheet), $this->action('finish_step'),
        ], ['class' => 'special', 'critical' => true, 'required_certifications' => ['电工证'], 'min_operators' => $supervised ? 2 : 1]));
    }

    private function startInspection(SerialUnit $unit, array $headers): array
    {
        $start = $this->scan($unit->serial_no, $headers)->assertOk()->assertJsonPath('status', 'started')
            ->assertJsonPath('job.next.kind', 'inspection_sheet');

        return $this->focus($start) + ['action_id' => 'electrical'];
    }

    private function record(array $focus, array $headers, string $value = '220'): TestResponse
    {
        return $this->sendAction($focus + ['kind' => 'inspection_record', 'items' => [['item_id' => 'voltage', 'value' => $value]]], $headers);
    }

    private function startPacking(SerialUnit $unit, array $headers, array $extra = []): array
    {
        $response = $this->scan($unit->serial_no, $headers, $extra)->assertOk()->assertJsonPath('status', 'started')
            ->assertJsonPath('job.unit', $unit->id)->assertJsonPath('job.active', true)->assertJsonPath('job.mine', true);

        return $this->focus($response);
    }

    private function finishedBin(): string
    {
        return ReceivingLocation::create([
            'warehouse_id' => Warehouse::where('code', 'CDU-FG')->sole()->id,
            'code' => 'FG-WAVE-01', 'name' => '成品库位', 'is_active' => true,
        ])->code;
    }

    private function openCarton(array $focus, array $headers): int
    {
        return $this->postJson(self::PACK.'/cartons', ['focus' => $focus, 'code' => 'CTN-01'], $headers)
            ->assertCreated()->json('data.container.id');
    }

    private function pack(SerialUnit $unit, int $carton, array $focus, array $headers): void
    {
        $this->postJson(self::PACK.'/scan-unit', ['focus' => $focus, 'serial' => $unit->serial_no, 'carton_id' => $carton], $headers)
            ->assertOk()->assertJsonPath('data.package.carton_id', $carton);
    }

    private function focus(TestResponse $response): array
    {
        return Arr::only($response->json('job'), ['unit', 'step', 'cycle', 'release']);
    }

    private function worker(string $code, array $extra = []): User
    {
        $this->actingAs($this->admin, 'web')->postJson(self::SETTINGS.'/workers', [
            'employee_code' => $code, 'name' => '工人'.$code, 'line_ids' => [$this->station->line_id], ...$extra,
        ])->assertCreated();
        $this->guest();

        return User::where('username', $code)->sole();
    }

    private function issue(User $user, string $code): void
    {
        app(StationBadgeAccess::class)->assign($this->admin, $user->id, $code);
    }

    private function guest(): void
    {
        $this->app['session']->flush();
        $this->app['auth']->forgetGuards();
    }

    private function pair(Workstation $station): string
    {
        $this->guest();
        $token = bin2hex(random_bytes(32));
        StationTerminal::create(['workstation_id' => $station->id, 'tenant_id' => $station->tenant_id,
            'token_hash' => hash('sha256', $token), 'bound_at' => now()]);
        $this->withCredentials()->withCookie(StationBadgeAccess::COOKIE, $token);

        return $token;
    }

    private function enter(?Workstation $station = null, string $badge = self::BADGE): array
    {
        $this->pair($station ?? $this->station);

        return $this->badge($badge);
    }

    private function badge(string $code, int $revision = 0): array
    {
        $session = $this->postJson('/station-terminal/badge', ['code' => $code, 'revision' => $revision, 'intent' => 'auto'])
            ->assertOk()->assertJsonPath('status', 'entered')->json('worker.session_id');

        return ['X-Station-Session' => $session];
    }

    private function scan(string $code, array $headers, array $extra = []): TestResponse
    {
        return $this->postJson('/station-terminal/scan', $extra + ['code' => $code, 'operation' => (string) Str::uuid()], $headers);
    }

    private function sendAction(array $payload, array $headers): TestResponse
    {
        return $this->postJson('/station-terminal/action', $payload + ['operation' => (string) Str::uuid()], $headers);
    }

    private function action(string $kind, ?string $id = null, array $parameters = []): array
    {
        return ['kind' => $kind, 'id' => $id ?? $kind, 'name' => $id ?? $kind, 'parameters' => $parameters];
    }

    private function step(int $number, array $actions = [], array $extra = []): array
    {
        return ['id' => 'step_'.$number, 'number' => $number, 'name' => '作业'.$number,
            'station' => $this->station->id, 'stations' => [$this->station->id],
            'critical' => false, 'timed' => true, 'test' => false, 'sop' => false,
            'checks' => [], 'ipqc_every' => 0, 'actions' => $actions, ...$extra];
    }

    private function order(array $steps, int $quantity, bool $accepted = false): WorkOrder
    {
        $revision = $this->fixture['revisions']['A'];
        $order = WorkOrder::factory()->inProgress()->create([
            'line_id' => $this->station->line_id, 'product_type_id' => $revision->product_type_id,
            'product_revision_id' => $revision->id, 'planned_qty' => $quantity, 'planned_start_at' => null,
            'process_snapshot' => ['steps' => array_map(fn ($step) => [
                'step_number' => $step['number'], 'name' => $step['name'], 'workstation_id' => $step['station'],
            ], $steps)],
        ]);
        $plan = ['version' => 1, 'steps' => $steps, 'bom' => [], 'fqc' => ['外观']];
        $release = DB::table('execution_releases')->insertGetId([
            'work_order_id' => $order->id, 'product_revision_id' => $revision->id,
            'version' => 1, 'created_at' => now(), 'plan' => Execution::json($plan),
        ]);
        $order->forceFill(['execution_release_id' => $release,
            'status' => $accepted ? WorkOrder::STATUS_ACCEPTED : WorkOrder::STATUS_IN_PROGRESS])->saveQuietly();

        return $order;
    }

    private function splitPackingRoute(): array
    {
        $packing = $this->fixture['stations'][1];
        $alternate = Workstation::factory()->create(['line_id' => $this->station->line_id]);
        $step = $this->step(2, [$this->action('pack_to_stock')], [
            'station' => $packing->id, 'stations' => [$packing->id, $alternate->id],
            'timed' => false, 'traveler' => ['pack_to_stock' => true],
        ]);
        [$unit] = $this->units(['PACK-SPLIT'], $this->step(1), following: [$step]);

        return [$unit, $packing, $alternate];
    }

    private function finishInspectionStep(SerialUnit $unit): array
    {
        $headers = $this->enter();
        $this->scan($unit->serial_no, $headers)->assertOk()->assertJsonPath('status', 'started');
        $this->travel(3)->seconds();
        $this->scan($unit->serial_no, $headers)->assertOk()->assertJsonPath('status', 'completed');

        return $headers;
    }

    private function packUnits(string ...$serials): array
    {
        $step = $this->step(1, [$this->action('pack_to_stock')], ['timed' => false, 'traveler' => ['pack_to_stock' => true]]);

        return $this->units($serials, $step, released: true);
    }

    private function unit(string $serial, array $step): SerialUnit
    {
        return $this->units([$serial], $step)[0];
    }

    private function units(array $serials, array $step, bool $released = false, array $following = []): array
    {
        $steps = [$step, ...$following];
        $order = $this->order($steps, count($serials));
        $batch = Batch::factory()->inProgress()->create(['work_order_id' => $order->id, 'target_qty' => count($serials)]);
        foreach ($steps as $operation) {
            BatchStep::factory()->create(['batch_id' => $batch->id, 'step_number' => $operation['number'], 'workstation_id' => $operation['station']]);
        }
        $units = [];
        foreach ($serials as $index => $serial) {
            $unit = SerialUnit::create(['work_order_id' => $order->id, 'batch_id' => $batch->id, 'psn' => $serial,
                'serial_no' => $serial, 'status' => SerialUnit::STATUS_IN_PRODUCTION]);
            DB::table('execution_cards')->insert([
                'work_order_id' => $order->id, 'release_id' => $order->execution_release_id, 'batch_id' => $batch->id,
                'serial_unit_id' => $unit->id, 'ordinal' => $index + 1, 'created_at' => now(),
                'fqc_at' => $released ? now() : null, 'fqc_by' => $released ? $this->fixture['users']['fqc']->id : null,
            ]);
            $units[] = $unit;
        }

        return $units;
    }
}
