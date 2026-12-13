<?php

namespace Tests\Feature\Production;

use App\Models\Batch;
use App\Models\BatchStep;
use App\Models\ExecutionBadPartCase;
use App\Models\Line;
use App\Models\Material;
use App\Models\MaterialLot;
use App\Models\ReceivingLocation;
use App\Models\SerialUnit;
use App\Models\Shift;
use App\Models\StationTerminal;
use App\Models\StockDocument;
use App\Models\Tenant;
use App\Models\UnitCarton;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\Workstation;
use App\Services\Execution\Execution;
use App\Services\Execution\InspectionDefinition;
use App\Services\Execution\InspectionPhotoUpload;
use App\Services\Execution\MobilePhotoTokenService;
use App\Services\Execution\PreassemblyInventory;
use App\Services\Execution\ProcessInspectionService;
use App\Services\Execution\ProductionTimeService;
use App\Services\Execution\ShiftSupport;
use App\Services\Execution\StationActionSequence;
use App\Services\Execution\StationAssignments;
use App\Services\Execution\StationBadgeAccess;
use App\Services\Execution\StationTerminalWork;
use App\Services\Execution\StepCrew;
use App\Services\Execution\SubstituteApprovals;
use App\Services\Execution\Testing\TestReportService;
use App\Services\Execution\UnitLabelService;
use App\Services\Execution\UnitProductionService;
use App\Services\Execution\UnitQualityService;
use App\Services\Execution\UnitQualitySignature;
use App\Services\Execution\WorkOrderPreparation;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Cache\RateLimiter as CacheRateLimiter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\ProcessInspectionFixture;
use Tests\Support\SerialExecutionFixture;
use Tests\TestCase;

class TerminalInspectionRecoveryTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/mes/v1';

    private const ITEMS = [['item_id' => 'voltage', 'value' => '220'], ['item_id' => 'visual', 'value' => true]];

    private array $fixture;

    private User $operator;

    private User $quality;

    private User $admin;

    private Workstation $station;

    private UnitProductionService $production;

    private UnitQualityService $service;

    private ProcessInspectionService $inspection;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(now()->setDate(2026, 12, 10)->setTime(10, 0));
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->fixture = SerialExecutionFixture::install(ProcessInspectionFixture::PASSWORD);
        $this->operator = $this->fixture['users']['operator'];
        $this->quality = $this->fixture['users']['quality'];
        $this->station = $this->fixture['stations'][0];
        $this->station->update(['execution_capacity' => 6]);
        $this->admin = User::factory()->admin()->create(['account_type' => 'user']);
        $this->production = app(UnitProductionService::class);
        $this->service = app(UnitQualityService::class);
        $this->inspection = app(ProcessInspectionService::class);
    }

    private function step(int $number = 1, array $extra = []): array
    {
        return [
            'id' => 'op_'.$number, 'number' => $number, 'name' => '装配'.$number,
            'station' => $this->station->id, 'stations' => [$this->station->id], 'critical' => false,
            'timed' => true, 'test' => false, 'sop' => false, 'checks' => [], 'ipqc_every' => 0, 'actions' => [], ...$extra,
        ];
    }

    private function action(string $kind, array $parameters = []): array
    {
        return ['id' => $kind, 'kind' => $kind, 'name' => $kind, 'parameters' => $parameters];
    }

    private function sheet(string $sign = 'none', bool $ipqc = false, bool $supervisor = false): array
    {
        $sheet = InspectionDefinition::freeze([
            'title' => '装配检验', 'sign_policy' => $sign, 'supervisor_sign' => $supervisor, 'mutual_reauth' => $sign === 'both',
            'items' => [
                ['id' => 'voltage', 'label' => '电压', 'type' => 'numeric', 'min' => '210', 'max' => '230',
                    'required' => true, 'ipqc_verify' => $ipqc, 'photo_policy' => 'optional'],
                ['id' => 'visual', 'label' => '外观', 'type' => 'boolean', 'required' => true],
            ],
        ]);

        return $this->step(extra: ['actions' => [
            $this->action('timed_operation'), $this->action('inspection_sheet', $sheet), $this->action('finish_step'),
        ]]);
    }

    private function unit(array $steps = [], array $extra = []): SerialUnit
    {
        $steps = $steps ?: [$this->step()];
        $revision = $this->fixture['revisions']['A'];
        $order = WorkOrder::factory()->inProgress()->create([
            'line_id' => $this->station->line_id, 'product_type_id' => $revision->product_type_id,
            'product_revision_id' => $revision->id, 'planned_qty' => 1, 'planned_start_at' => null,
        ]);
        $plan = ['version' => 1, 'steps' => $steps, 'bom' => [], 'fqc' => ['外观'], ...$extra];
        $release = DB::table('execution_releases')->insertGetId([
            'work_order_id' => $order->id, 'product_revision_id' => $revision->id, 'version' => 1,
            'plan' => Execution::json($plan), 'created_at' => now(),
        ]);
        $order->forceFill(['execution_release_id' => $release])->saveQuietly();
        $batch = Batch::factory()->inProgress()->create(['work_order_id' => $order->id, 'target_qty' => 1]);
        foreach ($steps as $step) {
            BatchStep::factory()->create(['batch_id' => $batch->id, 'step_number' => $step['number'], 'workstation_id' => $step['station']]);
        }
        $serial = 'RECOVERY-'.$order->id;
        $unit = SerialUnit::create(['work_order_id' => $order->id, 'batch_id' => $batch->id, 'psn' => $serial,
            'serial_no' => $serial, 'status' => SerialUnit::STATUS_IN_PRODUCTION]);
        DB::table('execution_cards')->insert(['work_order_id' => $order->id, 'release_id' => $release, 'batch_id' => $batch->id,
            'serial_unit_id' => $unit->id, 'ordinal' => 1, 'created_at' => now()]);

        return $unit;
    }

    private function start(SerialUnit $unit, int $step = 1): void
    {
        $this->production->start($unit, $step, $this->station->id, $this->operator, 'scan');
    }

    private function finish(SerialUnit $unit, int $step = 1): void
    {
        $this->production->finish($unit, $step, $this->station->id, [], $this->operator);
    }

    private function personal(User $user): self
    {
        $this->app['session']->flush();
        $this->app['auth']->forgetGuards();

        return $this->actingAs($user, 'web');
    }

    private function bindStation(): void
    {
        $token = bin2hex(random_bytes(32));
        StationTerminal::create(['workstation_id' => $this->station->id, 'tenant_id' => $this->station->tenant_id,
            'token_hash' => hash('sha256', $token), 'bound_at' => now()]);
        $this->withCredentials()->withCookie(StationBadgeAccess::COOKIE, $token);
    }

    private function badge(User $user, string $code, int $revision = 0): array
    {
        $user->givePermissionTo(Execution::OPERATE);
        app(StationBadgeAccess::class)->assign($this->admin, $user->id, $code);
        $session = $this->postJson('/station-terminal/badge', ['code' => $code, 'revision' => $revision, 'intent' => 'auto'])
            ->assertOk()->assertJsonPath('worker.user_id', $user->id)->json('worker.session_id');

        return ['X-Station-Session' => $session];
    }

    private function scan(string $code, array $headers, array $focus = []): TestResponse
    {
        return $this->postJson('/station-terminal/scan', [...$focus, 'code' => $code, 'operation' => (string) Str::uuid()], $headers);
    }

    private function send(array $payload, array $headers): TestResponse
    {
        return $this->postJson('/station-terminal/action', $payload + ['operation' => (string) Str::uuid()], $headers);
    }

    private function focus(SerialUnit $unit): array
    {
        return ['unit' => $unit->id, 'cycle' => 1, 'step' => 1, 'release' => Execution::card($unit)->release_id];
    }

    private function traveler(SerialUnit $unit): TestResponse
    {
        return $this->personal($this->admin)->getJson(self::API."/orders/{$unit->work_order_id}/traveler?unit_id={$unit->id}")->assertOk();
    }

    public function test_replacement_can_adopt_unchanged_values_then_a_badged_non_recorder_can_sign_mutual(): void
    {
        $unit = $this->unit([$this->sheet('both')]);
        $this->bindStation();
        $first = $this->badge($this->operator, '70005101');
        $this->scan($unit->serial_no, $first)->assertOk()->assertJsonPath('status', 'started');
        $focus = $this->focus($unit) + ['action_id' => 'inspection_sheet'];
        $record = $focus + ['kind' => 'inspection_record', 'items' => self::ITEMS];
        $this->send($record, $first)->assertOk();
        $relief = $this->fixture['users']['engineer'];
        $second = $this->badge($relief, '70005102', 1);
        $this->scan($unit->serial_no, $second)->assertOk()->assertJsonPath('status', 'started')
            ->assertJsonPath('job.mine', true)->assertJsonPath('job.next.mutual_available', false);
        $this->send($record, $second)->assertOk();
        $this->assertSame(2, DB::table(ProcessInspectionService::RESULTS)->where('recorded_by', $relief->id)->count());
        $this->send($focus + ['kind' => 'inspection_sign', 'role' => 'self'], $second)->assertOk();
        $challenge = '/station-terminal/inline/inspection/sign/challenge';
        $this->postJson($challenge, $focus + ['role' => 'mutual', 'badge_code' => '70005102'], $second)->assertForbidden();
        $checker = $this->fixture['users']['tester'];
        $third = $this->badge($checker, '70005103', 3);
        $this->scan($unit->serial_no, $third)->assertOk()->assertJsonPath('status', 'signer')
            ->assertJsonPath('job.next.can_mutual', true);
        $mutual = $focus + ['role' => 'mutual', 'badge_code' => '70005103'];
        $token = $this->postJson($challenge, $mutual, $third)->assertOk()->json('data.challenge');
        $this->send($mutual + ['kind' => 'inspection_sign', 'quality_method' => 'password', 'quality_challenge' => $token,
            'quality_credential' => ProcessInspectionFixture::PASSWORD], $third)->assertOk();
        $this->assertDatabaseHas(ProcessInspectionService::SIGNATURES, ['signer_id' => $checker->id, 'role_type' => 'mutual']);
    }

    public function test_handover_with_edited_note_transfers_the_unchanged_measurement_and_requires_fresh_ipqc(): void
    {
        $unit = $this->unit([$this->sheet('self', ipqc: true)]);
        $this->bindStation();
        $first = $this->badge($this->operator, '70005110');
        $this->scan($unit->serial_no, $first)->assertOk()->assertJsonPath('status', 'started');
        $focus = $this->focus($unit) + ['action_id' => 'inspection_sheet'];
        $record = $focus + ['kind' => 'inspection_record'];
        $this->send($record + ['items' => [self::ITEMS[0] + ['note' => '初测'], self::ITEMS[1]]], $first)->assertOk();
        $verify = fn () => $this->inspection->recordItems($unit, 1, 1, 'inspection_sheet', [self::ITEMS[0]],
            $this->station->id, $this->quality, inspectorRole: 'ipqc');
        $verify();
        $voltage = ['serial_unit_id' => $unit->id, 'item_id' => 'voltage'];
        $ipqc = $voltage + ['inspector_role' => 'ipqc', 'recorded_by' => $this->quality->id, 'invalidated_at' => null];
        $this->assertDatabaseHas(ProcessInspectionService::RESULTS, $ipqc);

        $relief = $this->fixture['users']['engineer'];
        $second = $this->badge($relief, '70005111', 1);
        $this->scan($unit->serial_no, $second)->assertOk()->assertJsonPath('job.mine', true);
        $this->send($record + ['items' => [self::ITEMS[0] + ['note' => '接班复测一致']]], $second)->assertOk();
        $this->assertDatabaseHas(ProcessInspectionService::RESULTS, $voltage + [
            'inspector_role' => 'self', 'recorded_by' => $relief->id, 'note' => '接班复测一致', 'invalidated_at' => null,
        ]);
        $this->assertDatabaseHas(ProcessInspectionService::RESULTS, ['item_id' => 'visual', 'recorded_by' => $this->operator->id]);
        $this->assertNotNull(DB::table(ProcessInspectionService::RESULTS)->where($voltage)->where('inspector_role', 'ipqc')->sole()->invalidated_at);
        $sign = $focus + ['kind' => 'inspection_sign', 'role' => 'self'];
        $this->send($sign, $second)->assertUnprocessable();
        $verify();
        $this->assertDatabaseHas(ProcessInspectionService::RESULTS, $ipqc);
        $this->send($sign, $second)->assertOk();
        $this->assertDatabaseHas(ProcessInspectionService::SIGNATURES, ['signer_id' => $relief->id, 'role_type' => 'self', 'invalidated_at' => null]);
    }

    public function test_supervisor_cannot_intercept_incomplete_work_and_ipqc_can_hold_its_own_ng(): void
    {
        $unit = $this->unit([$this->sheet('self', ipqc: true, supervisor: true)]);
        $this->bindStation();
        $headers = $this->badge($this->operator, '70005104');
        $this->scan($unit->serial_no, $headers)->assertOk();
        $supervisor = $this->fixture['users']['supervisor'];
        $supervisor->givePermissionTo(Execution::OPERATE);
        $job = app(StationTerminalWork::class)->forUnit($unit, $this->station, $supervisor);
        $this->assertFalse($job['next']['independent_available']);
        $focus = $this->focus($unit) + ['action_id' => 'inspection_sheet'];
        $this->send($focus + ['kind' => 'inspection_record', 'items' => self::ITEMS], $headers)->assertOk();
        $checker = $this->badge($this->quality, '70005105', 1);
        $this->scan($unit->serial_no, $checker)->assertOk()->assertJsonPath('status', 'signer')->assertJsonPath('job.next.can_ipqc', true);
        $this->send($focus + ['kind' => 'inspection_record', 'inspector_role' => 'ipqc',
            'items' => [['item_id' => 'voltage', 'value' => '250']]], $checker)->assertOk();
        $this->postJson('/station-terminal/inline/inspection/ng-hold', $this->focus($unit), $checker)->assertSuccessful();
        $this->assertDatabaseHas('execution_holds', ['card_id' => Execution::card($unit)->id,
            'kind' => 'process_inspection', 'raised_by' => $this->quality->id, 'cleared_at' => null]);
    }

    public function test_same_shift_handoff_requires_scan_and_traveler_reports_resume_state(): void
    {
        $unit = $this->unit();
        $this->start($unit);
        $run = DB::table('execution_time_runs')->sole();
        app(ProductionTimeService::class)->stop($unit, $run->id, $this->operator, 'handoff', '接手复核');
        $this->traveler($unit)->assertJsonPath('data.steps.0.needs_resume', true)->assertJsonPath('data.steps.0.time_run_state', 'handoff');
        $relief = $this->fixture['users']['tester'];
        $relief->givePermissionTo(Execution::OPERATE);
        $this->assertThrows(fn () => $this->production->start($unit, 1, $this->station->id, $relief), ValidationException::class);
        $this->production->start($unit, 1, $this->station->id, $relief, 'scan');
        $this->assertDatabaseHas('execution_time_runs', ['id' => $run->id, 'state' => 'active', 'coordinator_id' => $relief->id]);
        $this->traveler($unit)->assertJsonPath('data.steps.0.needs_resume', false)->assertJsonPath('data.steps.0.time_run_state', 'active');
    }

    public function test_unstarted_pass_retains_qualified_crew_and_return_releases_only_this_steps_reservation(): void
    {
        $step = $this->step(extra: ['min_operators' => 2]);
        $unit = $this->unit([$step]);
        $card = Execution::card($unit);
        app(StationAssignments::class)->claim($unit, $card, $step, $this->station->id, $this->operator);
        app(StationActionSequence::class)->write($card, $step, []);
        $helper = $this->fixture['users']['tester'];
        $helper->givePermissionTo(Execution::OPERATE);
        $crew = app(StepCrew::class);
        $crew->change($unit, ['step' => 1, 'method' => 'password', 'user_id' => $helper->id,
            'credential' => ProcessInspectionFixture::PASSWORD], $this->station->id, $this->operator, true);
        $this->assertSame(2, $crew->countOperators($unit, $card, $step, $this->operator, false));
        Execution::reserveFinalSerial($unit, 'TEMP-SN-1', 1);
        Execution::reserveFinalSerial($unit, 'TEMP-SN-2', 2);
        $this->production->returnStation($unit, 1, $this->station->id, $this->operator, '退回待领');
        $this->assertDatabaseMissing('execution_identifiers', ['identifier' => 'TEMP-SN-1']);
        $this->assertDatabaseHas('execution_identifiers', ['identifier' => 'TEMP-SN-2']);
    }

    public function test_fqc_reject_requires_a_finished_unit_and_reopens_the_route_until_retest(): void
    {
        $unit = $this->unit([$this->step(), $this->step(2)]);
        $this->start($unit);
        $this->finish($unit);
        $reject = self::API.'/quality/fqc/reject';
        $queue = self::API.'/quality/fqc-queue';
        $fqc = $this->fixture['users']['fqc'];
        $payload = ['unit_id' => $unit->id, 'target_step' => 1, 'retest_step' => 2, 'reason' => '外观不合格'];
        $this->personal($fqc)->postJson($reject, $payload)->assertUnprocessable();
        $this->assertThrows(fn () => $this->service->openRework($unit, 1, 1, '返工', $this->quality), ValidationException::class);
        $this->start($unit, 2);
        $this->finish($unit, 2);
        $this->personal($this->operator)->postJson($reject, $payload)->assertForbidden();
        $foreign = User::factory()->for(Tenant::factory())->create(['account_type' => 'user']);
        $foreign->givePermissionTo(Execution::FINAL);
        $this->personal($foreign)->postJson($reject, $payload)->assertNotFound();
        $this->personal($fqc)->getJson($queue)->assertOk()->assertJsonPath('data.0.unit_id', $unit->id);
        $this->postJson($reject, [...$payload, 'target_step' => 2, 'retest_step' => 1])->assertUnprocessable();
        $this->assertDatabaseHas('work_orders', ['id' => $unit->work_order_id, 'status' => WorkOrder::STATUS_DONE, 'produced_qty' => 1]);
        $payload['operation'] = (string) Str::uuid();
        $id = $this->postJson($reject, $payload)->assertCreated()->assertJsonPath('data.test_step', 2)->json('data.id');
        $this->assertDatabaseHas('work_orders', ['id' => $unit->work_order_id, 'status' => WorkOrder::STATUS_IN_PROGRESS, 'produced_qty' => 0]);
        $this->postJson($reject, $payload)->assertCreated()->assertJsonPath('data.id', $id);
        $this->postJson($reject, [...$payload, 'reason' => '内容变更'])->assertConflict();
        $this->assertSame(2, DB::table('execution_passes')->whereNotNull('invalidated_at')->count());
        $this->getJson($queue)->assertOk()->assertJsonCount(0, 'data');
        $card = Execution::card($unit);
        $this->assertDatabaseHas('execution_holds', ['card_id' => $card->id, 'kind' => 'fqc', 'step_no' => 2, 'cleared_at' => null]);
        $this->service->repair($unit->fresh(), 'claim', '', $this->operator, $this->station->id, $unit->serial_no);
        $this->assertNotNull(app(StationTerminalWork::class)->forUnit($unit->fresh(), $this->station, $this->operator));
        $this->service->repair($unit->fresh(), 'repair', '调整外壳', $this->operator, $this->station->id);
        $this->traveler($unit)->assertJsonPath('data.steps.0.reinspection', true)->assertJsonPath('data.steps.1.reinspection', true);
        foreach ([1, 2] as $step) {
            $this->start($unit->fresh(), $step);
            $this->finish($unit->fresh(), $step);
        }
        $this->assertDatabaseHas('execution_reworks', ['id' => $id, 'status' => 'closed']);
        $this->assertDatabaseHas('work_orders', ['id' => $unit->work_order_id, 'status' => WorkOrder::STATUS_DONE, 'produced_qty' => 1]);
        $this->assertFalse(Execution::holds($card)->exists());
        $this->assertNull(Execution::card($unit)->fqc_at);
        $this->personal($fqc)->getJson($queue)->assertOk()->assertJsonPath('data.0.unit_id', $unit->id);
    }

    public function test_ipqc_is_permission_checked_and_replay_does_not_duplicate_the_hold(): void
    {
        $unit = $this->unit();
        $this->start($unit);
        $url = self::API.'/quality/ipqc';
        $payload = ['unit_id' => $unit->id, 'step' => 1, 'station_id' => $this->station->id, 'passed' => false,
            'notes' => '巡检不合格', 'batch_scope' => false, 'operation' => (string) Str::uuid()];
        $this->personal($this->operator)->postJson($url, $payload)->assertForbidden();
        $this->personal($this->quality)->postJson($url, [...$payload, 'notes' => ''])->assertUnprocessable();
        $id = $this->postJson($url, $payload)->assertCreated()->assertJsonPath('data.inspector_id', $this->quality->id)->json('data.id');
        $this->postJson($url, $payload)->assertCreated()->assertJsonPath('data.id', $id);
        $this->postJson($url, [...$payload, 'passed' => true])->assertConflict();
        $this->assertDatabaseCount('execution_ipqc', 1);
        $this->assertDatabaseCount('execution_holds', 1);
        $this->assertSame(SerialUnit::STATUS_BLOCKED, $unit->fresh()->status);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_cross_line_bad_part_registration_replays_only_during_shift_support(bool $inline): void
    {
        $step = $this->step();
        $unit = $this->unit([$step]);
        $home = Line::factory()->create(['tenant_id' => $this->operator->tenant_id]);
        $this->operator->lines()->sync([$home->id]);
        Shift::create(['line_id' => $this->station->line_id, 'name' => '支援班', 'code' => 'PART-SUP',
            'start_time' => '08:00', 'end_time' => '10:10', 'is_active' => true]);
        app(ShiftSupport::class)->grant($this->admin, $this->station->line_id, $this->operator->id, '跨线支援');
        app(StationAssignments::class)->claim($unit, Execution::card($unit), $step, $this->station->id, $this->operator, shiftSupport: true);
        $payload = ['unit_id' => $unit->id, 'step' => 1, 'defect_reason' => '支援发现外壳损坏'];
        if ($inline) {
            $this->bindStation();
            $url = '/station-terminal/inline/bad-part';
            $headers = $this->badge($this->operator, '70005112') + ['Idempotency-Key' => (string) Str::uuid()];
        } else {
            $this->personal($this->operator);
            $url = self::API.'/quality/bad-parts';
            $headers = [];
            $payload['operation'] = (string) Str::uuid();
        }
        $this->postJson($url, [...$payload, 'defect_reason' => ''], $headers)->assertUnprocessable();
        $id = $this->postJson($url, $payload, $headers)->assertCreated()->assertJsonPath('data.reported_by', $this->operator->id)->json('data.id');
        $this->postJson($url, $payload, $headers)->assertCreated()->assertJsonPath('data.id', $id);
        $this->postJson($url, [...$payload, 'defect_reason' => '其他缺陷'], $headers)->assertConflict();
        $this->travel(10)->minutes();
        $this->postJson($url, $payload, $headers)->assertStatus($inline ? 401 : 403);
        $this->assertDatabaseCount('execution_bad_part_cases', 1);
    }

    public function test_me_reports_presence_of_a_badge_without_its_fingerprint(): void
    {
        $me = self::API.'/me';
        $this->personal($this->operator)->getJson($me)->assertOk()->assertJsonPath('data.user.badge_assigned', false);
        app(StationBadgeAccess::class)->assign($this->admin, $this->operator->id, '70005106');
        $this->getJson($me)->assertOk()->assertJsonPath('data.user.badge_assigned', true)->assertJsonMissingPath('data.user.fingerprint');
        $this->personal($this->quality)->getJson($me)->assertOk()->assertJsonPath('data.user.badge_assigned', false);
    }

    public function test_pass_proof_must_be_after_reinstallation_and_its_sheet_must_still_be_ready(): void
    {
        $unit = $this->unit([$this->sheet()]);
        $this->start($unit);
        $this->inspection->recordItems($unit, 1, 1, 'inspection_sheet', self::ITEMS, $this->station->id, $this->operator);
        $this->finish($unit);
        $pass = DB::table('execution_passes')->sole();
        $case = new ExecutionBadPartCase(['card_id' => $pass->card_id, 'step_no' => null, 'reinstalled_at' => now()->subMinute()]);
        $verify = fn () => $this->service->verifyBadPartRetest($unit, $case, null, null, verifiedPassId: $pass->id);
        $verify();
        $case->reinstalled_at = now()->addMinute();
        $this->assertThrows($verify, ValidationException::class);
        $case->reinstalled_at = now()->subMinute();
        DB::table(ProcessInspectionService::RESULTS)->where('item_id', 'visual')->update(['invalidated_at' => now()]);
        $this->assertThrows($verify, ValidationException::class);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_concession_requires_complete_self_inspection_and_survives_later_ipqc(bool $complete): void
    {
        $step = $this->sheet(ipqc: true) + ['failure_routing' => ['mode' => 'direct_recheck', 'allow_concession' => true]];
        $unit = $this->unit([$step]);
        $this->start($unit);
        $values = [['item_id' => 'voltage', 'value' => '250']];
        if ($complete) {
            $values[] = self::ITEMS[1];
        }
        $this->inspection->recordItems($unit, 1, 1, 'inspection_sheet', $values, $this->station->id, $this->operator);
        $hold = $this->inspection->triggerNgHold($unit, 1, 1, $this->station->id, $this->operator);
        $payload = ['unit_id' => $unit->id, 'hold_id' => $hold, 'reason' => '工程确认偏差', 'disposition' => 'concession', 'concession_ref' => 'C-001'];
        $clear = self::API.'/quality/holds/clear';
        $challenge = $this->personal($this->quality)->postJson($clear.'/signature', $payload);
        if (! $complete) {
            $challenge->assertUnprocessable();
            $this->assertDatabaseHas('execution_holds', ['id' => $hold, 'cleared_at' => null]);

            return;
        }
        $this->withCredentials()->withCookie(config('session.cookie'), session()->getId());
        $this->postJson($clear, $payload + ['quality_challenge' => $challenge->assertOk()->json('data.challenge'),
            'quality_method' => 'password', 'quality_credential' => ProcessInspectionFixture::PASSWORD])->assertOk();
        $gate = $this->inspection->recordItems($unit, 1, 1, 'inspection_sheet', [self::ITEMS[0]], $this->station->id, $this->quality, inspectorRole: 'ipqc');
        $this->assertTrue($gate['ready'], $gate['summary']);
        $values[0]['value'] = '251';
        $changed = $this->inspection->recordItems($unit, 1, 1, 'inspection_sheet', $values, $this->station->id, $this->operator);
        $this->assertNotEmpty($changed['ng_items']);
    }

    public function test_quality_only_mobile_token_prevents_return_and_historical_evidence_remains_readable(): void
    {
        Storage::fake('local');
        $this->quality->removeRole('Operator');
        $this->assertFalse(Execution::can($this->quality, Execution::OPERATE));
        $unit = $this->unit([$this->sheet()]);
        $this->start($unit);
        $card = Execution::card($unit);
        $token = app(MobilePhotoTokenService::class)->issueToken($unit, 1, 1, 'inspection_sheet', 'voltage', $this->station->id, $this->quality);
        $this->getJson(self::API.'/mobile-upload/info', ['X-Inspection-Token' => $token['token']])->assertOk();
        $this->assertThrows(fn () => $this->production->returnStation($unit, 1, $this->station->id, $this->operator, '退回'), ValidationException::class);
        $evidence = $this->inspection->uploadEvidence($unit, 1, 1, 'inspection_sheet', 'voltage',
            new InspectionPhotoUpload('sample', 'image/png', 'png', 'evidence.png'), $this->station->id, $this->quality);
        app(StationAssignments::class)->interrupt($card);
        DB::table('execution_cards')->where('id', $card->id)->update(['cycle' => 2]);
        DB::table('execution_passes')->where('card_id', $card->id)->update(['invalidated_at' => now()]);
        $this->assertSame(200, $this->inspection->streamEvidence($evidence->id, $this->quality, $this->station)->getStatusCode());
        $this->getJson(self::API.'/mobile-upload/info', ['X-Inspection-Token' => $token['token']])->assertConflict();
    }

    public function test_database_limiter_preserves_failed_badge_and_signature_attempts_across_nested_rollbacks(): void
    {
        config(['cache.default' => 'database', 'cache.limiter' => 'database']);
        RateLimiter::swap(new CacheRateLimiter(Cache::store('database')));
        $signatures = app(UnitQualitySignature::class);
        $verify = fn () => $signatures->verifyInspectionCredential($this->operator, $this->quality->id, 'password', 'invalid');
        $badge = fn () => $signatures->verifyBadge($this->operator, '70005999');
        foreach ([$verify, $badge] as $attempt) {
            for ($i = 1; $i <= 6; $i++) {
                $this->assertThrows(fn () => DB::transaction(fn () => DB::transaction($attempt)),
                    fn (ValidationException $error) => $error->status === ($i === 6 ? 429 : 422));
            }
        }
        $this->assertSame(5, RateLimiter::attempts('quality-signature:'.$this->quality->id));
        $this->assertSame(6, RateLimiter::attempts('inspection-credential:'.$this->operator->id));
        $this->assertSame(6, RateLimiter::attempts('inspection-badge:'.$this->operator->id));
    }

    public function test_automatic_substitute_selection_requires_one_approval_and_mistake_undo_restores_the_quota(): void
    {
        $material = $this->fixture['material'];
        $line = ['id' => $material->id, 'code' => $material->code, 'revision' => 'A', 'qty' => 1, 'step' => 1];
        $unit = $this->unit(extra: ['bom' => [$line]]);
        $card = Execution::card($unit);
        $approval = ['step_no' => 1, 'primary_material_id' => $material->id, 'primary_revision' => 'A',
            'actual_material_code' => 'CDU-WRONG', 'actual_revision' => 'R2', 'primary_quantity' => 1, 'actual_quantity' => 1,
            'scope' => 'order', 'valid_from' => today()->toDateString(), 'valid_until' => today()->addDay()->toDateString(),
            'reason' => '工单临时替代', 'requires_quality' => false];
        $approvals = app(SubstituteApprovals::class);
        $engineer = $this->fixture['users']['engineer'];
        $approvals->register($unit->workOrder, $approval + ['engineering_reference' => 'ALT-1'], $engineer);
        $approvalId = $approvals->list($unit->workOrder, $card->release_id)->sole()->id;
        $lot = MaterialLot::factory()->create(['material_id' => Material::where('code', 'CDU-WRONG')->sole()->id,
            'lot_number' => 'ALT-LOT', 'status' => MaterialLot::STATUS_RELEASED, 'extra_data' => ['revision' => 'R2']]);
        $stock = StockDocument::factory()->posted()->create(['work_order_id' => $unit->work_order_id]);
        DB::table('execution_transfers')->insert(['work_order_id' => $unit->work_order_id, 'release_id' => $card->release_id,
            'material_lot_id' => $lot->id, 'stock_document_id' => $stock->id, 'quantity' => 1, 'reference' => 'ALT-ISSUE',
            'substitute_approval_id' => $approvalId, 'issued_by' => $this->admin->id, 'signed_by' => $this->operator->id,
            'signed_at' => now(), 'created_at' => now()]);
        $this->bindStation();
        $headers = $this->badge($this->operator, '70005107');
        $this->scan($unit->serial_no, $headers)->assertOk()->assertJsonPath('job.substitute_approvals.0.id', $approvalId);
        $focus = $this->focus($unit);
        $this->scan($lot->lot_number, $headers, $focus)->assertOk()->assertJsonPath('status', 'material_saved')
            ->assertJsonPath('job.installed_components.0.material_code', 'CDU-WRONG')
            ->assertJsonPath('job.installed_components.0.material_id', $lot->material_id)
            ->assertJsonPath('job.installed_components.0.lot_number', 'ALT-LOT')
            ->assertJsonPath('job.installed_components.0.can_undo_mistake', true);
        $bound = $unit->components()->installed()->sole();
        $this->assertSame($approvalId, $bound->substitute_approval_id);
        $undo = $focus + ['kind' => 'unbind_mistake', 'component_id' => $bound->id, 'operation' => (string) Str::uuid()];
        $this->send($undo, $headers)->assertOk()->assertJsonPath('status', 'material_saved');
        $this->send($undo, $headers)->assertOk()->assertJsonPath('replayed', true);
        $this->assertTrue((bool) $bound->fresh()->restores_lot_quota);
        $this->scan($lot->lot_number, $headers, $focus + ['substitute_approval_id' => 0])->assertUnprocessable();
        $approvals->register($unit->workOrder, $approval + ['engineering_reference' => 'ALT-2'], $engineer);
        $this->scan($lot->lot_number, $headers, $focus)->assertUnprocessable()
            ->assertJsonPath('errors.execution.0', '该批次匹配多条替代批准，请在「按批录入数量」中选择替代批准编号。');
        $manual = $focus + ['kind' => 'material', 'code' => $lot->lot_number, 'substitute_approval_id' => $approvalId];
        $this->send($manual + ['quantity' => '0.00001'], $headers)->assertUnprocessable();
        $this->send($manual + ['quantity' => '0.0001'], $headers)->assertOk();
        $part = $unit->components()->installed()->sole();
        $this->assertSame('0.0001', $part->quantity);
        $this->personal($this->operator)->postJson(self::API.'/orders/execution/remove', [
            'unit_id' => $unit->id, 'component_id' => $part->id, 'step' => 1, 'station_id' => $this->station->id,
            'reason' => '误扫撤销', 'restore_quota' => true,
        ])->assertSuccessful();
        $this->assertTrue((bool) $part->fresh()->restores_lot_quota);
        $this->production->returnStation($unit, 1, $this->station->id, $this->operator, '退回重领');
        $this->assertFalse($unit->components()->installed()->exists());
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_finish_installs_stock_feeders_and_detach_preserves_only_the_historical_record(bool $actions): void
    {
        $source = $this->unit();
        $this->start($source);
        $this->finish($source);
        $sourceCard = Execution::card($source);
        $revision = $this->fixture['revisions']['A'];
        $feeder = ['key' => 'pump', 'label' => '水泵', 'quantity' => 1, 'station' => $this->station->id,
            'product_revision_id' => $revision->id, 'requires_quality' => false];
        $step = $this->step(extra: ['traveler' => ['stock_feeders' => [$feeder]], 'actions' => $actions
            ? [$this->action('timed_operation'), $this->action('material_bind'), $this->action('finish_step')] : []]);
        $unit = $this->unit([$step]);
        $card = Execution::card($unit);
        $batch = DB::table(PreassemblyInventory::BATCHES)->insertGetId([
            'tenant_key' => $unit->tenant_id ?? 0, 'request_id' => (string) Str::uuid(), 'request_hash' => hash('sha256', 'batch'),
            'code' => 'PA-1', 'work_order_id' => $source->work_order_id, 'release_id' => $sourceCard->release_id,
            'product_revision_id' => $revision->id, 'workstation_id' => $this->station->id,
            'location_id' => ReceivingLocation::create(['warehouse_id' => $this->fixture['line']->warehouse_id,
                'code' => 'PA-R01', 'name' => '预装库位', 'is_active' => true])->id,
            'planned_qty' => 1,
            'requires_quality' => false, 'status' => 'released', 'created_by' => $this->admin->id,
        ]);
        $code = 'PA-U-'.strtoupper((string) Str::ulid());
        DB::table(PreassemblyInventory::PARTS)->insert(['preassembly_batch_id' => $batch, 'source_card_id' => $sourceCard->id,
            'code' => $code, 'recorded_by' => $this->operator->id, 'recorded_at' => now()]);
        DB::table(PreassemblyInventory::RESERVATIONS)->insert(['preassembly_batch_id' => $batch, 'release_id' => $card->release_id,
            'step_no' => 1, 'feeder_key' => 'pump', 'remaining_qty' => 1]);
        $this->personal($this->fixture['users']['fqc'])->getJson(self::API.'/quality/fqc-queue')->assertOk()->assertJsonCount(0, 'data');
        $this->postJson(self::API.'/quality/fqc/signature', ['unit_id' => $source->id, 'checks' => ['外观']])->assertUnprocessable();
        $this->start($unit);
        $scans = ['pump' => [$code]];
        $this->personal($this->operator)->postJson(self::API.'/orders/execution/finish', ['unit_id' => $unit->id, 'step' => 1,
            'station_id' => $this->station->id, 'checks' => [], 'stock_feeders' => $scans])->assertSuccessful();
        $binding = DB::table(PreassemblyInventory::BINDINGS)->sole();
        $sequence = app(StationActionSequence::class);
        $this->assertSame($scans, $sequence->record($card, $step)['stock_feeders']);
        $this->service->openRework($unit->fresh(), 1, 1, '水泵异常', $this->quality);
        $this->service->repair($unit->fresh(), 'claim', '', $this->operator, $this->station->id, $unit->serial_no);
        $current = Execution::card($unit);
        $sequence->write($current, $step, ['stock_feeders' => $scans]);
        app(PreassemblyInventory::class)->detach($unit->fresh(), $binding->id, $code, $this->station->id, '水泵拆换', $this->operator);
        $this->assertArrayNotHasKey('pump', $sequence->record($current, $step)['stock_feeders'] ?? []);
        $history = DB::table('execution_passes')->where('card_id', $card->id)->whereNotNull('invalidated_at')->sole();
        $this->assertSame($scans, json_decode($history->production_record, true)['stock_feeders']);
    }

    public function test_preparation_for_a_still_active_older_release_survives_the_next_steps_wait(): void
    {
        $prep = $this->step(extra: ['timed' => false, 'actions' => [$this->action('order_preparation', ['text' => '清点工装'])]]);
        $label = $this->step(2, ['traveler' => ['feeders' => [['key' => 'pump', 'label' => '水泵']]],
            'actions' => [$this->action('unit_label_confirm'), $this->action('timed_operation'), $this->action('finish_step')]]);
        $unit = $this->unit([$prep, $label]);
        $card = Execution::card($unit);
        app(UnitLabelService::class)->recordPreparation($unit, $card, $label, (string) Str::uuid(), $this->station->id, $this->operator);
        $latest = DB::table('execution_releases')->insertGetId(['work_order_id' => $unit->work_order_id,
            'product_revision_id' => $this->fixture['revisions']['A']->id, 'version' => 2,
            'plan' => Execution::json(Execution::plan($card->release_id)), 'created_at' => now()]);
        DB::table('work_orders')->where('id', $unit->work_order_id)->update(['execution_release_id' => $latest]);
        $this->bindStation();
        $headers = $this->badge($this->operator, '70005108');
        $token = $this->scan($unit->serial_no, $headers)->assertOk()->assertJsonPath('status', 'preparation_required')->json('continuation_token');
        $data = ['kind' => 'preparation', 'order_id' => $unit->work_order_id, 'release' => $card->release_id,
            'preparation' => 'order_preparation', 'continuation_token' => $token];
        $this->send($data, $headers)->assertOk()->assertJsonPath('status', 'recorded')
            ->assertJsonPath('message', '工单准备已确认，请先完成本工序需要的预装支线。');
        $this->assertDatabaseHas('execution_order_preparations', ['release_id' => $card->release_id, 'performed_by' => $this->operator->id]);
        $this->assertDatabaseMissing('execution_order_preparations', ['release_id' => $latest]);
        $this->send($data, $headers)->assertUnprocessable();
        DB::table('execution_cards')->where('id', $card->id)->update(['completed_at' => now()]);
        $this->assertThrows(fn () => app(WorkOrderPreparation::class)->complete($unit->workOrder, $card->release_id,
            'order_preparation', $this->station->id, $this->operator), ValidationException::class);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_an_intermediate_failure_supersedes_the_open_device_retest(bool $structured): void
    {
        $first = $structured ? $this->sheet() : $this->step(extra: ['test' => true]);
        $unit = $this->unit([$first, $this->step(2, ['test' => true])]);
        $this->service->openRework($unit, 1, 2, '回退复测', $this->quality);
        $this->service->repair($unit->fresh(), 'claim', '', $this->operator, $this->station->id, $unit->serial_no);
        $this->assertNotNull(app(StationTerminalWork::class)->forUnit($unit->fresh(), $this->station, $this->operator));
        $this->service->repair($unit->fresh(), 'repair', '已调校', $this->operator, $this->station->id);
        $this->traveler($unit)->assertJsonPath('data.steps.0.reinspection', true)
            ->assertJsonPath('data.steps.1.reinspection', true)->assertJsonPath('data.steps.1.state', 'waiting');
        $card = Execution::card($unit);
        $ticket = Execution::openRework($card);
        $this->start($unit->fresh());
        if ($structured) {
            $this->inspection->recordItems($unit, 1, $card->cycle, 'inspection_sheet', [['item_id' => 'voltage', 'value' => '180']],
                $this->station->id, $this->operator);
            $this->inspection->triggerNgHold($unit, 1, $card->cycle, $this->station->id, $this->operator);
        } else {
            $tester = $this->fixture['users']['tester'];
            $entry = $unit->history()->create(['operator_id' => $tester->id, 'workstation_id' => $this->station->id, 'result' => 'fail',
                'processed_at' => now(), 'parameters' => ['event' => 'test', 'run_id' => 'RECHECK-1', 'ended_at' => now()->toIso8601String()]]);
            $this->service->capture($unit, $entry, $tester, number: 1);
        }
        $this->assertDatabaseHas('execution_reworks', ['id' => $ticket->id, 'status' => 'superseded']);
        $this->assertNull(Execution::openRework($card));
        $this->assertDatabaseHas('execution_holds', ['card_id' => $card->id, 'step_no' => 1, 'cleared_at' => null,
            'kind' => $structured ? 'process_inspection' : 'test']);
        $this->assertSame(SerialUnit::STATUS_BLOCKED, $unit->fresh()->status);
    }

    public function test_repeat_failure_on_a_linked_inspection_retest_allows_a_new_rework_ticket(): void
    {
        $unit = $this->unit([$this->sheet()]);
        $this->start($unit);
        $fail = function (int $cycle) use ($unit) {
            $this->inspection->recordItems($unit, 1, $cycle, 'inspection_sheet', [['item_id' => 'voltage', 'value' => '250']],
                $this->station->id, $this->operator);

            return $this->inspection->triggerNgHold($unit, 1, $cycle, $this->station->id, $this->operator);
        };
        $original = $fail(1);
        $this->service->openRework($unit->fresh(), 1, 1, '首次返工', $this->quality);
        $this->service->repair($unit->fresh(), 'claim', '', $this->operator, $this->station->id, $unit->serial_no);
        $this->service->repair($unit->fresh(), 'repair', '已调整', $this->operator, $this->station->id);
        $this->start($unit->fresh());
        $latest = $fail(2);
        $this->assertNotSame($original, $latest);
        $this->assertDatabaseHas('execution_reworks', ['inspection_hold_id' => $original, 'status' => 'superseded']);
        $this->service->openRework($unit->fresh(), 1, 1, '重新返工', $this->quality);
        $this->assertSame($latest, Execution::openRework(Execution::card($unit))->inspection_hold_id);
    }

    public function test_report_exposes_review_time_and_failure_hold_to_quality(): void
    {
        $step = $this->step(extra: ['test' => true, 'test_report' => ['mode' => 'device', 'min_reports' => 1, 'measurements' => []]]);
        $unit = $this->unit([$step]);
        $this->start($unit);
        $card = Execution::card($unit);
        $this->service->ipqc($unit, 1, false, false, '复核', $this->quality, $this->station->id);
        $hold = Execution::holds($card)->sole();
        DB::table('execution_test_reports')->insert(['tenant_key' => $unit->tenant_id ?? 0, 'workstation_id' => $this->station->id,
            'run_key' => 'REPORT-1', 'source' => 'device', 'intake' => 'upload', 'filename' => 'report.csv',
            'sha256' => hash('sha256', 'report'), 'original_base64' => base64_encode('report'), 'status' => 'pending',
            'received_by' => $this->quality->id, 'received_at' => now(), 'failure_hold_id' => $hold->id, 'reviewed_at' => now()]);
        $result = app(TestReportService::class)->traveler($card, $step, $this->quality)['reports']->sole();
        $this->assertSame($hold->id, $result->failure_hold_id);
        $this->assertNotNull($result->reviewed_at);
    }

    public function test_queue_excludes_open_defects_held_orders_and_semi_finished_routes(): void
    {
        $unit = $this->unit();
        $this->start($unit);
        $this->finish($unit);
        $card = Execution::card($unit);
        $id = DB::table('execution_bad_part_cases')->insertGetId(['case_no' => 'DEF-1', 'work_order_id' => $unit->work_order_id,
            'card_id' => $card->id, 'serial_unit_id' => $unit->id, 'defect_reason' => '外观划痕',
            'reported_by' => $this->operator->id, 'reported_at' => now()]);
        $url = self::API."/quality/bad-parts/$id";
        $queue = self::API.'/quality/fqc-queue';
        $fqc = $this->fixture['users']['fqc'];
        $this->personal($fqc)->getJson($queue)->assertOk()->assertJsonCount(0, 'data');
        $this->personal($this->quality)->postJson($url.'/close', ['retest_id' => 1, 'verified_pass_id' => 1])->assertUnprocessable();
        $this->postJson($url.'/cancel')->assertUnprocessable();
        $data = ['reason' => '误登记', 'operation' => (string) Str::uuid()];
        $this->postJson($url.'/cancel', $data)->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->postJson($url.'/cancel', $data)->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->personal($fqc)->getJson($queue)->assertOk()->assertJsonPath('data.0.unit_id', $unit->id);
        DB::table('work_orders')->where('id', $unit->work_order_id)->update(['status' => WorkOrder::STATUS_PAUSED]);
        $this->getJson($queue)->assertOk()->assertJsonCount(0, 'data');
        DB::table('work_orders')->where('id', $unit->work_order_id)->update(['status' => WorkOrder::STATUS_IN_PROGRESS]);
        $plan = Execution::plan($card->release_id);
        DB::table('execution_releases')->where('id', $card->release_id)->update(['plan' => Execution::json([...$plan, 'route_type' => 'semi_finished'])]);
        $this->getJson($queue)->assertOk()->assertJsonCount(0, 'data');
        $this->postJson(self::API.'/quality/fqc/signature', ['unit_id' => $unit->id, 'checks' => ['外观']])->assertUnprocessable();
        $this->assertThrows(fn () => $this->service->rejectFqc($unit, 1, '返工', $fqc), ValidationException::class);
    }

    public function test_unpack_replay_rechecks_the_only_station_without_an_active_claim(): void
    {
        $unit = $this->unit([$this->step(extra: ['traveler' => ['pack_to_stock' => true]])]);
        $carton = UnitCarton::factory()->create(['tenant_id' => $unit->tenant_id, 'work_order_id' => $unit->work_order_id, 'qty' => 1]);
        $unit->update(['carton_id' => $carton->id, 'packed_at' => now()]);
        $url = self::API."/orders/units/$unit->id/packaging/unpack";
        $headers = ['Idempotency-Key' => (string) Str::uuid()];
        $payload = ['reason' => '重新核对'];
        $this->personal($this->operator)->postJson($url, $payload, $headers)->assertOk()->assertJsonPath('data.station_id', $this->station->id);
        $this->postJson($url, $payload, $headers)->assertOk();
        $this->station->update(['is_active' => false]);
        $this->postJson($url, $payload, $headers)->assertUnprocessable()->assertJsonValidationErrors('execution');
        $this->assertSame(1, $unit->history()->where('parameters->event', 'unpacked')->count());
    }

    public function test_inline_and_traveler_packaging_corrections_require_their_own_authenticated_context(): void
    {
        $unit = $this->unit();
        $station = '/station-terminal/inline/packaging';
        $traveler = self::API.'/orders/units/'.$unit->id.'/packaging';
        $paths = ['unpack', 'cartons/1/discard'];
        $focus = $this->focus($unit);
        foreach ($paths as $path) {
            $this->postJson("$station/$path", $focus)->assertForbidden();
            $this->postJson("$traveler/$path")->assertUnauthorized();
        }
        $this->bindStation();
        foreach ($paths as $path) {
            $this->postJson("$station/$path", $focus)->assertUnauthorized();
        }
        $headers = $this->badge($this->operator, '70005109');
        $this->postJson($station.'/unpack', $focus, $headers)->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->postJson($station.'/cartons/1/discard', [], $headers)->assertUnprocessable()->assertJsonValidationErrors('unit_id');
    }
}
