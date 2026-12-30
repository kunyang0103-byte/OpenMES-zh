<?php

namespace Tests\Feature\Production;

use App\Models\Batch;
use App\Models\BatchStep;
use App\Models\ExecutionMaterialVoucher as Voucher;
use App\Models\ExecutionUnitShortage;
use App\Models\LabelTemplate;
use App\Models\Material;
use App\Models\MaterialLot;
use App\Models\PurchaseOrderLine;
use App\Models\ReceivingLocation;
use App\Models\SerialUnit;
use App\Models\Shift;
use App\Models\StationTerminal;
use App\Models\StockDocument;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\Worker;
use App\Models\WorkOrder;
use App\Models\Workstation;
use App\Services\Execution\Execution;
use App\Services\Execution\MaterialVoucherService;
use App\Services\Execution\ShiftSupport;
use App\Services\Execution\StationBadgeAccess;
use App\Services\Execution\StationTerminalExecution;
use App\Services\Execution\UnitLabelService;
use App\Services\Execution\UnitProductionService;
use App\Services\Execution\WorkOrderPlanService;
use App\Services\Warehouse\PurchaseReceivingService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\ProcessInspectionFixture;
use Tests\Support\SerialExecutionFixture;
use Tests\TestCase;

class StationTerminalWorkTest extends TestCase
{
    use RefreshDatabase;

    private array $fixture;

    private Workstation $station;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(now()->setDate(2026, 12, 3)->setTime(10, 0));
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->fixture = SerialExecutionFixture::install('synthetic-station-test');
        $this->station = Workstation::factory()->create(['line_id' => $this->fixture['line']->id, 'is_active' => true]);
        if ($this->station->id === $this->station->line_id) {
            $this->station = Workstation::factory()->create(['line_id' => $this->fixture['line']->id, 'is_active' => true]);
        }
        $this->assertNotSame($this->station->id, $this->station->line_id);
        $this->admin = User::factory()->admin()->create(['account_type' => 'user']);
    }

    public function test_scanned_label_starts_once_and_manual_check_requires_a_final_sn_scan(): void
    {
        $worker = $this->worker('70000001');
        $unit = $this->unit('TERMINAL-SN-01', true);
        $other = $this->unit('TERMINAL-SN-02');
        $card = Execution::card($unit);
        $template = $this->fixture['revisions']['A']->processTemplate;
        $step = $template->steps()->where('step_number', 1)->sole();
        Storage::fake();
        $photo = $template->photos()->create([
            'template_step_id' => $step->id, 'original_name' => 'fixture.png', 'storage_path' => 'process-template-photos/fixture.png',
            'mime_type' => 'image/png', 'file_size' => 5, 'width' => 1, 'height' => 1, 'caption' => 'Fixture orientation',
        ]);
        Storage::put($photo->storage_path, 'photo');
        $referencePath = 'execution-sop-media/fixture.png';
        Storage::disk('local')->put($referencePath, 'reference');
        $media = DB::table('execution_route_sop_media')->insertGetId([
            'product_revision_id' => $this->fixture['revisions']['A']->id, 'step_id' => 'first', 'path' => $referencePath,
            'mime_type' => 'image/png', 'size_bytes' => 9, 'sha256' => hash('sha256', 'reference'),
            'original_name' => 'fixture.png', 'caption' => 'Work instruction', 'uploaded_by' => $this->admin->id,
        ]);
        $plan = Execution::plan($card->release_id);
        $plan += ['doc_code' => 'SOP-TEST', 'doc_revision' => 'A.1', 'general_standards' => 'Inspect the fixture.'];
        $plan['steps'][0] += ['sop_media_ids' => [$media], 'stage' => 'online', 'safety_notes' => 'Wear gloves.'];
        $craft = DB::table('execution_crafts')->insertGetId([
            'tenant_key' => 0, 'name' => '夹具操作', 'created_by' => $this->admin->id, 'created_at' => now(),
        ]);
        $plan['steps'][0]['craft_id'] = $craft;
        $this->asPersonalUser($this->admin)->putJson('/api/mes/v1/settings/user-crafts/'.$worker->id, ['craft_ids' => [$craft]])->assertOk();
        $this->actingAsGuest();
        DB::table('execution_releases')->where('id', $card->release_id)->update(['plan' => Execution::json($plan)]);
        app(UnitLabelService::class)->recordPreparation($unit, $card, Execution::plan($card->release_id)['steps'][0],
            (string) Str::uuid(), $this->station->id, $worker);
        $this->getJson('/station-terminal/work')->assertForbidden();
        $this->pair();
        $badge = $this->badge('70000001', 0)->assertOk()->assertJsonPath('status', 'entered');
        $session = $badge->json('worker.session_id');
        $this->getJson('/station-terminal/work', ['X-Station-Session' => $session])->assertOk()
            ->assertJsonPath('job', null)->assertJsonPath('queue', []);
        $desk = $this->getJson('/station-terminal/work?unit='.$unit->id, ['X-Station-Session' => $session])->assertOk()->assertJsonPath('job.unit', $unit->id)
            ->assertJsonPath('job.mode', 'confirm_label')->assertJsonPath('job.sop', '核对夹具。')
            ->assertJsonPath('job.reference_photos.0.caption', 'Fixture orientation')
            ->assertJsonPath('job.sop_media.0.caption', 'Work instruction')->assertJsonPath('job.doc_code', 'SOP-TEST')
            ->assertJsonPath('job.safety_notes', 'Wear gloves.')->assertJsonPath('job.general_standards', 'Inspect the fixture.');
        $photoUrl = $desk->json('job.reference_photos.0.url');
        $sopUrl = $desk->json('job.sop_media.0.url');
        $this->get($sopUrl, ['X-Station-Session' => $session])->assertOk()->assertStreamedContent('reference');
        $this->getJson($sopUrl, ['X-Station-Session' => 'stale-session'])->assertConflict();
        $this->getJson(str_replace('step=1', 'step=2', $sopUrl), ['X-Station-Session' => $session])->assertNotFound();
        $grant = DB::table('execution_user_crafts')->where(['user_id' => $worker->id, 'craft_id' => $craft]);
        $row = $grant->sole();
        $grant->delete();
        $this->getJson($sopUrl, ['X-Station-Session' => $session])->assertNotFound();
        DB::table('execution_user_crafts')->insert((array) $row);
        $this->get($photoUrl, ['X-Station-Session' => $session])->assertOk()->assertHeader('Content-Type', 'image/png')
            ->assertStreamedContent('photo');
        $this->getJson($photoUrl, ['X-Station-Session' => 'stale-session'])->assertConflict();
        $this->getJson(str_replace('/1/'.$photo->id.'?', '/2/'.$photo->id.'?', $photoUrl), ['X-Station-Session' => $session])->assertNotFound();

        $operation = (string) Str::uuid();
        $this->scan('TERMINAL-SN-01', $session, $operation)->assertOk()->assertJsonPath('status', 'started')
            ->assertJsonPath('job.mine', true)->assertJsonPath('job.next.kind', 'manual');
        $this->assertDatabaseHas('execution_unit_labels', ['card_id' => $card->id, 'confirmed_by' => $worker->id]);
        $this->scan('TERMINAL-SN-01', $session)->assertOk()->assertJsonPath('status', 'duplicate');
        $this->scan($other->serial_no, $session)->assertUnprocessable();
        $this->assertDatabaseCount('execution_time_runs', 1);
        $this->assertDatabaseCount('execution_time_segments', 2);
        $this->travel(3)->seconds();
        $this->scan('TERMINAL-SN-01', $session, $operation)->assertOk()->assertJsonPath('replayed', true);
        $this->assertDatabaseHas('execution_passes', ['card_id' => $card->id, 'finished_at' => null]);

        $job = $this->assertNotReady($this->scan('TERMINAL-SN-01', $session));
        $this->postJson('/station-terminal/action', [
            'operation' => (string) Str::uuid(), 'kind' => 'manual', 'unit' => $unit->id, 'step' => $job['step'],
            'cycle' => $job['cycle'], 'release' => $job['release'], 'checks' => ['confirm_fixture'],
        ], ['X-Station-Session' => $session])->assertOk()->assertJsonPath('status', 'recorded')->assertJsonPath('job.next.kind', 'finish');
        $this->assertDatabaseHas('execution_passes', ['card_id' => $card->id, 'finished_at' => null]);
        $this->scan($unit->serial_no, $session)->assertOk()->assertJsonPath('status', 'completed')->assertJsonPath('job', null);
        $this->assertDatabaseHas('execution_passes', ['card_id' => $card->id, 'finished_by' => $worker->id]);
        $this->assertDatabaseHas('execution_time_runs', ['state' => 'completed']);
        $this->assertDatabaseCount('execution_passes', 1);
        $this->scan('TERMINAL-SN-01', $session)->assertOk()->assertJsonPath('status', 'duplicate');
    }

    public function test_remote_noncritical_signer_cannot_list_or_stream_reference_photos(): void
    {
        $worker = $this->worker('70000001');
        $unit = $this->unit('REMOTE-SIGNER');
        $card = Execution::card($unit);
        $remote = Workstation::factory()->create(['line_id' => $this->station->line_id, 'is_active' => true]);
        $plan = Execution::plan($card->release_id);
        $plan['steps'][0]['station'] = $remote->id;
        $plan['steps'][0]['stations'] = [$remote->id];
        $plan['steps'][0]['traveler']['signers'] = [
            ['key' => 'peer', 'station' => $this->station->id, 'label' => 'Peer check', 'responsible' => 'Peer'],
        ];
        Storage::fake();
        $path = 'execution-sop-media/remote.png';
        Storage::disk('local')->put($path, 'remote');
        $media = DB::table('execution_route_sop_media')->insertGetId([
            'product_revision_id' => $this->fixture['revisions']['A']->id, 'step_id' => 'remote', 'path' => $path,
            'mime_type' => 'image/png', 'size_bytes' => 6, 'sha256' => hash('sha256', 'remote'),
            'original_name' => 'remote.png', 'uploaded_by' => $this->admin->id,
        ]);
        $plan['steps'][0]['sop_media_ids'] = [$media];
        DB::table('execution_releases')->where('id', $card->release_id)->update(['plan' => Execution::json($plan)]);
        DB::table('execution_qualifications')->insert(['user_id' => $worker->id, 'workstation_id' => $remote->id,
            'assigned_by' => $this->admin->id, 'valid_until' => today()->addDay()]);
        app(UnitProductionService::class)->startTerminal($unit, 1, $remote->id, $worker);

        $template = $this->fixture['revisions']['A']->processTemplate;
        $step = $template->steps()->where('step_number', 1)->sole();
        $photo = $template->photos()->create([
            'template_step_id' => $step->id, 'original_name' => 'reference.png', 'storage_path' => 'process-template-photos/reference.png',
            'mime_type' => 'image/png', 'file_size' => 5, 'width' => 1, 'height' => 1,
        ]);
        Storage::put($photo->storage_path, 'photo');
        $this->pair();
        $session = $this->badge('70000001', 0)->assertOk()->json('worker.session_id');
        $operation = (string) Str::uuid();
        $this->scan($unit->serial_no, $session, $operation)->assertOk()->assertJsonPath('status', 'signer')
            ->assertJsonPath('job.next.kind', 'sign')->assertJsonPath('job.reference_photos', [])->assertJsonPath('job.sop_media', []);
        $this->getJson("/station-terminal/sop-media/{$media}?order={$unit->work_order_id}&step=1&unit={$unit->id}",
            ['X-Station-Session' => $session])->assertNotFound();
        $this->scan($unit->serial_no, $session, $operation)->assertOk()->assertJsonPath('replayed', true);

        $url = route('station-terminal.reference-photo', [
            'order' => $unit->work_order_id, 'step' => 1, 'photo' => $photo->id, 'unit' => $unit->id,
        ], false);
        $this->getJson($url, ['X-Station-Session' => $session])->assertNotFound();
    }

    public function test_stamped_receipts_require_the_original_station_claim(): void
    {
        $worker = $this->worker('70000001');
        $unit = $this->unit('REPLAY-STATION');
        $other = Workstation::factory()->for($this->station->line)->create();
        $this->pair();
        $session = $this->badge('70000001', 0)->assertOk()->json('worker.session_id');
        $operation = (string) Str::uuid();
        $this->scan($unit->serial_no, $session, $operation)->assertOk()->assertJsonPath('status', 'started');
        $this->scan($unit->serial_no, $session, $operation)->assertOk()->assertJsonPath('replayed', true);

        // A stamped receipt from before the claim identity was captured.
        $receipt = DB::table('station_terminal_work_receipts')->where('operation_id', $operation);
        $storedResult = json_decode($receipt->value('result'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertArrayHasKey('access', $storedResult);
        $legacyResult = $storedResult;
        unset($legacyResult['station_claim']);
        $receipt->update(['result' => Execution::json($legacyResult)]);
        $this->scan($unit->serial_no, $session, $operation)->assertOk()->assertJsonPath('replayed', true);

        app(UnitProductionService::class)->returnStation($unit, 1, $this->station->id, $worker, 'Return before work');
        $this->scan($unit->serial_no, $session, $operation)->assertForbidden();
        $key = ['card_id' => Execution::card($unit)->id, 'step_no' => 1, 'cycle' => 1];
        DB::table('execution_station_claims')->insert($key + [
            'workstation_id' => $other->id, 'claimed_by' => $worker->id, 'claimed_at' => now(),
        ]);
        $this->scan($unit->serial_no, $session, $operation)->assertForbidden();
        $receipt->update(['result' => Execution::json($storedResult)]);
        $this->scan($unit->serial_no, $session, $operation)->assertForbidden();
    }

    public function test_direct_print_provisions_missing_templates_and_falls_back_without_overwriting_admin_changes(): void
    {
        LabelTemplate::create([
            'name' => 'Only Work Order', 'type' => LabelTemplate::TYPE_WORK_ORDER, 'size' => '100x50',
            'barcode_format' => 'code128', 'fields_config' => [], 'is_default' => true, 'is_active' => true,
        ]);
        $worker = $this->worker('70000001');
        $unit = $this->unit('PARTIAL-LABEL-CATALOG', label: true);
        $card = Execution::card($unit);
        app(UnitLabelService::class)->recordPreparation($unit, $card, Execution::plan($card->release_id)['steps'][0],
            (string) Str::uuid(), $this->station->id, $worker);
        $this->pair();
        $session = $this->badge('70000001', 0)->assertOk()->json('worker.session_id');
        $headers = ['X-Station-Session' => $session];
        $url = route('station-terminal.label', $unit->id);

        $this->assertNull(LabelTemplate::defaultFor(LabelTemplate::TYPE_SERIAL_UNIT));
        $this->getJson($url, $headers)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->getJson('/station-terminal/work', $headers)->assertOk()->assertJsonPath('job', null);
        $this->getJson('/station-terminal/work?unit='.$unit->id, $headers)->assertOk()->assertJsonPath('job.can_print', true);

        $template = LabelTemplate::defaultFor(LabelTemplate::TYPE_SERIAL_UNIT);
        $template->update(['fields_config' => ['serial' => true]]);
        $this->getJson($url, $headers)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->getJson('/station-terminal/work?unit='.$unit->id, $headers)->assertOk()->assertJsonPath('job.can_print', true);
        $this->assertSame(['serial' => true], $template->fresh()->fields_config);
        $template->delete();
        $this->getJson($url, $headers)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertSoftDeleted($template);
        $this->assertSame(1, LabelTemplate::withTrashed()->forType(LabelTemplate::TYPE_SERIAL_UNIT)->count());
    }

    public function test_presented_duplicate_receipts_keep_focus_and_deny_released_or_reassigned_claims(): void
    {
        $worker = $this->worker('70000001');
        $unit = $this->unit('PRESENTED-DUPLICATE-CLAIM');
        $other = Workstation::factory()->for($this->station->line)->create();
        $this->pair();
        $session = $this->badge('70000001', 0)->assertOk()->json('worker.session_id');
        $job = $this->scan($unit->serial_no, $session)->assertOk()->assertJsonPath('status', 'started')->json('job');
        $focus = ['step' => $job['step'], 'cycle' => $job['cycle'], 'release' => $job['release']];
        $request = [
            ...$focus, 'code' => $unit->serial_no, 'operation' => (string) Str::uuid(), 'unit' => $unit->id,
        ];
        $headers = ['X-Station-Session' => $session];
        $replay = fn () => $this->postJson('/station-terminal/scan', $request, $headers);
        $replay()->assertOk()->assertJsonPath('status', 'duplicate')->assertJsonPath('focus', $focus);
        $replay()->assertOk()->assertJsonPath('replayed', true);
        $key = ['card_id' => Execution::card($unit)->id, 'step_no' => 1, 'cycle' => 1];
        $claim = DB::table('execution_station_claims')->where($key);
        $receipt = DB::table('station_terminal_work_receipts')->where('operation_id', $request['operation']);
        $result = json_decode($receipt->value('result'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(['id' => (int) $claim->value('id'), 'station' => $this->station->id], $result['station_claim']);

        $claim->update(['released_at' => now()]);
        $replay()->assertForbidden();
        $claim->update(['released_at' => null, 'workstation_id' => $other->id, 'claimed_by' => $worker->id]);
        $replay()->assertForbidden();

        unset($result['focus']);
        $result['station_claim'] = null;
        $receipt->update(['result' => Execution::json($result)]);
        $replay()->assertForbidden();
    }

    #[TestWith(['stamped'])]
    #[TestWith(['access-only'])]
    #[TestWith(['unstamped'])]
    public function test_remote_signer_can_replay_a_duplicate_scan_only_with_the_original_claim_and_current_access(string $receiptFormat): void
    {
        $signer = $this->worker('70000001');
        $signer->givePermissionTo(Execution::MATERIAL_SIGN);
        $producer = $this->worker('70000002');
        $unit = $this->unit('REMOTE-SIGNER-DUPLICATE');
        $card = Execution::card($unit);
        $production = Workstation::factory()->for($this->station->line)->create(['is_active' => true]);
        $replacement = Workstation::factory()->for($this->station->line)->create(['is_active' => true]);
        $plan = Execution::plan($card->release_id);
        $plan['steps'][0]['station'] = $production->id;
        $plan['steps'][0]['stations'] = [$production->id, $replacement->id];
        $plan['steps'][0]['traveler']['signers'] = [
            ['key' => 'peer', 'station' => $this->station->id, 'label' => 'Peer check', 'responsible' => 'Peer'],
        ];
        $release = DB::table('execution_releases')->where('id', $card->release_id);
        $release->update(['plan' => Execution::json($plan)]);
        DB::table('execution_qualifications')->insert(['user_id' => $producer->id, 'workstation_id' => $production->id,
            'assigned_by' => $this->admin->id, 'valid_until' => today()->addDay()]);
        $this->travelTo(now()->addMilliseconds(100));
        app(UnitProductionService::class)->startTerminal($unit, 1, $production->id, $producer);

        $this->travelTo(now()->addMilliseconds(100));
        $this->pair();
        $session = $this->badge('70000001', 0)->assertOk()->json('worker.session_id');
        $this->scan($unit->serial_no, $session)->assertOk()->assertJsonPath('status', 'signer')->assertJsonPath('job.next.kind', 'sign');
        $operation = (string) Str::uuid();
        $retry = fn () => $this->scan($unit->serial_no, $session, $operation);
        $retry()->assertOk()->assertJsonPath('status', 'duplicate')->assertJsonPath('replayed', false);
        if ($receiptFormat !== 'stamped') {
            $receipt = DB::table('station_terminal_work_receipts')->where('operation_id', $operation);
            $result = json_decode($receipt->value('result'), true, flags: JSON_THROW_ON_ERROR);
            unset($result['station_claim']);
            if ($receiptFormat === 'unstamped') {
                unset($result['access']);
            }
            $receipt->update(['result' => Execution::json($result)]);
        }
        $retry()->assertOk()->assertJsonPath('status', 'duplicate')->assertJsonPath('replayed', true);

        $claim = DB::table('execution_station_claims')->where(['card_id' => $card->id, 'step_no' => 1, 'cycle' => 1]);
        $claimedAt = $claim->value('claimed_at');
        if ($receiptFormat !== 'stamped') {
            $claim->update(['claimed_at' => now()->addMilliseconds(100)->format('Y-m-d H:i:s.u')]);
            $retry()->assertForbidden();
            $claim->update(['claimed_at' => now()->addSecond()]);
            $retry()->assertForbidden();
            $claim->update(['claimed_at' => $claimedAt]);
        }
        $claim->update(['released_at' => now()]);
        $retry()->assertForbidden();
        $claim->update(['released_at' => null, 'workstation_id' => $replacement->id]);
        $retry()->assertForbidden();
        $claim->update(['workstation_id' => $production->id]);

        $otherPlan = $plan;
        $otherPlan['steps'][0]['traveler']['signers'][0]['station'] = $production->id;
        $release->update(['plan' => Execution::json($otherPlan)]);
        $retry()->assertForbidden();
        $release->update(['plan' => Execution::json($plan)]);
        $this->travel(2)->seconds();
        $this->scan($unit->serial_no, $session)->assertOk()->assertJsonPath('status', 'signer');
        $retry()->assertOk()->assertJsonPath('replayed', true);

        if ($receiptFormat !== 'unstamped') {
            $craft = DB::table('execution_crafts')->insertGetId([
                'tenant_key' => 0, 'name' => '夹具调试', 'created_by' => $this->admin->id, 'created_at' => now(),
            ]);
            $assignment = ['tenant_key' => 0, 'user_id' => $signer->id, 'craft_id' => $craft];
            DB::table('execution_user_crafts')->insert($assignment + ['assigned_by' => $this->admin->id, 'created_at' => now()]);
            $retry()->assertForbidden();
            $this->travel(2)->seconds();
            $this->scan($unit->serial_no, $session)->assertOk()->assertJsonPath('status', 'signer');
            DB::table('execution_user_crafts')->where($assignment)->delete();
            $retry()->assertOk()->assertJsonPath('replayed', true);
        }

        $signer->revokePermissionTo(Execution::OPERATE);
        $retry()->assertForbidden();
    }

    public function test_direct_badges_handover_and_leave_keep_machine_and_unit_open(): void
    {
        $first = $this->worker('70000001');
        $second = $this->worker('70000002');
        $unit = $this->unit('TERMINAL-HANDOVER');
        $card = Execution::card($unit);
        $this->pair();
        $badge = $this->badge('70000001', 0)->assertOk();
        $firstSession = $badge->json('worker.session_id');
        $this->badge('70000001', 0)->assertOk()->assertJsonPath('status', 'debounced');
        $this->scan($unit->serial_no, $firstSession)->assertOk()->assertJsonPath('status', 'started');
        $secondBadge = $this->badge('70000002', 1)->assertOk()->assertJsonPath('worker.user_id', $second->id);
        $secondSession = $secondBadge->json('worker.session_id');
        $this->scan($unit->serial_no, $firstSession)->assertConflict();
        $this->getJson('/station-terminal/work', ['X-Station-Session' => $firstSession])->assertConflict();
        $this->assertDatabaseHas('execution_time_segments', ['user_id' => $first->id, 'end_reason' => 'badge_handover']);
        $this->assertDatabaseMissing('execution_time_segments', ['user_id' => $second->id]);
        $this->getJson('/station-terminal/work', ['X-Station-Session' => $secondSession])->assertOk()
            ->assertJsonPath('job', null);
        $this->scan($unit->serial_no, $secondSession)->assertOk()->assertJsonPath('status', 'started');
        $this->scan($unit->serial_no, $secondSession)->assertOk()->assertJsonPath('status', 'duplicate');
        $this->travel(3)->seconds();
        $this->badge('70000002', $secondBadge->json('revision'))->assertOk()->assertJsonPath('status', 'left')->assertJsonPath('worker', null);
        $this->assertDatabaseHas('execution_time_segments', ['user_id' => $second->id, 'end_reason' => 'badge_leave']);
        $this->assertDatabaseHas('execution_time_runs', ['state' => 'active']);
        $this->assertDatabaseHas('execution_time_segments', ['user_id' => null, 'ended_at' => null]);
        $this->assertDatabaseHas('execution_passes', ['card_id' => $card->id, 'finished_at' => null]);
    }

    public function test_refresh_does_not_restore_a_premature_finish_request_and_final_scan_replay_is_scoped(): void
    {
        $worker = $this->worker('70000006');
        $unit = $this->unit('TERMINAL-CANCEL-FINISH', true);
        $card = Execution::card($unit);
        app(UnitLabelService::class)->recordPreparation($unit, $card, Execution::plan($card->release_id)['steps'][0],
            (string) Str::uuid(), $this->station->id, $worker);
        $this->pair();
        $session = $this->badge('70000006', 0)->assertOk()->json('worker.session_id');
        $headers = ['X-Station-Session' => $session];
        $this->scan($unit->serial_no, $session)->assertJsonPath('status', 'started');
        $this->travel(2)->seconds();
        $job = $this->assertNotReady($this->scan($unit->serial_no, $session));
        $focus = ['unit' => $unit->id, 'step' => $job['step'], 'cycle' => $job['cycle'], 'release' => $job['release']];

        app(UnitProductionService::class)->recordStationActions($unit, $job['step'], $this->station->id, ['confirm_fixture'], [], $worker);
        $this->getJson('/station-terminal/work?'.http_build_query($focus), $headers)->assertOk()
            ->assertJsonPath('job.finish_requested', false)->assertJsonPath('job.next.kind', 'finish');
        $this->assertDatabaseHas('execution_passes', ['card_id' => $card->id, 'finished_at' => null]);

        $this->postJson('/station-terminal/action', $focus + ['kind' => 'cancel_finish', 'operation' => (string) Str::uuid()], $headers)
            ->assertUnprocessable()->assertJsonValidationErrors('execution');
        $this->postJson('/station-terminal/action', $focus + ['kind' => 'continue', 'operation' => (string) Str::uuid()], $headers)
            ->assertUnprocessable();
        $this->assertDatabaseHas('execution_passes', ['card_id' => $card->id, 'finished_at' => null]);
        $this->travel(2)->seconds();
        $operation = (string) Str::uuid();
        $this->scan($unit->serial_no, $session, $operation)->assertOk()->assertJsonPath('status', 'completed');
        $this->scan($unit->serial_no, $session, $operation)->assertOk()->assertJsonPath('status', 'completed')
            ->assertJsonPath('replayed', true);
        DB::table('execution_passes')->where('card_id', $card->id)->where('step_no', 1)->update(['invalidated_at' => now()]);
        DB::table('execution_cards')->where('id', $card->id)->update(['cycle' => 2]);
        $this->scan($unit->serial_no, $session, $operation)->assertForbidden();
    }

    public function test_station_skips_shortage_and_requires_sn_rescan_after_binding_the_last_lot(): void
    {
        $worker = $this->worker('70000003');
        $shortage = $this->unit('MATERIAL-SHORT', material: true, priority: 9);
        $ready = $this->unit('MATERIAL-READY', material: true);
        $card = Execution::card($ready);
        $lot = MaterialLot::factory()->create(['material_id' => $this->fixture['material']->id, 'lot_number' => 'TERMINAL-LOT',
            'status' => MaterialLot::STATUS_RELEASED, 'extra_data' => ['revision' => 'A']]);
        $stock = StockDocument::factory()->posted()->create(['work_order_id' => $ready->work_order_id]);
        DB::table('execution_transfers')->insert(['work_order_id' => $ready->work_order_id, 'release_id' => $card->release_id,
            'material_lot_id' => $lot->id, 'stock_document_id' => $stock->id, 'quantity' => 1, 'reference' => 'TERM-SIGNED',
            'issued_by' => $this->admin->id, 'signed_by' => $worker->id, 'signed_at' => now(), 'created_at' => now()]);

        $this->pair();
        $session = $this->badge('70000003', 0)->assertOk()->json('worker.session_id');
        $this->getJson('/station-terminal/work', ['X-Station-Session' => $session])->assertOk()->assertJsonPath('job', null);
        $this->scan($shortage->serial_no, $session)->assertUnprocessable()->assertJsonValidationErrors('execution');
        $this->scan($ready->serial_no, $session)->assertOk()->assertJsonPath('status', 'started')->assertJsonPath('job.next.kind', 'material')
            ->assertJsonPath('job.next.name', '扫描物料批次')->assertJsonPath('job.next.materials.0.tracking_type', 'batch')
            ->assertJsonPath('job.next.materials.0.bound_identifiers', []);
        $this->travel(2)->seconds();
        $job = $this->assertNotReady($this->scan($ready->serial_no, $session));
        $lotScan = ['operation' => (string) Str::uuid(), 'code' => $lot->lot_number,
            'unit' => $ready->id, 'step' => $job['step'], 'cycle' => $job['cycle'], 'release' => $job['release']];
        $this->postJson('/station-terminal/scan', [...$lotScan, 'code' => 'WRONG-LOT'], ['X-Station-Session' => $session])->assertUnprocessable();
        $this->postJson('/station-terminal/scan', $lotScan, ['X-Station-Session' => $session])
            ->assertOk()->assertJsonPath('status', 'material_saved')->assertJsonPath('job.next.kind', 'finish');
        $this->postJson('/station-terminal/scan', $lotScan, ['X-Station-Session' => $session])
            ->assertOk()->assertJsonPath('replayed', true);
        $this->assertDatabaseHas('execution_passes', ['card_id' => $card->id, 'finished_at' => null]);
        $this->scan($ready->serial_no, $session)->assertOk()->assertJsonPath('status', 'completed')->assertJsonPath('job', null);
        $this->assertDatabaseHas('serial_unit_components', ['serial_unit_id' => $ready->id, 'material_lot_id' => $lot->id,
            'bound_by_id' => $worker->id, 'workstation_id' => $this->station->id]);
        $this->assertDatabaseHas('execution_passes', ['card_id' => $card->id, 'finished_by' => $worker->id]);
        $this->assertDatabaseCount('serial_unit_components', 1);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_only_the_purchased_core_part_sn_is_required_even_when_the_consumable_is_unissued(bool $issueConsumable): void
    {
        $worker = $this->worker('70000031')->givePermissionTo(Execution::MATERIAL_SIGN);
        [$order, $voucher, $core, $general] = $this->issuePartsOrder('factory_consumable', $issueConsumable);
        $coreRow = ['material_id' => $core->id, 'supply_mode' => 'factory_bind', 'is_consumable' => false, 'tracking_type' => 'serial'];
        $generalRow = ['material_id' => $general->id, 'supply_mode' => 'factory_consumable', 'is_consumable' => true, 'tracking_type' => 'batch'];
        $this->asPersonalUser($this->fixture['users']['receiving'])->getJson("/api/mes/v1/warehouse/vouchers/{$voucher->id}")
            ->assertOk()->assertJsonCount(2, 'data.lines')->assertJson(['data' => ['lines' => [$coreRow, $generalRow]]])
            ->assertJsonPath('data.lines.1.qty_requested', '2.0000');
        $this->actingAsGuest();

        $this->pair();
        $session = $this->badge('70000031', 0)->assertOk()->json('worker.session_id');
        $headers = ['X-Station-Session' => $session];
        $this->getJson('/station-terminal/material-sign/queue', $headers)->assertOk()
            ->assertJsonPath('pending_count', $issueConsumable ? 2 : 1)
            ->assertJson(['vouchers' => [['items' => $issueConsumable ? [$coreRow, $generalRow] : [$coreRow]]]]);
        foreach ($issueConsumable ? ['PUMP-LOT', 'SCREW-LOT'] : ['PUMP-LOT'] as $lot) {
            $this->postJson('/station-terminal/material-sign/scan', ['operation' => (string) Str::uuid(), 'code' => $lot], $headers)
                ->assertOk()->assertJsonPath('status', 'signed');
        }
        $this->assertSame($issueConsumable ? '2.0000' : '0.0000', $voucher->lines()->where('material_id', $general->id)->sole()->qty_received);
        $unit = app(UnitProductionService::class)->launch($order, '', $worker, $this->station->id, 'CORE-UNIT-01', (string) Str::uuid());
        $started = $this->scan($unit->serial_no, $session)->assertOk()->assertJsonPath('status', 'started')
            ->assertJsonPath('job.next.kind', 'material')->assertJsonPath('job.next.name', '扫描核心件 SN')
            ->assertJsonCount(1, 'job.materials')->assertJsonCount(1, 'job.next.materials')
            ->assertJsonPath('job.materials.0.id', $core->id)->assertJsonPath('job.materials.0.name', $core->name)
            ->assertJsonPath('job.materials.0.tracking_type', 'serial')->assertJsonPath('job.materials.0.bound_identifiers', []);
        $this->assertSame($started->json('job.materials'), $started->json('job.next.materials'));
        $focus = $started->json('job');
        $scan = fn (string $code) => [
            'operation' => (string) Str::uuid(), 'code' => $code, 'unit' => $unit->id,
            'step' => $focus['step'], 'cycle' => $focus['cycle'], 'release' => $focus['release'],
        ];
        $this->postJson('/station-terminal/scan', $scan('SCREW-LOT'), $headers)->assertUnprocessable()
            ->assertJsonPath('errors.execution.0', '此物料无须逐台扫码安装。');
        $this->postJson('/station-terminal/scan', $scan('PUMP-LOT'), $headers)->assertUnprocessable()
            ->assertJsonPath('errors.execution.0', '序列号物料须逐件扫描已登记的零件 SN。');
        $this->assertDatabaseCount('serial_unit_components', 0);
        $bind = $scan('PUMP-SN-01');
        $this->postJson('/station-terminal/scan', $bind, $headers)->assertOk()->assertJsonPath('status', 'material_saved')
            ->assertJsonCount(1, 'job.materials')->assertJsonPath('job.materials.0.bound_identifiers', ['PUMP-SN-01'])
            ->assertJsonPath('job.materials.0.installed', 1)->assertJsonPath('job.next.kind', 'finish');
        $this->postJson('/station-terminal/scan', $bind, $headers)->assertOk()->assertJsonPath('replayed', true);
        $component = $unit->components()->sole();
        $this->assertSame(SerialUnit::where('serial_no', 'PUMP-SN-01')->sole()->id, $component->component_serial_unit_id);
        $this->assertSame('PUMP-LOT', $component->materialLot->lot_number);
        $this->travel(3)->seconds();
        $this->scan($unit->serial_no, $session)->assertOk()->assertJsonPath('status', 'completed')->assertJsonPath('job', null);
        $this->assertDatabaseHas('execution_passes', ['card_id' => Execution::card($unit)->id, 'finished_by' => $worker->id]);
    }

    public function test_manual_batch_binding_override_changes_the_mixed_prompt_as_parts_are_installed(): void
    {
        $worker = $this->worker('70000032');
        [$order, $voucher, $core, $general] = $this->issuePartsOrder('factory_bind', true);
        $vouchers = app(MaterialVoucherService::class);
        $signer = $this->fixture['users']['operator'];
        $lines = $voucher->lines->keyBy('material_id');
        $vouchers->receiveLine($voucher, $lines[$core->id], ['lot' => 'PUMP-LOT', 'quantity' => 1], $signer);
        $vouchers->receiveLine($voucher, $lines[$general->id], ['lot' => 'SCREW-LOT', 'quantity' => 2], $signer);
        $unit = app(UnitProductionService::class)->launch($order, '', $worker, $this->station->id, 'MIXED-UNIT-01', (string) Str::uuid());
        $this->pair();
        $session = $this->badge('70000032', 0)->assertOk()->json('worker.session_id');
        $job = $this->scan($unit->serial_no, $session)->assertOk()->assertJsonPath('job.next.name', '扫描核心件 SN 或物料批次')
            ->assertJsonCount(2, 'job.next.materials')->json('job');
        $headers = ['X-Station-Session' => $session];
        $focus = ['unit' => $unit->id, 'step' => $job['step'], 'cycle' => $job['cycle'], 'release' => $job['release']];
        $this->postJson('/station-terminal/scan', [
            ...$focus, 'operation' => (string) Str::uuid(), 'code' => 'PUMP-SN-01',
        ], $headers)->assertOk()->assertJsonPath('job.next.name', '扫描物料批次')
            ->assertJsonCount(1, 'job.next.materials')->assertJsonPath('job.next.materials.0.id', $general->id);
        $this->postJson('/station-terminal/action', [
            ...$focus, 'operation' => (string) Str::uuid(), 'kind' => 'material', 'code' => 'SCREW-LOT', 'quantity' => 2,
        ], $headers)->assertOk()->assertJsonPath('job.next.kind', 'finish')
            ->assertJsonPath('job.materials.0.bound_identifiers', ['PUMP-SN-01'])
            ->assertJsonPath('job.materials.1.bound_identifiers', ['SCREW-LOT']);
    }

    private function issuePartsOrder(string $generalMode, bool $issueGeneral): array
    {
        $users = $this->fixture['users'];
        $core = $this->fixture['material'];
        $core->update(['tracking_type' => 'serial']);
        $general = Material::factory()->create(['code' => 'SCREW', 'name' => '安装螺钉', 'tracking_type' => 'batch', 'unit_of_measure' => '件']);
        $design = ProcessInspectionFixture::design($this->fixture, [
            ['station' => 0, 'actions' => [['label', 'unit_label_confirm', []], ['install', 'material_bind', []], ['finish', 'finish_step', []]]],
        ]);
        $design['steps'][0]['station_id'] = $this->station->id;
        $design['bom'][0]['supply_mode'] = 'factory_bind';
        $design['bom'][] = ['id' => $general->id, 'step_id' => 'operation_1', 'revision' => 'A', 'qty' => 2, 'supply_mode' => $generalMode];
        ProcessInspectionFixture::publish($this->fixture, $design);
        $order = app(WorkOrderPlanService::class)->create([
            'order_no' => 'CORE-SN-WO', 'line_id' => $this->station->line_id, 'quantity' => 1,
        ], $this->fixture['revisions']['A'], $users['pmc'])['order'];
        $voucher = Voucher::where('work_order_id', $order->id)->where('voucher_type', Voucher::AUTO_ON_RELEASE)->sole();
        $location = ReceivingLocation::create(['warehouse_id' => $voucher->warehouse_id, 'code' => 'PARTS-BIN', 'name' => '零件库位']);
        $this->putAwayParts($core, $location, 'PUMP-LOT', 1, ['PUMP-SN-01']);
        $this->putAwayParts($general, $location, 'SCREW-LOT', 2);
        $vouchers = app(MaterialVoucherService::class);
        $lines = $voucher->lines->keyBy('material_id');
        $vouchers->issueLine($voucher, $lines[$core->id], ['lot' => 'PUMP-LOT', 'quantity' => 1], $users['receiving']);
        if ($issueGeneral) {
            $vouchers->issueLine($voucher, $lines[$general->id], ['lot' => 'SCREW-LOT', 'quantity' => 2], $users['receiving']);
        }

        return [$order, $voucher, $core, $general];
    }

    private function putAwayParts(Material $material, ReceivingLocation $location, string $lot, int $quantity, array $serials = []): void
    {
        $receiver = $this->fixture['users']['receiving'];
        $line = PurchaseOrderLine::create([
            'organization_code' => 'TEST', 'order_no' => 'PO-PARTS', 'line_no' => (string) $material->id,
            'material_id' => $material->id, 'revision' => 'A', 'supplier_code' => 'PARTS', 'ordered_qty' => $quantity, 'snapshot_at' => now(),
        ]);
        $receipt = $line->receipts()->create([
            'supplier_code' => $line->supplier_code, 'delivery_no' => 'DEL-PARTS', 'delivery_line_no' => $line->line_no,
            'material_revision' => $line->revision, 'received_qty' => $quantity, 'received_by_id' => $receiver->id, 'intake_code' => $lot,
        ]);
        app(PurchaseReceivingService::class)->putAway($receipt, $lot, $location->code, $receiver, $serials);
    }

    public function test_same_station_parallel_steps_require_one_choice_and_finish_only_the_operators_actual_step(): void
    {
        $worker = $this->worker('70000004');
        $unit = $this->unit('PARALLEL-SN', parallel: true);
        $card = Execution::card($unit);
        $this->pair();
        $session = $this->badge('70000004', 0)->assertOk()->json('worker.session_id');
        $choice = $this->scan($unit->serial_no, $session)->assertOk()->assertJsonPath('status', 'choose')->assertJsonCount(2, 'choices');
        $this->assertDatabaseCount('execution_passes', 0);
        $selection = ['code' => $unit->serial_no, 'selected_step' => 2, 'selected_cycle' => 1, 'selected_release' => $choice->json('release')];
        $this->postJson('/station-terminal/scan', $selection + ['operation' => (string) Str::uuid()],
            ['X-Station-Session' => $session])->assertOk()->assertJsonPath('status', 'started')->assertJsonPath('job.step', 2);
        $focus = ['unit' => $unit->id, 'step' => 2, 'cycle' => 1, 'release' => $choice->json('release')];
        $this->getJson('/station-terminal/work?'.http_build_query($focus), ['X-Station-Session' => $session])
            ->assertOk()->assertJsonPath('job.step', 2)->assertJsonPath('job.release', $choice->json('release'));
        $this->travel(2)->seconds();
        $this->scan($unit->serial_no, $session)->assertOk()->assertJsonPath('status', 'completed')->assertJsonPath('job', null);
        $this->postJson('/station-terminal/scan', $focus + ['code' => $unit->serial_no, 'operation' => (string) Str::uuid()],
            ['X-Station-Session' => $session])->assertOk()->assertJsonPath('status', 'duplicate');
        $this->assertDatabaseMissing('execution_passes', ['card_id' => $card->id, 'step_no' => 1]);
        $this->postJson('/station-terminal/scan', ['step' => 1] + $focus + ['code' => $unit->serial_no, 'operation' => (string) Str::uuid()],
            ['X-Station-Session' => $session])->assertOk()->assertJsonPath('status', 'started')->assertJsonPath('job.step', 1);
        $this->scan($unit->serial_no, $session)->assertOk()->assertJsonPath('status', 'duplicate');
        $this->travel(2)->seconds();
        $this->postJson('/station-terminal/scan', $selection + ['operation' => (string) Str::uuid()],
            ['X-Station-Session' => $session])->assertUnprocessable();
        $this->assertDatabaseHas('execution_passes', ['card_id' => $card->id, 'step_no' => 2, 'finished_by' => $worker->id]);
        $this->assertDatabaseHas('execution_passes', ['card_id' => $card->id, 'step_no' => 1, 'finished_at' => null]);
        $this->assertDatabaseHas('execution_cards', ['id' => $card->id, 'completed_at' => null]);
    }

    public function test_station_terminal_accepts_same_lot_until_full_and_rejects_the_third_scan(): void
    {
        $worker = $this->worker('70000023');
        $unit = $this->unit('DUPLICATE-LOT-UNIT', material: true);
        $card = Execution::card($unit);
        $plan = Execution::plan($card->release_id);
        $plan['bom'][0]['qty'] = 2;
        DB::table('execution_releases')->where('id', $card->release_id)->update(['plan' => Execution::json($plan)]);
        $lot = MaterialLot::factory()->create(['material_id' => $this->fixture['material']->id, 'lot_number' => 'P2-A-M02',
            'status' => MaterialLot::STATUS_RELEASED, 'extra_data' => ['revision' => 'A']]);
        $stock = StockDocument::factory()->posted()->create(['work_order_id' => $unit->work_order_id]);
        DB::table('execution_transfers')->insert(['work_order_id' => $unit->work_order_id, 'release_id' => $card->release_id,
            'material_lot_id' => $lot->id, 'stock_document_id' => $stock->id, 'quantity' => 2, 'reference' => 'DUPLICATE-SCAN',
            'issued_by' => $this->admin->id, 'signed_by' => $worker->id, 'signed_at' => now(), 'created_at' => now()]);
        $this->pair();
        $session = $this->badge('70000023', 0)->assertOk()->json('worker.session_id');
        $this->scan($unit->serial_no, $session)->assertOk()->assertJsonPath('status', 'started');
        $scan = ['code' => $lot->lot_number, 'unit' => $unit->id, 'step' => 1, 'cycle' => 1, 'release' => $card->release_id];
        $headers = ['X-Station-Session' => $session];
        $first = [...$scan, 'operation' => (string) Str::uuid()];
        $this->postJson('/station-terminal/scan', $first, $headers)->assertOk()->assertJsonPath('status', 'material_saved');
        $this->postJson('/station-terminal/scan', $first, $headers)->assertOk()->assertJsonPath('replayed', true);
        $this->assertSame('1.0000', $unit->components()->installed()->sole()->quantity);
        $this->postJson('/station-terminal/scan', [...$scan, 'operation' => (string) Str::uuid()], $headers)
            ->assertOk()->assertJsonPath('status', 'material_saved');
        $this->postJson('/station-terminal/scan', [...$scan, 'operation' => (string) Str::uuid()], $headers)
            ->assertUnprocessable()->assertJsonPath('errors.execution.0', '该物料在本工序已绑齐或将超出 BOM 需求量，请勿重复扫描。');
        $this->assertSame(2.0, (float) $unit->components()->installed()->sum('quantity'));
    }

    public function test_work_codes_do_not_spend_or_depend_on_the_badge_guess_quota(): void
    {
        $this->worker('70000009');
        $unit = $this->unit('TERMINAL-WORK-CODE');
        $this->pair();
        $session = $this->badge('70000009', 0)->assertOk()->json('worker.session_id');
        $this->travel(61)->seconds();

        for ($scan = 0; $scan < 95; $scan++) {
            $this->badge($unit->serial_no, 1)->assertOk()->assertJsonPath('status', 'not_badge');
        }
        for ($scan = 0; $scan < 21; $scan++) {
            $this->badge($unit->serial_no, 0)->assertConflict()->assertJsonPath('revision', 1);
        }
        for ($attempt = 0; $attempt < 20; $attempt++) {
            $this->badge('PA-U-'.str_pad((string) $attempt, 26, '0', STR_PAD_LEFT), 1)
                ->assertOk()->assertJsonPath('status', 'not_badge');
        }
        $this->badge('INVALID-20', 1)->assertTooManyRequests();
        $this->badge('70000009', 1)->assertTooManyRequests();
        $this->badge($unit->serial_no, 0)->assertConflict()->assertJsonPath('revision', 1);
        $this->badge($unit->serial_no, 1)->assertOk()->assertJsonPath('status', 'not_badge')
            ->assertJsonPath('worker.session_id', $session);
        $this->scan($unit->serial_no, $session)->assertOk()->assertJsonPath('status', 'started');
    }

    public function test_scan_validation_accepts_128_characters_and_rejects_129(): void
    {
        $worker = $this->worker('70000010');
        $serial = str_pad('TERMINAL-LONG-', 128, '7');
        $unit = $this->unit($serial, label: true);
        $card = Execution::card($unit);
        Execution::claim($unit, $serial);
        app(UnitLabelService::class)->recordPreparation($unit, $card, Execution::plan($card->release_id)['steps'][0],
            (string) Str::uuid(), $this->station->id, $worker);
        $this->pair();
        $session = $this->badge('70000010', 0)->assertOk()->json('worker.session_id');

        $this->badge($serial, 1)->assertOk()->assertJsonPath('status', 'not_badge');
        $this->scan($serial, $session)->assertOk()->assertJsonPath('status', 'started')->assertJsonPath('job.unit', $unit->id);
        $this->assertDatabaseHas('execution_unit_labels', ['card_id' => $card->id, 'serial_no' => $serial, 'confirmed_by' => $worker->id]);
        $this->scan($serial.'7', $session)->assertUnprocessable()->assertJsonValidationErrors('code');
    }

    public function test_recent_scans_from_an_earlier_cycle_do_not_debounce_the_current_cycle(): void
    {
        $worker = $this->worker('70000011');
        $unit = $this->unit('TERMINAL-CURRENT-CYCLE');
        $this->pair();
        $session = $this->badge('70000011', 0)->assertOk()->json('worker.session_id');
        $card = Execution::card($unit);
        DB::table('execution_cards')->where('id', $card->id)->update(['cycle' => 2]);
        DB::table('station_terminal_presentations')->insert([
            'workstation_id' => $this->station->id, 'card_id' => $card->id, 'step_no' => 1, 'cycle' => 1,
            'scanned_at' => now(), 'session_hash' => hash('sha256', $session), 'user_id' => $worker->id,
        ]);

        $this->scan($unit->serial_no, $session)->assertOk()->assertJsonPath('status', 'started')->assertJsonPath('job.cycle', 2);
        $this->scan($unit->serial_no, $session)->assertOk()->assertJsonPath('status', 'duplicate');
    }

    public function test_the_finish_scan_is_debounced_when_remaining_work_is_at_another_station(): void
    {
        $worker = $this->worker('70000012');
        $secondStation = Workstation::factory()->create(['line_id' => $this->station->line_id]);
        $unit = $this->unit('TERMINAL-NEXT-STATION', secondStation: $secondStation);
        $this->pair();
        $session = $this->badge('70000012', 0)->assertOk()->json('worker.session_id');
        $this->scan($unit->serial_no, $session)->assertOk()->assertJsonPath('status', 'started');

        $finishedAt = now()->addSeconds(2)->setMicrosecond(990000);
        $this->travelTo($finishedAt);
        $card = Execution::card($unit);
        $finishId = (string) Str::uuid();
        $duplicateId = (string) Str::uuid();
        $this->scan($unit->serial_no, $session, $finishId)->assertOk()->assertJsonPath('status', 'completed');
        $this->scan($unit->serial_no, $session, $duplicateId)->assertOk()->assertJsonPath('status', 'duplicate')
            ->assertJsonPath('focus.step', 1)->assertJsonPath('focus.cycle', 1)->assertJsonPath('focus.release', (int) $card->release_id);
        $this->scan($unit->serial_no, $session, $duplicateId)->assertOk()->assertJsonPath('replayed', true);
        $this->assertDatabaseHas('execution_cards', ['id' => $card->id, 'completed_at' => null]);

        // Older barcode-only receipts carry the unit but no operation focus.
        foreach ([$finishId, $duplicateId] as $operation) {
            $receipt = DB::table('station_terminal_work_receipts')->where('operation_id', $operation);
            $result = json_decode($receipt->value('result'), true, flags: JSON_THROW_ON_ERROR);
            unset($result['focus'], $result['station_claim']);
            $receipt->update(['result' => Execution::json($result)] + ($operation === $finishId
                ? ['created_at' => $finishedAt->copy()->addMilliseconds(20)->toDateTimeString()] : []));
            $this->scan($unit->serial_no, $session, $operation)->assertOk()->assertJsonPath('replayed', true);
        }
        $key = ['card_id' => $card->id, 'step_no' => 1, 'cycle' => 1];
        $this->assertDatabaseHas('execution_passes', $key + ['finished_at' => $finishedAt->toDateTimeString()]);
        $ambiguousPass = DB::table('execution_passes')->insertGetId([
            'card_id' => $card->id, 'step_no' => 2, 'cycle' => 1, 'finished_by' => $worker->id,
            'finished_at' => $finishedAt->copy()->addMilliseconds(20)->toDateTimeString(),
        ]);
        $this->scan($unit->serial_no, $session, $finishId)->assertForbidden();
        DB::table('execution_passes')->where('id', $ambiguousPass)->delete();
        $claim = DB::table('execution_station_claims')->where($key);
        $claim->update(['workstation_id' => $secondStation->id]);
        $this->scan($unit->serial_no, $session, $finishId)->assertForbidden();
        $this->scan($unit->serial_no, $session, $duplicateId)->assertForbidden();
        $claim->update(['workstation_id' => $this->station->id]);
        DB::table('execution_passes')->where($key)->update(['invalidated_at' => now()]);
        $this->scan($unit->serial_no, $session, $finishId)->assertForbidden();
        $this->scan($unit->serial_no, $session, $duplicateId)->assertForbidden();
    }

    public function test_temporary_shift_assignment_allows_station_work_until_its_original_expiry(): void
    {
        $worker = $this->worker('70000005');
        $worker->lines()->detach($this->fixture['line']->id);
        $unit = $this->unit('BORROWED-SN');
        $this->pair();
        $this->badge('70000005', 0)->assertOk()->assertJsonPath('status', 'not_badge');
        Shift::create(['line_id' => $this->station->line_id, 'name' => 'Support shift', 'code' => 'TERM-SUP',
            'start_time' => '08:00', 'end_time' => '10:10', 'is_active' => true]);
        app(ShiftSupport::class)->grant($this->admin, $this->station->line_id, $worker->id, 'Synthetic temporary assignment');
        $session = $this->badge('70000005', 0)->assertOk()->json('worker.session_id');
        $this->getJson('/station-terminal/work', ['X-Station-Session' => $session])->assertOk()->assertJsonPath('job', null);
        $this->scan($unit->serial_no, $session)->assertOk()->assertJsonPath('status', 'started');
        $this->travel(10)->minutes();
        $this->scan($unit->serial_no, $session)->assertUnauthorized();
        $this->assertDatabaseHas('execution_time_segments', ['user_id' => $worker->id, 'end_reason' => 'shift_end',
            'ended_at' => now()->toDateTimeString()]);
        $this->assertDatabaseHas('execution_passes', ['card_id' => Execution::card($unit)->id, 'finished_at' => null]);
        $this->assertFalse($worker->lines()->whereKey($this->station->line_id)->exists());
    }

    private function assertNotReady(TestResponse $response): array
    {
        $response->assertOk()->assertJsonPath('status', 'not_ready')->assertJsonPath('job.finish_requested', false);
        $this->assertNotEmpty($response->json('blockers'));

        return $response->json('job');
    }

    private function worker(string $badge): User
    {
        $person = Worker::factory()->create();
        $user = User::factory()->operator()->create(['worker_id' => $person->id]);
        $user->givePermissionTo(Execution::OPERATE);
        $user->lines()->attach($this->fixture['line']);
        DB::table('execution_qualifications')->insert(['user_id' => $user->id, 'workstation_id' => $this->station->id,
            'assigned_by' => $this->admin->id, 'approved_by' => $this->admin->id, 'valid_until' => today()->addDay()]);
        app(StationBadgeAccess::class)->assign($this->admin, $user->id, $badge);

        return $user;
    }

    private function pair(): string
    {
        $token = bin2hex(random_bytes(32));
        StationTerminal::create(['workstation_id' => $this->station->id, 'tenant_id' => $this->station->line->tenant_id,
            'token_hash' => hash('sha256', $token), 'bound_at' => now()]);
        $this->withCredentials()->withCookie(StationBadgeAccess::COOKIE, $token);

        return $token;
    }

    private function badge(string $code, int $revision): TestResponse
    {
        return $this->postJson('/station-terminal/badge', ['code' => $code, 'revision' => $revision, 'intent' => 'auto']);
    }

    private function scan(string $code, string $session, ?string $operation = null): TestResponse
    {
        return $this->postJson('/station-terminal/scan', ['code' => $code, 'operation' => $operation ?? (string) Str::uuid()],
            ['X-Station-Session' => $session]);
    }

    private function unit(string $serial, bool $label = false, bool $material = false, int $priority = 1, bool $parallel = false, ?Workstation $secondStation = null): SerialUnit
    {
        $revision = $this->fixture['revisions']['A'];
        $order = WorkOrder::factory()->inProgress()->create(['line_id' => $this->station->line_id,
            'product_type_id' => $revision->product_type_id, 'product_revision_id' => $revision->id, 'planned_qty' => 1, 'priority' => $label ? 5 : $priority]);
        $step = ['number' => 1, 'name' => '工位测试', 'station' => $this->station->id, 'stations' => [$this->station->id],
            'critical' => false, 'timed' => true, 'test' => false, 'sop' => false, 'instruction' => '核对夹具。', 'ipqc_every' => 0, 'checks' => []];
        if ($label) {
            $step['id'] = 'station_test';
            $step['actions'] = [
                ['id' => 'label', 'kind' => 'unit_label_confirm', 'name' => '实物回扫', 'parameters' => []],
                ['id' => 'timed', 'kind' => 'timed_operation', 'name' => '登记计时', 'parameters' => []],
                ['id' => 'confirm_fixture', 'kind' => 'check_item', 'name' => '核对夹具', 'parameters' => ['label' => '核对夹具']],
                ['id' => 'finish', 'kind' => 'finish_step', 'name' => '完工', 'parameters' => []],
            ];
        }
        $bom = $material ? [['id' => $this->fixture['material']->id, 'code' => $this->fixture['material']->code,
            'revision' => 'A', 'qty' => 1, 'step' => 1]] : [];
        $plan = ['steps' => [$step], 'bom' => $bom, 'fqc' => []];
        if ($parallel || $secondStation) {
            $nextStation = $secondStation?->id ?? $this->station->id;
            $plan['graph'] = ['version' => 1];
            $plan['steps'] = [[...$step, 'id' => 'first', 'depends_on' => []],
                [...$step, 'id' => 'second', 'depends_on' => [], 'number' => 2, 'name' => 'Second operation',
                    'station' => $nextStation, 'stations' => [$nextStation]]];
        }
        $release = DB::table('execution_releases')->insertGetId(['work_order_id' => $order->id, 'product_revision_id' => $revision->id,
            'version' => 1, 'created_at' => now(), 'plan' => Execution::json($plan)]);
        $order->forceFill(['execution_release_id' => $release])->saveQuietly();
        $batch = Batch::factory()->inProgress()->create(['work_order_id' => $order->id, 'target_qty' => 1]);
        foreach ($plan['steps'] as $plannedStep) {
            BatchStep::factory()->create(['batch_id' => $batch->id, 'step_number' => $plannedStep['number'], 'workstation_id' => $plannedStep['station']]);
        }
        $unit = SerialUnit::create(['work_order_id' => $order->id, 'batch_id' => $batch->id, 'psn' => $serial,
            'serial_no' => $serial, 'status' => SerialUnit::STATUS_IN_PRODUCTION]);
        DB::table('execution_cards')->insert(['work_order_id' => $order->id, 'release_id' => $release, 'batch_id' => $batch->id,
            'serial_unit_id' => $unit->id, 'ordinal' => 1, 'created_at' => now()]);

        return $unit;
    }

    public function test_scanning_blocked_unit_awaiting_reinspection_retest_starts_the_retest_cycle(): void
    {
        $this->pair();
        $worker = $this->worker('70000091');
        $unit = $this->unit('RETEST-SN-01');
        $card = Execution::card($unit);
        $holdId = DB::table('execution_holds')->insertGetId([
            'batch_id' => $card->batch_id, 'card_id' => $card->id, 'kind' => 'process_inspection',
            'step_no' => 1, 'inspection_cycle' => 1, 'reason' => 'NG torque',
            'raised_by' => $this->admin->id, 'created_at' => now(),
        ]);
        DB::table('execution_reworks')->insert([
            'card_id' => $card->id, 'target_step' => 1, 'test_step' => 1,
            'inspection_hold_id' => $holdId, 'status' => 'awaiting_retest',
            'reason' => 'Retorque', 'opened_by' => $this->admin->id, 'created_at' => now(),
        ]);
        DB::table('execution_cards')->where('id', $card->id)->update(['operation_cycles' => json_encode(['1' => 2])]);
        $unit->update(['status' => SerialUnit::STATUS_BLOCKED]);

        $session = $this->badge('70000091', 0)->assertOk()->json('worker.session_id');
        $this->getJson('/station-terminal/work', ['X-Station-Session' => $session])
            ->assertOk()->assertJsonPath('job', null);
        $this->scan($unit->serial_no, $session)->assertOk()
            ->assertJsonPath('status', 'started')
            ->assertJsonPath('job.unit', $unit->id)
            ->assertJsonPath('job.cycle', 2);
    }

    public function test_desk_stays_blank_until_scanned_restores_only_own_wip_and_allows_scanning_parallel_orders(): void
    {
        $this->pair();
        $this->worker('70000092');
        $unitA = $this->unit('PAR-WO-A-01', priority: 10);
        $unitB = $this->unit('PAR-WO-B-01', priority: 1);

        $session = $this->badge('70000092', 0)->assertOk()->json('worker.session_id');
        $headers = ['X-Station-Session' => $session];

        $this->getJson('/station-terminal/work', $headers)
            ->assertOk()->assertJsonPath('job', null)->assertJsonPath('queue', []);
        $this->getJson('/station-terminal/work?order_id='.$unitB->work_order_id, $headers)
            ->assertOk()->assertJsonPath('job', null)->assertJsonPath('queue', []);

        $this->scan($unitA->serial_no, $session)->assertOk()
            ->assertJsonPath('status', 'started')->assertJsonPath('job.unit', $unitA->id);
        $this->getJson('/station-terminal/work', $headers)
            ->assertOk()->assertJsonPath('job.unit', $unitA->id)->assertJsonPath('job.mine', true)->assertJsonPath('queue', []);
        $this->travel(2)->seconds();
        $this->scan($unitA->serial_no, $session)->assertOk()
            ->assertJsonPath('status', 'completed')->assertJsonPath('job', null)->assertJsonPath('queue', []);
        $this->getJson('/station-terminal/work', $headers)->assertOk()->assertJsonPath('job', null);

        $this->scan($unitB->serial_no, $session)->assertOk()
            ->assertJsonPath('status', 'started')->assertJsonPath('job.unit', $unitB->id);
    }

    public function test_two_terminals_keep_only_their_own_scanned_wip(): void
    {
        $this->station->update(['execution_capacity' => 2]);
        $first = $this->worker('70000094');
        $second = $this->worker('70000095');
        $firstUnit = $this->unit('MULTI-WIP-1', priority: 10);
        $secondUnit = $this->unit('MULTI-WIP-2');
        $firstToken = $this->pair();
        $firstSession = $this->badge('70000094', 0)->assertOk()->json('worker.session_id');

        $firstJob = $this->scan($firstUnit->serial_no, $firstSession)->assertOk()->assertJsonPath('status', 'started')->json('job');

        $secondToken = $this->pair();
        $secondSession = $this->badge('70000095', 0)->assertOk()->json('worker.session_id');
        $this->getJson('/station-terminal/work', ['X-Station-Session' => $secondSession])->assertOk()
            ->assertJsonPath('job', null)->assertJsonPath('queue', []);
        $this->scan($secondUnit->serial_no, $firstSession)->assertConflict();
        $this->scan($secondUnit->serial_no, $secondSession)->assertOk()->assertJsonPath('status', 'started');

        $this->withCookie(StationBadgeAccess::COOKIE, $firstToken);
        $this->getJson('/station-terminal/work?order_id='.$secondUnit->work_order_id, ['X-Station-Session' => $firstSession])
            ->assertOk()->assertJsonPath('job.unit', $firstUnit->id)->assertJsonPath('job.mine', true);
        $focus = http_build_query(array_intersect_key($firstJob, array_flip(['unit', 'step', 'cycle', 'release'])));
        $this->getJson('/station-terminal/work?'.$focus, ['X-Station-Session' => $firstSession])
            ->assertOk()->assertJsonPath('job.unit', $firstUnit->id)->assertJsonPath('queue', []);
        $this->withCookie(StationBadgeAccess::COOKIE, $secondToken);
        $this->getJson('/station-terminal/work', ['X-Station-Session' => $secondSession])->assertOk()
            ->assertJsonPath('job.unit', $secondUnit->id)->assertJsonPath('job.mine', true);

        foreach ([[$firstUnit, $first], [$secondUnit, $second]] as [$unit, $actor]) {
            $pass = DB::table('execution_passes')->where('card_id', Execution::card($unit)->id)->sole();
            $run = DB::table('execution_time_runs')->where('pass_id', $pass->id)->sole();
            $this->assertDatabaseHas('execution_time_segments', ['run_id' => $run->id, 'user_id' => $actor->id, 'ended_at' => null]);
        }

        $firstTerminal = StationTerminal::where('session_id', $firstSession)->sole();
        $this->asPersonalUser($this->admin)->deleteJson('/api/mes/v1/settings/terminals/bindings/'.$firstTerminal->id)->assertOk();
        $this->postJson('/api/mes/v1/auth/logout')->assertOk();
        $this->withCookie(StationBadgeAccess::COOKIE, $firstToken)->getJson('/station-terminal/session')
            ->assertOk()->assertJsonPath('station', null);
        $this->withCookie(StationBadgeAccess::COOKIE, $secondToken)->getJson('/station-terminal/work', ['X-Station-Session' => $secondSession])
            ->assertOk()->assertJsonPath('job.unit', $secondUnit->id)->assertJsonPath('job.mine', true);
        $this->assertDatabaseHas('execution_time_segments', ['user_id' => $first->id, 'end_reason' => 'terminal_unbound']);
        $this->assertDatabaseHas('execution_time_segments', ['user_id' => $second->id, 'ended_at' => null]);
        $this->assertDatabaseCount('execution_time_runs', 2);
    }

    public function test_critical_step_checks_personal_craft_and_certification_on_command_replay(): void
    {
        $operator = $this->fixture['users']['operator'];
        $craft = DB::table('execution_crafts')->insertGetId([
            'tenant_key' => 0, 'name' => '扭矩检查', 'created_by' => $this->admin->id, 'created_at' => now(),
        ]);
        $certification = [
            'tenant_key' => 0, 'user_id' => $operator->id, 'cert_code' => 'TORQUE',
        ];
        DB::table('execution_user_certifications')->insert($certification + [
            'cert_name' => '扭矩作业证', 'valid_until' => today()->addDay()->toDateString(),
        ]);
        $unit = $this->unit('PERSONAL-CRAFT-REPLAY');
        $card = Execution::card($unit);
        $plan = Execution::plan($card->release_id);
        $plan['steps'][0] = array_replace($plan['steps'][0], [
            'critical' => true, 'craft_id' => $craft, 'required_certifications' => ['TORQUE'],
        ]);
        DB::table('execution_releases')->where('id', $card->release_id)->update(['plan' => Execution::json($plan)]);

        $grant = '/api/mes/v1/settings/user-crafts/'.$operator->id;
        $start = '/api/mes/v1/orders/execution/start';
        $work = ['unit_id' => $unit->id, 'step' => 1, 'station_id' => $this->station->id, 'serial' => $unit->serial_no, 'time_mode' => 'scan'];
        $headers = ['Idempotency-Key' => (string) Str::uuid()];

        $this->asPersonalUser($operator)->postJson($start, $work, $headers)
            ->assertUnprocessable()->assertJsonValidationErrors('execution')
            ->assertJsonPath('errors.execution.0', fn (string $error) => str_contains($error, '操作人缺少当前工序所需的小能力'));
        $this->assertDatabaseCount('execution_passes', 0);
        $this->assertDatabaseCount('execution_qualifications', 0);

        $this->asPersonalUser($this->admin)->putJson($grant, ['craft_ids' => [$craft]])->assertOk();
        $originalResponse = $this->asPersonalUser($operator)->postJson($start, $work, $headers)->assertOk();
        $this->postJson($start, $work, $headers)->assertOk()->assertExactJson($originalResponse->json());
        $this->assertDatabaseCount('station_operations', 1);

        $certification = DB::table('execution_user_certifications')->where($certification);
        $certification->update(['valid_until' => today()->subDay()->toDateString()]);
        $this->postJson($start, $work, $headers)->assertForbidden();
        $certification->update(['valid_until' => today()->addDay()->toDateString()]);
        $this->postJson($start, $work, $headers)->assertOk()->assertExactJson($originalResponse->json());

        $this->asPersonalUser($this->admin)->putJson($grant, ['craft_ids' => []])->assertOk();
        $this->asPersonalUser($operator)->postJson($start, $work, $headers)->assertForbidden();
        $this->assertDatabaseMissing('execution_user_crafts', ['user_id' => $operator->id, 'craft_id' => $craft]);
        $this->assertDatabaseCount('execution_passes', 1);
        $this->assertDatabaseCount('station_operations', 1);
    }

    public function test_personal_craft_grants_cannot_cross_tenant_boundaries(): void
    {
        $operator = $this->fixture['users']['operator'];
        $foreign = User::factory()->admin()->for(Tenant::factory())->create(['account_type' => 'user']);
        $foreignCraft = DB::table('execution_crafts')->insertGetId([
            'tenant_key' => $foreign->tenant_id, 'name' => '外组织小能力', 'created_by' => $foreign->id, 'created_at' => now(),
        ]);
        $localCraft = DB::table('execution_crafts')->insertGetId([
            'tenant_key' => 0, 'name' => '本组织小能力', 'created_by' => $this->admin->id, 'created_at' => now(),
        ]);
        $url = '/api/mes/v1/settings/user-crafts';

        $this->asPersonalUser($this->admin)->putJson("$url/$foreign->id", ['craft_ids' => [$localCraft]])->assertNotFound();
        $this->putJson("$url/$operator->id", ['craft_ids' => [$foreignCraft]])
            ->assertUnprocessable()->assertJsonValidationErrors('craft_ids');
        $this->assertDatabaseCount('execution_user_crafts', 0);

        $this->putJson("$url/$operator->id", ['craft_ids' => [$localCraft]])->assertOk();
        $this->asPersonalUser($foreign)->putJson("$url/$operator->id", ['craft_ids' => []])->assertNotFound();
        $this->assertDatabaseHas('execution_user_crafts', ['user_id' => $operator->id, 'craft_id' => $localCraft]);
    }

    private function asPersonalUser(User $user): self
    {
        $this->app['session']->flush();
        $this->app['auth']->forgetGuards();

        return $this->actingAs($user, 'web');
    }

    #[TestWith(['test_open'])]
    #[TestWith(['test_start'])]
    #[TestWith(['test_match'])]
    #[TestWith(['test_review'])]
    public function test_nonfinal_test_actions_lock_the_order_then_batch_before_the_unit(string $kind): void
    {
        $worker = $this->worker('70000094');
        $unit = $this->unit('ACTION-LOCK', parallel: true);
        $card = Execution::card($unit);
        $plan = Execution::plan($card->release_id);
        $plan['steps'][1]['depends_on'] = ['first'];
        DB::table('execution_releases')->where('id', $card->release_id)->update(['plan' => Execution::json($plan)]);
        $this->assertFalse(app(UnitProductionService::class)->shouldLockOrderForFinish($unit, 1));
        $pg = DB::getDriverName() === 'pgsql';
        $reads = [];
        DB::listen(function ($query) use (&$reads, $pg) {
            if ((! $pg || str_contains($query->sql, 'for no key update'))
                && preg_match('/^select \* from "(work_orders|batches|serial_units)"/', $query->sql, $match)) {
                $reads[] = $match[1];
            }
        });
        try {
            app(StationTerminalExecution::class)->action($this->station, $worker, Request::create('/', 'POST'),
                ['kind' => $kind, 'unit' => $unit->id, 'step' => 1, 'cycle' => 999, 'release' => $card->release_id], (string) Str::uuid());
            $this->fail('旧轮次不应继续执行');
        } catch (ValidationException $error) {
            $this->assertStringContainsString('重新扫描', $error->getMessage());
        }
        // SQLite omits FOR UPDATE and includes the initial unlocked serial lookup.
        $this->assertSame(['work_orders', 'batches', 'serial_units'], array_slice($reads, $pg ? 0 : 1, 3));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_single_operator_packs_two_units_into_one_carton_and_stores_package_at_once(bool $stack): void
    {
        $this->pair();
        $worker = $this->worker('70000093');
        $warehouse = Warehouse::factory()->finishedGoods()->create(['tenant_id' => $this->fixture['line']->tenant_id, 'is_active' => true]);
        $bin = ReceivingLocation::create(['tenant_id' => $warehouse->tenant_id, 'warehouse_id' => $warehouse->id, 'code' => 'FG-PAIR-01', 'name' => '成品库位', 'is_active' => true]);

        $revision = $this->fixture['revisions']['A'];
        $order = WorkOrder::factory()->inProgress()->create([
            'line_id' => $this->station->line_id, 'product_type_id' => $revision->product_type_id,
            'product_revision_id' => $revision->id, 'planned_qty' => 2,
        ]);
        $plan = ['steps' => [[
            'number' => 1, 'id' => 'pack', 'name' => '包装入库', 'station' => $this->station->id, 'stations' => [$this->station->id],
            'critical' => false, 'timed' => false, 'test' => false, 'sop' => false, 'ipqc_every' => 0,
            'traveler' => ['pack_to_stock' => true], 'checks' => [],
            'actions' => [['id' => 'pack_to_stock', 'kind' => 'pack_to_stock', 'name' => '包装入库', 'parameters' => []]],
        ]], 'bom' => [], 'fqc' => []];
        $release = DB::table('execution_releases')->insertGetId([
            'work_order_id' => $order->id, 'product_revision_id' => $revision->id, 'version' => 1, 'created_at' => now(), 'plan' => Execution::json($plan),
        ]);
        $order->forceFill(['execution_release_id' => $release])->saveQuietly();
        $batch = Batch::factory()->inProgress()->create(['work_order_id' => $order->id, 'target_qty' => 2]);
        BatchStep::factory()->create(['batch_id' => $batch->id, 'step_number' => 1, 'workstation_id' => $this->station->id]);

        $u1 = SerialUnit::create(['tenant_id' => $order->tenant_id, 'work_order_id' => $order->id, 'batch_id' => $batch->id, 'psn' => 'PK-TWO-1', 'serial_no' => 'PK-TWO-1', 'status' => SerialUnit::STATUS_IN_PRODUCTION]);
        $u2 = SerialUnit::create(['tenant_id' => $order->tenant_id, 'work_order_id' => $order->id, 'batch_id' => $batch->id, 'psn' => 'PK-TWO-2', 'serial_no' => 'PK-TWO-2', 'status' => SerialUnit::STATUS_IN_PRODUCTION]);
        foreach ([$u1, $u2] as $i => $u) {
            DB::table('execution_cards')->insert([
                'work_order_id' => $order->id, 'release_id' => $release, 'batch_id' => $batch->id,
                'serial_unit_id' => $u->id, 'ordinal' => $i + 1, 'fqc_at' => now(), 'fqc_by' => $this->admin->id, 'created_at' => now(),
            ]);
        }

        $session = $this->badge('70000093', 0)->assertOk()->json('worker.session_id');
        $headers = ['X-Station-Session' => $session];

        $this->scan($u1->serial_no, $session)->assertOk()->assertJsonPath('job.mine', true)->assertJsonPath('job.active', true);
        $focus1 = ['unit' => $u1->id, 'step' => 1, 'cycle' => 1, 'release' => $release];
        $carton = $this->postJson('/station-terminal/inline/packaging/cartons', ['focus' => $focus1, 'code' => 'CTN-SAME-WO'], $headers)
            ->assertCreated()->json('data.container.id');
        $this->postJson('/station-terminal/inline/packaging/scan-unit', ['focus' => $focus1, 'serial' => $u1->serial_no, 'carton_id' => $carton], $headers)
            ->assertOk()->assertJsonPath('data.package.carton_id', $carton);

        // Single operator can scan second unit of the same WO while carton is still open
        $this->scan($u2->serial_no, $session)->assertOk()->assertJsonPath('job.mine', true)->assertJsonPath('job.active', true);
        $focus2 = ['unit' => $u2->id, 'step' => 1, 'cycle' => 1, 'release' => $release];
        $this->postJson('/station-terminal/inline/packaging/scan-unit', ['focus' => $focus2, 'serial' => $u2->serial_no, 'carton_id' => $carton], $headers)
            ->assertOk()->assertJsonPath('data.package.carton_id', $carton);
        $path = '/station-terminal/inline/packaging';
        if ($stack) {
            $open = ['focus' => $focus2, 'code' => 'PAL-SAME-WO'];
            $pallet = $this->postJson("$path/pallets", $open, $headers)->assertCreated()->json('data.container.id');
            $this->postJson("$path/pallets", $open, $headers)->assertConflict()->assertJsonPath('message', '托盘码已被占用，请更换后重试。');
            $hold = DB::table('execution_holds')->insertGetId(['batch_id' => $batch->id, 'card_id' => Execution::card($u1)->id,
                'step_no' => 1, 'kind' => 'ipqc', 'reason' => '同箱复检', 'raised_by' => $this->admin->id, 'created_at' => now()]);
            $this->postJson("$path/cartons/$carton/close", ['focus' => $focus2], $headers)->assertUnprocessable()->assertJsonValidationErrors('execution');
            $this->postJson("$path/cartons/$carton/pallet", ['focus' => $focus2, 'pallet_id' => $pallet], $headers)
                ->assertUnprocessable()->assertJsonValidationErrors('execution');
            DB::table('execution_holds')->where('id', $hold)->update(['cleared_at' => now()]);
        }
        $this->postJson("/station-terminal/inline/packaging/cartons/$carton/close", ['focus' => $focus2], $headers)->assertOk();
        if ($stack) {
            $this->postJson("$path/cartons/$carton/pallet", ['focus' => $focus2, 'pallet_id' => $pallet], $headers)->assertOk();
            $material = $this->fixture['material'];
            $shortage = ExecutionUnitShortage::create(['tenant_id' => $u1->tenant_id, 'card_id' => Execution::card($u1)->id,
                'work_order_id' => $order->id, 'serial_unit_id' => $u1->id, 'step_no' => 1, 'material_id' => $material->id,
                'material_code' => $material->code, 'qty_short' => 1, 'kind' => 'missing_material', 'status' => 'open',
                'authorized_by' => $this->admin->id, 'authorized_at' => now(), 'reason' => '同托待补料']);
            $this->postJson("$path/pallets/$pallet/close", ['focus' => $focus2], $headers)->assertUnprocessable();
            $shortage->update(['status' => 'cancelled', 'cancelled_by' => $this->admin->id, 'cancelled_at' => now()]);
            $this->postJson("$path/pallets/$pallet/close", ['focus' => $focus2], $headers)->assertOk();
        }

        // Rescan u2 to set finish_requested and put away entire carton in one FG bin scan
        $this->scan($u2->serial_no, $session)->assertOk()->assertJsonPath('status', 'pending')
            ->assertJsonPath('job.finish_requested', true)->assertJsonPath('job.next.kind', 'store');
        $package = $stack ? ['pallet_id' => $pallet] : ['carton_id' => $carton];
        $this->postJson('/station-terminal/inline/packaging/put-away', ['focus' => $focus2, 'bin' => $bin->code] + $package, $headers)
            ->assertOk()->assertJsonPath('data.stock_document.status', 'posted');

        $this->assertSame(SerialUnit::STATUS_COMPLETED, $u1->refresh()->status);
        $this->assertSame(SerialUnit::STATUS_COMPLETED, $u2->refresh()->status);
        $this->assertDatabaseCount('execution_stock_units', 2);
    }
}
