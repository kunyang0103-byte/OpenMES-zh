<?php

namespace Tests\Feature;

use App\Models\ExecutionMaterialVoucher;
use App\Models\Material;
use App\Models\MaterialLot;
use App\Models\SerialUnit;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WarehouseStock;
use App\Services\Execution\Execution;
use App\Services\Execution\MaterialVoucherService;
use App\Services\Execution\RouteCompiler;
use App\Services\Execution\RouteDesignInput;
use App\Services\Execution\RouteGraph;
use App\Services\Execution\StepMaterials;
use App\Services\Execution\WorkOrderPlanService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Support\ProcessInspectionFixture;
use Tests\Support\SerialExecutionFixture;
use Tests\TestCase;

class PhaseOneFlowTest extends TestCase
{
    use RefreshDatabase;

    private const ENGINEERING = '/api/mes/v1/engineering';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    public function test_quick_start_creates_released_revision_and_draft_and_handles_reuse_atomically(): void
    {
        $engineer = $this->engineer();
        $url = self::ENGINEERING.'/products/quick-start';
        $input = ['code' => 'B1-PRODUCT', 'name' => 'Test product', 'revision_code' => 'A.1'];
        $this->actingAs($engineer)->postJson($url, [...$input, 'blueprint' => 'unknown'])->assertUnprocessable();
        $this->assertDatabaseMissing('product_types', ['code' => $input['code']]);
        $response = $this->postJson($url, $input)->assertCreated()
            ->assertJsonPath('data.product.unit_of_measure', 'pcs')->assertJsonPath('data.template.is_active', true)
            ->assertJsonPath('data.revision.lifecycle_status', 'released')->json('data');
        $revision = $response['revision']['id'];
        $this->assertSame($revision, $response['route_revision_id']);
        $this->assertDatabaseHas('execution_route_versions', ['product_revision_id' => $revision, 'version' => 0, 'edited_by' => $engineer->id]);
        $this->getJson(self::ENGINEERING."/routes/{$revision}")->assertOk()->assertJsonPath('data.selected_version', 0);
        $this->postJson($url, $input)->assertConflict();
        $this->postJson($url, [...$input, 'reuse_existing_product' => true])->assertConflict();
        $this->postJson($url, [...$input, 'reuse_existing_product' => true, 'revision_code' => 'A.2'])
            ->assertCreated()->assertJsonPath('data.product.id', $response['product']['id'])->assertJsonPath('data.template.version', 2);
        $other = $this->asActor($this->engineer())->postJson($url, [...$input, 'reuse_existing_product' => true])->assertCreated()
            ->assertJsonPath('data.template.version', 1)->json('data.product.id');
        $this->assertNotSame($response['product']['id'], $other);
    }

    public function test_sop_images_are_sanitized_verified_and_scoped_to_tenant_and_revision(): void
    {
        Storage::fake('local');
        $engineer = $this->engineer();
        $this->actingAs($engineer);
        $revision = $this->newRevision('B1-MEDIA');
        $otherRevision = $this->newRevision('B1-OTHER');
        $url = self::ENGINEERING."/routes/{$revision}/sop-media";
        $this->post($url, ['step_id' => 'inspect', 'photo' => UploadedFile::fake()->createWithContent('file.svg', '<svg/>')], ['Accept' => 'application/json'])
            ->assertUnprocessable();
        $media = $this->upload($revision, 'inspect');
        $row = DB::table('execution_route_sop_media')->where('id', $media['id'])->firstOrFail();
        $this->assertSame($engineer->tenant_id, $row->tenant_id);
        $this->assertStringStartsWith("execution-sop-media/{$engineer->tenant_id}/{$revision}/", $row->path);
        $this->assertArrayNotHasKey('path', $media);
        $this->assertSame($media['sha256'], hash('sha256', Storage::disk('local')->get($row->path)));
        $this->getJson($url.'?step_id=inspect')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.caption', 'Reference');
        $this->getJson($url.'?step_id=other')->assertOk()->assertJsonCount(0, 'data');
        $stream = $this->get($media['download_url'])->assertOk()->assertHeader('Content-Type', 'image/png')
            ->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeader('Cache-Control', 'no-store, private');
        $this->assertSame($media['sha256'], hash('sha256', $stream->streamedContent()));
        $this->getJson(self::ENGINEERING."/routes/{$otherRevision}/sop-media/{$media['id']}")->assertNotFound();
        $this->asActor($this->engineer())->getJson($url)->assertNotFound();
        $this->get($media['download_url'])->assertNotFound();
        $this->deleteJson($media['download_url'])->assertNotFound();
        $this->asActor($engineer);
        Storage::disk('local')->put($row->path, str_repeat('x', $row->size_bytes));
        $this->get($media['download_url'])->assertNotFound();
        $this->deleteJson($media['download_url'])->assertOk();
        $this->assertDatabaseMissing('execution_route_sop_media', ['id' => $row->id]);
        Storage::disk('local')->assertMissing($row->path);
    }

    public function test_rich_sop_metadata_and_media_survive_release_and_are_visible_in_traveler(): void
    {
        Storage::fake('local');
        $fixture = $this->fixture();
        $this->actingAs($fixture['users']['engineer']);
        $revision = $fixture['revisions']['A'];
        $media = $this->upload($revision->id, 'operation_2');
        $unreferenced = $this->upload($revision->id, 'operation_2');
        $otherMedia = $this->upload($fixture['revisions']['B']->id, 'operation_2');
        $design = ProcessInspectionFixture::design($fixture, [
            ['station' => 0, 'actions' => [['label', 'unit_label_confirm', []], ['install', 'material_bind', []]]],
            ['station' => 1, 'actions' => [['sop', 'instruction', ['text' => str_repeat('x', 1600)]], ['finish', 'finish_step', []]]],
        ]);
        $design += ['doc_code' => 'SOP-012', 'doc_revision' => 'B', 'general_standards' => 'Check the station before work.'];
        $design['steps'][1] += [
            'stage' => 'offline', 'safety_notes' => 'Switch off power.', 'ppe' => ['Gloves'],
            'tools' => [['name' => 'Torque wrench', 'model' => 'S-1', 'quantity' => 1]],
            'consumables' => [['name' => 'Tie', 'qty_note' => 'As needed']], 'min_operators' => 2, 'required_certifications' => ['Assembly'],
            'role_headcount' => 3, 'cross_role_stations' => ['Preparation'], 'sop_media_ids' => [$otherMedia['id']],
        ];
        $compiler = app(RouteCompiler::class);
        try {
            $compiler->compile($revision, $design, $fixture['users']['engineer']);
            $this->fail('Expected media from another revision to be rejected.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('当前组织的产品版本', $exception->errors()['execution'][0]);
        }
        $design['steps'][1]['sop_media_ids'] = [$media['id']];
        $foreignId = DB::table('execution_route_sop_media')->insertGetId([
            'tenant_id' => Tenant::factory()->create()->id, 'product_revision_id' => $revision->id, 'step_id' => 'operation_2',
            'path' => 'foreign.png', 'mime_type' => 'image/png', 'size_bytes' => 1, 'sha256' => str_repeat('0', 64),
            'original_name' => 'foreign.png', 'uploaded_by' => $fixture['users']['engineer']->id,
        ]);
        $this->postJson(self::ENGINEERING."/routes/{$revision->id}/validate", ['design' => array_replace($design, [
            'steps' => [$design['steps'][0], array_replace($design['steps'][1], ['sop_media_ids' => [$foreignId]])],
        ])])->assertOk()->assertJsonPath('data.valid', false);

        ProcessInspectionFixture::publish($fixture, $design);
        [$order] = ProcessInspectionFixture::order($fixture, 'B1-SOP');
        $this->deleteJson($media['download_url'])->assertOk()
            ->assertJsonPath('data.deleted', true)->assertJsonPath('data.file_deleted', false);
        $this->asActor($fixture['users']['operator']);
        $url = "/api/mes/v1/orders/{$order->id}";
        $traveler = $this->getJson($url.'/traveler')->assertOk()->assertJsonPath('data.route.doc_code', 'SOP-012')
            ->assertJsonPath('data.route.doc_revision', 'B')->assertJsonPath('data.route.general_standards', $design['general_standards'])
            ->assertJsonPath('data.steps.1.stage', 'offline')->assertJsonPath('data.steps.1.safety_notes', 'Switch off power.')
            ->assertJsonPath('data.steps.1.ppe', ['Gloves'])->assertJsonPath('data.steps.1.tools.0.model', 'S-1')
            ->assertJsonPath('data.steps.1.consumables.0.name', 'Tie')->assertJsonPath('data.steps.1.min_operators', 2)
            ->assertJsonPath('data.steps.1.required_certifications', ['Assembly'])
            ->assertJsonPath('data.steps.1.sop_media.0.caption', 'Reference');
        $download = $this->get($traveler->json('data.steps.1.sop_media.0.url'))->assertOk();
        $this->assertSame($media['sha256'], hash('sha256', $download->streamedContent()));
        $this->getJson($url."/sop-media/{$unreferenced['id']}")->assertNotFound();
    }

    public function test_factory_bind_only_is_mandatory_and_factory_consumables_use_vouchers(): void
    {
        $fixture = $this->fixture();
        $materials = Material::factory()->count(3)->create(['is_active' => true, 'unit_of_measure' => 'pcs']);
        $design = ProcessInspectionFixture::design($fixture, [
            ['station' => 0, 'actions' => [['label', 'unit_label_confirm', []], ['install', 'material_bind', []]]],
            ['station' => 1, 'actions' => [['finish', 'finish_step', []]]],
        ]);
        $design['bom'] = [
            $design['bom'][0],
            ['id' => $materials[0]->id, 'step_id' => 'operation_2', 'supply_mode' => 'factory_consumable', 'qty' => '1.250'],
            ['id' => $materials[1]->id, 'step_id' => 'operation_2', 'supply_mode' => 'factory_consumable', 'qty' => '0'],
            ['id' => $materials[2]->id, 'step_id' => 'operation_2', 'supply_mode' => 'supplier_provided', 'supplier_qty' => '3'],
        ];
        ProcessInspectionFixture::publish($fixture, $design);
        $order = app(WorkOrderPlanService::class)->create(['order_no' => 'B1-BOM', 'line_id' => $fixture['line']->id, 'quantity' => 2],
            $fixture['revisions']['A'], $fixture['users']['pmc'])['order'];
        $plan = Execution::plan($order->execution_release_id);
        $this->assertSame('factory_bind', $plan['bom'][0]['supply_mode']);
        $this->assertEquals(3, collect($plan['bom'])->firstWhere('id', $materials[2]->id)['supplier_qty']);
        $inventory = app(StepMaterials::class)->forOrder($order);
        $this->assertSame([], app(StepMaterials::class)->progress($plan, 2, null, $inventory));
        $this->assertSame([], app(StepMaterials::class)->shortages($plan, 2, $inventory));
        $auto = ExecutionMaterialVoucher::where('work_order_id', $order->id)->where('voucher_type', ExecutionMaterialVoucher::AUTO_ON_RELEASE)->sole();
        $this->assertCount(2, $auto->lines);
        $this->assertFalse($auto->lines->firstWhere('material_id', $fixture['material']->id)->is_consumable);
        $line = $auto->lines->firstWhere('material_id', $materials[0]->id);
        $this->assertSame('factory_consumable', $line->supply_mode);
        $this->assertTrue($line->is_consumable);
        $this->assertSame('2.5000', $line->qty_requested);
        $vouchers = app(MaterialVoucherService::class);
        $requested = $vouchers->createProductionRequest($order, [['material_id' => $materials[1]->id, 'quantity' => 2]], $fixture['users']['operator']);
        $requestedLine = $requested->lines->sole();
        $this->assertTrue($requestedLine->is_consumable);
        $lot = MaterialLot::factory()->create([
            'material_id' => $materials[1]->id, 'warehouse_id' => $order->line->warehouse_id,
            'quantity_received' => 2, 'quantity_available' => 2,
        ]);
        WarehouseStock::factory()->create([
            'warehouse_id' => $lot->warehouse_id, 'material_id' => $lot->material_id, 'material_lot_id' => $lot->id, 'quantity' => 2,
        ]);
        $delivery = ['quantity' => 2, 'lot' => $lot->lot_number];
        $vouchers->issueLine($requested, $requestedLine, [...$delivery, 'reference' => 'B1-ON-DEMAND'], $fixture['users']['receiving']);
        $received = $vouchers->receiveLine($requested, $requestedLine, $delivery, $fixture['users']['operator']);
        $this->assertSame('2.0000', $received->qty_received);
        $this->expectExceptionMessage('供应商随件物料不能申请工厂领料。');
        $vouchers->createProductionRequest($order, [['material_id' => $materials[2]->id, 'quantity' => 2]], $fixture['users']['operator']);
    }

    public function test_any_join_and_extended_option_rules_preserve_legacy_conditions(): void
    {
        $fixture = $this->fixture();
        $design = ProcessInspectionFixture::design($fixture, [
            ['station' => 0, 'actions' => [['label', 'unit_label_confirm', []], ['install', 'material_bind', []]]],
            ['station' => 0, 'actions' => [['branch_a', 'finish_step', []]]],
            ['station' => 1, 'actions' => [['branch_b', 'finish_step', []]]],
            ['station' => 1, 'actions' => [['join', 'check_item', ['label' => 'Verify']]]],
        ], graph: true);
        $design['steps'][3]['join_mode'] = 'any';
        $design['graph']['edges'] = array_map(fn ($edge) => ['from' => 'operation_'.$edge[0], 'to' => 'operation_'.$edge[1]], [[1, 2], [1, 3], [2, 4], [3, 4]]);
        $design['graph']['options'] = array_map(fn ($id) => ['id' => $id, 'values' => [['id' => 'on'], ['id' => 'off']], 'selected' => 'on'], ['first', 'second']);
        $legacy = ['step_id' => 'operation_2', 'option' => 'first', 'equals' => 'on'];
        $design['graph']['conditions'] = [$legacy, ['step_id' => 'operation_3', 'match' => 'any', 'rules' => [
            ['option' => 'first', 'equals' => 'off'], ['option' => 'second', 'equals' => 'off', 'operator' => 'neq'],
        ]]];
        $revision = $fixture['revisions']['A'];
        $engineer = $fixture['users']['engineer'];
        $frozen = app(RouteCompiler::class)->compile($revision, RouteDesignInput::route($design, $engineer->tenant_id), $engineer);
        $this->assertSame($legacy, $frozen['graph']['conditions'][0]);
        $plan = RouteGraph::applicable($frozen);
        $this->assertSame([2, 3], array_column(Execution::readyAfter($plan, [1]), 'number'));
        $this->assertSame([3, 4], array_column(Execution::readyAfter($plan, [1, 2]), 'number'));
        $this->assertSame([1, 2, 3, 4], Execution::downstreamNumbers($plan, 1));
        $frozen['graph']['conditions'][1]['match'] = 'all';
        $theseSteps = array_column(RouteGraph::applicable($frozen)['steps'], 'number');
        $this->assertSame([1, 2, 4], $theseSteps);
    }

    public function test_semi_finished_erp_route_needs_no_fqc_unless_it_packs(): void
    {
        $fixture = $this->fixture();
        $design = ProcessInspectionFixture::design($fixture, [
            ['station' => 0, 'actions' => [['label', 'unit_label_confirm', []], ['install', 'material_bind', []]]],
            ['station' => 1, 'actions' => [['finish', 'finish_step', []]]],
        ]);
        $revision = $fixture['revisions']['A'];
        $engineer = $fixture['users']['engineer'];
        $material = $fixture['material'];
        DB::table('execution_boms')->insert(['product_revision_id' => $revision->id, 'source_ref' => 'BOM-TEST', 'snapshot_at' => now(),
            'materials' => Execution::json([['id' => $material->id, 'code' => $material->code, 'revision' => 'A', 'qty' => 1, 'step' => 1]])]);
        $design['source'] = 'erp';
        $design['bom'] = [['key' => "m{$material->id}_s1", 'step_id' => 'operation_1', 'supply_mode' => 'factory_bind']];
        $design['end_mode'] = 'semi_finished';
        $compiler = app(RouteCompiler::class);
        $this->assertSame('semi_finished', $compiler->compile($revision, $design, $engineer)['end_mode']);
        $this->actingAs($engineer);
        $packDesign = ProcessInspectionFixture::design($fixture, [
            ['station' => 0, 'actions' => [['label_pack', 'unit_label_confirm', []], ['install_pack', 'material_bind', []]]],
            ['station' => 1, 'actions' => [
                ['pack_sop', 'instruction', ['text' => 'Inspect the carton.']],
                ['pack_check', 'check_item', ['label' => 'Check packaging']],
                ['pack_sheet', 'inspection_sheet', [
                    'title' => 'Packing inspection',
                    'items' => [['id' => 'carton', 'label' => 'Carton intact', 'type' => 'boolean', 'required' => true]],
                ]],
                ['pack', 'pack_to_stock', []],
            ]],
        ]);
        $packDesign = array_replace($packDesign, array_intersect_key($design, array_flip(['source', 'bom', 'end_mode'])));
        $packDesign['steps'][1]['consumables'] = [['name' => 'Carton']];
        $url = self::ENGINEERING."/routes/{$revision->id}/validate";
        $this->postJson($url, ['design' => $packDesign])->assertOk()->assertJsonPath('data.valid', false);
        $this->postJson($url, ['design' => [...$packDesign, 'fqc' => ['Appearance']]])->assertOk()
            ->assertJsonPath('data.valid', true)->assertJsonPath('data.frozen.steps.1.consumables.0.name', 'Carton');
    }

    public function test_legacy_route_fingerprint_and_frozen_shape_stay_stable(): void
    {
        $fixture = $this->fixture();
        $design = ProcessInspectionFixture::design($fixture, [
            ['station' => 0, 'actions' => [['label', 'unit_label_confirm', []], ['install', 'material_bind', []]]],
            ['station' => 1, 'actions' => [['check', 'check_item', ['label' => ' Verify   alignment ']]]],
        ], graph: true);
        $design['fqc'] = ['Final appearance'];
        $revision = $fixture['revisions']['A'];
        $engineer = $fixture['users']['engineer'];
        $compiler = app(RouteCompiler::class);
        // An automatically bound serial part still uses the original frozen representation.
        $fixture['material']->update(['tracking_type' => 'serial']);
        unset($design['bom'][0]['supply_mode']);
        $legacy = $compiler->compile($revision, $design, $engineer);
        $this->assertArrayNotHasKey('supply_mode', $legacy['bom'][0]);
        $design += ['doc_code' => null, 'general_standards' => '', 'end_mode' => 'standard'];
        $design['steps'][1] += ['join_mode' => 'all', 'sop_media_ids' => [], 'failure_routing' => ['mode' => 'quality_review']];
        $this->assertSame($legacy, $compiler->compile($revision, $design, $engineer));

        $legacy['line_id'] = 100;
        $legacy['steps'][0]['station'] = 101;
        $legacy['steps'][1]['station'] = 102;
        $legacy['steps'][0]['bom_lines'][0]['id'] = $legacy['bom'][0]['id'] = 103;
        $this->assertSame('f595749465f44f492ebde0a537f8bf5d94453b36009b8efd47f3b12822b7fbfe', RouteCompiler::qualityFingerprint($legacy));
    }

    public function test_route_back_rejects_label_target_and_invalidates_cascade_passes_for_an_any_join(): void
    {
        $fixture = $this->fixture();
        $design = ProcessInspectionFixture::design($fixture, [
            ['station' => 0, 'actions' => [['label', 'unit_label_confirm', []], ['install', 'material_bind', []]]],
            ['station' => 0, 'actions' => [['repair', 'finish_step', []]]],
            ['station' => 0, 'actions' => [['cascade', 'finish_step', []]]],
            ['station' => 0, 'actions' => [['time', 'timed_operation', []], ['inspect', 'inspection_sheet', [
                'title' => 'Reinspection',
                'items' => [['id' => 'check', 'label' => 'Verify', 'type' => 'boolean', 'required' => true]],
            ]]]],
        ], graph: true);
        $design['graph']['edges'][] = ['from' => 'operation_2', 'to' => 'operation_4'];
        $design['steps'][3]['join_mode'] = 'any';
        $rule = ['mode' => 'route_back', 'target_step_id' => 'operation_2', 'cascade_recheck_step_ids' => ['operation_4', 'operation_3']];
        $design['steps'][3]['failure_routing'] = [...$rule, 'target_step_id' => 'operation_1'];
        $revision = $fixture['revisions']['A'];
        $this->actingAs($fixture['users']['engineer'])->postJson(self::ENGINEERING."/routes/{$revision->id}/validate", ['design' => $design])
            ->assertOk()->assertJsonPath('data.valid', false);
        $design['steps'][3]['failure_routing'] = $rule;
        ProcessInspectionFixture::publish($fixture, $design);
        [$order, $lot] = ProcessInspectionFixture::order($fixture, 'B1-CASCADE');
        $station = $fixture['stations'][0]->id;
        $root = '/operator/execution/';
        $serial = 'B1-CASCADE-SN';
        $this->asActor($fixture['users']['operator'])->post($root.'launch', ['order_id' => $order->id, 'station_id' => $station, 'sn' => $serial,
            'request_key' => (string) Str::uuid()])->assertRedirect()->assertSessionHasNoErrors();
        $unit = SerialUnit::where('serial_no', $serial)->sole();
        $this->post($root."unit-label/{$unit->id}/confirm", ['scan' => $serial, 'station_id' => $station])->assertRedirect()->assertSessionHasNoErrors();
        $data = ['serial' => $serial, 'station_id' => $station, 'checks' => []];
        $this->post($root.'bind', [...$data, 'number' => 1, 'lot' => $lot->lot_number, 'quantity' => 1])->assertRedirect()->assertSessionHasNoErrors();
        for ($step = 1; $step <= 3; $step++) {
            $this->post($root.'finish', [...$data, 'number' => $step])->assertRedirect()->assertSessionHasNoErrors();
        }
        $card = Execution::card($unit);
        $inspection = $root."process-inspection/{$unit->id}";
        $request = ['step' => 4, 'cycle' => 1, 'release' => $card->release_id, 'station_id' => $station];
        $entry = ['kind' => 'inspection_record', 'action_id' => 'inspect'];
        $this->post($root.'start', [...$data, 'number' => 4])->assertRedirect()->assertSessionHasNoErrors();
        $this->postJson($inspection, [...$request, ...$entry, 'items' => [['item_id' => 'check', 'value' => false]]])->assertOk();
        $this->postJson($inspection, [...$request, 'kind' => 'inspection_ng_hold'])->assertForbidden();
        $this->asActor($fixture['users']['quality'])->postJson($inspection, [...$request, 'kind' => 'inspection_ng_hold'])->assertOk();
        $rework = ['unit_id' => $unit->id, 'step' => 2, 'test_step' => 4, 'reason' => 'Inspect repaired connection'];
        $this->postJson('/api/mes/v1/quality/rework', [...$rework, 'step' => 3])->assertUnprocessable();
        $this->postJson('/api/mes/v1/quality/rework', $rework)->assertCreated()->assertJsonPath('data.target_step', 2);
        $passes = DB::table('execution_passes')->where('card_id', $card->id)->whereNotNull('invalidated_at')->orderBy('step_no')->pluck('step_no')->all();
        $this->assertSame([2, 3, 4], $passes);
        $hold = DB::table('execution_holds')->where('card_id', $card->id)->sole();
        $this->assertSame([3, 4], json_decode($hold->cascade_recheck_steps, true));
        $this->asActor($fixture['users']['operator'])->post($root.'claim', ['serial' => $serial])->assertRedirect()->assertSessionHasNoErrors();
        $this->post($root.'repair', ['serial' => $serial, 'reason' => 'Repair completed'])->assertRedirect()->assertSessionHasNoErrors();
        $this->post($root.'finish', [...$data, 'number' => 2])->assertRedirect()->assertSessionHasNoErrors();
        $this->post($root.'start', [...$data, 'number' => 4])->assertRedirect()->assertSessionHasNoErrors();
        $this->postJson($inspection, [...$request, 'cycle' => 2, ...$entry, 'items' => [['item_id' => 'check', 'value' => true]]])->assertOk();
        $clear = ['unit_id' => $unit->id, 'hold_id' => $hold->id, 'reason' => 'Reinspection complete'];
        $signature = '/api/mes/v1/quality/holds/clear/signature';
        $this->asActor($fixture['users']['quality'])->postJson($signature, $clear)->assertUnprocessable();
        $this->asActor($fixture['users']['operator'])->post($root.'finish', [...$data, 'number' => 3])->assertRedirect()->assertSessionHasNoErrors();
        $this->asActor($fixture['users']['quality'])->postJson($signature, $clear)->assertOk();
    }

    private function asActor(User $actor): self
    {
        $this->app['session']->flush();
        $this->app['auth']->forgetGuards();

        return $this->actingAs($actor, 'web');
    }

    private function engineer(): User
    {
        $user = User::factory()->create(['tenant_id' => Tenant::factory()->create()->id, 'force_password_change' => false]);
        $user->givePermissionTo(Execution::ENGINEER);

        return $user;
    }

    private function fixture(): array
    {
        $fixture = SerialExecutionFixture::install(ProcessInspectionFixture::PASSWORD);
        ProcessInspectionFixture::qualify($fixture);

        return $fixture;
    }

    private function newRevision(string $code): int
    {
        return $this->postJson(self::ENGINEERING.'/products/quick-start', ['code' => $code, 'name' => 'Test product', 'revision_code' => 'A.1'])
            ->assertCreated()->json('data.route_revision_id');
    }

    private function upload(int $revision, string $step): array
    {
        return $this->post(self::ENGINEERING."/routes/{$revision}/sop-media", [
            'step_id' => $step, 'caption' => 'Reference', 'photo' => UploadedFile::fake()->image('reference.png'),
        ], ['Accept' => 'application/json'])->assertCreated()->json('data');
    }
}
