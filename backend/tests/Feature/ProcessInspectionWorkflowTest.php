<?php

namespace Tests\Feature;

use App\Models\Line;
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
use App\Services\Execution\UnitProductionService;
use App\Services\Execution\UnitQualityService;
use App\Services\Media\ImageSanitizer;
use App\Services\Traceability\ShippedUnitTrace;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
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

    public function test_signed_concession_clears_only_the_signed_ng_and_is_visible_in_shipped_trace(): void
    {
        $this->launch(['mode' => 'direct_recheck', 'allow_concession' => true]);
        $this->record($this->values('15.2'))->assertOk();
        $this->requiredPhotos();
        $this->photo('screw_1_torque')->assertOk();
        $this->check('self')->assertOk();
        $this->check('mutual', 'quality')->assertOk();
        $this->action('inspection_ng_hold')->assertOk();
        $hold = DB::table('execution_holds')->where('kind', ProcessInspectionService::HOLD_KIND)->sole();
        $this->assertSame(SerialUnit::STATUS_BLOCKED, $this->unit->fresh()->status);
        $payload = ['unit_id' => $this->unit->id, 'hold_id' => $hold->id, 'reason' => 'Approved engineering variance', 'disposition' => 'concession'];
        $clear = '/api/mes/v1/quality/holds/clear';
        $this->asRole('quality')->postJson($clear.'/signature', $payload)->assertUnprocessable()->assertJsonValidationErrors('concession_ref');
        $payload['concession_ref'] = 'CONCESSION-001';
        $this->fixture['users']['operator']->givePermissionTo(Execution::QUALITY);
        $this->asRole('operator')->getJson('/api/mes/v1/quality/holds')->assertOk()->assertJsonPath('data.0.allow_concession', false);
        $this->postJson($clear.'/signature', $payload)->assertUnprocessable();
        $signature = $this->asRole('quality')->postJson($clear.'/signature', $payload)->assertOk()->json('data.challenge');
        $this->withCredentials()->withCookie(config('session.cookie'), session()->getId());
        $credentials = ['quality_challenge' => $signature, 'quality_method' => 'password', 'quality_credential' => ProcessInspectionFixture::PASSWORD];
        $this->postJson($clear, [...$payload, ...$credentials, 'concession_ref' => 'OTHER-REF'])->assertConflict();
        $this->postJson($clear, [...$payload, ...$credentials])->assertOk()->assertJsonPath('data.hold.disposition_type', 'concession')
            ->assertJsonPath('data.hold.concession_ref', 'CONCESSION-001')->assertJsonPath('data.hold.concession_approved_by', $this->fixture['users']['quality']->id);
        unset($this->defaultCookies[config('session.cookie')]);
        $this->assertSame(SerialUnit::STATUS_IN_PRODUCTION, $this->unit->fresh()->status);
        $this->assertDatabaseHas(ProcessInspectionService::RESULTS, ['item_id' => 'screw_1_torque', 'verdict' => 'ng']);
        $this->assertTrue($this->unit->history()->get()->contains(fn ($row) => ($row->parameters['event'] ?? null) === 'concession_released'));
        $this->finish()->assertRedirect()->assertSessionHasNoErrors();

        $this->unit->update(['status' => SerialUnit::STATUS_SHIPPED, 'shipped_at' => now()]);
        $reviewer = User::factory()->create(['tenant_id' => $this->unit->tenant_id]);
        $reviewer->assignRole(ShippedUnitTrace::ROLE);
        $this->app['session']->flush();
        $this->app['auth']->forgetGuards();
        $this->actingAs($reviewer)->getJson('/api/mes/v1/after-sales/unit?serial='.$this->unit->serial_no)->assertOk()
            ->assertJsonPath('data.process_inspections.concessions.0.concession_ref', 'CONCESSION-001');
    }

    public function test_frozen_failure_routing_can_disable_concession(): void
    {
        $this->launch(['mode' => 'quality_review', 'allow_concession' => false]);
        $this->record($this->values('15.2'))->assertOk();
        $this->action('inspection_ng_hold')->assertOk();
        $hold = DB::table('execution_holds')->where('kind', ProcessInspectionService::HOLD_KIND)->sole();
        $response = $this->asRole('quality')->postJson('/api/mes/v1/quality/holds/clear/signature', [
            'unit_id' => $this->unit->id, 'hold_id' => $hold->id, 'reason' => 'Request disposition',
            'disposition' => 'concession', 'concession_ref' => 'CONCESSION-002',
        ])->assertUnprocessable();
        $this->assertStringContainsString('当前工艺不允许', $response->json('message'));
    }

    public function test_ipqc_concession_releases_only_the_signed_cycle(): void
    {
        $this->launch(['mode' => 'direct_recheck', 'allow_concession' => true]);
        $quality = app(UnitQualityService::class);
        $quality->ipqc($this->unit, 2, false, false, 'First inspection failed', $this->fixture['users']['quality'], $this->station);
        $card = Execution::card($this->unit);
        $hold = DB::table('execution_holds')->where('kind', 'ipqc')->sole();
        $this->assertFalse(UnitQualityService::ipqcAccepted($card, 2, 1));
        $this->fixture['users']['supervisor']->givePermissionTo(Execution::QUALITY);
        $this->asRole('supervisor')->getJson('/api/mes/v1/quality/holds')->assertOk()
            ->assertJsonPath('data.0.allow_concession', true)->assertJsonPath('data.0.can_standard_clear', false)
            ->assertJsonPath('data.0.guidance_stage', 'open_rework');
        $disposition = ['unit_id' => $this->unit->id, 'hold_id' => $hold->id, 'reason' => 'Approved limit variance',
            'disposition' => 'concession', 'concession_ref' => 'CONCESSION-IPQC'];
        $url = '/api/mes/v1/quality/holds/clear';
        $challenge = $this->asRole('supervisor')->postJson($url.'/signature', $disposition)->assertOk()->json('data.challenge');
        $this->withCredentials()->withCookie(config('session.cookie'), session()->getId());
        $this->postJson($url, [...$disposition, 'quality_challenge' => $challenge, 'quality_method' => 'password',
            'quality_credential' => ProcessInspectionFixture::PASSWORD])->assertOk();
        $this->assertTrue(UnitQualityService::ipqcAccepted($card, 2, 1));
        $this->assertFalse(UnitQualityService::ipqcAccepted($card, 2, 2));
        $quality->ipqc($this->unit->fresh(), 2, false, false, 'Later inspection failed', $this->fixture['users']['quality'], $this->station);
        $this->assertFalse(UnitQualityService::ipqcAccepted($card, 2, 1));
        $this->assertSame(SerialUnit::STATUS_BLOCKED, $this->unit->fresh()->status);
    }

    public function test_underscore_app_locale_and_restored_language_keep_inspection_blockers_in_chinese(): void
    {
        $appLocale = $_SERVER['APP_LOCALE'] ?? null;
        $_SERVER['APP_LOCALE'] = 'zh_CN';
        try {
            config(['app.locale' => env('APP_LOCALE')]);
        } finally {
            if ($appLocale === null) {
                unset($_SERVER['APP_LOCALE']);
            } else {
                $_SERVER['APP_LOCALE'] = $appLocale;
            }
        }
        $this->assertSame('zh_CN', config('app.locale'));
        DB::table('system_settings')->where('key', 'language')->delete();
        $this->launch();
        $this->assertSame('zh-CN', app()->getLocale());
        $this->assertSame('取消', __('Cancel'));

        $this->record($this->values('15.2'))->assertOk();
        $this->action('inspection_ng_hold')->assertOk();
        DB::table('system_settings')->updateOrInsert(['key' => 'language'], ['value' => json_encode('zh_CN')]);
        app()->setLocale('en');
        $this->getJson(self::ROOT.'process-inspection/'.$this->unit->id.'/2')->assertOk();
        $this->assertSame('zh-CN', app()->getLocale());

        $card = Execution::card($this->unit);
        $plan = Execution::plan($card->release_id);
        $step = Execution::unitStep($plan, 2);
        $step['actions'][] = ['id' => 'bind_final', 'kind' => UnitProductionService::BIND_FINAL_SN, 'parameters' => []];
        $this->unit->serial_no = null;
        $blockers = app(UnitProductionService::class)->completionBlockers($this->unit, $card, $plan, $step);
        $this->assertContains('质量人员须先解除过程检验冻结后方可继续作业。', $blockers);
        $this->assertContains('完工前须先绑定并复扫确认整机最终序列号。', $blockers);
    }

    public function test_decimal_strings_preserve_adjacent_values_and_reject_float_inputs(): void
    {
        $this->sheet['items'][0]['precision'] = 6;
        $this->sheet['items'][1] = [...$this->sheet['items'][1], 'precision' => 6, 'min' => '999999999999.999998', 'max' => '999999999999.999999'];
        $badSheet = $this->sheet;
        $badSheet['items'][0]['min'] = 17.999999;
        $this->asRole('engineer')->postJson('/operator/standard-actions', ['code' => 'FLOAT-SHEET', 'name' => 'Float sheet',
            'kind' => 'inspection_sheet', 'parameters' => $badSheet])->assertUnprocessable()->assertJsonValidationErrors('parameters.items.0.min');
        $this->launch();

        $reading = fn ($id, $value) => ['item_id' => $id, 'value' => $value];
        $this->record([$reading('screw_1_torque', 17.999999)])->assertUnprocessable()->assertJsonValidationErrors('items.0.value');
        $this->record([$reading('screw_1_torque', '17.999999'), $reading('screw_2_torque', '999999999999.999997')])
            ->assertOk()->assertJsonCount(2, 'gate.ng_items');
        $this->record([$reading('screw_1_torque', '18.000000'), $reading('screw_2_torque', '999999999999.999998')])
            ->assertOk()->assertJsonCount(0, 'gate.ng_items');
        $this->record([$reading('screw_2_torque', '999999999999.999999')])->assertOk()->assertJsonCount(0, 'gate.ng_items');
        $this->getJson(self::ROOT.'process-inspection/'.$this->unit->id.'/2')->assertOk()
            ->assertJsonFragment(['item_id' => 'screw_2_torque', 'numeric_value' => '999999999999.999999']);
    }

    public function test_note_edits_invalidate_signatures_and_preserve_measurement_authorship(): void
    {
        $this->launch();
        $this->record($this->values())->assertOk();
        $this->requiredPhotos();
        $this->check('self')->assertOk();
        $this->check('mutual', 'quality')->assertOk();
        $operator = $this->fixture['users']['operator'];
        $editor = $this->fixture['users']['quality'];
        $editor->givePermissionTo(Execution::OPERATE);
        $before = DB::table(ProcessInspectionService::RESULTS)->where('item_id', 'screw_1_torque')->sole();
        $this->travel(2)->seconds();

        $this->action('inspection_record', ['action_id' => self::ACTION, 'items' => [
            ['item_id' => 'screw_1_torque', 'value' => 20, 'note' => 'Checked the instrument label.'],
        ]], 'quality')->assertOk()->assertJsonCount(2, 'gate.stale_signatures');

        $this->assertDatabaseHas(ProcessInspectionService::RESULTS, ['id' => $before->id, 'recorded_by' => $operator->id,
            'recorded_at' => $before->recorded_at, 'note' => 'Checked the instrument label.']);
        $this->assertDatabaseHas('unit_step_history', ['serial_unit_id' => $this->unit->id, 'operator_id' => $editor->id]);
        $this->check('self', 'quality')->assertUnprocessable();
        $this->check('self')->assertOk();
    }

    public function test_missing_and_corrupted_evidence_blocks_signing_and_finishing(): void
    {
        $this->launch();
        $this->record($this->values())->assertOk();
        $this->requiredPhotos();
        $sensor = DB::table(ProcessInspectionService::EVIDENCE)->where('item_id', 'sensor_seated')->sole();
        $appearance = DB::table(ProcessInspectionService::EVIDENCE)->where('item_id', 'visual_check')->sole();
        $disk = Storage::disk('local');
        $bytes = $disk->get($sensor->path);
        $disk->delete($sensor->path);
        $this->check('self')->assertUnprocessable();
        $disk->put($sensor->path, $bytes);
        $this->check('self')->assertOk();
        $this->check('mutual', 'quality')->assertOk();
        $disk->put($appearance->path, str_repeat('x', $appearance->size_bytes));
        $this->asRole('operator')->getJson(self::ROOT.'process-inspection/'.$this->unit->id.'/2')->assertOk()
            ->assertJsonPath('gate.invalid_evidence.0.evidence_id', $appearance->id);
        $this->finish()->assertUnprocessable();
    }

    public function test_active_photo_invalidation_is_audited_and_does_not_delete_the_file(): void
    {
        $this->launch();
        $this->record($this->values())->assertOk();
        $this->requiredPhotos();
        $this->check('self')->assertOk();
        $this->check('mutual', 'quality')->assertOk();
        $photo = DB::table(ProcessInspectionService::EVIDENCE)->where('item_id', 'sensor_seated')->sole();
        $this->invalidatePhoto($photo->id, 'visual_check')->assertNotFound();
        $this->invalidatePhoto($photo->id, 'sensor_seated')->assertOk();
        $disk = Storage::disk('local');
        $this->assertSame($photo->sha256, hash('sha256', $disk->get($photo->path)));
        $event = $this->unit->history()->get()->firstWhere('parameters.event', 'inspection_evidence_invalidated');
        $this->assertSame('The photo is blurry.', $event->parameters['reason']);
        $this->assertSame($photo->id, $event->parameters['evidence_id']);
        $this->getJson(self::ROOT.'process-inspection/'.$this->unit->id.'/2')->assertOk()
            ->assertJsonCount(2, 'gate.stale_signatures')->assertJsonPath('gate.missing_photos.0.item_id', 'sensor_seated');
        $replacement = $this->photo('sensor_seated')->assertOk()->json('evidence.id');
        $this->check('self')->assertOk();
        $this->check('mutual', 'quality')->assertOk();
        $this->finish()->assertRedirect()->assertSessionHasNoErrors();
        $this->invalidatePhoto($replacement, 'sensor_seated')->assertUnprocessable();
        $this->assertDatabaseHas(ProcessInspectionService::EVIDENCE, ['id' => $replacement, 'invalidated_at' => null]);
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

    public function test_shift_handover_allows_a_co_recorder_to_sign_self_but_neither_recorder_to_countersign(): void
    {
        $this->sheet['mutual_reauth'] = false;
        $this->sheet['supervisor_sign'] = true;
        $this->launch();
        $this->fixture['users']['relief'] = $this->qualifiedPeer();
        $this->fixture['users']['other'] = $this->qualifiedPeer();
        $this->record(array_slice($this->values(), 0, 3))->assertOk();
        $this->action('inspection_record', ['action_id' => self::ACTION, 'items' => array_slice($this->values(), 3)], 'relief')->assertOk();
        $this->requiredPhotos();

        $this->webSign('other', 'self')->assertUnprocessable()->assertJsonValidationErrors('execution');
        $this->webSign('relief', 'self')->assertOk();
        $this->webSign('relief', 'self')->assertOk();
        $this->assertDatabaseCount(ProcessInspectionService::SIGNATURES, 1);
        $this->assertDatabaseHas(ProcessInspectionService::SIGNATURES, [
            'role_type' => 'self', 'signer_id' => $this->fixture['users']['relief']->id,
        ]);
        foreach (['operator', 'relief'] as $recorder) {
            $this->fixture['users'][$recorder]->givePermissionTo(Execution::SUPERVISE);
            $this->webSign($recorder, 'mutual')->assertUnprocessable()->assertJsonValidationErrors('execution');
            $this->webSign($recorder, 'supervisor')->assertForbidden();
        }
        $this->webSign('quality', 'mutual')->assertOk();
        $this->assertDatabaseHas(ProcessInspectionService::SIGNATURES, [
            'role_type' => 'mutual', 'method' => 'session', 'signer_id' => $this->fixture['users']['quality']->id,
        ]);
        $this->fixture['users']['other']->givePermissionTo(Execution::SUPERVISE);
        $this->webSign('other', 'supervisor')->assertOk()->assertJsonPath('data.gate.ready', true);
    }

    public function test_personal_mutual_password_needs_no_badge_and_blocks_supervisor_until_invalidated(): void
    {
        $this->sheet['supervisor_sign'] = true;
        $this->sheet['mutual_reauth'] = true;
        $this->launch();
        $this->record($this->values())->assertOk();
        $this->requiredPhotos();
        $checker = $this->fixture['users']['quality'];
        $checker->givePermissionTo(Execution::SUPERVISE);
        $this->webSign('quality', 'mutual')->assertUnprocessable()->assertJsonValidationErrors('execution');
        $this->webSign('quality', 'mutual', ['quality_method' => 'badge', 'badge_code' => null])
            ->assertUnprocessable()->assertJsonValidationErrors('badge_code');
        $this->webSign('quality', 'mutual', ['quality_method' => 'password'])
            ->assertUnprocessable()->assertJsonValidationErrors('quality_credential');
        $this->webSign('quality', 'mutual', ['quality_method' => 'password', 'quality_credential' => ProcessInspectionFixture::PASSWORD])->assertOk();
        $this->assertDatabaseHas(ProcessInspectionService::SIGNATURES, [
            'role_type' => 'mutual', 'method' => 'password', 'signer_id' => $checker->id,
        ]);
        $this->webSign('quality', 'supervisor')->assertForbidden();
        $this->record($this->values('21.0'))->assertOk();
        $this->webSign('quality', 'supervisor', ['badge_code' => null, 'quality_credential' => null])->assertOk();
    }

    public function test_mutual_preparation_rejects_incomplete_sheets_co_recorders_and_the_active_supervisor(): void
    {
        $this->sheet['supervisor_sign'] = true;
        $this->launch();
        $actor = $this->fixture['users']['operator'];
        $relief = $this->fixture['users']['relief'] = $this->qualifiedPeer();
        $supervisor = $this->fixture['users']['quality'];
        $supervisor->givePermissionTo(Execution::SUPERVISE);
        $admin = User::factory()->admin()->create(['tenant_id' => $actor->tenant_id]);
        app(StationBadgeAccess::class)->assign($admin, $relief->id, '70000541');
        app(StationBadgeAccess::class)->assign($admin, $supervisor->id, '70000542');
        $terminal = new StationTerminal(['workstation_id' => $this->station, 'tenant_id' => $actor->tenant_id,
            'active_user_id' => $actor->id, 'session_id' => (string) Str::uuid()]);
        $prepare = fn (string $badge) => app(ProcessInspectionService::class)->prepareTerminalMutualSignature(
            $this->unit, 2, 1, self::ACTION, $terminal, $actor, ['badge_code' => $badge]);

        $this->record(array_slice($this->values(), 0, 3))->assertOk();
        $this->action('inspection_record', ['action_id' => self::ACTION, 'items' => array_slice($this->values(), 3)], 'relief')->assertOk();
        $this->assertThrows(fn () => $prepare('70000542'), ValidationException::class, __('Complete the inspection values and verify the photos before signing.'));
        $this->requiredPhotos();
        $this->assertThrows(fn () => $prepare('70000541'), ValidationException::class, __('The mutual checker must be a different person from every recorder.'));
        $this->assertNotEmpty($prepare('70000542')['challenge']);
        $this->webSign('quality', 'supervisor')->assertOk();
        $this->assertThrows(fn () => $prepare('70000542'), fn (HttpException $error) => $error->getStatusCode() === 403
            && $error->getMessage() === __('The mutual checker must differ from the supervisor.'));
        $this->webSign('operator', 'mutual', ['quality_method' => 'badge', 'badge_code' => '70000542'])->assertForbidden();
        $this->assertDatabaseMissing(ProcessInspectionService::SIGNATURES, ['role_type' => 'mutual']);
    }

    private function webSign(string $account, string $role, array $credentials = []): TestResponse
    {
        $card = Execution::card($this->unit);

        return $this->asRole($account)->postJson('/api/mes/v1/orders/units/'.$this->unit->id.'/inspection/sign', [
            'step' => 2, 'cycle' => Execution::stepCycle($card, 2), 'release' => $card->release_id,
            'station_id' => $this->station, 'action_id' => self::ACTION, 'role' => $role, 'quality_method' => 'session', ...$credentials,
        ]);
    }

    public function test_mobile_tokens_are_scoped_limited_and_only_returned_raw_once(): void
    {
        $this->launch();
        $url = '/api/v1/inspection-photos';
        $this->asRole('operator')->get('/inspection-photo')->assertOk();
        $token = $this->issueToken();
        $hash = hash('sha256', $token['token']);
        $this->assertStringEndsWith('#token='.$token['token'], $token['upload_url']);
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
        DB::table('execution_user_crafts')->insert([
            'user_id' => $checker->id, 'craft_id' => $craft, 'assigned_by' => $supervisor->id, 'created_at' => now(),
        ]);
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
        $this->asRole('quality')->postJson(self::ROOT.'clear-hold/signature', $release)->assertUnprocessable()
            ->assertJsonPath('errors.execution.0', '请先完成返工并在工位重新检验合格后，再解除此冻结。');
        $repair = ['serial' => $this->unit->serial_no, 'number' => 2, 'test_step' => 2, 'reason' => 'Correct screw torque.'];
        $this->postJson(self::ROOT.'rework', $repair)->assertUnprocessable()
            ->assertJsonPath('errors.execution.0', '开启返工前，请先上传不合格项要求的检验照片。');
        $id = $this->photo('screw_1_torque')->assertOk()->json('evidence.id');
        $original = DB::table(ProcessInspectionService::EVIDENCE)->find($id);
        $bytes = Storage::disk('local')->get($original->path);
        Storage::disk('local')->put($original->path, 'damaged');
        $this->asRole('quality')->postJson(self::ROOT.'rework', $repair)->assertUnprocessable();
        Storage::disk('local')->put($original->path, $bytes);
        $this->asRole('quality')->post(self::ROOT.'rework', $repair)->assertRedirect()->assertSessionHasNoErrors();
        $this->asRole('operator')->post(self::ROOT.'claim', ['serial' => $this->unit->serial_no])->assertRedirect()->assertSessionHasNoErrors();
        $this->post(self::ROOT.'repair', ['serial' => $this->unit->serial_no, 'reason' => 'Retorqued the screw.'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(2, Execution::stepCycle(Execution::card($this->unit), 2));
        $this->invalidatePhoto($id, 'screw_1_torque', ['cycle' => 1])->assertUnprocessable();
        $this->invalidatePhoto($id, 'screw_1_torque')->assertNotFound();
        $this->action('inspection_record', ['action_id' => self::ACTION, 'items' => $this->values(), 'cycle' => 1])->assertUnprocessable();
        $this->record($this->values())->assertOk();
        $this->requiredPhotos();
        $this->check('self')->assertOk();
        $this->check('mutual', 'quality')->assertOk();
        $this->finish()->assertUnprocessable();
        app()->setLocale('zh-CN');
        $card = Execution::card($this->unit);
        $plan = Execution::plan($card->release_id);
        $this->assertContains('质量人员须先解除过程检验冻结后方可继续作业。',
            app(\App\Services\Execution\UnitProductionService::class)->completionBlockers($this->unit, $card, $plan, Execution::unitStep($plan, 2)));
        $this->approveReinspection($release);
        // Releases made before this migration retain their proof in the quality signature.
        DB::table('execution_reworks')->where('inspection_hold_id', $hold)->update(['inspection_release' => null]);
        $this->finish()->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('execution_reworks', ['inspection_hold_id' => $hold, 'status' => 'closed']);
        $this->assertDatabaseHas(ProcessInspectionService::RESULTS, ['cycle' => 1, 'item_id' => 'screw_1_torque', 'numeric_value' => 15.2, 'verdict' => 'ng']);
        $state = $this->getJson(self::ROOT.'process-inspection/'.$this->unit->id.'/2')->assertOk()->assertJsonPath('gate.ready', true)
            ->assertJsonPath('previous_cycles.0.cycle', 1)->assertJsonPath('previous_cycles.0.evidences.0.sha256', $original->sha256)->json();
        $this->assertNotNull($state['previous_cycles'][0]['evidences'][0]['invalidated_at']);
        $this->assertSame($bytes, Storage::disk('local')->get($original->path));
        $this->assertSame($original->sha256, hash('sha256', $bytes));
    }

    public function test_changed_reinspection_values_and_photos_require_a_new_quality_release(): void
    {
        $this->launch();
        $this->record($this->values('15.2'))->assertOk();
        $this->photo('screw_1_torque')->assertOk();
        $hold = $this->action('inspection_ng_hold')->assertOk()->json('hold_id');
        $serial = $this->unit->serial_no;
        $this->asRole('quality')->post(self::ROOT.'rework', ['serial' => $serial, 'number' => 2, 'test_step' => 2, 'reason' => 'Correct the torque.'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->asRole('operator')->post(self::ROOT.'claim', ['serial' => $serial])->assertRedirect()->assertSessionHasNoErrors();
        $this->post(self::ROOT.'repair', ['serial' => $serial, 'reason' => 'Retorqued the screw.'])->assertRedirect()->assertSessionHasNoErrors();
        // MES v2 traveler API must unlock round-2 re-inspection during awaiting_retest (not state=held).
        $this->getJson('/api/mes/v1/orders/'.$this->unit->work_order_id.'/traveler?unit_id='.$this->unit->id.'&step=2')
            ->assertOk()
            ->assertJsonPath('data.steps.1.state', 'ready')
            ->assertJsonPath('data.steps.1.reinspection', true);
        $this->record($this->values())->assertOk();
        $this->requiredPhotos();
        $this->check('self')->assertOk();
        $this->check('mutual', 'quality')->assertOk();
        $release = ['serial' => $serial, 'hold_id' => $hold, 'reason' => 'Verified reinspection.'];
        $this->approveReinspection($release);
        $work = DB::table('execution_reworks')->where('inspection_hold_id', $hold);
        $approval = json_decode((clone $work)->value('inspection_release'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertEquals(2, $approval['cycle']);
        $this->assertDatabaseHas('execution_signatures', ['id' => $approval['signature_id'], 'hold_id' => $hold]);
        $this->record($this->values())->assertOk();
        $this->assertSame('closed', (clone $work)->value('status'));

        // Exercise the finish guard independently of the ordinary mutation hooks.
        DB::table(ProcessInspectionService::RESULTS)->where(['cycle' => 2, 'item_id' => 'screw_1_torque'])->update(['note' => 'Changed after approval.']);
        $this->check('self')->assertOk();
        $this->check('mutual', 'quality')->assertOk();
        $this->finish()->assertUnprocessable()->assertJsonPath('errors.execution.0',
            '质量放行后复检记录已被修改，需由质量人员重新复核放行。');

        $this->record($this->values('21.0'))->assertOk();
        $this->assertSame('awaiting_retest', (clone $work)->value('status'));
        $this->check('self')->assertOk();
        $this->check('mutual', 'quality')->assertOk();
        $this->finish()->assertUnprocessable();
        $this->approveReinspection($release);
        $this->photo('sensor_seated')->assertOk();
        $this->assertSame('awaiting_retest', (clone $work)->value('status'));
        $this->assertDatabaseHas('execution_holds', ['id' => $hold, 'cleared_at' => null]);
        $this->check('self')->assertOk();
        $this->check('mutual', 'quality')->assertOk();
        $this->approveReinspection($release);
        $this->finish()->assertRedirect()->assertSessionHasNoErrors();
    }

    public function test_photo_decode_runs_before_the_work_transaction_and_bad_images_return_validation_errors(): void
    {
        $this->launch();
        $level = DB::transactionLevel();
        $sanitizer = new ImageSanitizer;
        $this->mock(ImageSanitizer::class)->shouldReceive('sanitize')->times(3)
            ->andReturnUsing(function (string $path) use ($level, $sanitizer) {
                $this->assertSame($level, DB::transactionLevel());

                return $sanitizer->sanitize($path);
            });
        $this->photo('sensor_seated')->assertOk();
        $this->action('inspection_photo', ['action_id' => self::ACTION, 'item_id' => 'sensor_seated',
            'photo' => $this->pngHeader(5000, 5000)])->assertUnprocessable()->assertJsonPath('errors.photo.0', 'Image exceeds the 20 megapixel limit.');
        $this->action('inspection_photo', ['action_id' => self::ACTION, 'item_id' => 'sensor_seated',
            'photo' => $this->pngHeader(20, 20)])->assertUnprocessable()->assertJsonValidationErrors('photo');
        $this->assertDatabaseCount(ProcessInspectionService::EVIDENCE, 1);
    }

    public function test_rolling_back_an_upload_after_the_evidence_write_removes_the_file(): void
    {
        $this->launch();
        $inspection = app(ProcessInspectionService::class);
        $photo = $inspection->preparePhoto($this->image());
        $actor = $this->fixture['users']['operator'];
        try {
            DB::transaction(function () use ($inspection, $photo, $actor) {
                $inspection->uploadEvidence($this->unit, 2, 1, self::ACTION, 'sensor_seated', $photo, $this->station, $actor);
                $this->assertCount(1, Storage::disk('local')->allFiles('inspection-evidence'));
                throw new RuntimeException('Simulate failure after all upload writes.');
            });
            $this->fail('The enclosing transaction should have failed.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Simulate failure after all upload writes.', $exception->getMessage());
        }
        $this->assertDatabaseCount(ProcessInspectionService::EVIDENCE, 0);
        $this->assertSame([], Storage::disk('local')->allFiles('inspection-evidence'));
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
        $checker = $this->fixture['users']['quality'];
        $checker->removeRole('Operator');
        $checker->update(['worker_id' => Worker::factory()->create()->id]);
        $this->assertSame('cdu-quality', $checker->username);
        $this->assertFalse(Execution::can($checker, Execution::OPERATE));
        $badgePath = '/api/mes/v1/settings/user-badges';
        $this->app['session']->flush();
        $this->actingAs($admin, 'web')->getJson("$badgePath?q=cdu-quality")->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.can_operate_station', false)->assertJsonPath('data.0.can_countersign', true);
        $this->postJson("$badgePath/$checker->id", ['badge_code' => '70000534'])->assertOk()
            ->assertJsonPath('data.assignment.assigned', true);
        $foreignTenant = Tenant::factory()->create();
        $foreignAdmin = User::factory()->admin()->create(['tenant_id' => $foreignTenant->id]);
        $foreignChecker = User::factory()->create(['tenant_id' => $foreignTenant->id,
            'worker_id' => Worker::factory()->create(['tenant_id' => $foreignTenant->id])->id]);
        $foreignChecker->givePermissionTo(Execution::QUALITY);
        $this->app['session']->flush();
        $this->actingAs($foreignAdmin, 'web')->postJson("$badgePath/$foreignChecker->id", ['badge_code' => '70000535'])->assertOk();
        $pairing = bin2hex(random_bytes(32));
        StationTerminal::create(['workstation_id' => $this->station, 'token_hash' => hash('sha256', $pairing), 'bound_at' => now()]);
        $this->app['session']->flush();
        $this->actingAsGuest()->withCredentials()->withCookie(StationBadgeAccess::COOKIE, $pairing);
        $this->get('/mes/terminal')->assertOk();
        $this->postJson('/station-terminal/badge', ['code' => '70000534', 'revision' => 0, 'intent' => 'enter'])->assertForbidden();
        $this->getJson('/station-terminal/session')->assertOk()->assertJsonPath('worker', null);
        $session = $this->postJson('/station-terminal/badge', ['code' => '70000533', 'revision' => 0, 'intent' => 'auto'])->assertOk()->json('worker.session_id');
        $headers = ['X-Station-Session' => $session];
        $scan = ['code' => $this->unit->serial_no, 'operation' => (string) Str::uuid()];
        $this->postJson('/station-terminal/scan', $scan, $headers)
            ->assertOk()->assertJsonPath('job.next.kind', 'inspection_sheet');
        $this->postJson('/station-terminal/scan', $scan, $headers)->assertOk()->assertJsonPath('replayed', true);
        $otherLine = Line::factory()->create(['tenant_id' => $operator->tenant_id]);
        $operator->lines()->attach($otherLine);
        $this->postJson('/station-terminal/scan', $scan, $headers)->assertForbidden()->assertJsonMissingPath('unit');
        $operator->lines()->detach($otherLine);
        $this->travel(2)->seconds();
        $early = $this->postJson('/station-terminal/scan', ['code' => $this->unit->serial_no, 'operation' => (string) Str::uuid()], $headers)
            ->assertOk()->assertJsonPath('status', 'not_ready')->assertJsonPath('job.finish_requested', false);
        $this->assertNotEmpty($early->json('blockers'));
        $job = $early->json('job');
        $common = ['unit' => $this->unit->id, 'step' => 2, 'cycle' => $job['cycle'], 'release' => $job['release'], 'action_id' => self::ACTION];
        $send = fn ($kind, $data = []) => $this->postJson('/station-terminal/action', [...$common, ...$data, 'kind' => $kind,
            'operation' => (string) Str::uuid()], $headers);
        $send('inspection_record', ['items' => $this->values()])->assertOk()->assertJsonCount(2, 'job.inspection.gate.missing_photos');
        $token = $send('inspection_issue_token', ['item_id' => 'sensor_seated'])->assertOk()->json('photo_token');
        foreach (DB::table('station_terminal_work_receipts')->pluck('result') as $receipt) {
            $this->assertStringNotContainsString($token['token'], $receipt);
        }
        $level = DB::transactionLevel();
        $sanitizer = new ImageSanitizer;
        $this->mock(ImageSanitizer::class)->shouldReceive('sanitize')->twice()
            ->andReturnUsing(function (string $path) use ($level, $sanitizer) {
                $this->assertSame($level, DB::transactionLevel());

                return $sanitizer->sanitize($path);
            });
        $this->post('/api/v1/inspection-photos', ['photo' => $this->image()], ['Accept' => 'application/json', 'X-Inspection-Token' => $token['token']])->assertCreated();
        $this->post('/station-terminal/action', [...$common, 'kind' => 'inspection_photo', 'item_id' => 'visual_check', 'photo' => $this->image(),
            'operation' => (string) Str::uuid()], ['Accept' => 'application/json', ...$headers])->assertOk();
        $send('inspection_sign', ['role' => 'self'])->assertOk();
        $send('inspection_sign', ['role' => 'mutual'])->assertUnprocessable();
        $badge = ['role' => 'mutual', 'badge_code' => '70000534'];
        $send('inspection_sign', [...$badge, 'quality_method' => 'badge'])->assertUnprocessable()->assertJsonValidationErrors('quality_challenge');
        $challengePath = '/station-terminal/inline/inspection/sign/challenge';
        $this->postJson($challengePath, [...$common, ...$badge, 'badge_code' => '70000535'], $headers)
            ->assertUnprocessable()->assertJsonValidationErrors('badge_code');
        $challenge = $this->postJson($challengePath, [...$common, ...$badge], $headers)
            ->assertOk()->json('data.challenge');
        $credentials = [...$badge, 'quality_method' => 'password', 'signer_id' => $checker->id, 'quality_challenge' => $challenge];
        $send('inspection_sign', [...$credentials, 'quality_credential' => 'invalid'])->assertUnprocessable();
        app(StationBadgeAccess::class)->revoke($admin, $checker->id);
        $send('inspection_sign', [...$credentials, 'quality_credential' => ProcessInspectionFixture::PASSWORD])
            ->assertUnprocessable()->assertJsonValidationErrors('badge_code');
        app(StationBadgeAccess::class)->assign($admin, $checker->id, $badge['badge_code']);
        $credentials['quality_challenge'] = $this->postJson($challengePath, [...$common, ...$badge], $headers)
            ->assertOk()->json('data.challenge');
        $sign = [...$common, ...$credentials, 'quality_credential' => ProcessInspectionFixture::PASSWORD,
            'kind' => 'inspection_sign', 'operation' => (string) Str::uuid()];
        $this->postJson('/station-terminal/action', $sign, $headers)->assertOk()->assertJsonPath('status', 'recorded')
            ->assertJsonPath('job.next.kind', 'finish')->assertJsonPath('job.finish_requested', false);
        $this->postJson('/station-terminal/action', $sign, $headers)->assertOk()->assertJsonPath('replayed', true);
        app(StationBadgeAccess::class)->revoke($admin, $checker->id);
        $this->postJson('/station-terminal/action', $sign, $headers)->assertUnprocessable()->assertJsonValidationErrors('badge_code');
        $this->assertDatabaseHas(ProcessInspectionService::SIGNATURES, ['role_type' => 'mutual', 'method' => 'password', 'signer_id' => $credentials['signer_id']]);
        $this->assertDatabaseHas('execution_passes', ['card_id' => Execution::card($this->unit)->id, 'step_no' => 2, 'finished_at' => null]);
        $this->postJson('/station-terminal/scan', ['code' => $this->unit->serial_no, 'operation' => (string) Str::uuid()], $headers)
            ->assertOk()->assertJsonPath('status', 'completed');
        $this->assertDatabaseHas('execution_passes', ['step_no' => 2, 'finished_by' => $operator->id]);
    }

    private function design(): array
    {
        return ProcessInspectionFixture::design($this->fixture, [
            ['station' => 0, 'actions' => [['label', 'unit_label_confirm', []], ['install', 'material_bind', []]]],
            ['station' => 1, 'actions' => [[self::ACTION, 'inspection_sheet', $this->sheet], ['finish', 'finish_step', []]]],
        ]);
    }

    private function launch(?array $failureRouting = null): void
    {
        $design = $this->design();
        if ($failureRouting !== null) {
            $design['steps'][1]['failure_routing'] = $failureRouting;
        }
        ProcessInspectionFixture::publish($this->fixture, $design);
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
            ['item_id' => 'screw_2_torque', 'value' => 18],
            ['item_id' => 'screw_3_torque', 'value' => 22],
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
        $credentials = $role === 'mutual' && $account === 'quality'
            ? ['quality_method' => 'password', 'quality_credential' => ProcessInspectionFixture::PASSWORD]
            : [];

        return $this->action('inspection_sign', ['action_id' => self::ACTION, 'role' => $role, ...$credentials], $account);
    }

    private function photo(string $item): TestResponse
    {
        return $this->action('inspection_photo', ['action_id' => self::ACTION, 'item_id' => $item, 'photo' => $this->image()]);
    }

    private function invalidatePhoto(int $evidence, string $item, array $extra = []): TestResponse
    {
        return $this->action('inspection_invalidate_photo', ['action_id' => self::ACTION, 'item_id' => $item, 'evidence_id' => $evidence,
            'reason' => 'The photo is blurry.', ...$extra]);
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

    private function pngHeader(int $width, int $height): UploadedFile
    {
        $header = 'IHDR'.pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0);

        return UploadedFile::fake()->createWithContent('header.png', "\x89PNG\r\n\x1a\n".pack('N', 13).$header.pack('N', crc32($header)));
    }

    private function approveReinspection(array $release): void
    {
        $signature = $this->asRole('quality')->postJson(self::ROOT.'clear-hold/signature', $release)->assertOk()->json('challenge');
        $this->withCookie(config('session.cookie'), session()->getId());
        $this->post(self::ROOT.'clear-hold', [...$release, 'quality_challenge' => $signature,
            'quality_method' => 'password', 'quality_credential' => ProcessInspectionFixture::PASSWORD])->assertRedirect()->assertSessionHasNoErrors();
        unset($this->defaultCookies[config('session.cookie')]);
    }

    private function finish(): TestResponse
    {
        return $this->asRole('operator')->postJson(self::ROOT.'finish', ['serial' => $this->unit->serial_no, 'station_id' => $this->station,
            'number' => 2, 'checks' => []]);
    }

    public function test_qualified_peer_operate_user_can_countersign_mutual_without_quality_role_when_craft_is_null(): void
    {
        $this->launch();
        $this->record($this->values())->assertOk();
        $this->requiredPhotos();
        $this->check('self')->assertOk();

        $peer = $this->qualifiedPeer();
        $admin = User::factory()->admin()->create(['tenant_id' => $peer->tenant_id]);
        app(StationBadgeAccess::class)->assign($admin, $peer->id, '70000999');

        $this->action('inspection_sign', [
            'action_id' => self::ACTION,
            'role' => 'mutual',
            'quality_method' => 'badge',
            'badge_code' => '70000999',
        ])->assertOk();

        $this->assertDatabaseHas(ProcessInspectionService::SIGNATURES, [
            'serial_unit_id' => $this->unit->id,
            'role_type' => 'mutual',
            'signer_id' => $peer->id,
            'method' => 'badge',
        ]);
    }

    private function qualifiedPeer(): User
    {
        $tenant = $this->fixture['users']['operator']->tenant_id;
        $peer = User::factory()->operator()->create([
            'tenant_id' => $tenant, 'worker_id' => Worker::factory()->create(['tenant_id' => $tenant])->id,
            'account_type' => 'user', 'force_password_change' => false,
        ]);
        $peer->givePermissionTo(Execution::OPERATE);
        $peer->lines()->syncWithoutDetaching([$this->fixture['line']->id]);
        DB::table('execution_qualifications')->insert([
            'user_id' => $peer->id, 'workstation_id' => $this->station,
            'assigned_by' => $this->fixture['users']['supervisor']->id,
            'approved_by' => $this->fixture['users']['engineer']->id,
            'valid_until' => today()->addMonth(),
        ]);

        return $peer;
    }

    private function asRole(string $role): self
    {
        $this->app['session']->flush();
        $this->app['auth']->forgetGuards();

        return $this->actingAs($this->fixture['users'][$role], 'web');
    }
}
