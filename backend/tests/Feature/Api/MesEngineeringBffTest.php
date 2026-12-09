<?php

namespace Tests\Feature\Api;

use App\Models\Line;
use App\Models\ProcessSegment;
use App\Models\ProcessTemplate;
use App\Models\ProductType;
use App\Models\TemplateStep;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Workstation;
use App\Services\Execution\Execution;
use App\Services\Execution\StandardActions;
use App\Services\Execution\StationCrafts;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class MesEngineeringBffTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/mes/v1/engineering';

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->tenant = Tenant::create(['name' => 'Water unit manufacturing']);
    }

    public function test_second_product_and_line_can_publish_a_controlled_inspection_route_entirely_through_the_api(): void
    {
        $engineer = $this->actor(Execution::ENGINEER);
        $reviewer = $this->actor(Execution::QUALITY);
        ProductType::factory()->create(['tenant_id' => $this->tenant->id]);
        Line::factory()->create(['tenant_id' => $this->tenant->id]);

        $this->actingAs($engineer);
        $product = $this->postJson(self::API.'/products', ['code' => 'REFILL', 'name' => 'Water refill unit'])
            ->assertCreated()->assertJsonPath('data.revisions_count', 0)->json('data.id');
        $revision = $this->postJson(self::API."/products/{$product}/revisions", ['revision_code' => 'B.1'])
            ->assertCreated()->assertJsonPath('data.lifecycle_status', 'draft')->json('data.id');
        $template = $this->postJson(self::API."/products/{$product}/templates", ['name' => 'Refill assembly'])
            ->assertCreated()->assertJsonPath('data.version', 1)->json('data.id');
        $this->postJson(self::API."/revisions/{$revision}/associate-template", ['process_template_id' => $template])
            ->assertOk()->assertJsonPath('data.process_template_id', $template);
        $this->postJson(self::API."/revisions/{$revision}/release")
            ->assertOk()->assertJsonPath('data.lifecycle_status', 'released');
        $this->putJson(self::API."/revisions/{$revision}", ['description' => 'Too late'])->assertConflict();

        $line = $this->postJson(self::API.'/lines', ['code' => 'REFILL-LINE', 'name' => 'Refill production'])
            ->assertCreated()->json('data.id');
        $this->postJson(self::API."/lines/{$line}/product-types", ['product_type_ids' => [$product]])
            ->assertOk()->assertJsonPath('data.product_type_ids', [$product]);
        $capability = $this->postJson(self::API.'/capabilities', ['code' => 'REFILL-ASSEMBLY', 'name' => 'Refill installation'])
            ->assertCreated()->assertJsonPath('data.scope', 'tenant')->json('data.id');
        $station = $this->postJson(self::API."/lines/{$line}/workstations", [
            'code' => 'REFILL-INSTALL', 'name' => 'Install water unit', 'execution_capability_ids' => [$capability],
            'workstation_type_id' => $capability, 'execution_capacity' => 2,
        ])->assertCreated()->assertJsonPath('data.execution_capability_ids', [$capability])
            ->assertJsonPath('data.execution_capacity', 2)->assertJsonPath('data.terminal_paired', false)->json('data.id');

        $material = $this->postJson(self::API.'/materials', ['code' => 'REFILL-SCREW', 'name' => 'Installation screw'])
            ->assertCreated()->json('data.id');
        $preset = $this->getJson(self::API.'/inspection-presets')
            ->assertOk()->assertJsonPath('data.0.name', '补水单元安装过程检验表')
            ->assertJsonPath('data.0.parameters.items.0.min', '18.0')->assertJsonPath('data.0.parameters.items.3.max', '22.0')
            ->assertJsonPath('data.0.parameters.items.4.photo_policy', 'required')
            ->assertJsonPath('data.0.parameters.items.5.type', 'enum')
            ->assertJsonPath('data.0.parameters.sign_policy', 'both')->json('data.0.parameters');
        $label = $this->action('REFILL-LABEL', 'unit_label_confirm');
        $bind = $this->action('REFILL-INSTALL', 'material_bind');
        $sheet = $this->action('REFILL-SHEET', 'inspection_sheet', $preset);
        $finish = $this->action('REFILL-FINISH', 'finish_step');
        $this->getJson(self::API.'/standard-actions')->assertOk()
            ->assertJsonStructure(['data' => [['id', 'kind']], 'meta' => ['executors' => ['inspection_sheet', 'bind_final_sn']]])
            ->assertJsonCount(4, 'data');

        $base = ['station_id' => $station, 'capability_id' => $capability, 'responsible' => 'Assembly operator'];
        $steps = [
            [...$base, 'id' => 'label', 'name' => 'Label and scan', 'number' => 10, 'actions' => [
                ['id' => 'label_scan', 'action_version_id' => $label],
            ]],
            [...$base, 'id' => 'assembly', 'name' => 'Install and inspect', 'number' => 20, 'actions' => [
                ['id' => 'install_screws', 'action_version_id' => $bind],
                ['id' => 'inspect_assembly', 'action_version_id' => $sheet, 'depends_on' => ['install_screws']],
            ]],
            [...$base, 'id' => 'verification', 'name' => 'Complete optional verification', 'number' => 30, 'actions' => [
                ['id' => 'verify_installation', 'action_version_id' => $finish],
            ]],
        ];
        $this->postJson(self::API.'/operation-templates', ['name' => 'Refill assembly', 'step' => $steps[1]])
            ->assertCreated()->assertJsonPath('data.step.station_id', null);
        $route = self::API."/routes/{$revision}";
        $draft = $this->postJson($route.'/draft')->assertCreated()->assertJsonPath('data.design.source', 'trial')->json('data');
        $design = [
            'title' => 'Refill production route', 'line_id' => $line, 'source' => 'trial', 'steps' => $steps,
            'bom' => [['id' => $material, 'qty' => '4', 'step_id' => 'assembly']],
            'graph' => [
                'version' => 1,
                'edges' => [['from' => 'label', 'to' => 'assembly'], ['from' => 'label', 'to' => 'verification']],
                'options' => [['id' => 'verify', 'values' => [['id' => 'on'], ['id' => 'off']], 'selected' => 'on']],
                'conditions' => [['step_id' => 'verification', 'option' => 'verify', 'equals' => 'on']],
            ],
        ];
        $this->postJson($route.'/simulate', ['design' => $design])
            ->assertOk()->assertJsonPath('data.valid', true)->assertJsonPath('data.execution_order', ['label', 'verification', 'assembly'])
            ->assertJsonPath('data.parallel_branches', [['verification', 'assembly']]);
        $this->postJson($route.'/simulate', ['design' => $design, 'options' => ['verify' => 'off']])
            ->assertOk()->assertJsonPath('data.execution_order', ['label', 'assembly']);
        $this->assertDatabaseHas('execution_route_versions', ['product_revision_id' => $revision, 'edit_token' => $draft['token']]);

        $validation = self::API."/revisions/{$revision}/route/validate";
        $this->postJson($validation, ['design' => ['source' => 'trial']])
            ->assertOk()->assertJsonPath('data.valid', false)->assertJsonMissingPath('data.frozen')
            ->assertJsonCount(1, 'data.errors.execution');
        $this->postJson($validation, ['design' => $design])
            ->assertOk()->assertJsonPath('data.valid', true)->assertJsonMissingPath('data.errors')
            ->assertJsonPath('data.frozen.bom.0.qty', '4')
            ->assertJsonPath('data.frozen.direct_bom.0.qty', '4')
            ->assertJsonPath('data.frozen.steps.0.station_id', $station)
            ->assertJsonStructure(['data' => ['requires_quality', 'fingerprint', 'reviewed', 'from_previous', 'may_publish', 'may_approve', 'frozen']]);
        $save = $this->putJson($route.'/draft', ['token' => $draft['token'], 'request_id' => 'refill-first-save', 'design' => $design])
            ->assertOk()->assertJsonPath('data.inspection.valid', true)->assertJsonPath('data.inspection.requires_quality', true)
            ->assertJsonPath('data.inspection.may_publish', false)->assertJsonPath('data.save.previous_token', $draft['token'])
            ->assertJsonPath('data.save.request_id', 'refill-first-save')->json('data');
        $firstToken = $token = $save['save']['token'];
        $this->getJson(self::API.'/routes?q=REFILL')->assertOk()->assertJsonPath('data.0.quality_review_status', 'pending')
            ->assertJsonPath('data.0.draft_author_name', $engineer->name);
        $this->assertTrue(Str::isUlid($token));
        $this->assertNotSame($draft['token'], $token);
        $this->putJson($route.'/draft', ['token' => $draft['token'], 'design' => [...$design, 'title' => 'Stale tab']])
            ->assertConflict()->assertJsonPath('code', 'STALE_DRAFT')->assertJsonPath('details.current_token', $token);
        $this->putJson($route.'/draft', ['token' => $token, 'request_id' => '../invalid', 'design' => $design])
            ->assertUnprocessable()->assertJsonValidationErrors('request_id');
        $this->getJson($route.'/draft/receipts/not%20safe')->assertNotFound();
        $this->post($route.'/publish', ['token' => $token])->assertUnprocessable()
            ->assertJsonPath('code', 'SIGN_OFF_REQUIRED')->assertJsonValidationErrors('execution');
        $approval = ['token' => $token, 'fingerprint' => $save['inspection']['fingerprint']];
        $this->postJson($route.'/approve', $approval)->assertForbidden();
        $engineer->givePermissionTo(Execution::QUALITY);
        $this->postJson($route.'/approve', $approval)->assertForbidden()->assertJsonPath('code', 'INDEPENDENT_REVIEW_REQUIRED');

        $cosmetic = [...$design, 'title' => 'Refill production route (display title)', 'notes' => 'Display notes'];
        $this->actingAs($this->actor(Execution::ENGINEER));
        $this->getJson($route.'/draft/receipts/refill-first-save')->assertNotFound();
        $token = $this->putJson($route.'/draft', [
            'token' => $token, 'request_id' => 'cosmetic-edit', 'design' => $cosmetic,
        ])->assertOk()->assertJsonPath('data.inspection.fingerprint', $approval['fingerprint'])->json('data.save.token');
        $incomplete = $cosmetic;
        $incomplete['steps'][1]['responsible'] = null;
        $token = $this->putJson($route.'/draft', ['token' => $token, 'design' => $incomplete])
            ->assertOk()->assertJsonPath('data.inspection.valid', false)->json('data.save.token');
        $canonical = self::API."/revisions/{$revision}/route";
        $token = $this->putJson($canonical.'/draft', ['token' => $token, 'request_id' => 'repair-incomplete', 'design' => $cosmetic])
            ->assertOk()->assertJsonMissingPath('data.inspection')->json('data.save.token');
        $this->getJson($canonical.'/inspection?token='.$token)->assertOk()->assertJsonPath('data.fingerprint', $approval['fingerprint']);
        $approval['token'] = $token;
        $this->actingAs($engineer)->postJson($route.'/approve', $approval)->assertForbidden();
        $this->putJson($route.'/draft', ['token' => $token, 'request_id' => 'refill-first-save', 'design' => $design])
            ->assertConflict()->assertJsonPath('code', 'IDEMPOTENCY_MISMATCH');
        $this->getJson($route.'/draft/receipts/refill-first-save')->assertOk()->assertJsonPath('data.token', $firstToken);
        $this->assertDatabaseHas('execution_route_versions', ['product_revision_id' => $revision, 'version' => 0, 'edited_by' => $engineer->id]);

        $this->actingAs($reviewer)->getJson($route)->assertOk()->assertJsonPath('data.inspection.may_approve', true)
            ->assertJsonPath('data.draft_token', $token)->assertJsonPath('data.workstations.0.id', $station)
            ->assertJsonPath('data.operation_templates.0.name', 'Refill assembly');
        $this->postJson($route.'/approve', [...$approval, 'fingerprint' => str_repeat('0', 64)])
            ->assertConflict()->assertJsonPath('code', 'STALE_FINGERPRINT');
        $this->postJson($route.'/approve', $approval)->assertOk()->assertJsonPath('data.inspection.reviewed', true);
        $this->postJson($route.'/publish', ['token' => $token])->assertForbidden();
        $this->actingAs($engineer)->postJson($route.'/publish', ['token' => $token])
            ->assertCreated()->assertJsonPath('data.version', 1)
            ->assertJsonPath('data.frozen.steps.2.actions.1.kind', 'inspection_sheet')
            ->assertJsonPath('data.frozen.steps.2.actions.1.parameters.items.0.min', '18.000000');
        $this->getJson($route.'?version=1')->assertOk()->assertJsonPath('data.selected_version', 1)->assertJsonPath('data.draft_token', null);
        $this->getJson($route.'/draft/receipts/refill-first-save')->assertOk()->assertJsonPath('data.token', $firstToken);
        $this->getJson(self::API.'/routes')->assertOk()->assertJsonPath('data.0.published.version', 1)
            ->assertJsonPath('data.0.quality_review_status', 'reviewed');
        $this->getJson(self::API.'/products?q=Refill')->assertOk()->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.revisions_count', 1)->assertJsonPath('data.0.active_templates_count', 1)
            ->assertJsonPath('data.0.has_published_route', true);
        $this->getJson(self::API."/templates/{$template}/bom/snapshots")->assertOk()
            ->assertJsonPath('data.trial_route_boms.0.source', 'trial')->assertJsonCount(0, 'data.execution_boms');
        $fork = $this->postJson($route.'/draft', ['version' => 1])->assertCreated()
            ->assertJsonPath('data.design.title', $cosmetic['title'])->assertJsonPath('data.inspection.from_previous', true)->json('data.token');
        $this->deleteJson($route.'/draft', ['token' => $fork])->assertOk();
        $this->assertDatabaseCount('execution_route_versions', 1);
    }

    public function test_bom_preview_commit_and_crud_keep_formal_snapshots_separate(): void
    {
        $this->actingAs($this->actor(Execution::ENGINEER));
        $product = ProductType::factory()->create(['tenant_id' => $this->tenant->id]);
        $template = ProcessTemplate::factory()->create(['tenant_id' => $this->tenant->id, 'product_type_id' => $product->id, 'is_active' => true]);
        $revision = $this->postJson(self::API."/products/{$product->id}/revisions", [
            'revision_code' => 'A', 'process_template_id' => $template->id,
        ])->assertCreated()->json('data.id');
        $bom = self::API."/templates/{$template->id}/bom";
        $screw = $this->postJson(self::API.'/materials', [
            'code' => 'SCREW', 'name' => 'Screw', 'default_scrap_percentage' => 2.5,
        ])->assertCreated()->json('data.id');
        $sensor = $this->postJson(self::API.'/materials', ['code' => 'SENSOR', 'name' => 'Sensor'])->assertCreated()->json('data.id');
        $this->getJson(self::API.'/materials?q=sensor&is_active=true')->assertOk()->assertJsonPath('data.0.id', $sensor);
        $this->postJson($bom, ['quantity_per_unit' => '0'])->assertUnprocessable()->assertJsonValidationErrors('quantity_per_unit');
        $item = $this->postJson($bom, ['material_id' => $screw, 'quantity_per_unit' => '4'])
            ->assertCreated()->assertJsonPath('data.scrap_percentage', 2.5)->json('data.id');
        $this->putJson($bom.'/'.$item, ['notes' => 'Hand tighten'])->assertOk()->assertJsonPath('data.notes', 'Hand tighten');
        DB::table('execution_boms')->insert([
            'product_revision_id' => $revision, 'source_ref' => 'ERP-REFILL-001', 'snapshot_at' => now(),
            'materials' => Execution::json([['id' => $screw, 'code' => 'SCREW', 'step' => 10, 'qty' => 4]]),
        ]);

        $header = "material_code,quantity_per_unit,consumed_at\n";
        $invalid = UploadedFile::fake()->createWithContent('bom.csv', $header."MISSING,4,start\n");
        $this->post(self::API.'/bom-import/preview', ['template_id' => $template->id, 'file' => $invalid])
            ->assertOk()->assertJsonPath('data.can_import', false)->assertJsonPath('data.rows.0.action', 'error')
            ->assertJsonStructure(['data' => ['rows' => [['errors' => ['material_code']]]]]);
        $csv = $header."SCREW,6,during\nSENSOR,1,end\n";
        $first = $this->post($bom.'/import-preview', ['file' => UploadedFile::fake()->createWithContent('bom.csv', $csv)])
            ->assertOk()->assertJsonPath('data.can_import', true)->assertJsonPath('data.rows.0.action', 'update')
            ->assertJsonPath('data.rows.1.action', 'create')->json('data.token');
        $this->assertDatabaseCount('bom_items', 1);
        $this->putJson($bom.'/'.$item, ['notes' => 'Updated after preview'])->assertOk();
        $this->postJson($bom.'/import', ['token' => $first], ['Idempotency-Key' => (string) Str::uuid()])
            ->assertConflict()->assertJsonPath('code', 'STALE_PREVIEW');
        $token = $this->post($bom.'/import-preview', ['file' => UploadedFile::fake()->createWithContent('bom.csv', $csv)])
            ->assertOk()->json('data.token');
        $headers = ['Idempotency-Key' => (string) Str::uuid()];
        $result = $this->postJson($bom.'/import', ['token' => $token], $headers)
            ->assertOk()->assertJsonPath('data.created', 1)->assertJsonPath('data.updated', 1)
            ->assertJsonPath('data.items.0.consumed_at', 'during')->json();
        $this->postJson($bom.'/import', ['token' => $token], $headers)->assertOk()->assertExactJson($result);
        $this->postJson($bom.'/import', ['token' => (string) Str::ulid()], $headers)->assertConflict()->assertJsonPath('code', 'IDEMPOTENCY_MISMATCH');
        $this->getJson($bom.'/snapshots')->assertOk()->assertJsonPath('data.execution_boms.0.source_ref', 'ERP-REFILL-001')
            ->assertJsonPath('data.execution_boms.0.rows.0.qty', 4);
        $this->getJson($bom)->assertOk()->assertJsonPath('data.0.quantity_per_unit', '6.0000')->assertJsonPath('meta.total', 2);
        $this->deleteJson($bom.'/'.$item)->assertOk();
        $this->assertSoftDeleted('bom_items', ['id' => $item]);
    }

    public function test_session_authorization_scope_validation_and_soft_deletion_return_json_even_without_accept_header(): void
    {
        $this->get(self::API.'/products')->assertUnauthorized()->assertJsonPath('code', 'UNAUTHENTICATED');
        $this->post(self::API.'/products', ['code' => 'X'])->assertUnauthorized();

        $wrong = $this->actor(Execution::OPERATE);
        $this->actingAs($wrong)->post(self::API.'/products', ['code' => 'X'])->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');
        $forced = $this->actor(Execution::ENGINEER);
        $forced->update(['force_password_change' => true]);
        $this->actingAs($forced)->get(self::API.'/products')->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');

        $foreign = Tenant::create(['name' => 'Other organization']);
        $foreignProduct = ProductType::factory()->create(['tenant_id' => $foreign->id]);
        $foreignLine = Line::factory()->create(['tenant_id' => $foreign->id]);
        $foreignStation = Workstation::factory()->create(['line_id' => $foreignLine->id]);
        $engineer = $this->actor(Execution::ENGINEER);
        $this->actingAs($engineer)->get(self::API.'/products/'.$foreignProduct->id)->assertNotFound()->assertJsonPath('code', 'NOT_FOUND');
        $this->put(self::API.'/workstations/'.$foreignStation->id, ['name' => 'Changed'])->assertNotFound();
        $this->get(self::API.'/products/invalid')->assertNotFound()->assertJsonPath('code', 'NOT_FOUND');
        $this->post(self::API.'/products', ['code' => 'X', 'tenant_id' => $foreign->id])
            ->assertUnprocessable()->assertJsonValidationErrors(['name', 'tenant_id']);

        $product = ProductType::factory()->create(['tenant_id' => $this->tenant->id]);
        $line = Line::factory()->create(['tenant_id' => $this->tenant->id]);
        $station = Workstation::factory()->create(['line_id' => $line->id]);
        $this->delete(self::API.'/workstations/'.$station->id)->assertForbidden();
        $admin = User::factory()->admin()->create(['tenant_id' => $this->tenant->id]);
        $this->actingAs($admin)->delete(self::API.'/products/'.$product->id)->assertOk();
        $this->delete(self::API.'/workstations/'.$station->id)->assertOk();
        $this->delete(self::API.'/lines/'.$line->id)->assertOk();
        $this->assertSoftDeleted($product);
        $this->assertSoftDeleted($station);
        $this->assertSoftDeleted($line);
        $this->get(self::API.'/products/'.$product->id)->assertNotFound();
    }

    public function test_action_versions_and_capability_and_craft_bindings_are_scoped(): void
    {
        $engineer = $this->actor(Execution::ENGINEER, Execution::SUPERVISE);
        $this->actingAs($engineer);
        $action = $this->postJson(self::API.'/standard-actions', [
            'code' => 'INSTALL', 'name' => 'Initial instruction', 'kind' => 'instruction', 'parameters' => ['text' => 'Apply first instruction.'],
        ])->assertCreated()->json('data');
        $this->postJson(self::API.'/standard-actions/'.$action['segment_id'].'/versions', [
            'name' => 'Updated instruction', 'kind' => 'instruction', 'parameters' => ['text' => 'Apply updated instruction.'],
        ])->assertCreated()->assertJsonPath('data.version', 2);
        $this->getJson(self::API.'/standard-actions?segment_id='.$action['segment_id'])
            ->assertOk()->assertJsonPath('data.1.parameters.text', 'Apply first instruction.');
        StationCrafts::create($engineer, 'Installation checker');
        $craft = $this->getJson(self::API.'/crafts')->assertOk()->json('data.0.id');
        $line = Line::factory()->create(['tenant_id' => $this->tenant->id]);
        $station = Workstation::factory()->create(['line_id' => $line->id]);
        $qualification = DB::table('execution_qualifications')->insertGetId([
            'workstation_id' => $station->id, 'user_id' => $engineer->id, 'assigned_by' => $engineer->id, 'valid_until' => now()->addDay(),
        ]);
        $this->putJson(self::API.'/workstations/'.$station->id, [
            'craft_bindings' => [['qualification_id' => $qualification, 'craft_ids' => [$craft]]],
        ])->assertOk()->assertJsonPath('data.craft_bindings.0.craft_ids', [$craft]);

        $other = Tenant::create(['name' => 'Foreign capabilities']);
        $foreign = User::factory()->create(['tenant_id' => $other->id])->givePermissionTo(Execution::ENGINEER);
        $capability = $this->actingAs($foreign)->postJson(self::API.'/capabilities', ['code' => 'CHECK', 'name' => 'Foreign check'])
            ->assertCreated()->json('data.id');
        $this->actingAs($engineer)->putJson(self::API.'/capabilities/'.$capability, ['name' => 'New name'])->assertNotFound();
        $this->putJson(self::API.'/workstations/'.$station->id, ['execution_capability_ids' => [$capability]])
            ->assertUnprocessable()->assertJsonValidationErrors('execution_capability_ids.0');
        $this->postJson(self::API.'/standard-actions/'.$action['segment_id'].'/versions', [
            'name' => '', 'kind' => 'unknown',
        ])->assertUnprocessable()->assertJsonValidationErrors(['name', 'kind']);
        ProcessSegment::findOrFail($action['segment_id'])->delete();
        $this->getJson(self::API.'/standard-actions')->assertOk()->assertJsonPath('data', []);
        $this->assertSame('Initial instruction', app(StandardActions::class)->versions($engineer)->firstWhere('id', $action['id'])['name']);
    }

    public function test_unsafe_requests_require_a_csrf_token_even_without_an_accept_header(): void
    {
        $this->app->instance(ValidateCsrfToken::class, new class($this->app, $this->app['encrypter']) extends ValidateCsrfToken
        {
            protected function runningUnitTests(): bool
            {
                return false;
            }
        });
        $token = Str::random(40);
        $input = ['code' => 'CSRF-ENGINEERING', 'name' => 'CSRF validation'];
        $this->actingAs($this->actor(Execution::ENGINEER))->withSession(['_token' => $token]);
        $this->post(self::API.'/products', $input)->assertStatus(419)->assertJsonPath('code', 'CSRF_MISMATCH');
        $this->assertDatabaseMissing('product_types', ['code' => $input['code']]);
        $this->post(self::API.'/products', $input, ['X-CSRF-TOKEN' => $token])->assertCreated();
    }

    public function test_master_data_writes_require_the_grant_for_each_resource(): void
    {
        $product = ProductType::factory()->create(['tenant_id' => $this->tenant->id]);
        $template = ProcessTemplate::factory()->create(['tenant_id' => $this->tenant->id, 'product_type_id' => $product->id, 'is_active' => true]);
        $engineer = $this->actor(Execution::ENGINEER);
        $revision = $this->actingAs($engineer)->postJson(self::API."/products/{$product->id}/revisions", [
            'revision_code' => 'A', 'process_template_id' => $template->id,
        ])->assertCreated()->json('data.id');
        $release = self::API."/revisions/{$revision}/release";
        $preview = self::API."/templates/{$template->id}/bom/import-preview";
        $commit = self::API."/templates/{$template->id}/bom/import";
        $materials = self::API.'/materials';
        $createMaterial = ['code' => 'MASTER-PART', 'name' => 'Master part'];
        $csv = "material_code,quantity_per_unit\nMASTER-PART,1\n";

        $this->actingAs($this->actor('tab:production'));
        $this->postJson(self::API.'/lines', ['code' => 'PROD-LINE', 'name' => 'Production line'])->assertCreated();
        $this->postJson($materials, $createMaterial)->assertForbidden()->assertJsonPath('required_permissions', [Execution::ENGINEER, 'tab:materials']);
        $this->postJson($release)->assertForbidden()->assertJsonPath('required_permissions', [Execution::ENGINEER, 'tab:product_engineering']);
        $this->post($preview, ['file' => UploadedFile::fake()->createWithContent('bom.csv', $csv)])->assertForbidden();
        $this->postJson($commit, ['token' => (string) Str::ulid()])->assertForbidden();

        $this->actingAs($this->actor('tab:materials'));
        $this->postJson($materials, $createMaterial)->assertCreated();
        $this->getJson($materials)->assertOk()->assertJsonPath('data.0.code', 'MASTER-PART');
        $this->postJson($release)->assertForbidden();
        $this->post($preview, ['file' => UploadedFile::fake()->createWithContent('bom.csv', $csv)])->assertForbidden();

        $this->actingAs($this->actor(Execution::QUALITY));
        $this->getJson(self::API.'/routes')->assertOk();
        $this->postJson($materials, ['code' => 'QUALITY-PART', 'name' => 'Quality part'])->assertForbidden();
        $this->postJson($release)->assertForbidden();
        $this->post($preview, ['file' => UploadedFile::fake()->createWithContent('bom.csv', $csv)])->assertForbidden();

        $this->actingAs($engineer);
        $this->postJson($materials, ['code' => 'ENGINEER-PART', 'name' => 'Engineering part'])->assertCreated();
        $this->postJson($release)->assertOk();
        $token = $this->post($preview, ['file' => UploadedFile::fake()->createWithContent('bom.csv', $csv)])
            ->assertOk()->assertJsonPath('data.can_import', true)->json('data.token');
        $this->postJson($commit, ['token' => $token], ['Idempotency-Key' => (string) Str::uuid()])
            ->assertOk()->assertJsonPath('data.created', 1);
    }

    public function test_codes_are_unique_only_among_live_records_of_the_same_tenant(): void
    {
        $foreign = Tenant::create(['name' => 'Same code organization']);
        ProductType::factory()->create(['tenant_id' => $foreign->id, 'code' => 'SHARED-PRODUCT']);
        $foreignLine = Line::factory()->create(['tenant_id' => $foreign->id, 'code' => 'SHARED-LINE']);
        Workstation::factory()->create(['line_id' => $foreignLine->id, 'code' => 'SHARED-STATION']);
        $this->actingAs($this->actor(Execution::ENGINEER));

        $productInput = ['code' => 'SHARED-PRODUCT', 'name' => 'Local product'];
        $product = $this->postJson(self::API.'/products', $productInput)->assertCreated()->json('data.id');
        $this->postJson(self::API.'/products', $productInput)->assertUnprocessable()->assertJsonValidationErrors('code');
        $lineInput = ['code' => 'SHARED-LINE', 'name' => 'Local line'];
        $line = $this->postJson(self::API.'/lines', $lineInput)->assertCreated()->json('data.id');
        $this->postJson(self::API.'/lines', $lineInput)->assertUnprocessable()->assertJsonValidationErrors('code');
        $stationInput = ['code' => 'SHARED-STATION', 'name' => 'Local station'];
        $station = $this->postJson(self::API."/lines/{$line}/workstations", $stationInput)->assertCreated()->json('data.id');
        $secondLine = $this->postJson(self::API.'/lines', ['code' => 'LOCAL-SECOND', 'name' => 'Second line'])->assertCreated()->json('data.id');
        $this->postJson(self::API."/lines/{$secondLine}/workstations", $stationInput)->assertUnprocessable()->assertJsonValidationErrors('code');

        $this->actingAs(User::factory()->admin()->create(['tenant_id' => $this->tenant->id]));
        $this->deleteJson(self::API."/products/{$product}")->assertOk();
        $this->deleteJson(self::API."/workstations/{$station}")->assertOk();
        $this->deleteJson(self::API."/lines/{$line}")->assertOk();
        $this->postJson(self::API.'/products', $productInput)->assertCreated();
        $this->postJson(self::API.'/lines', $lineInput)->assertCreated();
        $this->postJson(self::API."/lines/{$secondLine}/workstations", $stationInput)->assertCreated();
        $this->assertDatabaseHas('workstations', ['line_id' => $secondLine, 'code' => 'SHARED-STATION', 'tenant_id' => $this->tenant->id]);
    }

    public function test_bom_import_resolves_both_component_kinds_and_step_numbers_and_consumes_each_preview_once(): void
    {
        $engineer = $this->actor(Execution::ENGINEER);
        $foreign = Tenant::create(['name' => 'Foreign BOM organization']);
        ProductType::factory()->create(['tenant_id' => $foreign->id, 'code' => 'OTHER-ASSEMBLY']);
        ProductType::factory()->create(['tenant_id' => $foreign->id, 'code' => 'COMPONENT-ASSEMBLY']);
        $parent = ProductType::factory()->create(['tenant_id' => $this->tenant->id]);
        $component = ProductType::factory()->create(['tenant_id' => $this->tenant->id, 'code' => 'COMPONENT-ASSEMBLY', 'is_active' => true]);
        $template = ProcessTemplate::factory()->create(['tenant_id' => $this->tenant->id, 'product_type_id' => $parent->id]);
        $otherTemplate = ProcessTemplate::factory()->create(['tenant_id' => $this->tenant->id, 'product_type_id' => $component->id]);
        $station = Workstation::factory()->create(['line_id' => Line::factory()->create(['tenant_id' => $this->tenant->id])->id]);
        $step = TemplateStep::factory()->create(['process_template_id' => $template->id, 'step_number' => 20, 'workstation_id' => $station->id]);
        TemplateStep::factory()->create(['process_template_id' => $otherTemplate->id, 'step_number' => 90, 'workstation_id' => $station->id]);

        $this->actingAs($engineer);
        $material = $this->postJson(self::API.'/materials', ['code' => 'COMPONENT-ASSEMBLY', 'name' => 'Material with same code'])
            ->assertCreated()->json('data.id');
        $bom = self::API."/templates/{$template->id}/bom";
        $header = "material_code,component_product_code,step_number,quantity_per_unit,per\n";
        $bad = $header.",OTHER-ASSEMBLY,20,1,\n,COMPONENT-ASSEMBLY,90,1,\nCOMPONENT-ASSEMBLY,COMPONENT-ASSEMBLY,20,1,\n";
        $this->post($bom.'/import-preview', ['file' => UploadedFile::fake()->createWithContent('bom.csv', $bad)])
            ->assertOk()->assertJsonPath('data.can_import', false)
            ->assertJsonPath('data.rows.0.errors.component_product_code.0', '请选择当前组织内有效的物料或子产品编码。')
            ->assertJsonPath('data.rows.1.errors.step_number.0', '请选择与当前工艺模板工序匹配的编号。')
            ->assertJsonStructure(['data' => ['rows' => [
                ['errors' => ['component_product_code']], ['errors' => ['step_number']], ['errors' => ['material_code']],
            ]]]);
        $this->assertDatabaseCount('bom_items', 0);
        $csv = $header."COMPONENT-ASSEMBLY,,20,1.2345,\n,COMPONENT-ASSEMBLY,20,2.5000,carton\n";
        $preview = fn () => $this->post($bom.'/import-preview', ['file' => UploadedFile::fake()->createWithContent('bom.csv', $csv)])
            ->assertOk()->assertJsonPath('data.can_import', true)
            ->assertJsonPath('data.rows.0.item.material_id', $material)
            ->assertJsonPath('data.rows.1.item.product_type_id', $component->id)
            ->assertJsonPath('data.rows.1.item.template_step_id', $step->id)->json('data.token');

        $this->postJson($bom.'/import', ['token' => $preview()], ['Idempotency-Key' => (string) Str::uuid()])
            ->assertOk()->assertJsonPath('data.created', 2)->assertJsonPath('data.items.0.quantity_per_unit', '1.2345')
            ->assertJsonPath('data.items.1.per', 'carton')->assertJsonPath('data.items.1.product_type.id', $component->id);
        $token = $preview();
        $cache = Cache::store('file');
        $previewKey = 'mes-engineering-bom-preview:'.hash('sha256', Execution::json([$engineer->tenant_id, $engineer->id, $token]));
        $copy = $cache->get($previewKey);
        $headers = ['Idempotency-Key' => (string) Str::uuid()];
        $this->postJson($bom.'/import', ['token' => $token], $headers)->assertOk()->assertJsonPath('data.updated', 2);
        $cache->put($previewKey, $copy, 60); // A second commit already read the same unchanged preview.
        $this->postJson($bom.'/import', ['token' => $token], ['Idempotency-Key' => (string) Str::uuid()])
            ->assertConflict()->assertJsonPath('code', 'STALE_PREVIEW');
        $this->postJson($bom.'/import', ['token' => $token], $headers)->assertOk()->assertJsonPath('data.updated', 2);
        $this->assertDatabaseCount('mes_bom_import_commits', 2);
        $this->assertDatabaseCount('bom_items', 2);
    }

    private function actor(string ...$permissions): User
    {
        return User::factory()->create(['tenant_id' => $this->tenant->id])->givePermissionTo($permissions);
    }

    private function action(string $code, string $kind, array $parameters = []): int
    {
        return $this->postJson(self::API.'/standard-actions', [
            'code' => $code, 'name' => $code, 'kind' => $kind, 'parameters' => $parameters,
        ])->assertCreated()->json('data.id');
    }
}
