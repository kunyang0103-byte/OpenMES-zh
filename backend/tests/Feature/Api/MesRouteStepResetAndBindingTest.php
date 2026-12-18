<?php

namespace Tests\Feature\Api;

use App\Models\Line;
use App\Models\Material;
use App\Models\ProcessTemplate;
use App\Models\ProductRevision;
use App\Models\ProductType;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Workstation;
use App\Models\WorkstationType;
use App\Services\Execution\Execution;
use App\Services\Execution\UnitLabelService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class MesRouteStepResetAndBindingTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/mes/v1/engineering';

    private Tenant $tenant;

    private User $engineer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->tenant = Tenant::factory()->create();
        $this->engineer = $this->actor($this->tenant, Execution::ENGINEER);
    }

    public function test_step_inspector_fields_and_station_capability_binding_round_trip_and_clear_cleanly(): void
    {
        $line = Line::factory()->create(['tenant_id' => $this->tenant->id]);
        $stationA = Workstation::factory()->for($line)->create(['code' => 'ST-A', 'name' => '装配工位 A']);
        $stationB = Workstation::factory()->for($line)->create(['code' => 'ST-B', 'name' => '测试工位 B']);
        $capability = WorkstationType::factory()->create([
            'tenant_key' => $this->tenant->id,
            'code' => 'CAP-ELEC',
            'name' => '电气测试能力',
        ]);
        $stationB->executionCapabilities()->attach($capability);
        $material = Material::factory()->create([
            'tenant_id' => $this->tenant->id,
            'code' => 'MAT-RESET-01',
            'tracking_type' => 'none',
        ]);

        $revision = $this->revision($this->tenant);
        $routeUrl = self::API.'/routes/'.$revision->id;

        $this->actingAs($this->engineer);
        $labelAction = $this->action('LBL-RESET', UnitLabelService::KIND);
        $opAction = $this->action('OP-RESET', 'timed_operation');
        $checkAction = $this->action('CHK-RESET', 'check_item', ['label' => '复核项目']);
        $finishAction = $this->action('FIN-RESET', 'finish_step');

        $token = $this->postJson($routeUrl.'/draft')->assertCreated()->json('data.token');

        $baseDesign = [
            'title' => '工序属性清空与工位绑定回归路线',
            'line_id' => $line->id,
            'source' => 'trial',
            'fqc' => ['外观确认'],
            'bom' => [
                ['key' => 'step_10', 'id' => $material->id, 'step_id' => 'step_10', 'qty' => 1, 'supply_mode' => 'factory_consumable'],
            ],
            'steps' => [
                [
                    'id' => 'step_10',
                    'number' => 10,
                    'name' => '贴码准备',
                    'responsible' => '标识岗',
                    'station_id' => $stationA->id,
                    'capability_id' => null,
                    'depends_on' => [],
                    'actions' => [
                        ['id' => 'act_label', 'action_version_id' => $labelAction, 'parameters' => [], 'depends_on' => []],
                        ['id' => 'act_finish_10', 'action_version_id' => $finishAction, 'parameters' => [], 'depends_on' => ['act_label']],
                    ],
                ],
                [
                    'id' => 'step_20',
                    'number' => 20,
                    'name' => '安规检查',
                    'responsible' => '安规岗',
                    'station_id' => $stationA->id,
                    'capability_id' => null,
                    'stage' => 'offline',
                    'required_certifications' => ['电工证'],
                    'role_headcount' => 2,
                    'min_operators' => 10,
                    'ppe' => ['防割手套'],
                    'join_mode' => 'any',
                    'safety_notes' => '高压测试须两人互监',
                    'tools' => [['name' => '耐压仪', 'model' => 'HP-500', 'quantity' => 1]],
                    'consumables' => [['code' => 'CON-1', 'name' => '绝缘胶带', 'qty_note' => '按需']],
                    'cross_role_stations' => ['电气装配岗'],
                    'failure_routing' => [
                        'mode' => 'direct_recheck',
                        'target_step_id' => 'step_20',
                        'allow_concession' => false,
                    ],
                    'depends_on' => ['step_10'],
                    'actions' => [
                        ['id' => 'act_op', 'action_version_id' => $opAction, 'parameters' => [], 'depends_on' => []],
                        ['id' => 'act_chk', 'action_version_id' => $checkAction, 'parameters' => ['label' => '安规复核'], 'depends_on' => ['act_op']],
                        ['id' => 'act_finish_20', 'action_version_id' => $finishAction, 'parameters' => [], 'depends_on' => ['act_chk']],
                    ],
                ],
            ],
        ];

        $saved1 = $this->putJson($routeUrl.'/draft', ['token' => $token, 'design' => $baseDesign])
            ->assertOk()
            ->assertJsonPath('data.inspection.valid', true)
            ->json('data');
        $token = $saved1['save']['token'];

        $hydrated1 = $this->getJson($routeUrl)->assertOk()->json('data');
        $step20 = $hydrated1['design']['steps'][1];
        $this->assertSame($stationA->id, $step20['station_id']);
        $this->assertNull($step20['capability_id']);
        $this->assertSame('offline', $step20['stage']);
        $this->assertSame(['电工证'], $step20['required_certifications']);
        $this->assertSame(2, $step20['role_headcount']);
        $this->assertSame(10, $step20['min_operators']);
        $this->assertSame(['防割手套'], $step20['ppe']);
        $this->assertSame('any', $step20['join_mode']);
        $this->assertSame('direct_recheck', $step20['failure_routing']['mode']);

        // Switch workstation binding from explicit station_id to capability_id.
        $switchedDesign = $baseDesign;
        $switchedDesign['steps'][1]['station_id'] = null;
        $switchedDesign['steps'][1]['capability_id'] = $capability->id;

        $saved2 = $this->putJson($routeUrl.'/draft', ['token' => $token, 'design' => $switchedDesign])
            ->assertOk()
            ->assertJsonPath('data.inspection.valid', true)
            ->json('data');
        $token = $saved2['save']['token'];

        $hydrated2 = $this->getJson($routeUrl)->assertOk()->json('data');
        $this->assertNull($hydrated2['design']['steps'][1]['station_id']);
        $this->assertSame($capability->id, $hydrated2['design']['steps'][1]['capability_id']);
        $this->assertSame($stationB->id, $hydrated2['inspection']['frozen']['steps'][1]['station']);
        $this->assertSame($capability->id, $hydrated2['inspection']['frozen']['steps'][1]['capability_id']);

        // Clear all optional step fields by omitting them (matching frontend patchClean) and clearing both bindings.
        $clearedByOmit = $switchedDesign;
        $clearedByOmit['steps'][1]['station_id'] = null;
        $clearedByOmit['steps'][1]['capability_id'] = null;
        $optionalKeys = [
            'stage', 'required_certifications', 'role_headcount', 'min_operators', 'ppe',
            'join_mode', 'safety_notes', 'tools', 'consumables', 'cross_role_stations', 'failure_routing',
        ];
        foreach ($optionalKeys as $key) {
            unset($clearedByOmit['steps'][1][$key]);
        }

        $saved3 = $this->putJson($routeUrl.'/draft', ['token' => $token, 'design' => $clearedByOmit])
            ->assertOk()
            ->json('data');
        $token = $saved3['save']['token'];

        $hydrated3 = $this->getJson($routeUrl)->assertOk()->json('data');
        foreach ([$hydrated3['design']['steps'][1], $hydrated3['draft']['design']['steps'][1]] as $storedStep) {
            $this->assertNull($storedStep['station_id']);
            $this->assertNull($storedStep['capability_id']);
            foreach ($optionalKeys as $key) {
                $this->assertArrayNotHasKey($key, $storedStep, "Omitted key {$key} should not be resurrected.");
            }
        }

        // Re-populate and then clear via explicit null values while binding back to stationA so compilation passes.
        $saved4 = $this->putJson($routeUrl.'/draft', ['token' => $token, 'design' => $baseDesign])
            ->assertOk()
            ->json('data');
        $token = $saved4['save']['token'];

        $clearedByNull = $baseDesign;
        $clearedByNull['steps'][1]['station_id'] = $stationA->id;
        $clearedByNull['steps'][1]['capability_id'] = null;
        foreach ($optionalKeys as $key) {
            $clearedByNull['steps'][1][$key] = null;
        }

        $this->putJson($routeUrl.'/draft', ['token' => $token, 'design' => $clearedByNull])
            ->assertOk()
            ->assertJsonPath('data.inspection.valid', true);

        $hydrated4 = $this->getJson($routeUrl)->assertOk()->json('data');
        $storedNullStep = $hydrated4['design']['steps'][1];
        $frozenStep = $hydrated4['inspection']['frozen']['steps'][1];
        foreach ($optionalKeys as $key) {
            $this->assertNull($storedNullStep[$key], "Null-cleared key {$key} should remain null.");
            $this->assertArrayNotHasKey($key, $frozenStep, "Cleared key {$key} should be omitted from frozen step.");
        }
    }

    public function test_role_headcount_and_min_operators_validation_boundaries(): void
    {
        $line = Line::factory()->create(['tenant_id' => $this->tenant->id]);
        $station = Workstation::factory()->for($line)->create();
        $foreignTenant = Tenant::factory()->create();
        $foreignLine = Line::factory()->create(['tenant_id' => $foreignTenant->id]);
        $foreignStation = Workstation::factory()->for($foreignLine)->create();
        $foreignCapability = WorkstationType::factory()->create(['tenant_key' => $foreignTenant->id]);
        $revision = $this->revision($this->tenant);
        $routeUrl = self::API.'/routes/'.$revision->id;

        $this->actingAs($this->engineer);
        $token = $this->postJson($routeUrl.'/draft')->assertCreated()->json('data.token');

        $makeDesign = fn (array $stepOverrides) => [
            'title' => '校验边界测试',
            'line_id' => $line->id,
            'source' => 'trial',
            'steps' => [[
                'id' => 'step_10',
                'number' => 10,
                'name' => '边界工序',
                'station_id' => $station->id,
                'capability_id' => null,
                'actions' => [],
                ...$stepOverrides,
            ]],
        ];

        $this->putJson($routeUrl.'/draft', ['token' => $token, 'design' => $makeDesign(['role_headcount' => 0])])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('design.steps.0.role_headcount');

        $this->putJson($routeUrl.'/draft', ['token' => $token, 'design' => $makeDesign(['role_headcount' => 51])])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('design.steps.0.role_headcount');

        $this->putJson($routeUrl.'/draft', ['token' => $token, 'design' => $makeDesign(['min_operators' => 0])])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('design.steps.0.min_operators');

        $this->putJson($routeUrl.'/draft', ['token' => $token, 'design' => $makeDesign(['min_operators' => 11])])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('design.steps.0.min_operators');

        $this->putJson($routeUrl.'/draft', ['token' => $token, 'design' => $makeDesign(['station_id' => $foreignStation->id])])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('design.steps.0.station_id');

        $this->putJson($routeUrl.'/draft', ['token' => $token, 'design' => $makeDesign(['station_id' => null, 'capability_id' => $foreignCapability->id])])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('design.steps.0.capability_id');

        // Explicit null values succeed.
        $token = $this->putJson($routeUrl.'/draft', [
            'token' => $token,
            'design' => $makeDesign(['role_headcount' => null, 'min_operators' => null]),
        ])->assertOk()->json('data.save.token');

        // Omitted values succeed.
        $this->putJson($routeUrl.'/draft', [
            'token' => $token,
            'design' => $makeDesign([]),
        ])->assertOk();
    }

    public function test_blueprint_capability_matched_steps_never_populate_both_station_and_capability(): void
    {
        $line = Line::factory()->create(['tenant_id' => $this->tenant->id]);
        $labelStation = Workstation::factory()->for($line)->create(['code' => 'ST-01', 'name' => '一号工位']);
        $testStation = Workstation::factory()->for($line)->create(['code' => 'ST-02', 'name' => '二号工位']);
        $labelCapability = WorkstationType::factory()->create([
            'tenant_key' => $this->tenant->id,
            'code' => 'CAP-LABEL',
            'name' => '贴码能力',
        ]);
        $testCapability = WorkstationType::factory()->create([
            'tenant_key' => $this->tenant->id,
            'code' => 'CAP-TEST',
            'name' => '测试能力',
        ]);
        $labelStation->executionCapabilities()->attach($labelCapability);
        $testStation->executionCapabilities()->attach($testCapability);

        foreach (['CDU-125-HX-MODULE', 'CDU-125-PIPE-MODULE', 'CDU-125-CTRL-MODULE'] as $code) {
            Material::factory()->create(['tenant_id' => $this->tenant->id, 'code' => $code]);
        }

        $revision = $this->revision($this->tenant);
        $this->actingAs($this->engineer);

        $applied = $this->postJson(self::API."/routes/{$revision->id}/apply-blueprint", [
            'blueprint' => 'cdu_125_full',
            'line_id' => $line->id,
        ])->assertOk()->assertJsonPath('data.inspection.valid', true)->json('data');

        $steps = array_column($applied['design']['steps'], null, 'id');
        foreach ($steps as $id => $step) {
            $this->assertFalse(
                ($step['station_id'] ?? null) !== null && ($step['capability_id'] ?? null) !== null,
                "Blueprint step {$id} must not bind both station_id and capability_id."
            );
        }

        // prepare & label match labelCapability -> station_id must be null, capability_id set.
        $this->assertNull($steps['prepare']['station_id']);
        $this->assertSame($labelCapability->id, $steps['prepare']['capability_id']);
        $this->assertNull($steps['label']['station_id']);
        $this->assertSame($labelCapability->id, $steps['label']['capability_id']);

        // hipot matches testCapability -> station_id must be null, capability_id set.
        $this->assertNull($steps['hipot']['station_id']);
        $this->assertSame($testCapability->id, $steps['hipot']['capability_id']);

        // clean has no matching capability -> falls back to concrete station_id with capability_id null.
        $this->assertSame($labelStation->id, $steps['clean']['station_id']);
        $this->assertNull($steps['clean']['capability_id']);

        // Compiled frozen route still resolves concrete stations for capability-bound steps.
        $frozenSteps = array_column($applied['inspection']['frozen']['steps'], null, 'id');
        $this->assertSame($labelStation->id, $frozenSteps['prepare']['station']);
        $this->assertSame($labelCapability->id, $frozenSteps['prepare']['capability_id']);
        $this->assertSame($testStation->id, $frozenSteps['hipot']['station']);
        $this->assertSame($testCapability->id, $frozenSteps['hipot']['capability_id']);
    }

    public function test_route_draft_save_enforces_auth_tenant_isolation_and_stale_token_conflict(): void
    {
        $line = Line::factory()->create(['tenant_id' => $this->tenant->id]);
        $station = Workstation::factory()->for($line)->create();
        $revision = $this->revision($this->tenant);
        $routeUrl = self::API.'/routes/'.$revision->id;

        $this->actingAs($this->engineer);
        $token = $this->postJson($routeUrl.'/draft')->assertCreated()->json('data.token');

        $payload = [
            'token' => $token,
            'design' => [
                'title' => '权限与并发令牌校验',
                'line_id' => $line->id,
                'source' => 'trial',
                'steps' => [[
                    'id' => 'step_10',
                    'number' => 10,
                    'name' => '首工序',
                    'station_id' => $station->id,
                    'capability_id' => null,
                    'actions' => [],
                ]],
            ],
        ];

        // 401 Unauthenticated
        $this->app['auth']->forgetGuards();
        $this->putJson($routeUrl.'/draft', $payload)->assertUnauthorized();

        // 403 Unauthorized roles (operator & quality)
        $operator = $this->actor($this->tenant, Execution::OPERATE);
        $quality = $this->actor($this->tenant, Execution::QUALITY);
        $this->actingAs($operator)->putJson($routeUrl.'/draft', $payload)->assertForbidden();
        $this->actingAs($quality)->putJson($routeUrl.'/draft', $payload)->assertForbidden();

        // 404 Cross-tenant engineer isolation
        $foreignTenant = Tenant::factory()->create();
        $foreignEngineer = $this->actor($foreignTenant, Execution::ENGINEER);
        $this->actingAs($foreignEngineer)->getJson($routeUrl)->assertNotFound();
        $this->actingAs($foreignEngineer)->putJson($routeUrl.'/draft', $payload)->assertNotFound();

        // 409 Stale token conflict does not overwrite current draft
        $this->actingAs($this->engineer);
        $this->putJson($routeUrl.'/draft', [...$payload, 'token' => (string) Str::ulid()])
            ->assertConflict()
            ->assertJsonPath('code', 'STALE_DRAFT')
            ->assertJsonPath('details.current_token', $token);
    }

    private function actor(Tenant $tenant, string ...$permissions): User
    {
        $user = User::factory()->create([
            'tenant_id' => $tenant->id,
            'force_password_change' => false,
            'account_type' => 'user',
        ]);
        $user->givePermissionTo($permissions);

        return $user;
    }

    private function revision(Tenant $tenant): ProductRevision
    {
        $product = ProductType::factory()->create(['tenant_id' => $tenant->id]);
        $template = ProcessTemplate::factory()->create([
            'product_type_id' => $product->id,
            'tenant_id' => $tenant->id,
        ]);

        return ProductRevision::factory()->released()->create([
            'product_type_id' => $product->id,
            'process_template_id' => $template->id,
        ]);
    }

    private function action(string $code, string $kind, array $parameters = []): int
    {
        return $this->postJson(self::API.'/standard-actions', [
            'code' => $code,
            'name' => $code,
            'kind' => $kind,
            'parameters' => $parameters,
        ])->assertCreated()->json('data.id');
    }
}
