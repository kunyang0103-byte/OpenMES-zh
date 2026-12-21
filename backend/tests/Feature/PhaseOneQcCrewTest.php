<?php

namespace Tests\Feature;

use App\Models\SerialUnit;
use App\Models\StationTerminal;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Worker;
use App\Services\Execution\Execution;
use App\Services\Execution\InspectionDefinition;
use App\Services\Execution\ProcessInspectionService;
use App\Services\Execution\RouteCompiler;
use App\Services\Execution\StationBadgeAccess;
use App\Services\Execution\StepCrew;
use App\Services\Traceability\ShippedUnitTrace;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\ProcessInspectionFixture;
use Tests\Support\SerialExecutionFixture;
use Tests\TestCase;

class PhaseOneQcCrewTest extends TestCase
{
    use RefreshDatabase;

    private const ORDERS = '/api/mes/v1/orders';

    private const CERTIFICATIONS = '/api/mes/v1/settings/certifications';

    private const SHEET = 'dimensions';

    private array $fixture;

    private SerialUnit $unit;

    private int $station;

    private array $focus;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(now()->setDate(2026, 12, 10)->setTime(10, 0));
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->fixture = SerialExecutionFixture::install(ProcessInspectionFixture::PASSWORD);
        ProcessInspectionFixture::qualify($this->fixture);
        $this->station = $this->fixture['stations'][1]->id;
        $this->permit($this->person('supervisor'));
    }

    public function test_strict_boundaries_and_exact_nominal_tolerance_are_frozen_and_evaluated(): void
    {
        $this->launch([
            'title' => 'Dimensions',
            'items' => [
                $this->numeric('lower', ['min' => '2', 'min_inclusive' => false]),
                $this->numeric('upper', ['max' => '0.1', 'max_inclusive' => false]),
                $this->numeric('nominal', ['nominal' => '-0.1', 'tolerance' => '0.09']),
                $this->numeric('explicit', ['nominal' => '0.1', 'tolerance' => '0.02', 'min' => '0.09', 'required' => false]),
            ],
        ]);
        $this->record('operator', ['lower' => '2.0', 'upper' => '0.1', 'nominal' => '-0.190001'])->assertOk()
            ->assertJsonCount(3, 'data.gate.ng_items')->assertJsonPath('data.gate.ready', false)
            ->assertJsonPath('data.sheets.0.parameters.items.2.min', '-0.190000')
            ->assertJsonPath('data.sheets.0.parameters.items.2.max', '-0.010000')
            ->assertJsonPath('data.sheets.0.parameters.items.3.nominal', '0.100000')
            ->assertJsonPath('data.sheets.0.parameters.items.3.min', '0.090000')
            ->assertJsonPath('data.sheets.0.parameters.items.3.max', '0.120000');
        $this->assertDatabaseHas(ProcessInspectionService::RESULTS, ['item_id' => 'lower', 'verdict' => 'ng', 'spec_min_inclusive' => false]);
        $this->assertDatabaseHas(ProcessInspectionService::RESULTS, ['item_id' => 'upper', 'verdict' => 'ng', 'spec_max_inclusive' => false]);
        $this->finish()->assertUnprocessable();
        $this->record('operator', ['lower' => '2.01', 'upper' => '0.09', 'nominal' => '-0.19'])->assertOk()
            ->assertJsonPath('data.gate.ready', true);
        $this->finish()->assertOk();
    }

    public static function invalidLimits(): array
    {
        return [
            'exclusive equal endpoints' => [['min' => '0.1', 'max' => '0.100', 'max_inclusive' => false]],
            'reversed endpoints' => [['min' => '2', 'max' => '1']],
            'negative tolerance' => [['nominal' => '2', 'tolerance' => '-0.01']],
            'fractional float' => [['nominal' => 0.1, 'tolerance' => '0.01']],
            'derived limit exceeds precision' => [['nominal' => '999999999999.999999', 'tolerance' => '0.000001']],
        ];
    }

    #[DataProvider('invalidLimits')]
    public function test_invalid_limit_definitions_are_rejected(array $limits): void
    {
        $this->expectException(ValidationException::class);
        InspectionDefinition::freeze(['title' => 'Dimensions', 'items' => [$this->numeric('length', $limits)]]);
    }

    public function test_nominal_must_lie_inside_the_resolved_interval_including_single_sided_bounds(): void
    {
        $freeze = fn (array $limits) => InspectionDefinition::freeze([
            'title' => '尺寸', 'items' => [$this->numeric('length', $limits)],
        ]);
        foreach ([
            ['nominal' => 30, 'tolerance' => 2, 'min' => 6, 'max' => 7],
            ['nominal' => 6, 'min' => 6, 'min_inclusive' => false],
            ['nominal' => 7, 'max' => 7, 'max_inclusive' => false],
            ['nominal' => 0, 'min' => '0.000001'],
        ] as $limits) {
            $this->assertThrows(fn () => $freeze($limits), ValidationException::class, '数值型检验项的标称值必须位于上下限范围内。');
        }
        $this->assertSame('0.000000', $freeze(['nominal' => 0, 'min' => 0, 'max' => 0])['items'][0]['nominal']);
    }

    public function test_boolean_inspections_accept_only_empty_units(): void
    {
        $freeze = fn (?string $unit) => InspectionDefinition::freeze([
            'title' => '外观', 'items' => [['id' => 'surface', 'label' => '表面完好', 'type' => 'boolean', 'required' => true, 'unit' => $unit]],
        ])['items'][0];
        foreach (['', '   '] as $unit) {
            $this->assertArrayNotHasKey('unit', $freeze($unit));
        }
        $this->assertNull($freeze(null)['unit'] ?? null);
        $this->assertThrows(fn () => $freeze('N·m'), ValidationException::class, '布尔型检验项不可配置计量单位。');
    }

    public function test_legacy_fingerprint_and_explicit_default_fields_are_identical(): void
    {
        $legacy = ['title' => 'Dimensions', 'items' => [$this->numeric('length', ['min' => '2', 'max' => '3'])]];
        $defaults = $legacy;
        $defaults['supervisor_sign'] = false;
        $defaults['items'][0] += ['min_inclusive' => true, 'max_inclusive' => true, 'ipqc_verify' => false,
            'nominal' => null, 'tolerance' => null, 'standard' => null, 'method' => null, 'category' => null];
        $expected = ['items' => [['id' => 'length', 'label' => 'length', 'max' => '3.000000', 'min' => '2.000000', 'photo_policy' => 'none',
            'precision' => 6, 'required' => true, 'sign_policy' => 'none', 'type' => 'numeric']],
            'mutual_reauth' => false, 'sign_policy' => 'none', 'title' => 'Dimensions'];
        $plan = fn ($parameters) => ['fqc' => [], 'steps' => [['number' => 1, 'instruction' => '', 'checks' => [],
            'actions' => [['kind' => InspectionDefinition::KIND, 'id' => self::SHEET, 'parameters' => $parameters,
                'parallel_preassembly' => [], 'dual_sign' => []]]]]];
        $hash = RouteCompiler::qualityFingerprint($plan($expected));

        $this->assertSame($expected, InspectionDefinition::freeze($legacy));
        $this->assertSame($hash, RouteCompiler::qualityFingerprint($plan(InspectionDefinition::freeze($legacy))));
        $this->assertSame($hash, RouteCompiler::qualityFingerprint($plan(InspectionDefinition::freeze($defaults))));
        $this->assertNotSame($hash, RouteCompiler::qualityFingerprint($plan(InspectionDefinition::freeze([...$legacy, 'supervisor_sign' => true]))));
    }

    public function test_ipqc_and_supervisor_are_independent_gates_and_trace_retains_both_results(): void
    {
        $this->assertTrue(Execution::can($this->person('quality'), Execution::QUALITY));
        $this->assertFalse(Execution::can($this->person('quality'), Execution::SUPERVISE));
        $this->assertTrue(Execution::can($this->person('supervisor'), Execution::SUPERVISE));
        $this->assertFalse(Execution::can($this->person('supervisor'), Execution::QUALITY));
        $this->launch($this->verifiedSheet());
        $this->record('quality', ['length' => '2.05'], 'ipqc')->assertUnprocessable();
        $this->record('supervisor', ['length' => '2.05'], 'ipqc')->assertForbidden();
        $this->record('operator', ['length' => '2.01'])->assertOk()
            ->assertJsonPath('data.gate.missing_ipqc_items.0.item_id', 'length');
        $this->finish()->assertUnprocessable()->assertJsonPath('message', 'Required IPQC verification is missing.');
        $this->record('operator', ['length' => '2.03'], 'ipqc')->assertForbidden();
        $this->sign('operator', 'supervisor')->assertForbidden();
        $this->person('operator')->givePermissionTo(Execution::QUALITY);
        $this->record('operator', ['length' => '2.03'], 'ipqc')->assertForbidden();
        $this->record('quality', ['length' => '2'], 'ipqc')->assertOk()
            ->assertJsonPath('data.gate.ng_ipqc_items.0.inspector_role', 'ipqc')->assertJsonPath('data.items.0.numeric_value', '2.010000');
        $this->finish()->assertUnprocessable()->assertJsonPath('message', 'IPQC verification contains failed items.');
        $this->record('quality', ['length' => '2.05'], 'ipqc')->assertOk()
            ->assertJsonPath('data.ipqc_items.0.standard_text', 'SOP 2')->assertJsonPath('data.ipqc_items.0.method_tool', 'Caliper')
            ->assertJsonPath('data.ipqc_items.0.category', 'Dimensional');
        $this->sign('operator', 'self')->assertOk();
        $this->sign('operator', 'supervisor')->assertForbidden();
        $this->sign('quality', 'supervisor')->assertForbidden();
        $this->sign('quality', 'mutual')->assertOk();
        $this->finish()->assertUnprocessable();
        $this->sign('supervisor', 'supervisor', ['quality_method' => 'password', 'quality_credential' => ProcessInspectionFixture::PASSWORD])
            ->assertOk()->assertJsonPath('data.gate.ready', true)->assertJsonPath('data.signatures.2.method', 'password');
        $this->record('operator', ['length' => '2.02'])->assertOk()
            ->assertJsonCount(0, 'data.ipqc_items')->assertJsonCount(3, 'data.gate.stale_signatures');
        $this->record('quality', ['length' => '2.05'], 'ipqc')->assertOk()->assertJsonCount(1, 'data.ipqc_items');
        $this->sign('operator', 'self')->assertOk();
        $this->sign('quality', 'mutual')->assertOk();
        $this->sign('supervisor', 'supervisor')->assertOk()->assertJsonPath('data.gate.ready', true);
        $this->assertDatabaseCount(ProcessInspectionService::RESULTS, 2);
        $this->as($this->person('operator'))->getJson($this->inspectionUrl().'?step=2&action_id='.self::SHEET)->assertOk()
            ->assertJsonPath('data.items.0.recorded_by', $this->person('operator')->id)
            ->assertJsonPath('data.ipqc_items.0.recorded_by', $this->person('quality')->id)
            ->assertJsonPath('data.signatures.2.role_type', 'supervisor');
        $this->getJson($this->travelerUrl())->assertOk()->assertJsonPath('data.inspections.0.ipqc_items.0.numeric_value', '2.050000');
        $this->finish()->assertOk();
        $this->shippedTrace()->assertOk()
            ->assertJsonPath('data.process_inspections.inspection_results.0.inspector_role', 'self')
            ->assertJsonPath('data.process_inspections.ipqc_items.0.inspector_role', 'ipqc')
            ->assertJsonPath('data.process_inspections.ipqc_items.0.recorder_name', $this->person('quality')->name)
            ->assertJsonPath('data.process_inspections.ipqc_items.0.verdict', 'ok')
            ->assertJsonPath('data.process_inspections.inspection_signatures.2.role_type', 'supervisor');
    }

    public function test_certifications_upsert_and_delete_require_supervision_and_are_tenant_scoped(): void
    {
        $operator = $this->person('operator');
        $payload = ['user_id' => $operator->id, 'cert_code' => 'HOTWORK', 'cert_name' => 'Hot work', 'valid_until' => today()->toDateString()];
        $this->as($operator)->getJson(self::CERTIFICATIONS)->assertForbidden();
        $this->postJson(self::CERTIFICATIONS, $payload)->assertForbidden();
        $supervisor = $this->person('supervisor');
        $id = $this->as($supervisor)->postJson(self::CERTIFICATIONS, $payload)->assertOk()
            ->assertJsonPath('data.verified_by', $supervisor->id)->json('data.id');
        $this->postJson(self::CERTIFICATIONS, [...$payload, 'cert_no' => 'HW-001'])->assertOk()->assertJsonPath('data.id', $id);
        $this->getJson(self::CERTIFICATIONS.'?user_id='.$operator->id)->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.cert_no', 'HW-001');
        $foreignTenant = Tenant::factory()->create();
        $foreignAdmin = User::factory()->admin()->create(['tenant_id' => $foreignTenant->id, 'account_type' => 'user']);
        $terminalAccount = User::factory()->create(['tenant_id' => $supervisor->tenant_id, 'account_type' => 'workstation']);
        $this->postJson(self::CERTIFICATIONS, [...$payload, 'user_id' => $terminalAccount->id])->assertNotFound();
        $this->postJson(self::CERTIFICATIONS, [...$payload, 'user_id' => $foreignAdmin->id])->assertNotFound();
        $this->as($foreignAdmin)->getJson(self::CERTIFICATIONS)->assertOk()->assertJsonCount(0, 'data');
        $this->getJson(self::CERTIFICATIONS.'?user_id='.$operator->id)->assertNotFound();
        $this->deleteJson(self::CERTIFICATIONS.'/'.$id)->assertNotFound();
        $foreignId = $this->postJson(self::CERTIFICATIONS, [...$payload, 'user_id' => $foreignAdmin->id])->assertOk()->json('data.id');
        $this->as($supervisor)->deleteJson(self::CERTIFICATIONS.'/'.$foreignId)->assertNotFound();
        $this->deleteJson(self::CERTIFICATIONS.'/'.$id)->assertOk();
        $this->assertDatabaseMissing('execution_user_certifications', ['id' => $id]);
        $this->assertDatabaseHas('execution_user_certifications', ['id' => $foreignId, 'tenant_key' => $foreignTenant->id]);
    }

    public function test_missing_or_expired_certifications_and_distinct_crew_block_timed_work(): void
    {
        $operator = $this->person('operator');
        $colleague = $this->person('quality');
        $colleague->update(['pin' => Hash::make('123456')]);
        $this->launch(safety: ['min_operators' => 2, 'required_certifications' => ['HOTWORK', 'Electrical safety']], timed: true);
        $this->execute('start')->assertUnprocessable()->assertJsonPath('message', '操作人缺少该工序要求的有效特种/上岗资质：HOTWORK、Electrical safety');
        $expired = today()->subDay()->toDateString();
        $this->certify($operator, 'HOTWORK', 'Hot work', $expired);
        $this->certify($operator, 'ELEC', 'Electrical safety');
        $this->execute('start')->assertUnprocessable()->assertJsonPath('message', '操作人缺少该工序要求的有效特种/上岗资质：HOTWORK');
        $this->certify($operator, 'HOTWORK', 'Hot work');
        $this->execute('start')->assertOk();
        $blocker = '本工序须至少 2 名人员协同/监护作业，当前已到位 1 人。';
        $this->finish()->assertUnprocessable()->assertJsonPath('message', $blocker);
        $this->execute('crew-checkin', ['user_id' => $operator->id, 'method' => 'password',
            'credential' => ProcessInspectionFixture::PASSWORD])->assertUnprocessable();
        $pin = ['user_id' => $colleague->id, 'method' => 'pin', 'credential' => '123456', 'role' => 'guardian'];
        $this->execute('crew-checkin', [...$pin, 'credential' => '000000'])->assertUnprocessable();
        $this->execute('crew-checkin', $pin)->assertUnprocessable();
        $this->certify($colleague, 'HOTWORK', 'Hot work');
        $firstCert = $this->certify($colleague, 'ELEC', 'Electrical safety');
        $this->execute('crew-checkin', $pin)->assertOk()->assertJsonPath('data.result.crew_checkins.0.role', 'guardian');
        $this->execute('crew-checkin', $pin)->assertOk()->assertJsonCount(1, 'data.result.crew_checkins');
        $this->assertDatabaseCount(StepCrew::TABLE, 1);
        $this->assertDatabaseHas('execution_time_segments', ['user_id' => $colleague->id, 'source' => 'crew_checkin', 'ended_at' => null]);
        $this->getJson($this->travelerUrl())->assertOk()->assertJsonPath('data.steps.1.crew_checkins.0.user_id', $colleague->id);
        $this->travel(2)->minutes();
        $this->execute('crew-checkout', ['user_id' => $colleague->id])->assertOk()->assertJsonCount(0, 'data.result.crew_checkins');
        $this->assertDatabaseHas('execution_time_segments', ['user_id' => $colleague->id, 'source' => 'crew_checkin', 'end_reason' => 'crew_checkout']);
        $this->finish()->assertUnprocessable()->assertJsonPath('message', $blocker);
        $this->execute('crew-checkin', $pin)->assertOk();
        $this->as($this->person('supervisor'))->deleteJson(self::CERTIFICATIONS.'/'.$firstCert)->assertOk();
        $this->finish()->assertUnprocessable()->assertJsonPath('message', $blocker);
        $this->certify($colleague, 'ELEC', 'Electrical safety');
        $this->certify($operator, 'HOTWORK', 'Hot work', $expired);
        $this->finish()->assertUnprocessable()->assertJsonPath('message', '操作人缺少该工序要求的有效特种/上岗资质：HOTWORK');
        $this->certify($operator, 'HOTWORK', 'Hot work');
        $this->travel(1)->minutes();
        $this->finish()->assertOk();
        $this->assertDatabaseMissing(StepCrew::TABLE, ['checked_out_at' => null]);
        $this->assertDatabaseHas('execution_time_segments', ['user_id' => $colleague->id, 'source' => 'crew_checkin', 'end_reason' => 'finish']);
        $events = $this->unit->history()->get()->map(fn ($event) => $event->parameters['event'] ?? null)->all();
        $this->assertCount(2, array_keys($events, 'crew_checked_in', true));
        $this->assertCount(2, array_keys($events, 'crew_checked_out', true));
        $this->shippedTrace()->assertOk()->assertJsonCount(2, 'data.process_inspections.crew_checkins')
            ->assertJsonPath('data.process_inspections.crew_checkins.1.user_id', $colleague->id);
    }

    public function test_station_badge_crew_endpoints_show_the_active_colleague_only(): void
    {
        $this->launch(safety: ['min_operators' => 2], timed: true);
        $badge = 'QC-CREW-PRIMARY';
        $secondBadge = 'QC-CREW-SECOND';
        $this->assignBadge('operator', $badge);
        $this->assignBadge('quality', $secondBadge);
        $this->pairStation();
        $headers = $this->enterStation($badge);
        $this->scanStation($headers)->assertOk()->assertJsonPath('status', 'started');
        $payload = ['unit' => $this->unit->id, ...$this->focus, 'method' => 'badge'];
        $this->postJson('/station-terminal/crew-checkin', [...$payload, 'badge_code' => $badge], $headers)->assertUnprocessable();
        $this->postJson('/station-terminal/crew-checkin', [...$payload, 'badge_code' => $secondBadge,
            'user_id' => $this->person('supervisor')->id], $headers)->assertForbidden();
        $this->postJson('/station-terminal/crew-checkin', [...$payload, 'badge_code' => $secondBadge], $headers)->assertOk()
            ->assertJsonPath('job.crew_checkins.0.user_id', $this->person('quality')->id)
            ->assertJsonPath('crew_checkins.0.method', 'badge')->assertJsonPath('job.next.kind', 'finish');
        $this->postJson('/station-terminal/crew-checkout', [...$payload, 'user_id' => $this->person('quality')->id], $headers)->assertOk()
            ->assertJsonCount(0, 'job.crew_checkins')->assertJsonPath('job.next.kind', 'wait');
    }

    public function test_station_lists_only_active_granted_line_colleagues_and_accepts_both_pin_identifiers(): void
    {
        $this->launch(safety: ['min_operators' => 2], timed: true);
        $member = $this->person('quality');
        $worker = Worker::factory()->create(['tenant_id' => $member->tenant_id, 'code' => 'QC-CREW-W01']);
        $member->update(['name' => '02 质检员', 'worker_id' => $worker->id, 'pin' => Hash::make('0456')]);
        $admin = User::factory()->admin()->create(['tenant_id' => $member->tenant_id, 'account_type' => 'user', 'name' => '01 管理员', 'username' => 'crew-admin']);
        $admin->lines()->attach($this->fixture['line']->id);
        $this->person('supervisor')->lines()->detach($this->fixture['line']->id);
        $this->person('fqc')->update(['worker_id' => Worker::factory()->inactive()->create(['tenant_id' => $member->tenant_id])->id]);
        $this->person('buyer')->givePermissionTo(Execution::MATERIAL_SIGN);
        $this->assignBadge('operator', 'QC-CREW-LEAD');
        $this->pairStation();
        $headers = $this->enterStation('QC-CREW-LEAD');
        $this->scanStation($headers)->assertOk()->assertJsonPath('job.min_operators', 2)
            ->assertJsonPath('job.crew_candidates', [
                ['id' => $admin->id, 'name' => $admin->name, 'username' => $admin->username, 'worker_code' => null],
                ['id' => $member->id, 'name' => $member->name, 'username' => $member->username, 'worker_code' => $worker->code],
            ]);

        $pin = ['unit' => $this->unit->id, ...$this->focus, 'method' => 'pin', 'credential' => '0456', 'role' => 'guardian'];
        $this->postJson('/station-terminal/crew-checkin', [...$pin, 'identifier' => $member->username, 'credential' => '0000'], $headers)
            ->assertUnprocessable()->assertJsonValidationErrors('quality_credential');
        foreach ([$member->username, $worker->code] as $identifier) {
            $this->postJson('/station-terminal/crew-checkin', [...$pin, 'identifier' => $identifier], $headers)
                ->assertOk()->assertJsonCount(1, 'crew_checkins')->assertJsonPath('crew_checkins.0.user_id', $member->id)
                ->assertJsonPath('crew_checkins.0.role', 'guardian')->assertJsonPath('crew_checkins.0.method', 'pin');
        }
        $this->assertDatabaseCount(StepCrew::TABLE, 1);
    }

    public function test_privileged_crew_badges_require_personal_credentials_and_invalid_badges_stay_generic(): void
    {
        $this->launch(safety: ['min_operators' => 2], timed: true);
        $this->assignBadge('operator', 'QC-CREW-LEAD');
        // Newly privileged accounts may still have a badge issued before promotion.
        $this->assignBadge('supervisor', 'QC-CREW-SUP');
        $this->person('supervisor')->assignRole('Supervisor');
        $this->assignBadge('quality', 'QC-CREW-ADMIN');
        $this->person('quality')->assignRole('Admin');
        $this->pairStation();
        $headers = $this->enterStation('QC-CREW-LEAD');
        $this->scanStation($headers)->assertOk();
        $payload = ['unit' => $this->unit->id, ...$this->focus];
        $scan = fn (string $code) => $this->postJson('/station-terminal/crew-checkin',
            [...$payload, 'method' => 'badge', 'badge_code' => $code], $headers)->assertUnprocessable();
        $hint = '管理员或主管账号不支持仅刷工牌核验，请切换为「个人 PIN」或「个人密码」签到。';
        $scan('QC-CREW-SUP')->assertJsonPath('errors.badge_code.0', $hint);
        $scan('QC-CREW-ADMIN')->assertJsonPath('errors.badge_code.0', $hint);
        $scan('QC-CREW-UNKNOWN')->assertJsonPath('errors.badge_code.0', '工牌核验未通过。');
        $this->person('quality')->worker()->update(['is_active' => false]);
        $scan('QC-CREW-ADMIN')->assertJsonPath('errors.badge_code.0', '工牌核验未通过。');
        $this->assertDatabaseCount(StepCrew::TABLE, 0);

        $this->postJson('/station-terminal/crew-checkin', [...$payload, 'method' => 'password',
            'identifier' => $this->person('supervisor')->username, 'credential' => ProcessInspectionFixture::PASSWORD], $headers)
            ->assertOk()->assertJsonPath('crew_checkins.0.user_id', $this->person('supervisor')->id);
    }

    public function test_crew_identifier_rejects_ambiguous_foreign_and_unassigned_accounts(): void
    {
        $this->launch(safety: ['min_operators' => 2], timed: true);
        $this->execute('start')->assertOk();
        $member = $this->person('quality');
        $foreign = Tenant::factory()->create();
        $worker = Worker::factory()->create(['tenant_id' => $foreign->id, 'code' => 'QC-CREW-FOREIGN']);
        $outsider = User::factory()->create(['tenant_id' => $foreign->id, 'account_type' => 'user', 'worker_id' => $worker->id, 'username' => 'crew-foreign']);
        $this->person('fqc')->update(['worker_id' => Worker::factory()->create(['tenant_id' => $member->tenant_id, 'code' => $member->username])->id]);
        $password = ['method' => 'password', 'credential' => ProcessInspectionFixture::PASSWORD];
        $this->execute('crew-checkin', $password)->assertUnprocessable()->assertJsonValidationErrors(['user_id', 'identifier']);
        $this->execute('crew-checkin', [...$password, 'identifier' => str_repeat('x', 121)])->assertUnprocessable()->assertJsonValidationErrors('identifier');
        $this->execute('crew-checkin', [...$password, 'identifier' => $member->username, 'user_id' => $member->id])
            ->assertUnprocessable()->assertJsonValidationErrors('identifier');
        foreach ([$member->username, $outsider->username, $worker->code] as $identifier) {
            $this->execute('crew-checkin', [...$password, 'identifier' => $identifier])->assertUnprocessable()
                ->assertJsonPath('errors.identifier.0', '未找到匹配的协同人员账号，请核对工号或用户名。');
        }
        $this->person('supervisor')->lines()->detach($this->fixture['line']->id);
        $this->execute('crew-checkin', [...$password, 'identifier' => $this->person('supervisor')->username])->assertNotFound();
        $this->assertDatabaseCount(StepCrew::TABLE, 0);
    }

    public function test_terminal_accepts_ipqc_and_supervisor_signature_in_the_presented_session(): void
    {
        $this->launch([...$this->verifiedSheet(), 'sign_policy' => 'self']);
        $this->person('quality')->givePermissionTo(Execution::OPERATE);
        $this->person('supervisor')->givePermissionTo(Execution::OPERATE);
        $this->assignBadge('operator', 'QC-SELF');
        $this->assignBadge('quality', 'QC-INDEPENDENT');
        $this->assignBadge('supervisor', 'QC-SUPERVISOR');
        $this->assertTrue(Execution::can($this->person('quality'), Execution::QUALITY));
        $this->assertFalse(Execution::can($this->person('quality'), Execution::SUPERVISE));
        $this->assertTrue(Execution::can($this->person('supervisor'), Execution::SUPERVISE));
        $this->assertFalse(Execution::can($this->person('supervisor'), Execution::QUALITY));
        $this->pairStation();
        $headers = $this->enterStation('QC-SELF');
        $this->scanStation($headers)->assertOk()->assertJsonPath('job.crew_candidates', []);
        $payload = ['unit' => $this->unit->id, ...$this->focus, 'action_id' => self::SHEET];
        $action = fn (array $data, array $session) => $this->postJson('/station-terminal/action', [
            ...$payload, ...$data, 'operation' => (string) Str::uuid(),
        ], $session);
        $items = [['item_id' => 'length', 'value' => '2.05']];
        $action(['kind' => 'inspection_record', 'items' => $items], $headers)->assertOk();
        $headers = $this->enterStation('QC-INDEPENDENT', 1);
        $this->travel(3)->seconds();
        $this->scanStation($headers)->assertOk()->assertJsonPath('status', 'signer');
        $action(['kind' => 'inspection_record', 'items' => $items, 'inspector_role' => 'ipqc'], $headers)->assertOk()
            ->assertJsonPath('job.inspection.ipqc_items.0.inspector_role', 'ipqc');
        $action(['kind' => 'inspection_sign', 'role' => 'supervisor'], $headers)->assertForbidden();

        $headers = $this->enterStation('QC-SUPERVISOR');
        $this->scanStation($headers)->assertOk()->assertJsonPath('status', 'signer')
            ->assertJsonPath('job.next.independent_available', true);
        $action(['kind' => 'inspection_sign', 'role' => 'supervisor'], $headers)->assertOk()
            ->assertJsonPath('job.inspection.signatures.0.role_type', 'supervisor');
    }

    public function test_terminal_supervisor_availability_does_not_include_quality_only_users(): void
    {
        $this->launch(['title' => 'Supervisor-only inspection', 'supervisor_sign' => true,
            'items' => [$this->numeric('length', ['min' => '2'])]]);
        $this->person('quality')->givePermissionTo(Execution::OPERATE);
        $this->person('supervisor')->givePermissionTo(Execution::OPERATE);
        $this->assignBadge('operator', 'QC-OPERATOR-START');
        $this->assignBadge('quality', 'QC-QUALITY-ONLY');
        $this->assignBadge('supervisor', 'QC-SUPERVISOR-ONLY');
        $this->pairStation();

        $operatorHeaders = $this->enterStation('QC-OPERATOR-START');
        $this->scanStation($operatorHeaders)->assertOk();
        $this->postJson('/station-terminal/action', [
            'unit' => $this->unit->id, ...$this->focus, 'action_id' => self::SHEET,
            'kind' => 'inspection_record', 'items' => [['item_id' => 'length', 'value' => '2.05']],
            'operation' => (string) Str::uuid(),
        ], $operatorHeaders)->assertOk();

        $qualityHeaders = $this->enterStation('QC-QUALITY-ONLY');
        $this->getJson('/station-terminal/work?unit='.$this->unit->id, $qualityHeaders)->assertOk()
            ->assertJsonPath('job.next.independent_available', false);
        $this->scanStation($qualityHeaders)->assertOk()->assertJsonPath('job.next.independent_available', false);
        $this->postJson('/station-terminal/action', [
            'unit' => $this->unit->id, ...$this->focus, 'action_id' => self::SHEET,
            'kind' => 'inspection_sign', 'role' => 'supervisor', 'operation' => (string) Str::uuid(),
        ], $qualityHeaders)->assertForbidden();

        $supervisorHeaders = $this->enterStation('QC-SUPERVISOR-ONLY');
        $this->scanStation($supervisorHeaders)->assertOk()->assertJsonPath('status', 'signer')
            ->assertJsonPath('job.next.independent_available', true);
        $this->postJson('/station-terminal/action', [
            'unit' => $this->unit->id, ...$this->focus, 'action_id' => self::SHEET,
            'kind' => 'inspection_sign', 'role' => 'supervisor', 'operation' => (string) Str::uuid(),
        ], $supervisorHeaders)->assertOk()
            ->assertJsonPath('job.inspection.signatures.0.role_type', 'supervisor');
    }

    public function test_migration_round_trip_preserves_legacy_rows_and_restores_the_original_constraints(): void
    {
        $this->launch($this->verifiedSheet());
        $this->record('operator', ['length' => '2.01'])->assertOk();
        $this->record('quality', ['length' => '2.02'], 'ipqc')->assertOk();
        $this->sign('operator', 'self')->assertOk();
        $this->sign('quality', 'mutual')->assertOk();
        $this->sign('supervisor', 'supervisor')->assertOk();
        $legacy = DB::table(ProcessInspectionService::RESULTS)->where('inspector_role', 'self')->sole();
        $terminalHardening = require database_path('migrations/2026_12_12_100000_harden_terminal_ownership_and_badge_version.php');
        $terminalHardening->down();
        $signatures = DB::table(ProcessInspectionService::SIGNATURES)->whereIn('role_type', ['self', 'mutual'])->orderBy('id')->get();
        $migration = require database_path('migrations/2026_12_10_110000_extend_inspections_and_crew_safety_tables.php');
        $migration->down();
        $this->assertFalse(Schema::hasTable(StepCrew::TABLE));
        $this->assertFalse(Schema::hasColumn(ProcessInspectionService::RESULTS, 'inspector_role'));
        $this->assertSame($legacy->id, DB::table(ProcessInspectionService::RESULTS)->sole()->id);
        $this->assertEquals($signatures, DB::table(ProcessInspectionService::SIGNATURES)->orderBy('id')->get());
        $this->assertInsertRejected(ProcessInspectionService::RESULTS, (array) DB::table(ProcessInspectionService::RESULTS)->sole());
        $this->assertInsertRejected(ProcessInspectionService::SIGNATURES, [...(array) $signatures[0], 'role_type' => 'supervisor']);
        $migration->up();
        $terminalHardening->up();
        $this->assertTrue(Schema::hasTable(StepCrew::TABLE));
        $this->assertDatabaseHas(ProcessInspectionService::RESULTS, ['id' => $legacy->id, 'inspector_role' => 'self']);
        $this->assertEquals($signatures, DB::table(ProcessInspectionService::SIGNATURES)->orderBy('id')->get(array_keys((array) $signatures[0])));
        $this->record('quality', ['length' => '2.02'], 'ipqc')->assertOk();
        $this->sign('supervisor', 'supervisor')->assertOk();
        $this->assertDatabaseHas(ProcessInspectionService::SIGNATURES, ['role_type' => 'supervisor', 'invalidated_at' => null]);
    }

    private function launch(?array $sheet = null, array $safety = [], bool $timed = false): void
    {
        $actions = [];
        if ($timed) {
            $actions[] = ['start', 'timed_operation', []];
        }
        if ($sheet !== null) {
            $actions[] = [self::SHEET, InspectionDefinition::KIND, $sheet];
        }
        $actions[] = ['finish', 'finish_step', []];
        $design = ProcessInspectionFixture::design($this->fixture, [
            ['station' => 0, 'actions' => [['label', 'unit_label_confirm', []], ['install', 'material_bind', []]]],
            ['station' => 1, 'actions' => $actions],
        ]);
        $design['steps'][1] += $safety;
        ProcessInspectionFixture::publish($this->fixture, $design);
        [$order, $lot] = ProcessInspectionFixture::order($this->fixture, 'QC-CREW-ORDER');
        $station = $this->fixture['stations'][0]->id;
        $serial = 'QC-CREW-SN';
        $this->as($this->person('operator'))->post('/operator/execution/launch', ['order_id' => $order->id, 'station_id' => $station,
            'sn' => $serial, 'request_key' => (string) Str::uuid()])->assertRedirect()->assertSessionHasNoErrors();
        $this->unit = SerialUnit::where('serial_no', $serial)->sole();
        $this->post('/operator/execution/unit-label/'.$this->unit->id.'/confirm', ['scan' => $serial, 'station_id' => $station])
            ->assertRedirect()->assertSessionHasNoErrors();
        $first = ['unit_id' => $this->unit->id, 'station_id' => $station, 'step' => 1];
        $this->postJson(self::ORDERS.'/execution/bind', [...$first, 'lot' => $lot->lot_number, 'quantity' => 1])->assertOk();
        $this->postJson(self::ORDERS.'/execution/finish', [...$first, 'checks' => []])->assertOk();
        $card = Execution::card($this->unit);
        $this->focus = ['station_id' => $this->station, 'release' => $card->release_id, 'step' => 2, 'cycle' => Execution::stepCycle($card, 2)];
    }

    private function numeric(string $id, array $fields): array
    {
        return [...['id' => $id, 'label' => $id, 'type' => 'numeric', 'required' => true], ...$fields];
    }

    private function verifiedSheet(): array
    {
        return ['title' => 'Verified dimensions', 'sign_policy' => 'both', 'supervisor_sign' => true,
            'items' => [$this->numeric('length', ['min' => '2', 'min_inclusive' => false, 'ipqc_verify' => true,
                'standard' => 'SOP 2', 'method' => 'Caliper', 'category' => 'Dimensional'])]];
    }

    private function inspectionUrl(): string
    {
        return self::ORDERS.'/units/'.$this->unit->id.'/inspection';
    }

    private function travelerUrl(): string
    {
        return self::ORDERS.'/'.$this->unit->work_order_id.'/traveler?unit_id='.$this->unit->id.'&step=2';
    }

    private function record(string $person, array $values, ?string $role = null): TestResponse
    {
        $items = [];
        foreach ($values as $id => $value) {
            $items[] = ['item_id' => $id, 'value' => $value];
        }

        return $this->as($this->person($person))->postJson($this->inspectionUrl().'/record', [
            ...$this->focus, 'action_id' => self::SHEET, 'items' => $items, ...($role === null ? [] : ['inspector_role' => $role]),
        ]);
    }

    private function sign(string $person, string $role, array $credentials = []): TestResponse
    {
        return $this->as($this->person($person))->postJson($this->inspectionUrl().'/sign',
            [...$this->focus, 'action_id' => self::SHEET, 'role' => $role, ...$credentials]);
    }

    private function finish(): TestResponse
    {
        return $this->execute('finish', ['checks' => []]);
    }

    private function execute(string $command, array $fields = []): TestResponse
    {
        return $this->as($this->person('operator'))->postJson(self::ORDERS.'/execution/'.$command,
            ['unit_id' => $this->unit->id, ...$this->focus, ...$fields]);
    }

    private function certify(User $user, string $code, string $name, ?string $date = null): int
    {
        return $this->as($this->person('supervisor'))->postJson(self::CERTIFICATIONS, ['user_id' => $user->id, 'cert_code' => $code,
            'cert_name' => $name, 'valid_until' => $date ?? today()->toDateString()])->assertOk()->json('data.id');
    }

    private function permit(User $user): void
    {
        DB::table('execution_qualifications')->insert(['user_id' => $user->id, 'workstation_id' => $this->station,
            'assigned_by' => $this->person('supervisor')->id, 'approved_by' => $this->person('engineer')->id, 'valid_until' => today()->addMonth()]);
    }

    private function shippedTrace(): TestResponse
    {
        $this->unit->refresh()->update(['status' => SerialUnit::STATUS_SHIPPED, 'shipped_at' => now()]);
        $reviewer = User::factory()->create(['tenant_id' => $this->unit->tenant_id]);
        $reviewer->assignRole(ShippedUnitTrace::ROLE);

        return $this->as($reviewer)->getJson('/api/mes/v1/after-sales/unit?serial='.$this->unit->serial_no);
    }

    private function assignBadge(string $person, string $badge): void
    {
        $user = $this->person($person);
        $user->update(['worker_id' => Worker::factory()->create(['tenant_id' => $user->tenant_id])->id]);
        app(StationBadgeAccess::class)->assign(User::factory()->admin()->create(['tenant_id' => $user->tenant_id]), $user->id, $badge);
    }

    private function pairStation(): void
    {
        $pairing = bin2hex(random_bytes(32));
        StationTerminal::create(['workstation_id' => $this->station, 'tenant_id' => $this->unit->tenant_id,
            'token_hash' => hash('sha256', $pairing), 'bound_at' => now()]);
        $this->app['session']->flush();
        $this->actingAsGuest()->withCredentials()->withCookie(StationBadgeAccess::COOKIE, $pairing);
        $this->get('/mes/terminal')->assertOk();
    }

    private function enterStation(string $badge, ?int $revision = null): array
    {
        $revision ??= (int) (StationTerminal::where('workstation_id', $this->station)->value('revision') ?? 0);
        $session = $this->postJson('/station-terminal/badge', ['code' => $badge, 'revision' => $revision, 'intent' => 'enter'])
            ->assertOk()->json('worker.session_id');

        return ['X-Station-Session' => $session];
    }

    private function scanStation(array $headers): TestResponse
    {
        return $this->postJson('/station-terminal/scan', ['code' => $this->unit->serial_no, 'operation' => (string) Str::uuid()], $headers);
    }

    private function assertInsertRejected(string $table, array $data): void
    {
        unset($data['id']);
        try {
            DB::transaction(fn () => DB::table($table)->insert($data));
            $this->fail('The restored constraint should reject this row.');
        } catch (QueryException $exception) {
            $this->assertContains($exception->getCode(), ['23000', '23505', '23514']);
        }
    }

    private function as(User $user): self
    {
        $this->app['session']->flush();
        $this->app['auth']->forgetGuards();

        return $this->actingAs($user, 'web');
    }

    private function person(string $role): User
    {
        return $this->fixture['users'][$role];
    }

    public function test_supervised_sheet_requires_a_guardian_when_recording_and_again_after_checkout(): void
    {
        $this->launch($this->verifiedSheet(), ['min_operators' => 2], timed: true);
        $this->execute('start')->assertOk();
        $member = $this->person('quality');
        $guardian = ['method' => 'password', 'credential' => ProcessInspectionFixture::PASSWORD,
            'role' => 'guardian', 'user_id' => $member->id];
        $this->record('operator', ['length' => '2.05'])->assertUnprocessable()->assertJsonValidationErrors('execution');
        $this->execute('crew-checkin', $guardian)->assertOk();
        $this->record('operator', ['length' => '2.05'])->assertOk();
        $this->travel(1)->minutes();
        $this->execute('crew-checkout', ['user_id' => $member->id])->assertOk();
        $blocked = $this->record('operator', ['length' => '2.07'])->assertUnprocessable();
        $this->assertStringContainsString('监护人', $blocked->json('message'));
    }
}
