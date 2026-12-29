<?php

namespace Tests\Feature\Api;

use App\Http\Requests\Api\Mes\Engineering;
use App\Models\Line;
use App\Models\Material;
use App\Models\ProcessSegment;
use App\Models\ProcessTemplate;
use App\Models\ProductRevision;
use App\Models\ProductType;
use App\Models\StationTerminal;
use App\Models\TemplateStep;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WorkOrder;
use App\Models\Workstation;
use App\Models\WorkstationType;
use App\Services\Erp\BomImportService;
use App\Services\Execution\Execution;
use App\Services\Execution\RouteSopMedia;
use App\Services\Execution\StandardActions;
use App\Services\Execution\StationCrafts;
use App\Services\Material\BomService;
use App\Support\TenantContext;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\ProcessInspectionFixture;
use Tests\Support\SerialExecutionFixture;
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

    public function test_engineering_validation_reports_chinese_field_labels(): void
    {
        $requests = [
            Engineering\ProductRequest::class => 'unit_of_measure',
            Engineering\MaterialRequest::class => 'default_scrap_percentage',
            Engineering\RevisionRequest::class => 'process_template_id',
            Engineering\LineRequest::class => 'planning_efficiency_pct',
            Engineering\WorkstationRequest::class => 'craft_bindings.*.qualification_id',
            Engineering\CapabilityRequest::class => 'code',
            Engineering\BomItemRequest::class => 'quantity_per_unit',
            Engineering\BomImportRequest::class => 'component_product_code',
            Engineering\RouteImportRequest::class => 'sheet',
            Engineering\ActionRequest::class => 'parameters.items.*.precision',
        ];
        foreach ($requests as $request => $field) {
            $this->assertMatchesRegularExpression('/\p{Han}/u', (new $request)->attributes()[$field]);
        }
        $this->actingAs($this->actor(Execution::ENGINEER));
        $response = $this->postJson(self::API.'/products', ['unit_of_measure' => str_repeat('x', 21)])
            ->assertUnprocessable()->assertJsonValidationErrors(['code', 'name', 'unit_of_measure']);
        $this->assertStringContainsString('计量单位', $response->json('errors.unit_of_measure.0'));
        $this->assertStringNotContainsString('unit of measure', $response->json('message'));
    }

    public function test_quick_start_reuses_an_active_product_for_product_engineering_without_granting_route_edits(): void
    {
        $this->actingAs($this->actor('tab:product_engineering'));
        $created = $this->quickStartProduct('TAB-ONLY');
        $body = ['code' => 'TAB-ONLY', 'revision_code' => 'B', 'reuse_existing_product' => true];
        $revision = $this->postJson(self::API.'/products/quick-start', $body)->assertCreated()
            ->assertJsonPath('data.product.id', $created['product']['id'])->json('data.route_revision_id');
        $this->assertDatabaseHas('execution_route_versions', ['product_revision_id' => $revision, 'version' => 0]);
        $this->postJson(self::API.'/products/quick-start', $body)->assertConflict();
        $this->postJson(self::API.'/products/quick-start', [...$body, 'code' => 'UNKNOWN'])->assertUnprocessable()->assertJsonValidationErrors('code');
        $this->putJson(self::API."/routes/{$revision}/draft", [])->assertForbidden();
        $this->actingAs($this->actor(Execution::QUALITY))->postJson(self::API.'/products/quick-start', $body)->assertForbidden();
    }

    public function test_inactive_product_or_template_prevents_approval_and_publication_with_a_chinese_error(): void
    {
        $this->actingAs($this->actor(Execution::ENGINEER, Execution::QUALITY));
        $revision = ProductRevision::findOrFail($this->quickStartProduct('INACTIVE-SETUP')['route_revision_id']);
        $route = self::API.'/routes/'.$revision->id;
        $token = $this->getJson($route)->assertOk()->json('data.draft_token');
        foreach ([$revision->productType, $revision->processTemplate] as $setup) {
            $setup->update(['is_active' => false]);
            foreach (['approve' => ['fingerprint' => str_repeat('a', 64)], 'publish' => []] as $action => $extra) {
                $this->postJson($route.'/'.$action, ['token' => $token, ...$extra])->assertUnprocessable()
                    ->assertJsonPath('errors.process_template_id.0', '必须选择已启用的产品和工艺模板。');
            }
            $setup->update(['is_active' => true]);
        }
        $this->assertDatabaseHas('execution_route_versions', [
            'product_revision_id' => $revision->id, 'version' => 0, 'edit_token' => $token, 'quality_by' => null,
        ]);
    }

    public function test_blueprint_requires_a_matching_edit_token_when_replacing_a_draft(): void
    {
        $this->actingAs($this->actor(Execution::ENGINEER));
        $created = $this->quickStartProduct('BLUEPRINT-LOCK');
        $route = self::API.'/routes/'.$created['route_revision_id'];
        $view = $this->getJson($route)->assertOk()->assertJsonPath('data.product.is_active', true)->json('data');
        $body = ['blueprint' => 'cdu_125_full'];
        $this->postJson($route.'/apply-blueprint', $body)->assertConflict()->assertJsonPath('code', 'STALE_DRAFT');
        $this->postJson($route.'/apply-blueprint', $body + ['edit_token' => 'invalid'])->assertUnprocessable()->assertJsonValidationErrors('edit_token');
        $this->postJson($route.'/apply-blueprint', $body + ['edit_token' => (string) Str::ulid()])
            ->assertConflict()->assertJsonPath('details.current_token', $view['draft_token']);
        $this->getJson($route)->assertJsonPath('data.design', $view['design']);
        $this->postJson($route.'/apply-blueprint', $body + ['edit_token' => $view['draft_token']])
            ->assertOk()->assertJsonPath('data.design.doc_code', 'SOP-CDU-STD');
        $this->postJson($route.'/apply-blueprint', $body + ['edit_token' => $view['draft_token']])->assertConflict();
    }

    public function test_sop_media_can_follow_a_renamed_step_only_within_its_revision(): void
    {
        Storage::fake('local');
        $this->actingAs($this->actor(Execution::ENGINEER));
        $revision = $this->quickStartProduct('SOP-ONE')['route_revision_id'];
        $other = $this->quickStartProduct('SOP-TWO')['route_revision_id'];
        $media = $this->uploadDraftSopPhoto($revision);
        $otherMedia = $this->uploadDraftSopPhoto($other);
        $path = self::API."/routes/{$revision}/sop-media?step_id=renamed";
        $this->getJson($path)->assertOk()->assertJsonCount(0, 'data');
        $this->getJson($path."&media_ids[]={$media->id}&media_ids[]={$otherMedia->id}")
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $media->id);
        $this->getJson($path.'&media_ids[]=0')->assertUnprocessable()->assertJsonValidationErrors('media_ids.0');
    }

    public function test_sop_media_ids_ignore_non_lists_and_normalize_duplicate_references(): void
    {
        $this->assertSame([12, 13], RouteSopMedia::ids([
            ['sop_media_ids' => null], ['sop_media_ids' => 'invalid'], [],
            ['sop_media_ids' => ['12', 12]], ['sop_media_ids' => [12, '13']],
        ]));
    }

    public function test_deleting_sop_media_immediately_detaches_from_route_while_preserving_published_and_released_history(): void
    {
        Storage::fake('local');
        $fixture = app(TenantContext::class)->within($this->tenant->id, fn () => SerialExecutionFixture::install(ProcessInspectionFixture::PASSWORD));
        ProcessInspectionFixture::qualify($fixture);
        $this->actingAs($fixture['users']['engineer']);
        $revision = $fixture['revisions']['A']->id;
        $route = self::API."/routes/{$revision}";
        $media = $route.'/sop-media';
        $unused = $this->uploadDraftSopPhoto($revision);
        DB::transaction(function () use ($media, $unused) {
            $this->deleteJson($media.'/'.$unused->id)->assertOk()->assertJsonPath('data.id', $unused->id)
                ->assertJsonPath('data.deleted', true)->assertJsonPath('data.file_deleted', true);
            $this->assertDatabaseMissing('execution_route_sop_media', ['id' => $unused->id]);
            Storage::disk('local')->assertExists($unused->path);
        });
        Storage::disk('local')->assertMissing($unused->path);

        $published = $this->post($media, [
            'step_id' => 'operation_2', 'photo' => UploadedFile::fake()->image('published.jpg', 640, 320),
        ], ['Accept' => 'application/json'])->assertCreated()->json('data');
        $id = $published['id'];
        $download = $media.'/'.$id;
        $path = DB::table('execution_route_sop_media')->where('id', $id)->value('path');
        $this->assertSame($download, $published['download_url']);
        $this->assertSame($download.'?thumb=1', $published['thumb_url']);
        $design = ProcessInspectionFixture::design($fixture, [
            ['station' => 0, 'actions' => [['label', 'unit_label_confirm', []], ['install', 'material_bind', []]]],
            ['station' => 1, 'actions' => [['finish', 'finish_step', []]]],
        ]);
        $design['steps'][1]['sop_media_ids'] = [$id];
        ProcessInspectionFixture::publish($fixture, $design);
        [$order] = ProcessInspectionFixture::order($fixture, 'SOP-HISTORY');
        $step = $media.'?step_id=operation_2';
        $this->getJson($step)->assertOk()->assertJsonPath('data.0.thumb_url', $published['thumb_url']);
        $this->deleteJson($download)->assertOk()->assertJsonPath('data.id', $id)
            ->assertJsonPath('data.deleted', true)->assertJsonPath('data.file_deleted', false);
        $this->assertDatabaseHas('execution_route_sop_media', ['id' => $id, 'step_id' => '']);
        Storage::disk('local')->assertExists($path);
        $this->getJson($step)->assertOk()->assertJsonCount(0, 'data');
        $this->getJson($media)->assertOk()->assertJsonCount(0, 'data');
        $this->getJson($step.'&media_ids[]='.$id)->assertOk()->assertJsonPath('data.0.id', $id);
        $original = $this->get($download)->assertOk()->assertHeader('Content-Type', 'image/jpeg')
            ->assertHeader('Cache-Control', 'no-store, private')->streamedContent();
        $this->assertSame($published['sha256'], hash('sha256', $original));
        $thumb = $this->get($published['thumb_url'])->assertOk()->assertHeader('Content-Type', 'image/png')
            ->assertHeader('Cache-Control', 'no-store, private')->streamedContent();
        $this->assertSame([320, 160], array_slice(getimagesizefromstring($thumb), 0, 2));

        $draft = $this->postJson($route.'/draft', ['version' => 1])->assertCreated()->json('data');
        $draftOnly = $this->uploadDraftSopPhoto($revision, 'operation_2');
        $design = $draft['design'];
        $design['steps'][1]['sop_media_ids'] = [$draftOnly->id];
        $token = $this->putJson($route.'/draft', ['token' => $draft['token'], 'design' => $design])
            ->assertOk()->json('data.save.token');
        $this->deleteJson($media.'/'.$draftOnly->id)->assertOk()->assertJsonPath('data.deleted', true)
            ->assertJsonPath('data.file_deleted', false);
        $this->getJson($route)->assertOk()->assertJsonPath('data.draft.design.steps.1.sop_media_ids', [$draftOnly->id]);
        $this->getJson($step.'&media_ids[]='.$draftOnly->id)->assertOk()->assertJsonPath('data.0.id', $draftOnly->id);
        $this->assertDatabaseHas('execution_route_sop_media', ['id' => $draftOnly->id, 'step_id' => '']);
        Storage::disk('local')->assertExists($draftOnly->path);
        unset($design['steps'][1]['sop_media_ids']);
        $this->putJson($route.'/draft', ['token' => $token, 'design' => $design])->assertOk();
        $this->assertDatabaseMissing('execution_route_sop_media', ['id' => $draftOnly->id]);
        Storage::disk('local')->assertMissing($draftOnly->path);

        $this->flushSession();
        $orderPhoto = $this->actingAs($fixture['users']['operator'])->get("/api/mes/v1/orders/{$order->id}/sop-media/{$id}")->assertOk();
        $this->assertSame($original, $orderPhoto->streamedContent());
        $this->flushSession();
        $foreign = User::factory()->create(['tenant_id' => Tenant::factory()->create()->id])->givePermissionTo(Execution::ENGINEER);
        $this->actingAs($foreign)->deleteJson($download)->assertNotFound();
        $this->assertDatabaseHas('execution_route_sop_media', ['id' => $id, 'step_id' => '']);
        Storage::disk('local')->assertExists($path);
    }

    public function test_discarding_a_draft_prunes_detached_sop_media_without_deleting_shared_files(): void
    {
        Storage::fake('local');
        $this->actingAs($this->actor(Execution::ENGINEER));
        $revision = $this->quickStartProduct('SOP-DISCARD')['route_revision_id'];
        $other = $this->quickStartProduct('SOP-SHARED')['route_revision_id'];
        $photo = $this->uploadDraftSopPhoto($revision);
        $shared = (array) $photo;
        unset($shared['id']);
        $sharedId = DB::table('execution_route_sop_media')->insertGetId([...$shared, 'product_revision_id' => $other]);
        $route = self::API."/routes/{$revision}";
        $draft = $this->getJson($route)->assertOk()->json('data.draft');
        $draft['design']['steps'] = [['id' => 'inspect', 'name' => '检查', 'number' => 1, 'actions' => [], 'sop_media_ids' => [(string) $photo->id]]];
        $token = $this->putJson($route.'/draft', $draft)->assertOk()->json('data.save.token');
        $this->deleteJson($route.'/sop-media/'.$photo->id)->assertOk()->assertJsonPath('data.file_deleted', false);
        $this->deleteJson($route.'/draft', ['token' => $token])->assertOk();
        $this->assertDatabaseMissing('execution_route_sop_media', ['id' => $photo->id]);
        $this->assertDatabaseHas('execution_route_sop_media', ['id' => $sharedId]);
        Storage::disk('local')->assertExists($photo->path);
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
            'bom' => [['id' => $material, 'qty' => '4', 'supply_mode' => 'factory_bind', 'step_id' => 'assembly']],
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
            ->assertOk()->assertJsonPath('data.inspection.valid', true)->assertJsonPath('data.inspection.requires_quality', false)
            ->assertJsonPath('data.inspection.may_publish', true)->assertJsonPath('data.save.previous_token', $draft['token'])
            ->assertJsonPath('data.save.request_id', 'refill-first-save')->json('data');
        $firstToken = $token = $save['save']['token'];
        $this->getJson(self::API.'/routes?q=REFILL')->assertOk()->assertJsonPath('data.0.quality_review_status', 'not_required')
            ->assertJsonPath('data.0.draft_author_name', $engineer->name);
        $pending = self::API.'/routes?quality_review_status=pending&per_page=1';
        $this->getJson($pending)->assertOk()->assertJsonPath('meta.total', 0);
        $this->getJson(self::API.'/routes?quality_review_status=unknown')->assertUnprocessable()->assertJsonValidationErrors('quality_review_status');
        $this->assertTrue(Str::isUlid($token));
        $this->assertNotSame($draft['token'], $token);
        $this->putJson($route.'/draft', ['token' => $draft['token'], 'design' => [...$design, 'title' => 'Stale tab']])
            ->assertConflict()->assertJsonPath('code', 'STALE_DRAFT')->assertJsonPath('details.current_token', $token);
        $this->putJson($route.'/draft', ['token' => $token, 'request_id' => '../invalid', 'design' => $design])
            ->assertUnprocessable()->assertJsonValidationErrors('request_id');
        $this->getJson($route.'/draft/receipts/not%20safe')->assertNotFound();
        $approval = ['token' => $token, 'fingerprint' => $save['inspection']['fingerprint']];
        $this->postJson($route.'/approve', $approval)->assertForbidden();
        $engineer->givePermissionTo(Execution::QUALITY);
        $this->getJson($pending)->assertOk()->assertJsonPath('meta.total', 1);
        $this->getJson($route)->assertOk()->assertJsonPath('data.inspection.may_approve', true);
        $this->postJson($route.'/approve', $approval)->assertOk()->assertJsonPath('data.inspection.reviewed', true)
            ->assertJsonPath('data.inspection.may_publish', true)->assertJsonPath('data.inspection.may_approve', false);
        $this->getJson($pending)->assertOk()->assertJsonPath('meta.total', 0);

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
        $this->actingAs($engineer)->postJson($route.'/approve', $approval)->assertOk()->assertJsonPath('data.inspection.reviewed', true);
        $this->putJson($route.'/draft', ['token' => $token, 'request_id' => 'refill-first-save', 'design' => $design])
            ->assertConflict()->assertJsonPath('code', 'IDEMPOTENCY_MISMATCH');
        $this->getJson($route.'/draft/receipts/refill-first-save')->assertOk()->assertJsonPath('data.token', $firstToken);
        $this->assertDatabaseHas('execution_route_versions', ['product_revision_id' => $revision, 'version' => 0, 'edited_by' => $engineer->id]);

        $this->actingAs($reviewer)->getJson($route)->assertOk()->assertJsonPath('data.inspection.may_approve', false)
            ->assertJsonPath('data.draft_token', $token)->assertJsonPath('data.workstations.0.id', $station)
            ->assertJsonPath('data.operation_templates.0.name', 'Refill assembly');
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
        $this->getJson($pending)->assertOk()->assertJsonPath('meta.total', 0);
        $this->getJson('/api/mes/v1/quality/summary')->assertOk()->assertJsonPath('data.route_approvals', 0);
        $this->deleteJson($route.'/draft', ['token' => $fork])->assertOk();
        $this->assertDatabaseCount('execution_route_versions', 1);
    }

    public function test_route_draft_preserves_incomplete_edits_while_publish_validate_and_standard_actions_enforce_chinese_rules(): void
    {
        $engineer = $this->actor(Execution::ENGINEER);
        $this->actingAs($engineer);
        $previousEnv = $_ENV['SESSION_LIFETIME'] ?? null;
        $previousServer = $_SERVER['SESSION_LIFETIME'] ?? null;
        $previousGetenv = getenv('SESSION_LIFETIME');
        try {
            unset($_ENV['SESSION_LIFETIME'], $_SERVER['SESSION_LIFETIME']);
            putenv('SESSION_LIFETIME');
            $sessionConfig = require base_path('config/session.php');
            $this->assertSame(1440, $sessionConfig['lifetime']);
        } finally {
            if ($previousEnv !== null) {
                $_ENV['SESSION_LIFETIME'] = $previousEnv;
            }
            if ($previousServer !== null) {
                $_SERVER['SESSION_LIFETIME'] = $previousServer;
            }
            putenv($previousGetenv === false ? 'SESSION_LIFETIME' : 'SESSION_LIFETIME='.$previousGetenv);
        }

        $line = Line::factory()->create(['tenant_id' => $this->tenant->id]);
        $station = Workstation::factory()->create(['line_id' => $line->id, 'is_active' => true]);
        $material = Material::factory()->create(['tenant_id' => $this->tenant->id, 'is_active' => true]);
        $labelAction = $this->action('VAL-LABEL', 'unit_label_confirm');
        $sheetAction = $this->action('VAL-SHEET', 'inspection_sheet', [
            'title' => '过程检验',
            'items' => [['id' => 'base_item', 'label' => '基础项', 'type' => 'boolean', 'required' => true]],
        ]);
        $testAction = $this->action('VAL-TEST', 'device_test');

        // Standard actions remain strictly validated at creation time.
        $this->postJson(self::API.'/standard-actions', [
            'code' => 'EMPTY-ITEMS', 'name' => '空检验表动作', 'kind' => 'inspection_sheet',
            'parameters' => ['title' => '空表', 'items' => []],
        ])->assertUnprocessable()->assertJsonValidationErrors('parameters.items');
        $this->postJson(self::API.'/standard-actions', [
            'code' => 'EMPTY-OK', 'name' => '空合格值动作', 'kind' => 'inspection_sheet',
            'parameters' => ['title' => '缺合格值', 'items' => [
                ['id' => 'finish', 'type' => 'enum', 'label' => '表面', 'options' => ['光滑'], 'ok_values' => [], 'required' => true],
            ]],
        ])->assertUnprocessable()->assertJsonValidationErrors('parameters.items.0.ok_values');

        $revision = $this->quickStartProduct('ROUTE-VALIDATION')['revision']['id'];
        $route = self::API."/routes/{$revision}";
        $draft = $this->getJson($route)->assertOk()->json('data.draft');

        $incompleteStep = [
            'id' => 'inspect', 'name' => '尺寸检验', 'number' => 20, 'responsible' => '质检员', 'station_id' => $station->id,
            'ppe' => ['  '],
            'tools' => [['name' => ' ']],
            'consumables' => [['name' => '']],
            'actions' => [
                [
                    'id' => 'measure',
                    'action_version_id' => $sheetAction,
                    'parameters' => ['items' => [
                        ['id' => 'length', 'type' => 'numeric', 'label' => '', 'min' => '20 mm', 'required' => true],
                        ['id' => 'finish', 'type' => 'enum', 'label' => '表面', 'options' => ['光滑'], 'ok_values' => [], 'required' => true],
                    ]],
                ],
                [
                    'id' => 'dev_test',
                    'action_version_id' => $testAction,
                    'test_report' => ['mode' => 'manual', 'min_reports' => 1, 'measurements' => [['id' => '']]],
                ],
            ],
        ];
        $emptyItemsStep = [
            'id' => 'empty_sheet_step', 'name' => '空检验表工序', 'number' => 30, 'responsible' => '质检员', 'station_id' => $station->id,
            'actions' => [[
                'id' => 'empty_sheet',
                'action_version_id' => $sheetAction,
                'parameters' => ['title' => '已清空表', 'items' => []],
            ]],
        ];
        $labelStep = [
            'id' => 'label_step', 'name' => '首次贴码', 'number' => 10, 'responsible' => '装配员', 'station_id' => $station->id,
            'actions' => [['id' => 'label_act', 'action_version_id' => $labelAction]],
        ];
        $designPayload = [
            ...$draft['design'],
            'title' => '带草稿校验的路线',
            'line_id' => $line->id,
            // Place inspect before label_step so graph topological sort reorders it and verifies original index mapping.
            'steps' => [$incompleteStep, $emptyItemsStep, $labelStep],
            'graph' => [
                'version' => 1,
                'edges' => [
                    ['from' => 'label_step', 'to' => 'inspect'],
                    ['from' => 'inspect', 'to' => 'empty_sheet_step'],
                ],
            ],
            'fqc' => ['', '外观', '外观'],
            'bom' => [['id' => $material->id, 'qty' => '1.0001', 'step_id' => 'label_step', 'supply_mode' => 'factory_consumable']],
        ];

        $saved = $this->putJson($route.'/draft', ['token' => $draft['token'], 'design' => $designPayload])
            ->assertOk()
            ->assertJsonPath('data.inspection.valid', false)
            ->json('data');
        $expectedPersistedStep = $incompleteStep;
        $expectedPersistedStep['ppe'] = [null];
        $expectedPersistedStep['tools'] = [['name' => null]];
        $expectedPersistedStep['consumables'] = [['name' => null]];
        $expectedPersistedStep['actions'][0]['parameters']['items'][0]['label'] = null;
        $expectedPersistedStep['actions'][1]['test_report']['measurements'] = [['id' => null]];

        $this->assertSame($expectedPersistedStep, $saved['draft']['design']['steps'][0]);
        $this->assertSame([], $saved['draft']['design']['steps'][1]['actions'][0]['parameters']['items']);
        $this->assertSame([null, '外观', '外观'], $saved['draft']['design']['fqc']);
        $this->assertSame('1.0001', $saved['draft']['design']['bom'][0]['qty']);

        $reloaded = $this->getJson($route)->assertOk()->json('data');
        $this->assertSame($expectedPersistedStep, $reloaded['design']['steps'][0]);
        $this->assertSame([], $reloaded['design']['steps'][1]['actions'][0]['parameters']['items']);

        // Operation template saves incomplete step when named, while blank template name returns Chinese 422.
        $this->postJson(self::API.'/operation-templates', ['name' => '未填完检验工序', 'step' => $incompleteStep])
            ->assertCreated();
        $this->postJson(self::API.'/operation-templates', ['name' => '', 'step' => $incompleteStep])
            ->assertUnprocessable()->assertJsonPath('code', 'VALIDATION_FAILED')
            ->assertJsonPath('errors.name.0', '请填写工序名称后再保存为工序模板。');

        // Publish is strictly blocked by RouteCompiler.
        $this->postJson($route.'/publish', ['token' => $saved['save']['token']])
            ->assertUnprocessable()->assertJsonPath('code', 'VALIDATION_FAILED');

        // Validate pinpoints original step index even under graph topological reordering.
        $validateItems = $this->postJson($route.'/validate', ['design' => $designPayload])
            ->assertOk()->assertJsonPath('data.valid', false)->json('data.errors');
        $this->assertArrayHasKey('steps.0.ppe.0', $validateItems);

        // Fix step 0 SOP & sheet, verify empty items[] on step 1 is still caught at compile time (not hidden by default action items).
        $fixStep0 = $designPayload;
        $fixStep0['steps'][0]['ppe'] = ['手套'];
        $fixStep0['steps'][0]['tools'] = [['name' => '扭矩扳手']];
        $fixStep0['steps'][0]['consumables'] = [['name' => '胶带']];
        $emptySheetErrors = $this->postJson($route.'/validate', ['design' => [
            ...$fixStep0,
            'steps' => [$emptyItemsStep, $fixStep0['steps'][0], $labelStep],
            'graph' => ['version' => 1, 'edges' => [['from' => 'label_step', 'to' => 'empty_sheet_step'], ['from' => 'empty_sheet_step', 'to' => 'inspect']]],
        ]])->assertOk()->assertJsonPath('data.valid', false)->json('data.errors');
        $this->assertSame(['请至少添加一项过程检验项目。'], $emptySheetErrors['steps.0.actions.0.parameters.items']);

        // Fix FQC & BOM only after testing item/test_report errors through compile().
        $fixBothSteps = $fixStep0;
        $fixBothSteps['steps'][1] = [
            'id' => 'empty_sheet_step', 'name' => '完整检验', 'number' => 30, 'responsible' => '质检员', 'station_id' => $station->id,
            'actions' => [['id' => 'empty_sheet', 'action_version_id' => $sheetAction]],
        ];
        $sheetCompileErrors = $this->postJson($route.'/validate', ['design' => $fixBothSteps])
            ->assertOk()->assertJsonPath('data.valid', false)->json('data.errors');
        $this->assertSame(['请填写检验项名称，或删除空的检验项。'], $sheetCompileErrors['steps.0.actions.0.parameters.items.0.label']);
        $this->assertSame(['数值型检验项的下限、上限、标称值与公差须填写纯数字（单位请填在“单位”栏）。'], $sheetCompileErrors['steps.0.actions.0.parameters.items.0.min']);
        $this->assertSame(['请选择有效的枚举合格值。'], $sheetCompileErrors['steps.0.actions.0.parameters.items.1.ok_values']);

        // Make inspection_sheet valid, verify test_report errors, FQC duplicate, and BOM 4-decimal errors trigger at compile time.
        $fixBothSteps['steps'][0]['actions'][0]['parameters']['items'] = [
            ['id' => 'length', 'type' => 'numeric', 'label' => '长度', 'min' => '20', 'required' => true],
            ['id' => 'finish', 'type' => 'enum', 'label' => '表面', 'options' => ['光滑'], 'ok_values' => ['光滑'], 'required' => true],
        ];
        $testReportErrors = $this->postJson($route.'/validate', ['design' => $fixBothSteps])
            ->assertOk()->assertJsonPath('data.valid', false)->json('data.errors');
        $this->assertSame(['请填写测试测项标识，或删除空测项。'], $testReportErrors['steps.0.actions.1.test_report.measurements.0.id']);

        $fixBothSteps['steps'][0]['actions'][1]['test_report']['measurements'] = [['id' => 'leak']];
        $fqcErrors = $this->postJson($route.'/validate', ['design' => $fixBothSteps])
            ->assertOk()->assertJsonPath('data.valid', false)->json('data.errors');
        $this->assertSame(['请填写终检项目内容，或删除空行。'], $fqcErrors['fqc.0']);

        $fixBothSteps['fqc'] = ['外观', '外观'];
        $fqcDupErrors = $this->postJson($route.'/validate', ['design' => $fixBothSteps])
            ->assertOk()->assertJsonPath('data.valid', false)->json('data.errors');
        $this->assertSame(['FQC 终检清单存在重复项目，请删除重复项。'], $fqcDupErrors['fqc.1']);

        $fixBothSteps['fqc'] = ['外观'];
        $bomErrors = $this->postJson($route.'/validate', ['design' => $fixBothSteps])
            ->assertOk()->assertJsonPath('data.valid', false)->json('data.errors');
        $this->assertSame(['BOM 单台用量须为不小于 0 的数字，最多保留 3 位小数。'], $bomErrors['bom.0.qty']);
    }

    public function test_operation_templates_can_be_deleted_with_tenant_and_permission_isolation(): void
    {
        $engineer = $this->actor(Execution::ENGINEER);
        $this->actingAs($engineer);
        $templates = self::API.'/operation-templates';
        $action = $this->action('PREPARE', 'instruction', ['text' => 'Check the work area.']);
        $step = ['id' => 'prepare', 'name' => '检查作业区', 'number' => 1, 'actions' => [
            ['id' => 'check_area', 'action_version_id' => $action],
        ]];
        $first = $this->postJson($templates, ['name' => '作业前准备', 'step' => $step + [
            'sop_media_ids' => [42], 'failure_routing' => ['mode' => 'route_back', 'target_step_id' => 'other'],
            'quality_disposition' => ['mode' => 'rework_retest', 'target_step_id' => 'other'],
        ]])->assertCreated()->assertJsonMissingPath('data.step.sop_media_ids')
            ->assertJsonMissingPath('data.step.failure_routing')->assertJsonMissingPath('data.step.quality_disposition')->json('data');
        $firstId = $first['id'];
        $secondId = $this->postJson($templates, ['name' => '作业前准备', 'step' => $step])->assertCreated()->json('data.id');

        $product = $this->quickStartProduct('PREP-ROUTE');
        $route = self::API.'/routes/'.$product['revision']['id'];
        $draft = $this->getJson($route)->assertOk()->json('data.draft');
        $copiedStep = [...$first['step'], 'id' => 'copied_prepare'];
        $token = $this->putJson($route.'/draft', [
            'token' => $draft['token'], 'request_id' => 'copy-operation-template',
            'design' => [...$draft['design'], 'steps' => [$copiedStep]],
        ])->assertOk()->json('data.save.token');

        $target = $templates.'/'.$firstId;
        $this->actingAs($this->actor(Execution::QUALITY))->deleteJson($target)
            ->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');
        $this->assertDatabaseHas('execution_operation_templates', ['id' => $firstId, 'tenant_id' => $this->tenant->id]);
        $this->assertDatabaseHas('execution_operation_templates', ['id' => $secondId, 'tenant_id' => $this->tenant->id]);

        $other = Tenant::create(['name' => 'Other tenant']);
        $otherEngineer = User::factory()->create(['tenant_id' => $other->id])->givePermissionTo(Execution::ENGINEER);
        $this->actingAs($otherEngineer)->deleteJson($target)->assertNotFound()->assertJsonPath('code', 'NOT_FOUND');
        $this->assertDatabaseHas('execution_operation_templates', ['id' => $firstId, 'tenant_id' => $this->tenant->id]);
        $this->assertDatabaseHas('execution_operation_templates', ['id' => $secondId, 'tenant_id' => $this->tenant->id]);

        $this->actingAs($engineer);
        foreach (['abc', '0', '-1', '999999'] as $id) {
            $this->deleteJson($templates.'/'.$id)->assertNotFound()->assertJsonPath('code', 'NOT_FOUND');
        }

        $this->deleteJson($target)->assertOk()->assertJsonPath('data.id', $firstId)->assertJsonPath('data.deleted', true);
        $this->assertDatabaseMissing('execution_operation_templates', ['id' => $firstId]);
        $this->assertDatabaseHas('execution_operation_templates', ['id' => $secondId, 'tenant_id' => $this->tenant->id]);
        $this->getJson($templates)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $secondId);
        $this->deleteJson($target)->assertNotFound()->assertJsonPath('code', 'NOT_FOUND');

        $this->getJson($route)->assertOk()->assertJsonPath('data.draft_token', $token)
            ->assertJsonCount(1, 'data.design.steps')->assertJsonPath('data.design.steps.0.id', $copiedStep['id'])
            ->assertJsonPath('data.design.steps.0.name', $copiedStep['name'])
            ->assertJsonPath('data.design.steps.0.actions.0.action_version_id', $action)
            ->assertJsonCount(1, 'data.operation_templates')->assertJsonPath('data.operation_templates.0.id', $secondId);
    }

    public function test_material_updates_preserve_omitted_fields_and_refresh_route_options_without_rewriting_the_erp_bom(): void
    {
        $this->actingAs($this->actor(Execution::ENGINEER));
        $revision = $this->quickStartProduct('PUMP-UNIT')['revision']['id'];
        $id = $this->postJson(self::API.'/materials', ['code' => 'PUMP', 'name' => '水泵', 'tracking_type' => 'none'])
            ->assertCreated()->assertJsonPath('data.tracking_type', 'none')->json('data.id');
        $url = self::API."/materials/{$id}";
        $bom = [['id' => $id, 'code' => 'PUMP', 'step' => 1, 'qty' => 1]];
        DB::table('execution_boms')->insert([
            'product_revision_id' => $revision, 'source_ref' => 'ERP-PUMP', 'snapshot_at' => now(), 'materials' => Execution::json($bom),
        ]);

        $this->patchJson($url, [
            'code' => 'PUMP', 'name' => '冷却水泵', 'tracking_type' => 'serial', 'unit_of_measure' => '台',
            'tracking_reason' => '逐件记录', 'confirm_impact' => true,
        ])->assertOk()->assertJsonPath('data.code', 'PUMP')->assertJsonPath('data.name', '冷却水泵')
            ->assertJsonPath('data.tracking_type', 'serial')->assertJsonPath('data.unit_of_measure', '台');
        $route = self::API."/routes/{$revision}";
        $this->getJson($route)->assertOk()->assertJsonPath('data.materials.0.id', $id)
            ->assertJsonPath('data.materials.0.tracking_type', 'serial')
            ->assertJsonPath('data.erp_rows.0.name', '冷却水泵')->assertJsonPath('data.erp_rows.0.tracking_type', 'serial')
            ->assertJsonPath('data.erp_bom.rows.0.tracking_type', 'serial');
        $this->patchJson($url, ['tracking_type' => 'batch', 'unit_of_measure' => '', 'tracking_reason' => '按批追溯', 'confirm_impact' => true])
            ->assertOk()->assertJsonPath('data.tracking_type', 'batch')->assertJsonPath('data.unit_of_measure', '台')
            ->assertJsonPath('data.code', 'PUMP')->assertJsonPath('data.name', '冷却水泵');
        $this->putJson($url, ['is_active' => false])->assertOk()->assertJsonPath('data.tracking_type', 'batch');
        $this->getJson($route.'/options')->assertOk()->assertJsonCount(0, 'data.materials')
            ->assertJsonPath('data.erp_rows.0.tracking_type', 'batch');
        $snapshot = DB::table('execution_boms')->where('product_revision_id', $revision)->value('materials');
        $this->assertEquals($bom, json_decode($snapshot, true, flags: JSON_THROW_ON_ERROR));
    }

    public function test_material_update_checks_write_access_tenant_and_validation_before_changing_tracking(): void
    {
        $material = Material::factory()->create(['tenant_id' => $this->tenant->id, 'tracking_type' => 'none']);
        $foreign = Material::factory()->create(['tenant_id' => Tenant::factory()->create()->id]);
        $url = self::API."/materials/{$material->id}";
        $update = ['tracking_type' => 'serial', 'tracking_reason' => '逐件记录'];
        $this->patchJson($url, $update)->assertUnauthorized();
        $this->actingAs($this->actor(Execution::QUALITY))->patchJson($url, $update)
            ->assertForbidden()->assertJsonPath('required_permissions', [Execution::ENGINEER, 'tab:materials']);
        $this->actingAs($this->actor('tab:materials'))->patchJson(self::API."/materials/{$foreign->id}", $update)->assertNotFound();
        $this->patchJson($url, [])->assertUnprocessable()->assertJsonValidationErrors('_');
        $this->patchJson($url, ['tracking_type' => 'unknown'])->assertUnprocessable()->assertJsonValidationErrors('tracking_type');
        $this->patchJson($url, [...$update, 'tenant_id' => $foreign->tenant_id])->assertUnprocessable()->assertJsonValidationErrors('tenant_id');
        $this->assertSame('none', $material->refresh()->tracking_type);
        $this->patchJson($url, $update)->assertOk()->assertJsonPath('data.tracking_type', 'serial');
        $material->delete();
        $this->patchJson($url, $update)->assertNotFound();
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

    public function test_template_bom_supply_mode_crud_resets_to_live_tracking_and_is_scoped(): void
    {
        $template = $this->supplyTemplate();
        $material = Material::factory()->create(['tenant_id' => $this->tenant->id, 'tracking_type' => 'batch']);
        $foreign = Material::factory()->create(['tenant_id' => Tenant::factory()->create()->id]);
        $bom = self::API."/templates/{$template->id}/bom";
        $data = ['material_id' => $material->id, 'quantity_per_unit' => 2, 'supply_mode' => 'supplier_provided'];
        $this->postJson($bom, $data)->assertUnauthorized();
        $this->actingAs($this->actor(Execution::QUALITY))->postJson($bom, $data)->assertForbidden();
        $this->actingAs($this->actor(Execution::ENGINEER));
        $this->postJson($bom, [...$data, 'material_id' => $foreign->id])->assertUnprocessable()->assertJsonValidationErrors('material_id');
        $this->postJson($bom, [...$data, 'supply_mode' => 'invalid'])->assertUnprocessable()
            ->assertJsonPath('errors.supply_mode.0', '请选择有效的供料方式。');
        $id = $this->postJson($bom, $data)->assertCreated()->assertJsonPath('data.material.tracking_type', 'batch')
            ->assertJsonPath('data.material.unit_of_measure', $material->unit_of_measure)
            ->assertJsonPath('data.supply_mode', 'supplier_provided')->assertJsonPath('data.effective_supply_mode', 'supplier_provided')
            ->json('data.id');
        $url = $bom.'/'.$id;
        $this->patchJson($url, ['supply_mode' => 'factory_bind'])->assertOk()->assertJsonPath('data.effective_supply_mode', 'factory_bind');
        $this->putJson($url, ['notes' => '手动绑定'])->assertOk()->assertJsonPath('data.supply_mode', 'factory_bind');
        $this->patchJson($url, ['supply_mode' => 'invalid'])->assertUnprocessable()->assertJsonValidationErrors('supply_mode');
        $this->patchJson($url, ['supply_mode' => null])->assertOk()->assertJsonStructure(['data' => ['supply_mode']])
            ->assertJsonPath('data.supply_mode', null)->assertJsonPath('data.effective_supply_mode', 'factory_consumable');
        $this->assertDatabaseHas('bom_items', ['id' => $id, 'supply_mode' => null]);
        $material->update(['tracking_type' => 'serial']);
        $this->getJson($bom)->assertOk()->assertJsonPath('data.0.material.tracking_type', 'serial')
            ->assertJsonPath('data.0.effective_supply_mode', 'factory_bind');
        $child = ProductType::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->postJson($bom, ['product_type_id' => $child->id, 'quantity_per_unit' => 1])
            ->assertCreated()->assertJsonPath('data.effective_supply_mode', 'factory_bind');
        $this->deleteJson($url)->assertOk();
        $this->assertSoftDeleted('bom_items', ['id' => $id]);
    }

    public function test_bom_supply_mode_import_checks_the_snapshot_even_when_the_csv_overrides_the_mode(): void
    {
        $this->actingAs($this->actor(Execution::ENGINEER));
        $template = $this->supplyTemplate();
        $bom = self::API."/templates/{$template->id}/bom";
        $material = Material::factory()->create(['tenant_id' => $this->tenant->id, 'code' => 'SEAL']);
        $id = $this->postJson($bom, ['material_id' => $material->id, 'quantity_per_unit' => 1])->assertCreated()->json('data.id');
        $preview = fn (string $csv) => $this->post($bom.'/import-preview', [
            'file' => UploadedFile::fake()->createWithContent('bom.csv', $csv),
        ])->assertOk();
        $header = "material_code,quantity_per_unit,supply_mode\n";
        $preview($header."SEAL,2,invalid\n")->assertJsonPath('data.can_import', false)
            ->assertJsonPath('data.rows.0.errors.supply_mode.0', '请选择有效的供料方式。');
        $csv = $header."SEAL,2,factory_consumable\n";
        $token = $preview($csv)->assertJsonPath('data.rows.0.item.supply_mode', 'factory_consumable')->json('data.token');
        $this->patchJson($bom.'/'.$id, ['supply_mode' => 'supplier_provided'])->assertOk();
        $this->postJson($bom.'/import', ['token' => $token], ['Idempotency-Key' => (string) Str::uuid()])
            ->assertConflict()->assertJsonPath('code', 'STALE_PREVIEW');
        $this->assertDatabaseHas('bom_items', ['id' => $id, 'supply_mode' => 'supplier_provided', 'quantity_per_unit' => 1]);

        $token = $preview($csv)->json('data.token');
        $headers = ['Idempotency-Key' => (string) Str::uuid()];
        $result = $this->postJson($bom.'/import', ['token' => $token], $headers)->assertOk()
            ->assertJsonPath('data.items.0.supply_mode', 'factory_consumable')->json();
        $this->postJson($bom.'/import', ['token' => $token], $headers)->assertOk()->assertExactJson($result);
        $preview("material_code,quantity_per_unit\nSEAL,3\n")->assertJsonPath('data.rows.0.item.supply_mode', 'factory_consumable');
    }

    public function test_erp_bom_import_applies_only_valid_modes_and_blank_service_inputs_restore_tracking(): void
    {
        $this->actingAs($this->actor(Execution::ENGINEER));
        $template = $this->supplyTemplate();
        $material = Material::factory()->create(['tenant_id' => $this->tenant->id, 'tracking_type' => 'none']);
        $service = app(BomService::class);
        $item = $service->addItem($template, ['material_id' => $material->id, 'quantity_per_unit' => 1, 'supply_mode' => '']);
        $this->assertNull($item->fresh()->supply_mode);
        $component = ['material_code' => $material->code, 'quantity_per_unit' => 2];
        $import = fn (array $data) => app(BomImportService::class)->import([[
            'product_type_code' => $template->productType->code, 'components' => [$data],
        ]]);
        $this->assertSame(1, $import($component + ['supply_mode' => 'supplier_provided'])['updated']);
        $this->assertSame('supplier_provided', $item->fresh()->supply_mode);
        $this->assertSame(1, $import($component + ['supply_mode' => 'invalid'])['updated']);
        $this->assertSame('supplier_provided', $item->fresh()->supply_mode);
        $this->assertSame(1, $import($component)['updated']);
        $this->assertSame('supplier_provided', $item->fresh()->supply_mode);
        $item = $service->updateItem($item, ['supply_mode' => '']);
        $this->assertNull($item->supply_mode);
        $this->assertSame('factory_consumable', $item->effectiveSupplyMode());
    }

    public function test_route_draft_inherits_all_explicit_supply_modes_and_exposes_sorted_template_references(): void
    {
        $this->actingAs($this->actor(Execution::ENGINEER));
        $template = $this->supplyTemplate();
        $step = TemplateStep::factory()->create(['process_template_id' => $template->id, 'step_number' => 20]);
        $revision = ProductRevision::factory()->released()->create([
            'product_type_id' => $template->product_type_id, 'process_template_id' => $template->id,
        ]);
        $rows = [];
        foreach (['GLUE' => 'factory_consumable', 'PUMP' => 'supplier_provided', 'VALVE' => 'factory_bind', 'BOLT' => null] as $code => $mode) {
            $material = Material::factory()->create(['tenant_id' => $this->tenant->id, 'code' => $code, 'tracking_type' => 'batch']);
            $template->bomItems()->create([
                'material_id' => $material->id, 'quantity_per_unit' => 2, 'template_step_id' => $step->id,
                'sort_order' => $code === 'BOLT' ? 0 : 1, 'supply_mode' => $mode,
            ]);
            $rows[] = ['id' => $material->id, 'code' => $code, 'step' => 20, 'qty' => 2];
        }
        $template->bomItems()->create([
            'product_type_id' => ProductType::factory()->create(['tenant_id' => $this->tenant->id])->id, 'quantity_per_unit' => 1,
        ]);
        DB::table('execution_boms')->insert([
            'product_revision_id' => $revision->id, 'source_ref' => 'ERP-SUPPLY', 'snapshot_at' => now(), 'materials' => Execution::json($rows),
        ]);
        $route = self::API."/routes/{$revision->id}";
        $this->postJson($route.'/draft')->assertCreated()->assertJsonPath('data.design.source', 'erp')
            ->assertJsonPath('data.design.bom.0.step_id', 'step_20')->assertJsonPath('data.design.bom.0.supply_mode', 'factory_consumable')
            ->assertJsonPath('data.design.bom.1.supply_mode', 'supplier_provided')
            ->assertJsonPath('data.design.bom.2.supply_mode', 'factory_bind')->assertJsonMissingPath('data.design.bom.3.supply_mode');
        foreach ([$route, $route.'/options'] as $url) {
            $this->getJson($url)->assertOk()->assertJsonCount(4, 'data.template_bom')
                ->assertJsonPath('data.erp_rows.0.template_supply_mode', 'factory_consumable')
                ->assertJsonPath('data.erp_rows.1.template_supply_mode', 'supplier_provided')
                ->assertJsonPath('data.erp_rows.2.template_supply_mode', 'factory_bind')
                ->assertJsonPath('data.erp_rows.3.template_supply_mode', null)
                ->assertJsonPath('data.template_bom.0.material_id', $rows[3]['id'])->assertJsonPath('data.template_bom.0.code', 'BOLT')
                ->assertJsonPath('data.template_bom.0.tracking_type', 'batch')->assertJsonPath('data.template_bom.0.quantity_per_unit', '2.0000')
                ->assertJsonPath('data.template_bom.0.step_number', 20)->assertJsonPath('data.template_bom.0.supply_mode', null)
                ->assertJsonPath('data.template_bom.0.effective_supply_mode', 'factory_consumable')
                ->assertJsonPath('data.template_bom.1.code', 'GLUE')->assertJsonPath('data.template_bom.2.supply_mode', 'supplier_provided');
        }
        $this->assertEquals($rows, json_decode(DB::table('execution_boms')->where('product_revision_id', $revision->id)->value('materials'), true));
        $other = User::factory()->create(['tenant_id' => Tenant::factory()->create()->id])->givePermissionTo(Execution::ENGINEER);
        $this->actingAs($other)->getJson($route.'/options')->assertNotFound();
        $this->getJson($route)->assertNotFound();
        $this->getJson(self::API."/templates/{$template->id}/bom")->assertNotFound();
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
        ])->assertOk()->assertJsonPath('data.craft_bindings.0.craft_ids', [$craft])
            ->assertJsonPath('data.craft_bindings.0.user_name', $engineer->name);
        $this->actingAs($this->actor(Execution::ENGINEER))->getJson(self::API.'/workstations/'.$station->id)
            ->assertOk()->assertJsonPath('data.craft_bindings.0.user_name', null);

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

    public function test_workstation_code_is_required_on_create_and_optional_but_validated_on_update(): void
    {
        $line = Line::factory()->create(['tenant_id' => $this->tenant->id]);
        $station = Workstation::factory()->create(['line_id' => $line->id, 'code' => 'ASSEMBLY']);
        $otherStation = Workstation::factory()->create(['line_id' => $line->id, 'code' => 'INSPECTION']);
        $capability = WorkstationType::factory()->create(['tenant_key' => $this->tenant->id]);
        $this->actingAs($this->actor(Execution::ENGINEER));

        $this->postJson(self::API."/lines/{$line->id}/workstations", ['name' => 'New station'])
            ->assertUnprocessable()->assertJsonValidationErrors('code');

        $url = self::API."/workstations/{$station->id}";
        $this->patchJson($url, [
            'code' => $station->code,
            'name' => 'Final assembly',
            'workstation_type_id' => $capability->id,
            'execution_capacity' => 4,
        ])->assertOk()->assertJsonPath('data.code', $station->code)->assertJsonPath('data.name', 'Final assembly')
            ->assertJsonPath('data.workstation_type_id', $capability->id)->assertJsonPath('data.execution_capacity', 4);
        $this->putJson($url, ['code' => 'FINAL-ASSEMBLY'])
            ->assertOk()->assertJsonPath('data.code', 'FINAL-ASSEMBLY');
        $this->patchJson($url, ['code' => ''])->assertUnprocessable()->assertJsonValidationErrors('code');
        $this->patchJson($url, ['code' => $otherStation->code])->assertUnprocessable()->assertJsonValidationErrors('code');
        $this->patchJson($url, ['execution_capacity' => 5])
            ->assertOk()->assertJsonPath('data.execution_capacity', 5)->assertJsonPath('data.code', 'FINAL-ASSEMBLY');
    }

    public function test_engineer_without_a_tenant_can_patch_a_workstation_code_and_capacity(): void
    {
        $engineer = User::factory()->create(['tenant_id' => null])->givePermissionTo(Execution::ENGINEER);
        $line = Line::factory()->create(['tenant_id' => null]);
        $station = Workstation::factory()->create(['line_id' => $line->id, 'code' => 'BENCH']);

        $this->actingAs($engineer)->patchJson(self::API."/workstations/{$station->id}", [
            'code' => $station->code,
            'execution_capacity' => 4,
        ])->assertOk()->assertJsonPath('data.code', $station->code)->assertJsonPath('data.execution_capacity', 4);
    }

    #[DataProvider('masterDataCodeResources')]
    public function test_master_data_code_is_required_on_create_and_optional_but_validated_on_update(string $resource, array $changes, array $requestOnly = []): void
    {
        $this->actingAs($this->actor(Execution::ENGINEER));
        $collection = self::API.'/'.$resource;
        $this->postJson($collection, ['name' => 'Missing code'])->assertUnprocessable()->assertJsonValidationErrors('code');
        $id = $this->postJson($collection, ['code' => 'ORIGINAL', 'name' => 'Original'])->assertCreated()->json('data.id');
        $this->postJson($collection, ['code' => 'OTHER', 'name' => 'Other'])->assertCreated();

        $url = $collection.'/'.$id;
        $this->patchJson($url, ['code' => 'ORIGINAL', ...$changes, ...$requestOnly])->assertOk()
            ->assertJsonPath('data.code', 'ORIGINAL')->assertJson(['data' => $changes]);
        $this->putJson($url, ['code' => 'RENAMED'])->assertOk()->assertJsonPath('data.code', 'RENAMED');
        $this->patchJson($url, ['code' => ''])->assertUnprocessable()->assertJsonValidationErrors('code');
        $this->patchJson($url, ['code' => 'OTHER'])->assertUnprocessable()->assertJsonValidationErrors('code');
        $this->patchJson($url, ['name' => 'Updated again'])->assertOk()
            ->assertJsonPath('data.name', 'Updated again')->assertJsonPath('data.code', 'RENAMED');
    }

    public static function masterDataCodeResources(): array
    {
        return [
            'lines' => ['lines', ['name' => 'Updated line', 'description' => 'Updated line description']],
            'materials' => ['materials', ['name' => 'Updated material', 'tracking_type' => 'serial'], ['tracking_reason' => '改为逐件追溯']],
            'products' => ['products', ['name' => 'Updated product']],
            'capabilities' => ['capabilities', ['name' => 'Updated capability']],
        ];
    }

    public function test_revision_code_is_required_on_create_and_optional_but_validated_on_draft_update(): void
    {
        $this->actingAs($this->actor(Execution::ENGINEER));
        $product = ProductType::factory()->create(['tenant_id' => $this->tenant->id]);
        $collection = self::API."/products/{$product->id}/revisions";
        $this->postJson($collection, ['description' => 'Missing code'])->assertUnprocessable()->assertJsonValidationErrors('revision_code');
        $id = $this->postJson($collection, ['revision_code' => 'A.1'])->assertCreated()->json('data.id');
        $this->postJson($collection, ['revision_code' => 'A.2'])->assertCreated();

        $url = self::API.'/revisions/'.$id;
        $this->patchJson($url, ['revision_code' => 'A.1', 'description' => 'Updated draft'])->assertOk()
            ->assertJsonPath('data.revision_code', 'A.1')->assertJsonPath('data.description', 'Updated draft');
        $this->putJson($url, ['revision_code' => 'B.1'])->assertOk()->assertJsonPath('data.revision_code', 'B.1');
        $this->patchJson($url, ['revision_code' => ''])->assertUnprocessable()->assertJsonValidationErrors('revision_code');
        $this->patchJson($url, ['revision_code' => 'A.2'])->assertUnprocessable()->assertJsonValidationErrors('revision_code');
        $this->patchJson($url, ['description' => 'Updated again'])->assertOk()
            ->assertJsonPath('data.description', 'Updated again')->assertJsonPath('data.revision_code', 'B.1');
    }

    public function test_template_name_is_validated_on_create_and_update(): void
    {
        $this->actingAs($this->actor(Execution::ENGINEER));
        $product = ProductType::factory()->create(['tenant_id' => $this->tenant->id]);
        $collection = self::API."/products/{$product->id}/templates";
        $this->postJson($collection, ['version' => 1])->assertUnprocessable()->assertJsonValidationErrors('name');
        $id = $this->postJson($collection, ['name' => 'Original template'])->assertCreated()->json('data.id');

        $url = self::API.'/templates/'.$id;
        $this->patchJson($url, ['name' => 'Updated template'])->assertOk()->assertJsonPath('data.name', 'Updated template');
        $this->putJson($url, ['name' => 'Renamed template'])->assertOk()->assertJsonPath('data.name', 'Renamed template');
        $this->patchJson($url, ['name' => ''])->assertUnprocessable()->assertJsonValidationErrors('name');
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

    public function test_admin_can_delete_a_quick_start_product_and_its_draft_data(): void
    {
        Storage::fake('local');
        $engineer = $this->actor(Execution::ENGINEER);
        $this->actingAs($engineer);
        $draftProduct = $this->quickStartProduct('DRAFT-PRODUCT');
        $product = $draftProduct['product']['id'];
        $revision = $draftProduct['revision']['id'];
        $template = $draftProduct['template']['id'];

        $line = Line::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->postJson(self::API."/lines/{$line->id}/product-types", ['product_type_ids' => [$product]])
            ->assertOk()->assertJsonPath('data.product_type_ids', [$product]);
        $this->postJson(self::API.'/materials', ['code' => 'DRAFT-PART', 'name' => 'Trial part'])->assertCreated();
        $bom = self::API."/templates/{$template}/bom";
        $csv = UploadedFile::fake()->createWithContent('bom.csv', "material_code,quantity_per_unit\nDRAFT-PART,1\n");
        $preview = $this->post($bom.'/import-preview', ['file' => $csv])->assertOk()
            ->assertJsonPath('data.can_import', true)->json('data.token');
        $item = $this->postJson($bom.'/import', ['token' => $preview], ['Idempotency-Key' => (string) Str::uuid()])
            ->assertOk()->assertJsonPath('data.created', 1)->json('data.items.0.id');
        $this->assertDatabaseHas('mes_bom_import_commits', ['process_template_id' => $template, 'preview_token' => $preview]);

        $route = self::API."/revisions/{$revision}/route";
        $draft = $this->getJson($route)->assertOk()->assertJsonPath('data.selected_version', 0)->json('data.draft');
        $this->putJson($route.'/draft', [
            'token' => $draft['token'], 'request_id' => 'draft-product-save',
            'design' => [...$draft['design'], 'title' => 'Trial route', 'line_id' => $line->id],
        ])->assertOk()->assertJsonPath('data.save.request_id', 'draft-product-save');
        $this->assertDatabaseHas('mes_route_save_receipts', ['product_revision_id' => $revision, 'request_id' => 'draft-product-save']);
        $media = $this->uploadDraftSopPhoto($revision);
        Storage::disk('local')->assertExists($media->path);

        $this->actingAs(User::factory()->admin()->create(['tenant_id' => $this->tenant->id]));
        $this->deleteJson(self::API."/products/{$product}")->assertOk()
            ->assertJsonPath('data.id', $product)->assertJsonPath('data.deleted', true);

        $this->assertSoftDeleted('product_types', ['id' => $product]);
        $this->assertSoftDeleted('product_revisions', ['id' => $revision]);
        $this->assertSoftDeleted('process_templates', ['id' => $template]);
        $this->assertSoftDeleted('bom_items', ['id' => $item]);
        $this->assertDatabaseMissing('execution_route_versions', ['product_revision_id' => $revision]);
        $this->assertDatabaseMissing('mes_route_save_receipts', ['product_revision_id' => $revision]);
        $this->assertDatabaseMissing('mes_bom_import_commits', ['process_template_id' => $template]);
        $this->assertDatabaseMissing('execution_route_sop_media', ['product_revision_id' => $revision]);
        $this->assertDatabaseMissing('line_product_type', ['product_type_id' => $product]);
        Storage::disk('local')->assertMissing($media->path);

        $this->actingAs($engineer);
        $replacement = $this->quickStartProduct('DRAFT-PRODUCT');
        $this->assertSame('DRAFT-PRODUCT', $replacement['product']['code']);
        $this->assertNotSame($product, $replacement['product']['id']);
    }

    public function test_admin_without_a_tenant_can_delete_a_quick_start_product_created_without_a_tenant(): void
    {
        $engineer = User::factory()->create(['tenant_id' => null])->givePermissionTo(Execution::ENGINEER);
        $admin = User::factory()->admin()->create(['tenant_id' => null]);
        $this->actingAs($engineer);
        $draft = $this->quickStartProduct('NO-TENANT-DRAFT');
        $product = $draft['product']['id'];
        $this->assertDatabaseHas('product_types', ['id' => $product, 'tenant_id' => null]);

        $this->actingAs($admin)->deleteJson(self::API."/products/{$product}")->assertOk()->assertJsonPath('data.deleted', true);
        $this->assertSoftDeleted('product_types', ['id' => $product]);
        $this->assertSoftDeleted('product_revisions', ['id' => $draft['revision']['id']]);
        $this->assertSoftDeleted('process_templates', ['id' => $draft['template']['id']]);
        $this->assertDatabaseMissing('execution_route_versions', ['product_revision_id' => $draft['revision']['id']]);
    }

    public function test_deleting_a_product_keeps_sop_photos_referenced_by_another_revision(): void
    {
        Storage::fake('local');
        $this->actingAs($this->actor(Execution::ENGINEER));
        $first = $this->quickStartProduct('DRAFT-SHARED-SOP');
        $second = $this->quickStartProduct('DRAFT-OTHER-SOP');
        $media = $this->uploadDraftSopPhoto($first['revision']['id']);
        $shared = (array) $media;
        unset($shared['id']);
        $sharedId = DB::table('execution_route_sop_media')->insertGetId([
            ...$shared, 'product_revision_id' => $second['revision']['id'],
        ]);

        $this->actingAs(User::factory()->admin()->create(['tenant_id' => $this->tenant->id]));
        $this->deleteJson(self::API.'/products/'.$first['product']['id'])->assertOk();
        $this->assertDatabaseMissing('execution_route_sop_media', ['id' => $media->id]);
        $this->assertDatabaseHas('execution_route_sop_media', ['id' => $sharedId]);
        Storage::disk('local')->assertExists($media->path);

        DB::transaction(function () use ($second, $media) {
            $this->deleteJson(self::API.'/products/'.$second['product']['id'])->assertOk();
            Storage::disk('local')->assertExists($media->path);
        });
        $this->assertDatabaseMissing('execution_route_sop_media', ['id' => $sharedId]);
        Storage::disk('local')->assertMissing($media->path);
    }

    public function test_product_with_a_published_route_cannot_be_deleted(): void
    {
        $this->actingAs($this->actor(Execution::ENGINEER));
        $draft = $this->quickStartProduct('PUBLISHED-ROUTE');
        $revision = $draft['revision']['id'];
        DB::table('execution_route_versions')->where('product_revision_id', $revision)->where('version', 0)
            ->update(['version' => 1, 'published_by' => auth()->id(), 'published_at' => now()]);

        $this->actingAs(User::factory()->admin()->create(['tenant_id' => $this->tenant->id]));
        $this->assertProductDeletionBlocked($draft['product']['id']);
        $this->assertDatabaseHas('execution_route_versions', ['product_revision_id' => $revision, 'version' => 1]);
    }

    public function test_product_with_a_live_or_trashed_work_order_cannot_be_deleted(): void
    {
        $product = ProductType::factory()->create(['tenant_id' => $this->tenant->id]);
        $line = Line::factory()->create(['tenant_id' => $this->tenant->id]);
        $order = WorkOrder::create([
            'order_no' => 'DRAFT-PRODUCT-WO', 'line_id' => $line->id, 'product_type_id' => $product->id,
            'tenant_id' => $this->tenant->id, 'planned_qty' => 1, 'status' => WorkOrder::STATUS_PENDING,
        ]);

        $this->actingAs(User::factory()->admin()->create(['tenant_id' => $this->tenant->id]));
        $this->assertProductDeletionBlocked($product->id);
        $order->delete();
        $this->assertSoftDeleted($order);
        $this->assertProductDeletionBlocked($product->id);
    }

    public function test_product_with_a_bom_snapshot_on_a_trashed_revision_cannot_be_deleted(): void
    {
        $this->actingAs($this->actor(Execution::ENGINEER));
        $draft = $this->quickStartProduct('FORMAL-BOM');
        $revision = $draft['revision']['id'];
        DB::table('execution_boms')->insert([
            'product_revision_id' => $revision, 'source_ref' => 'ERP-FORMAL-BOM', 'snapshot_at' => now(), 'materials' => '[]',
        ]);
        DB::table('product_revisions')->where('id', $revision)->update(['deleted_at' => now()]);

        $this->actingAs(User::factory()->admin()->create(['tenant_id' => $this->tenant->id]));
        $this->assertProductDeletionBlocked($draft['product']['id']);
        $this->assertDatabaseHas('execution_boms', ['product_revision_id' => $revision]);
    }

    public function test_product_used_as_a_component_in_another_products_bom_cannot_be_deleted(): void
    {
        $this->actingAs($this->actor(Execution::ENGINEER));
        $component = ProductType::factory()->create(['tenant_id' => $this->tenant->id]);
        $assembly = $this->quickStartProduct('ASSEMBLY-WITH-COMPONENT');
        $this->postJson(self::API.'/templates/'.$assembly['template']['id'].'/bom', [
            'product_type_id' => $component->id, 'quantity_per_unit' => 1,
        ])->assertCreated();

        $this->actingAs(User::factory()->admin()->create(['tenant_id' => $this->tenant->id]));
        $this->assertProductDeletionBlocked($component->id);
    }

    public function test_product_with_an_obsolete_revision_cannot_be_deleted(): void
    {
        $this->actingAs($this->actor(Execution::ENGINEER));
        $draft = $this->quickStartProduct('OBSOLETE-REVISION');
        $revision = self::API.'/revisions/'.$draft['revision']['id'];
        $token = $this->getJson($revision.'/route')->assertOk()->json('data.draft.token');
        $this->deleteJson($revision.'/route/draft', ['token' => $token])->assertOk();
        $this->postJson($revision.'/obsolete')->assertOk()->assertJsonPath('data.lifecycle_status', 'obsolete');

        $this->actingAs(User::factory()->admin()->create(['tenant_id' => $this->tenant->id]));
        $this->assertProductDeletionBlocked($draft['product']['id']);
    }

    public function test_product_with_a_sales_line_cannot_be_deleted(): void
    {
        $product = ProductType::factory()->create(['tenant_id' => $this->tenant->id]);
        DB::table('execution_sales_lines')->insert([
            'tenant_key' => $this->tenant->id, 'product_type_id' => $product->id, 'order_no' => 'SALE-001',
            'line_no' => '1', 'customer_code' => 'BUYER', 'revision' => 'A.1', 'quantity' => 1, 'active' => true, 'snapshot_at' => now(),
        ]);

        $this->actingAs(User::factory()->admin()->create(['tenant_id' => $this->tenant->id]));
        $this->assertProductDeletionBlocked($product->id);
    }

    public function test_product_deletion_requires_the_production_grant_and_is_tenant_scoped(): void
    {
        $this->actingAs($this->actor(Execution::ENGINEER));
        $draft = $this->quickStartProduct('LOCAL-DRAFT');
        $product = $draft['product']['id'];
        $url = self::API."/products/{$product}";
        $this->deleteJson($url)->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');

        $other = Tenant::create(['name' => 'Other tenant']);
        $otherAdmin = User::factory()->admin()->create(['tenant_id' => $other->id]);
        $this->actingAs($otherAdmin)->deleteJson($url)->assertNotFound()->assertJsonPath('code', 'NOT_FOUND');
        $this->assertNotSoftDeleted('product_types', ['id' => $product]);
        $this->assertDatabaseHas('execution_route_versions', ['product_revision_id' => $draft['revision']['id'], 'version' => 0]);
    }

    public function test_route_station_capability_ids_are_json_lists_after_filtering_by_station(): void
    {
        $this->actingAs($this->actor(Execution::ENGINEER));
        $revision = $this->quickStartProduct('ROUTE-CAPS')['route_revision_id'];
        $line = Line::factory()->create(['tenant_id' => $this->tenant->id]);
        WorkstationType::factory()->create(['tenant_key' => $this->tenant->id, 'code' => 'A-UNUSED']);
        $second = WorkstationType::factory()->create(['tenant_key' => $this->tenant->id, 'code' => 'B-TEST']);
        $station = Workstation::factory()->create(['line_id' => $line->id, 'code' => 'BENCH-A']);
        $station->executionCapabilities()->attach($second);
        Workstation::factory()->create(['line_id' => $line->id, 'code' => 'BENCH-B']);

        foreach (["/routes/{$revision}", "/routes/{$revision}/options"] as $path) {
            $response = $this->getJson(self::API.$path)->assertOk()->assertJsonPath('data.stations.0.id', $station->id);
            $stations = $response->getData()->data->stations;
            $ids = $stations[0]->capability_ids;
            $this->assertIsArray($ids);
            $this->assertTrue(array_is_list($ids));
            $this->assertSame([$second->id], $ids);
            $this->assertSame([], $stations[1]->capability_ids);
        }
    }

    public function test_quick_start_blank_route_preserves_selected_line_id(): void
    {
        $engineer = $this->actor(Execution::ENGINEER);
        $line = Line::factory()->create(['tenant_id' => $this->tenant->id, 'is_active' => true]);
        $station = Workstation::factory()->create(['line_id' => $line->id, 'is_active' => true]);

        $revisionId = $this->actingAs($engineer)->postJson(self::API.'/products/quick-start', [
            'code' => 'QS-LINE-01',
            'name' => 'Quick start with line',
            'revision_code' => 'A.1',
            'line_id' => $line->id,
        ])->assertCreated()->json('data.route_revision_id');

        $this->getJson(self::API."/routes/{$revisionId}")
            ->assertOk()
            ->assertJsonPath('data.design.line_id', $line->id);
        $this->getJson(self::API."/routes/{$revisionId}/options")
            ->assertOk()
            ->assertJsonFragment(['id' => $station->id, 'line_id' => $line->id]);
    }

    public function test_engineering_warehouses_and_line_reference_warehouse_lifecycle(): void
    {
        $this->getJson(self::API.'/warehouses')->assertUnauthorized();
        $this->actingAs($this->actor(Execution::OPERATE))->getJson(self::API.'/warehouses')->assertForbidden();

        $raw = Warehouse::factory()->rawMaterial()->create(['tenant_id' => $this->tenant->id, 'code' => 'WH-RAW', 'name' => '主原料仓']);
        $mixed = Warehouse::factory()->create(['tenant_id' => $this->tenant->id, 'code' => 'WH-MIX', 'name' => '综合仓', 'kind' => Warehouse::KIND_MIXED]);
        $fg = Warehouse::factory()->finishedGoods()->create(['tenant_id' => $this->tenant->id, 'code' => 'WH-FG']);
        $inactive = Warehouse::factory()->rawMaterial()->create(['tenant_id' => $this->tenant->id, 'code' => 'WH-OFF', 'is_active' => false]);
        $trashed = Warehouse::factory()->rawMaterial()->create(['tenant_id' => $this->tenant->id, 'code' => 'WH-DEL']);
        $trashed->delete();
        $foreignTenant = Tenant::create(['name' => 'Foreign warehouse tenant']);
        $foreign = Warehouse::factory()->rawMaterial()->create(['tenant_id' => $foreignTenant->id, 'code' => 'WH-EXT']);

        $engineer = $this->actor(Execution::ENGINEER);
        $this->actingAs($engineer)->getJson(self::API.'/warehouses')->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $mixed->id)
            ->assertJsonPath('data.1.id', $raw->id);

        $created = $this->postJson(self::API.'/lines', [
            'code' => 'LINE-REF', 'name' => '参考仓产线', 'warehouse_id' => $raw->id,
        ])->assertCreated()
            ->assertJsonPath('data.warehouse_id', $raw->id)
            ->assertJsonPath('data.warehouse.code', 'WH-RAW')
            ->json('data.id');

        $this->patchJson(self::API."/lines/{$created}", ['warehouse_id' => $mixed->id])->assertOk()
            ->assertJsonPath('data.warehouse_id', $mixed->id)
            ->assertJsonPath('data.warehouse.code', 'WH-MIX');

        $this->patchJson(self::API."/lines/{$created}", ['warehouse_id' => null])->assertOk()
            ->assertJsonPath('data.warehouse_id', null)
            ->assertJsonPath('data.warehouse', null);

        foreach ([$fg->id, $inactive->id, $trashed->id, $foreign->id, 999999] as $invalidId) {
            $this->patchJson(self::API."/lines/{$created}", ['warehouse_id' => $invalidId])
                ->assertUnprocessable()->assertJsonValidationErrors('warehouse_id');
        }
    }

    private function supplyTemplate(): ProcessTemplate
    {
        return ProcessTemplate::factory()->create([
            'tenant_id' => $this->tenant->id, 'product_type_id' => ProductType::factory()->create(['tenant_id' => $this->tenant->id])->id,
        ]);
    }

    private function quickStartProduct(string $code): array
    {
        return $this->postJson(self::API.'/products/quick-start', ['code' => $code, 'name' => 'Test product', 'revision_code' => 'A.1'])
            ->assertCreated()->assertJsonPath('data.revision.lifecycle_status', 'released')->json('data');
    }

    private function uploadDraftSopPhoto(int $revision, string $stepId = 'inspect'): object
    {
        $media = $this->post(self::API."/routes/{$revision}/sop-media", [
            'step_id' => $stepId, 'photo' => UploadedFile::fake()->image('reference.png'),
        ], ['Accept' => 'application/json'])->assertCreated()->json('data.id');

        return DB::table('execution_route_sop_media')->where('id', $media)->firstOrFail();
    }

    private function assertProductDeletionBlocked(int $product): void
    {
        $response = $this->deleteJson(self::API."/products/{$product}")->assertConflict()->assertJsonPath('code', 'STATE_CONFLICT');
        $this->assertStringContainsString('停用', $response->json('message'));
        $this->assertNotSoftDeleted('product_types', ['id' => $product]);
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

    public function test_discarding_a_draft_also_removes_still_attached_draft_only_photos(): void
    {
        Storage::fake('local');
        $this->actingAs($this->actor(Execution::ENGINEER));
        $revision = $this->quickStartProduct('SOP-ATTACHED')['route_revision_id'];
        $photo = $this->uploadDraftSopPhoto($revision);
        $route = self::API."/routes/{$revision}";
        $draft = $this->getJson($route)->assertOk()->json('data.draft');
        $draft['design']['steps'] = [['id' => 'inspect', 'name' => '检查', 'number' => 1, 'actions' => [], 'sop_media_ids' => [$photo->id]]];
        $token = $this->putJson($route.'/draft', $draft)->assertOk()->json('data.save.token');
        $this->deleteJson($route.'/draft', ['token' => $token])->assertOk();
        $this->assertDatabaseMissing('execution_route_sop_media', ['id' => $photo->id]);
        Storage::disk('local')->assertMissing($photo->path);
    }

    public function test_draft_references_block_deletion_of_line_station_and_material(): void
    {
        $this->actingAs($this->actor(Execution::ENGINEER));
        $revision = $this->quickStartProduct('REF-GUARD')['route_revision_id'];
        $line = Line::factory()->create(['tenant_id' => $this->tenant->id]);
        $station = Workstation::factory()->create(['line_id' => $line->id]);
        $part = Material::factory()->create(['tenant_id' => $this->tenant->id]);
        DB::table('execution_route_versions')->where('product_revision_id', $revision)->where('version', 0)
            ->update(['definition' => Execution::json(['steps' => [['station_id' => $station->id]],
                'bom' => [['id' => $part->id]]])]);
        $this->actingAs(User::factory()->admin()->create(['tenant_id' => $this->tenant->id]));
        foreach (['lines' => $line, 'workstations' => $station, 'materials' => $part] as $path => $row) {
            $this->deleteJson(self::API."/{$path}/{$row->id}")->assertUnprocessable();
            $this->assertNotSoftDeleted($row);
        }
    }

    public function test_three_product_cycle_is_rejected_and_removing_the_middle_edge_allows_it(): void
    {
        $this->actingAs($this->actor(Execution::ENGINEER));
        [$a, $b, $c] = [$this->supplyTemplate(), $this->supplyTemplate(), $this->supplyTemplate()];
        $bom = app(BomService::class);
        $item = fn ($template) => ['product_type_id' => $template->product_type_id, 'quantity_per_unit' => 1];
        $bom->addItem($a, $item($b));
        $edge = $bom->addItem($b, $item($c));
        try {
            $bom->addItem($c, $item($a));
            $this->fail('应当拒绝三跳循环。');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('product_type_id', $e->errors());
        }
        $this->assertSame(0, $c->bomItems()->count());
        $bom->removeItem($edge);
        $this->assertSame($a->product_type_id, $bom->addItem($c, $item($a))->product_type_id);
    }

    public function test_cross_link_product_and_manufactured_material_cycle_is_rejected(): void
    {
        $this->actingAs($this->actor(Execution::ENGINEER));
        [$a, $b] = [$this->supplyTemplate(), $this->supplyTemplate()];
        $bom = app(BomService::class);
        $bom->addItem($a, ['product_type_id' => $b->product_type_id, 'quantity_per_unit' => 1]);
        $manufacturedA = Material::factory()->create([
            'tenant_id' => $this->tenant->id,
            'is_manufactured' => true,
            'producing_process_template_id' => $a->id,
            'is_active' => true,
        ]);
        try {
            $bom->addItem($b, ['material_id' => $manufacturedA->id, 'quantity_per_unit' => 1]);
            $this->fail('应当拒绝跨 product_type_id 与自制物料的 BOM 循环。');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('material_id', $e->errors());
        }
        $this->assertSame(0, $b->bomItems()->count());
    }

    public function test_active_terminal_blocks_workstation_delete_but_unbound_terminal_allows_it(): void
    {
        $line = Line::factory()->create(['tenant_id' => $this->tenant->id]);
        $station = Workstation::factory()->create(['tenant_id' => $this->tenant->id, 'line_id' => $line->id]);
        $terminal = StationTerminal::create([
            'tenant_id' => $this->tenant->id,
            'line_id' => $line->id,
            'workstation_id' => $station->id,
            'code' => 'TERM-UNBIND-1',
            'name' => '测试终端',
            'token_hash' => hash('sha256', 'secret-token'),
            'bound_at' => now(),
        ]);

        $this->actingAs(User::factory()->admin()->create(['tenant_id' => $this->tenant->id]));
        $this->deleteJson(self::API."/workstations/{$station->id}")->assertUnprocessable();
        $this->assertNotSoftDeleted($station);

        $terminal->update(['token_hash' => null, 'bound_at' => null]);
        $this->deleteJson(self::API."/workstations/{$station->id}")->assertOk();
        $this->assertSoftDeleted($station);
    }
}
