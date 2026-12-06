<?php

namespace Tests\Feature;

use App\Models\SerialUnit;
use App\Models\StationTerminal;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Worker;
use App\Services\Execution\Execution;
use App\Services\Execution\InspectionSampleTemplates;
use App\Services\Execution\MobilePhotoTokenService;
use App\Services\Execution\ProcessInspectionService;
use App\Services\Execution\RouteDesignService;
use App\Services\Execution\StationBadgeAccess;
use App\Services\Execution\StationCrafts;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\ProcessInspectionFixture;
use Tests\Support\SerialExecutionFixture;
use Tests\TestCase;

class ProcessInspectionWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private const ROOT = '/operator/execution/';

    private const ACTION = 'water_refill';

    private array $fixture;

    private SerialUnit $unit;

    private int $station;

    private array $sheet;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(now()->setDate(2026, 12, 6)->setTime(10, 0));
        $this->seed(RolesAndPermissionsSeeder::class);
        Storage::fake('local');
        $this->fixture = SerialExecutionFixture::install(ProcessInspectionFixture::PASSWORD);
        $this->station = $this->fixture['stations'][1]->id;
        $this->sheet = InspectionSampleTemplates::waterRefillUnit();
        ProcessInspectionFixture::qualify($this->fixture);
    }

    public function test_required_values_and_photos_block_finish(): void
    {
        $this->launch();
        $this->record(array_slice($this->values(), 1))->assertOk()
            ->assertJsonPath('gate.missing_items.0', ['action_id' => self::ACTION, 'item_id' => 'screw_1_torque']);
        $this->finish()->assertUnprocessable()->assertJsonValidationErrors('execution');
        $this->record($this->values())->assertOk()->assertJsonCount(0, 'gate.missing_items')->assertJsonCount(2, 'gate.missing_photos');
        $this->photo('sensor_seated')->assertOk();
        $this->finish()->assertUnprocessable()->assertJsonValidationErrors('execution');
        $this->assertDatabaseMissing('execution_passes', ['step_no' => 2, 'finished_by' => $this->fixture['users']['operator']->id]);
        $this->record([['item_id' => 'screw_1_torque', 'value' => '20.01']])->assertUnprocessable();
        $this->record([['item_id' => 'sensor_orientation', 'value' => 'Unknown']])->assertUnprocessable();
        $this->record([['item_id' => 'unexpected', 'value' => 20]])->assertUnprocessable();
    }

    public function test_a_low_torque_is_ng_and_requires_its_own_photo(): void
    {
        $this->launch();
        $gate = $this->record($this->values('15.2'))->assertOk()->json('gate');
        $failure = ['action_id' => self::ACTION, 'item_id' => 'screw_1_torque'];
        $this->assertSame([$failure], $gate['ng_items']);
        $this->assertContains($failure, $gate['missing_photos']);
        $this->assertDatabaseHas(ProcessInspectionService::RESULTS, ['item_id' => 'screw_1_torque', 'numeric_value' => 15.2, 'verdict' => 'ng']);
        $this->finish()->assertUnprocessable()->assertJsonValidationErrors('execution');
    }

    public function test_signatures_require_independent_signers_and_bind_values_and_photos(): void
    {
        $this->launch();
        $this->record($this->values())->assertOk();
        $this->requiredPhotos();
        $theseRoles = $this->fixture['users'];
        $theseRoles['operator']->givePermissionTo(Execution::QUALITY);
        $this->check('mutual')->assertUnprocessable();
        $this->check('self', 'quality')->assertForbidden();
        $this->check('mutual', 'quality')->assertOk();
        $this->finish()->assertUnprocessable()->assertJsonValidationErrors('execution');
        $this->check('self')->assertOk();
        $this->record($this->values())->assertOk()->assertJsonPath('gate.ready', true);
        $this->record($this->values('21.0'))->assertOk()->assertJsonCount(2, 'gate.stale_signatures');
        $this->finish()->assertUnprocessable();
        $this->check('self')->assertOk();
        $this->finish()->assertUnprocessable();
        $this->check('mutual', 'quality')->assertOk();
        $this->photo('sensor_seated')->assertOk();
        $this->finish()->assertUnprocessable();
        $this->check('self')->assertOk();
        $this->check('mutual', 'quality')->assertOk();
        $this->finish()->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('execution_passes', ['card_id' => Execution::card($this->unit)->id, 'step_no' => 2, 'cycle' => 1,
            'finished_by' => $theseRoles['operator']->id]);
    }

    public function test_mobile_tokens_are_scoped_limited_and_only_returned_raw_once(): void
    {
        $this->launch();
        $url = '/api/v1/inspection-photos';
        $this->asRole('operator')->get('/inspection-photo')->assertOk();
        $token = $this->issueToken();
        $hash = hash('sha256', $token['token']);
        $this->assertStringEndsWith('#'.$token['token'], $token['upload_url']);
        $this->assertDatabaseHas(MobilePhotoTokenService::TABLE, ['id' => $token['id'], 'token_hash' => $hash, 'created_by' => $this->fixture['users']['operator']->id]);
        $this->assertDatabaseMissing(MobilePhotoTokenService::TABLE, ['token_hash' => $token['token']]);
        $this->actingAsGuest();
        $this->post($url, ['photo' => UploadedFile::fake()->create('not-image.txt', 2)], ['Accept' => 'application/json', 'X-Inspection-Token' => $token['token']])->assertUnprocessable();
        for ($upload = 0; $upload < $token['max_uploads']; $upload++) {
            $evidenceId = $this->post($url, ['photo' => $this->image()], ['Accept' => 'application/json', 'X-Inspection-Token' => $token['token']])
                ->assertCreated()->json('evidence.id');
        }
        $this->assertDatabaseHas(ProcessInspectionService::EVIDENCE, ['id' => $evidenceId, 'serial_unit_id' => $this->unit->id, 'item_id' => 'sensor_seated',
            'uploaded_by' => $this->fixture['users']['operator']->id, 'source' => 'mobile_qr']);
        $this->post($url, ['photo' => $this->image()], ['Accept' => 'application/json', 'X-Inspection-Token' => $token['token']])->assertTooManyRequests();

        $download = self::ROOT.'process-inspection/photos/'.$evidenceId;
        $this->getJson($download)->assertUnauthorized();
        $this->asRole('engineer')->getJson($download)->assertForbidden();
        $foreign = User::factory()->operator()->create(['tenant_id' => Tenant::factory()->create()->id, 'force_password_change' => false]);
        $foreign->givePermissionTo(Execution::OPERATE);
        $this->app['session']->flush();
        $this->app['auth']->forgetGuards();
        $this->actingAs($foreign, 'web')->getJson($download)->assertNotFound();
        $response = $this->asRole('operator')->get($download)->assertOk()->assertHeader('Content-Type', 'image/png');
        $row = DB::table(ProcessInspectionService::EVIDENCE)->find($evidenceId);
        $this->assertSame($row->sha256, hash('sha256', $response->streamedContent()));
        Storage::disk('local')->put($row->path, 'damaged');
        $this->getJson($download)->assertNotFound();

        $revoked = $this->issueToken();
        $this->action('inspection_revoke_token', ['token_id' => $revoked['id']])->assertOk();
        $expired = $this->issueToken();
        $this->travel(15)->minutes();
        $this->actingAsGuest();
        foreach ([$revoked, $expired] as $unusable) {
            $this->post($url, ['photo' => $this->image()], ['Accept' => 'application/json', 'X-Inspection-Token' => $unusable['token']])->assertGone();
        }
    }

    public function test_mutual_signature_checks_the_frozen_craft_for_badge_and_pin(): void
    {
        $supervisor = $this->fixture['users']['supervisor'];
        StationCrafts::create($supervisor, 'Inspection craft');
        $craft = DB::table('execution_crafts')->where('name', 'Inspection craft')->value('id');
        $this->sheet['mutual_craft'] = $craft;
        $this->sheet['mutual_reauth'] = true;
        $checker = $this->fixture['users']['quality'];
        $checker->givePermissionTo(Execution::OPERATE);
        $checker->update(['worker_id' => Worker::factory()->create()->id, 'pin' => Hash::make('5584')]);
        app(StationBadgeAccess::class)->assign(User::factory()->admin()->create(), $checker->id, '70000166');
        $this->launch();
        $checker->revokePermissionTo(Execution::QUALITY);
        $this->record($this->values())->assertOk();
        $this->requiredPhotos();
        $data = ['action_id' => self::ACTION, 'role' => 'mutual'];
        $badge = ['quality_method' => 'badge', 'badge_code' => '70000166'];
        $this->action('inspection_sign', [...$data, ...$badge])->assertUnprocessable();
        $permit = DB::table('execution_qualifications')->where(['user_id' => $checker->id, 'workstation_id' => $this->station])->value('id');
        StationCrafts::replace($supervisor, $permit, [$craft]);
        $this->action('inspection_sign', [...$data, ...$badge])->assertOk();
        $this->record($this->values('21.0'))->assertOk();
        $this->action('inspection_sign', [...$data, 'quality_method' => 'pin', 'quality_credential' => '5584', 'signer_id' => $checker->id])->assertOk();
        $this->assertDatabaseHas(ProcessInspectionService::SIGNATURES, ['signer_id' => $checker->id, 'method' => 'badge']);
        $this->assertDatabaseHas(ProcessInspectionService::SIGNATURES, ['signer_id' => $checker->id, 'method' => 'pin', 'invalidated_at' => null]);
    }

    public function test_rework_keeps_the_failed_measurement_and_original_photo_in_cycle_one(): void
    {
        $this->launch();
        $this->record($this->values('15.2'))->assertOk();
        $hold = $this->action('inspection_ng_hold')->assertOk()->json('hold_id');
        $this->assertDatabaseHas('execution_holds', ['id' => $hold, 'inspection_cycle' => 1, 'step_no' => 2]);
        $this->assertSame([['action_id' => self::ACTION, 'item_id' => 'screw_1_torque']],
            json_decode(DB::table('execution_holds')->find($hold)->inspection_failures, true));
        $this->assertSame(SerialUnit::STATUS_BLOCKED, $this->unit->fresh()->status);
        $release = ['serial' => $this->unit->serial_no, 'hold_id' => $hold, 'reason' => 'Verified reinspection.'];
        $this->asRole('quality')->postJson(self::ROOT.'clear-hold/signature', $release)->assertUnprocessable();
        $repair = ['serial' => $this->unit->serial_no, 'number' => 2, 'test_step' => 2, 'reason' => 'Correct screw torque.'];
        $this->postJson(self::ROOT.'rework', $repair)->assertUnprocessable();
        $id = $this->photo('screw_1_torque')->assertOk()->json('evidence.id');
        $original = DB::table(ProcessInspectionService::EVIDENCE)->find($id);
        $bytes = Storage::disk('local')->get($original->path);
        $this->asRole('quality')->post(self::ROOT.'rework', $repair)->assertRedirect()->assertSessionHasNoErrors();
        $this->asRole('operator')->post(self::ROOT.'claim', ['serial' => $this->unit->serial_no])->assertRedirect()->assertSessionHasNoErrors();
        $this->post(self::ROOT.'repair', ['serial' => $this->unit->serial_no, 'reason' => 'Retorqued the screw.'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(2, Execution::stepCycle(Execution::card($this->unit), 2));
        $this->action('inspection_record', ['action_id' => self::ACTION, 'items' => $this->values(), 'cycle' => 1])->assertUnprocessable();
        $this->record($this->values())->assertOk();
        $this->requiredPhotos();
        $this->check('self')->assertOk();
        $this->check('mutual', 'quality')->assertOk();
        $this->finish()->assertUnprocessable();
        $signature = $this->asRole('quality')->postJson(self::ROOT.'clear-hold/signature', $release)->assertOk()->json('challenge');
        $this->withCookie(config('session.cookie'), session()->getId());
        $this->post(self::ROOT.'clear-hold', [...$release, 'quality_challenge' => $signature,
            'quality_method' => 'password', 'quality_credential' => ProcessInspectionFixture::PASSWORD])->assertRedirect()->assertSessionHasNoErrors();
        unset($this->defaultCookies[config('session.cookie')]);
        $this->finish()->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('execution_reworks', ['inspection_hold_id' => $hold, 'status' => 'closed']);
        $this->assertDatabaseHas(ProcessInspectionService::RESULTS, ['cycle' => 1, 'item_id' => 'screw_1_torque', 'numeric_value' => 15.2, 'verdict' => 'ng']);
        $state = $this->getJson(self::ROOT.'process-inspection/'.$this->unit->id.'/2')->assertOk()->assertJsonPath('gate.ready', true)
            ->assertJsonPath('previous_cycles.0.cycle', 1)->assertJsonPath('previous_cycles.0.evidences.0.sha256', $original->sha256)->json();
        $this->assertNotNull($state['previous_cycles'][0]['evidences'][0]['invalidated_at']);
        $this->assertSame($bytes, Storage::disk('local')->get($original->path));
        $this->assertSame($original->sha256, hash('sha256', $bytes));
    }

    public function test_tolerance_photo_and_sign_policy_changes_need_independent_route_review(): void
    {
        $design = $this->design();
        ProcessInspectionFixture::publish($this->fixture, $design);
        $revision = $this->fixture['revisions']['A'];
        $prior = RouteDesignService::latest($revision->id);
        $url = '/operator/product-routes/'.$revision->id;
        $this->fixture['users']['engineer']->givePermissionTo(Execution::QUALITY);
        $this->asRole('engineer')->post($url.'/draft')->assertRedirect()->assertSessionHasNoErrors();
        foreach (['min' => '19.0', 'photo_policy' => 'required', 'sign_policy' => 'mutual'] as $field => $value) {
            $draft = RouteDesignService::versions($revision->id)->where('version', 0)->sole();
            $changed = $this->sheet;
            $changed['items'][0][$field] = $value;
            $design['steps'][1]['actions'][0]['parameters'] = $changed;
            $this->put($url.'/draft', ['token' => $draft->edit_token, 'design' => $design])->assertRedirect()->assertSessionHasNoErrors();
            $draft = RouteDesignService::versions($revision->id)->where('version', 0)->sole();
            $review = app(RouteDesignService::class)->inspection($revision, $draft, $this->fixture['users']['engineer']);
            $this->assertTrue($review['requires_quality']);
            $this->assertFalse($review['reviewed']);
            $this->assertNotSame($prior->quality_fingerprint, $review['fingerprint']);
            $this->postJson($url.'/publish', ['token' => $draft->edit_token])->assertUnprocessable();
        }
        $approval = ['token' => $draft->edit_token, 'fingerprint' => $review['fingerprint']];
        $this->postJson($url.'/approve', $approval)->assertUnprocessable();
        $this->asRole('quality')->post($url.'/approve', $approval)->assertRedirect()->assertSessionHasNoErrors();
        $this->asRole('engineer')->post($url.'/publish', ['token' => $draft->edit_token])->assertRedirect()->assertSessionHasNoErrors();
    }

    public function test_fixed_terminal_rescan_waits_for_inspection_and_reauthenticated_mutual_check(): void
    {
        $this->sheet['mutual_reauth'] = true;
        $this->launch();
        $operator = $this->fixture['users']['operator'];
        $admin = User::factory()->admin()->create();
        $operator->update(['worker_id' => Worker::factory()->create()->id]);
        app(StationBadgeAccess::class)->assign($admin, $operator->id, '70000533');
        $pairing = bin2hex(random_bytes(32));
        StationTerminal::create(['workstation_id' => $this->station, 'token_hash' => hash('sha256', $pairing), 'bound_at' => now()]);
        $this->actingAsGuest()->withCredentials()->withCookie(StationBadgeAccess::COOKIE, $pairing);
        $session = $this->postJson('/station-terminal/badge', ['code' => '70000533', 'revision' => 0, 'intent' => 'auto'])->assertOk()->json('worker.session_id');
        $headers = ['X-Station-Session' => $session];
        $this->postJson('/station-terminal/scan', ['code' => $this->unit->serial_no, 'operation' => (string) Str::uuid()], $headers)
            ->assertOk()->assertJsonPath('job.next.kind', 'inspection_sheet');
        $this->travel(2)->seconds();
        $job = $this->postJson('/station-terminal/scan', ['code' => $this->unit->serial_no, 'operation' => (string) Str::uuid()], $headers)
            ->assertOk()->assertJsonPath('status', 'pending')->assertJsonPath('job.finish_requested', true)->json('job');
        $common = ['unit' => $this->unit->id, 'step' => 2, 'cycle' => $job['cycle'], 'release' => $job['release'], 'action_id' => self::ACTION];
        $send = fn ($kind, $data = []) => $this->postJson('/station-terminal/action', [...$common, ...$data, 'kind' => $kind,
            'operation' => (string) Str::uuid()], $headers);
        $send('inspection_record', ['items' => $this->values()])->assertOk()->assertJsonCount(2, 'job.inspection.gate.missing_photos');
        $token = $send('inspection_issue_token', ['item_id' => 'sensor_seated'])->assertOk()->json('photo_token');
        foreach (DB::table('station_terminal_work_receipts')->pluck('result') as $receipt) {
            $this->assertStringNotContainsString($token['token'], $receipt);
        }
        $this->post('/api/v1/inspection-photos', ['photo' => $this->image()], ['Accept' => 'application/json', 'X-Inspection-Token' => $token['token']])->assertCreated();
        $this->post('/station-terminal/action', [...$common, 'kind' => 'inspection_photo', 'item_id' => 'visual_check', 'photo' => $this->image(),
            'operation' => (string) Str::uuid()], ['Accept' => 'application/json', ...$headers])->assertOk();
        $send('inspection_sign', ['role' => 'self'])->assertOk();
        $send('inspection_sign', ['role' => 'mutual'])->assertUnprocessable();
        $credentials = ['role' => 'mutual', 'quality_method' => 'password', 'signer_id' => $this->fixture['users']['quality']->id];
        $send('inspection_sign', [...$credentials, 'quality_credential' => 'invalid'])->assertUnprocessable();
        $send('inspection_sign', [...$credentials, 'quality_credential' => ProcessInspectionFixture::PASSWORD])
            ->assertOk()->assertJsonPath('status', 'completed');
        $this->assertDatabaseHas(ProcessInspectionService::SIGNATURES, ['role_type' => 'mutual', 'method' => 'password', 'signer_id' => $credentials['signer_id']]);
        $this->assertDatabaseHas('execution_passes', ['step_no' => 2, 'finished_by' => $operator->id]);
    }

    private function design(): array
    {
        return ProcessInspectionFixture::design($this->fixture, [
            ['station' => 0, 'actions' => [['label', 'unit_label_confirm', []], ['install', 'material_bind', []]]],
            ['station' => 1, 'actions' => [[self::ACTION, 'inspection_sheet', $this->sheet], ['finish', 'finish_step', []]]],
        ]);
    }

    private function launch(): void
    {
        ProcessInspectionFixture::publish($this->fixture, $this->design());
        [$order, $lot] = ProcessInspectionFixture::order($this->fixture, 'INSPECTION-WORKFLOW');
        $serial = 'INSPECTION-SN';
        $station = $this->fixture['stations'][0]->id;
        $this->asRole('operator')->post(self::ROOT.'launch', ['order_id' => $order->id, 'station_id' => $station, 'sn' => $serial,
            'request_key' => (string) Str::uuid()])->assertRedirect()->assertSessionHasNoErrors();
        $this->unit = SerialUnit::where('serial_no', $serial)->sole();
        $this->post(self::ROOT.'unit-label/'.$this->unit->id.'/confirm', ['scan' => $serial, 'station_id' => $station])->assertRedirect()->assertSessionHasNoErrors();
        $first = ['serial' => $serial, 'station_id' => $station, 'number' => 1];
        $this->post(self::ROOT.'bind', [...$first, 'lot' => $lot->lot_number, 'quantity' => 1])->assertRedirect()->assertSessionHasNoErrors();
        $this->post(self::ROOT.'finish', [...$first, 'checks' => []])->assertRedirect()->assertSessionHasNoErrors();
    }

    private function values(string $first = '20.0'): array
    {
        return [
            ['item_id' => 'screw_1_torque', 'value' => $first],
            ['item_id' => 'screw_2_torque', 'value' => 18.0],
            ['item_id' => 'screw_3_torque', 'value' => 22.0],
            ['item_id' => 'screw_4_torque', 'value' => '19.5'],
            ['item_id' => 'sensor_seated', 'value' => true],
            ['item_id' => 'sensor_orientation', 'value' => $this->sheet['items'][5]['ok_values'][0]],
            ['item_id' => 'visual_check', 'value' => true],
        ];
    }

    private function action(string $kind, array $data = [], string $role = 'operator'): TestResponse
    {
        $card = Execution::card($this->unit);
        $payload = ['kind' => $kind, 'step' => 2, 'cycle' => Execution::stepCycle($card, 2),
            'release' => $card->release_id, 'station_id' => $this->station, ...$data];
        $url = self::ROOT.'process-inspection/'.$this->unit->id;
        $this->asRole($role);

        return isset($data['photo']) ? $this->post($url, $payload, ['Accept' => 'application/json']) : $this->postJson($url, $payload);
    }

    private function record(array $values): TestResponse
    {
        return $this->action('inspection_record', ['action_id' => self::ACTION, 'items' => $values]);
    }

    private function check(string $role, string $account = 'operator'): TestResponse
    {
        return $this->action('inspection_sign', ['action_id' => self::ACTION, 'role' => $role], $account);
    }

    private function photo(string $item): TestResponse
    {
        return $this->action('inspection_photo', ['action_id' => self::ACTION, 'item_id' => $item, 'photo' => $this->image()]);
    }

    private function requiredPhotos(): void
    {
        $this->photo('sensor_seated')->assertOk();
        $this->photo('visual_check')->assertOk();
    }

    private function issueToken(): array
    {
        return $this->action('inspection_issue_token', ['action_id' => self::ACTION, 'item_id' => 'sensor_seated'])->assertOk()->json('photo_token');
    }

    private function image(): UploadedFile
    {
        return UploadedFile::fake()->image('inspection.png', 48, 32);
    }

    private function finish(): TestResponse
    {
        return $this->asRole('operator')->postJson(self::ROOT.'finish', ['serial' => $this->unit->serial_no, 'station_id' => $this->station,
            'number' => 2, 'checks' => []]);
    }

    private function asRole(string $role): self
    {
        $this->app['session']->flush();
        $this->app['auth']->forgetGuards();

        return $this->actingAs($this->fixture['users'][$role], 'web');
    }
}
