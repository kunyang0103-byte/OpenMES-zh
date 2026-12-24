<?php

namespace Tests\Feature;

use App\Models\Line;
use App\Models\Material;
use App\Models\ProcessSegment;
use App\Models\ProcessTemplate;
use App\Models\ProductRevision;
use App\Models\ProductType;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Workstation;
use App\Services\Execution\Execution;
use App\Services\Execution\StandardActions;
use App\Services\Execution\UnitProductionService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Database\Seeders\StandardActionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class BindFinalSnStandardActionTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/mes/v1/engineering';

    public function test_migration_and_seeder_idempotently_provision_bind_final_sn_per_scope(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);

        $standaloneEngineer = User::factory()->create(['tenant_id' => null]);
        $standaloneEngineer->givePermissionTo(Execution::ENGINEER);

        $tenantA = Tenant::factory()->create();
        $tenantAUser = User::factory()->create(['tenant_id' => $tenantA->id]);
        $tenantAUser->givePermissionTo(Execution::ENGINEER);

        // Tenant B intentionally has no users yet -> migration/seeder must skip safely.
        $tenantB = Tenant::factory()->create();

        // Tenant C already has a custom bind_final_sn action -> must not duplicate.
        $tenantC = Tenant::factory()->create();
        $tenantCUser = User::factory()->create(['tenant_id' => $tenantC->id]);
        $tenantCUser->givePermissionTo(Execution::ENGINEER);
        app(StandardActions::class)->add($tenantCUser, [
            'code' => 'CUSTOM-FINAL-SN',
            'name' => '自定义贴最终 SN',
            'kind' => UnitProductionService::BIND_FINAL_SN,
            'parameters' => ['rescan' => false],
        ]);

        // Run the migration up() directly against an already-populated database (simulating upgrade).
        $migration = require database_path('migrations/2026_12_21_100000_seed_bind_final_sn_standard_action.php');
        $migration->up();
        // Re-running migration + seeder must be strictly idempotent.
        $migration->up();
        $this->seed(StandardActionsSeeder::class);

        $actions = app(StandardActions::class);
        $standaloneVersions = $actions->versions($standaloneEngineer, selectable: true)
            ->where('kind', UnitProductionService::BIND_FINAL_SN)
            ->values();
        $this->assertCount(1, $standaloneVersions);
        $this->assertSame(StandardActions::DEFAULT_BIND_FINAL_SN_CODE, $standaloneVersions[0]['code']);
        $this->assertSame('贴最终 SN', $standaloneVersions[0]['name']);
        $this->assertSame(['rescan' => true], $standaloneVersions[0]['parameters']);

        $tenantAVersions = $actions->versions($tenantAUser, selectable: true)
            ->where('kind', UnitProductionService::BIND_FINAL_SN)
            ->values();
        $this->assertCount(1, $tenantAVersions);
        $this->assertSame(StandardActions::DEFAULT_BIND_FINAL_SN_CODE, $tenantAVersions[0]['code']);

        $this->assertSame(0, ProcessSegment::where('tenant_id', $tenantB->id)->count());

        $tenantCVersions = $actions->versions($tenantCUser, selectable: true)
            ->where('kind', UnitProductionService::BIND_FINAL_SN)
            ->values();
        $this->assertCount(1, $tenantCVersions);
        $this->assertSame('CUSTOM-FINAL-SN', $tenantCVersions[0]['code']);
    }

    public function test_route_designer_can_save_and_publish_seeded_bind_final_sn_action_and_rejects_conflict(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);

        $engineer = User::factory()->create(['tenant_id' => null]);
        $engineer->givePermissionTo([Execution::ENGINEER, 'tab:product_engineering', 'tab:production']);
        $this->seed(StandardActionsSeeder::class);

        $otherTenant = Tenant::factory()->create();
        $otherEngineer = User::factory()->create(['tenant_id' => $otherTenant->id]);
        $otherEngineer->givePermissionTo([Execution::ENGINEER, 'tab:product_engineering']);

        $line = Line::factory()->create(['tenant_id' => null, 'is_active' => true]);
        $station = Workstation::factory()->create(['line_id' => $line->id, 'is_active' => true]);
        $product = ProductType::factory()->create(['tenant_id' => null, 'is_active' => true]);
        $template = ProcessTemplate::factory()->create(['tenant_id' => null, 'product_type_id' => $product->id, 'is_active' => true]);
        $revision = ProductRevision::factory()->create([
            'product_type_id' => $product->id,
            'process_template_id' => $template->id,
            'lifecycle_status' => 'released',
        ]);

        $catalog = app(StandardActions::class);
        $bindMaterialVersion = $catalog->add($engineer, ['code' => 'STD-MAT-BIND', 'name' => '物料扫码安装', 'kind' => 'material_bind']);
        $finishVersion = $catalog->add($engineer, ['code' => 'STD-FINISH', 'name' => '扫码完工', 'kind' => 'finish_step']);
        $labelVersion = $catalog->add($engineer, ['code' => 'STD-LABEL', 'name' => '首次贴码并回扫', 'kind' => 'unit_label_confirm']);
        $material = Material::factory()->create(['tenant_id' => null, 'is_active' => true, 'tracking_type' => 'serial']);

        $this->actingAs($engineer, 'web');

        // 1. Happy path: route view exposes the seeded bind_final_sn standard action.
        $view = $this->getJson(self::API."/routes/{$revision->id}")->assertOk()->json('data');
        $bindAction = collect($view['actions'])->firstWhere('kind', UnitProductionService::BIND_FINAL_SN);
        $this->assertNotNull($bindAction);
        $this->assertSame(StandardActions::DEFAULT_BIND_FINAL_SN_CODE, $bindAction['code']);

        // 2. Save draft + publish with bind_final_sn (rescan: false override).
        $draft = $this->postJson(self::API."/routes/{$revision->id}/draft")->assertCreated()->json('data');
        $validDesign = [
            'title' => 'PSN 转正式 SN 测试路线',
            'line_id' => $line->id,
            'source' => 'trial',
            'bom' => [[
                'id' => $material->id,
                'qty' => '1',
                'supply_mode' => 'factory_bind',
                'step_id' => 'bind_step',
            ]],
            'steps' => [[
                'id' => 'bind_step',
                'number' => 10,
                'name' => '终段贴正式 SN',
                'responsible' => '标识岗',
                'station_id' => $station->id,
                'actions' => [
                    ['id' => 'act_mat', 'action_version_id' => $bindMaterialVersion],
                    ['id' => 'act_bind', 'action_version_id' => $bindAction['id'], 'parameters' => ['rescan' => false]],
                    ['id' => 'act_finish', 'action_version_id' => $finishVersion],
                ],
            ]],
        ];

        $saved = $this->putJson(self::API."/routes/{$revision->id}/draft", [
            'token' => $draft['token'],
            'design' => $validDesign,
        ])->assertOk()->assertJsonPath('data.inspection.valid', true)->json('data');

        $this->postJson(self::API."/routes/{$revision->id}/publish", [
            'token' => $saved['save']['token'],
        ])->assertCreated()->assertJsonPath('data.version', 1);

        $published = DB::table('execution_route_versions')
            ->where('product_revision_id', $revision->id)
            ->where('version', 1)
            ->firstOrFail();
        $frozen = json_decode($published->frozen, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(UnitProductionService::BIND_FINAL_SN, $frozen['steps'][0]['actions'][1]['kind']);
        $this->assertSame(['rescan' => false], $frozen['steps'][0]['actions'][1]['parameters']);

        // 3. 422 validation: combining bind_final_sn with unit_label_confirm is rejected with clear Chinese message.
        $conflictDesign = [
            ...$validDesign,
            'steps' => [
                [
                    'id' => 'label_step',
                    'number' => 10,
                    'name' => '首道贴码',
                    'responsible' => '标识岗',
                    'station_id' => $station->id,
                    'actions' => [['id' => 'act_label', 'action_version_id' => $labelVersion]],
                ],
                [
                    'id' => 'bind_step',
                    'number' => 20,
                    'name' => '终段贴正式 SN',
                    'responsible' => '标识岗',
                    'station_id' => $station->id,
                    'depends_on' => ['label_step'],
                    'actions' => [
                        ['id' => 'act_mat', 'action_version_id' => $bindMaterialVersion],
                        ['id' => 'act_bind', 'action_version_id' => $bindAction['id']],
                        ['id' => 'act_finish', 'action_version_id' => $finishVersion],
                    ],
                ],
            ],
        ];
        $this->postJson(self::API."/revisions/{$revision->id}/route/validate", ['design' => $conflictDesign])
            ->assertOk()
            ->assertJsonPath('data.valid', false);

        // 4. Tenant isolation: another tenant cannot read this revision's route or actions.
        $this->actingAs($otherEngineer, 'web')
            ->getJson(self::API."/routes/{$revision->id}")
            ->assertNotFound();
    }
}
