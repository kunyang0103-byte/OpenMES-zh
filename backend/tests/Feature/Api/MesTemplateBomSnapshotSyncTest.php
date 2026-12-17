<?php

namespace Tests\Feature\Api;

use App\Models\Line;
use App\Models\Material;
use App\Models\ProcessTemplate;
use App\Models\ProductRevision;
use App\Models\ProductType;
use App\Models\TemplateStep;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Workstation;
use App\Services\Erp\ErpReadSyncService;
use App\Services\Execution\Execution;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class MesTemplateBomSnapshotSyncTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/mes/v1/engineering';

    private Tenant $tenant;

    private User $engineer;

    private ProcessTemplate $template;

    private ProductRevision $revision;

    private TemplateStep $assembly;

    private TemplateStep $packing;

    private string $bom;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->tenant = Tenant::factory()->create();
        $this->engineer = $this->actor(Execution::ENGINEER);
        $this->template = $this->makeTemplate($this->tenant);
        $this->revision = $this->makeRevision($this->template);
        $this->assembly = $this->step(10, '总装');
        $this->packing = $this->step(20, '包装');
        $this->bom = self::API."/templates/{$this->template->id}/bom";
    }

    public function test_automatic_draft_row_uses_its_capture_override_to_merge_with_an_explicit_consumable(): void
    {
        $pump = $this->material(['tracking_type' => 'serial']);
        $this->routeVersion(0, $this->trial([
            ['id' => $pump->id, 'step_id' => 'pack', 'qty' => 1, 'capture_mode' => 'batch'],
            ['id' => $pump->id, 'step_id' => 'build', 'qty' => 2, 'supply_mode' => 'factory_consumable'],
        ]));
        $this->actingAs($this->engineer);
        $this->sync(['version' => 0])->assertOk()->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.supply_mode', 'factory_consumable')->assertJsonPath('data.items.0.quantity_per_unit', '3.0000');
    }

    public function test_trial_draft_resolves_steps_combines_materials_and_repeated_merge_retains_manual_fields(): void
    {
        $pump = $this->material(['tracking_type' => 'serial']);
        $seal = $this->material(['tracking_type' => 'batch', 'default_scrap_percentage' => 1.25]);
        $this->routeVersion(0, $this->trial([
            ['id' => $seal->id, 'step_id' => 'pack', 'qty' => 0, 'supplier_qty' => '3.125', 'supply_mode' => 'supplier_provided', 'capture_mode' => 'none'],
            ['id' => $pump->id, 'step_id' => 'pack', 'qty' => 2, 'supply_mode' => 'factory_consumable', 'capture_mode' => 'batch'],
            ['id' => $pump->id, 'step_id' => 'build', 'qty' => '0.375'],
        ]));
        $this->actingAs($this->engineer)->getJson($this->bom.'/snapshots')->assertOk()
            ->assertJsonPath('data.trial_route_boms.0.rows.0.code', $seal->code)
            ->assertJsonPath('data.trial_route_boms.0.rows.0.name', $seal->name)
            ->assertJsonPath('data.trial_route_boms.0.rows.0.tracking_type', 'batch')
            ->assertJsonPath('data.trial_route_boms.0.rows.0.capture_mode', 'none')
            ->assertJsonPath('data.trial_route_boms.0.rows.0.step_id', 'pack')
            ->assertJsonPath('data.trial_route_boms.0.rows.0.step', 20);

        $ids = $this->sync(['version' => 0])->assertOk()->assertJsonPath('data.version', 0)
            ->assertJsonPath('data.revision_id', $this->revision->id)
            ->assertJsonPath('data.source_label', "产品版本 {$this->revision->revision_code} · 试制路线草稿")
            ->assertJsonPath('data.created', 2)->assertJsonPath('data.updated', 0)->assertJsonCount(2, 'data.items')
            ->assertJsonMissingPath('data.items.0.capture_mode')->assertJsonMissingPath('data.items.1.capture_mode')
            ->assertJsonPath('data.items.0.material_id', $seal->id)->assertJsonPath('data.items.0.quantity_per_unit', '3.1250')
            ->assertJsonPath('data.items.0.template_step_id', $this->packing->id)->assertJsonPath('data.items.0.supply_mode', 'supplier_provided')
            ->assertJsonPath('data.items.0.per', 'unit')->assertJsonPath('data.items.0.scrap_percentage', 1.25)
            ->assertJsonPath('data.items.0.consumed_at', 'start')->assertJsonPath('data.items.0.sort_order', 0)
            ->assertJsonPath('data.items.1.material_id', $pump->id)->assertJsonPath('data.items.1.quantity_per_unit', '2.3750')
            ->assertJsonPath('data.items.1.template_step_id', null)->assertJsonPath('data.items.1.supply_mode', 'factory_bind')
            ->json('data.synced_ids');

        $item = $this->template->bomItems()->where('material_id', $seal->id)->sole();
        $this->assertSame('supplier_provided', $item->supply_mode);
        $this->assertArrayNotHasKey('capture_mode', $item->getAttributes());
        $this->assertArrayNotHasKey('capture_mode', $item->extra_data ?? []);
        $item->update([
            'per' => 'carton', 'scrap_percentage' => 4.5, 'consumed_at' => 'end', 'notes' => '单独包装',
            'quantity_per_unit' => 7, 'template_step_id' => null, 'supply_mode' => null, 'sort_order' => 10,
        ]);
        $this->sync()->assertOk()->assertJsonPath('data.synced_ids', $ids)
            ->assertJsonPath('data.created', 0)->assertJsonPath('data.updated', 2)->assertJsonPath('data.removed', 0)
            ->assertJsonPath('data.items.0.quantity_per_unit', '3.1250')->assertJsonPath('data.items.0.template_step_id', $this->packing->id)
            ->assertJsonPath('data.items.0.supply_mode', 'supplier_provided')->assertJsonPath('data.items.0.sort_order', 0)
            ->assertJsonPath('data.items.0.per', 'carton')->assertJsonPath('data.items.0.scrap_percentage', 4.5)
            ->assertJsonPath('data.items.0.consumed_at', 'end')->assertJsonPath('data.items.0.notes', '单独包装');
        $this->assertSame(2, $this->template->bomItems()->count());
    }

    public function test_draft_sync_adds_missing_steps_once_and_breaks_down_repeated_materials_by_step(): void
    {
        $station = Workstation::factory()->create(['line_id' => Line::factory()->create(['tenant_id' => $this->tenant->id])->id]);
        $other = Workstation::factory()->create(['line_id' => Line::factory()->create(['tenant_id' => Tenant::factory()->create()->id])->id]);
        $this->packing->update([
            'kind' => TemplateStep::KIND_PACKING, 'config' => ['carton_capacity' => 10], 'workstation_id' => $other->id,
        ]);
        $before = $this->packing->refresh()->getAttributes();
        $shared = $this->material(['code' => 'B058001208']);
        $single = $this->material();
        $item = $this->template->bomItems()->create([
            'material_id' => $shared->id, 'quantity_per_unit' => 9, 'template_step_id' => $this->assembly->id,
            'extra_data' => ['drawing' => 'A1'],
        ]);
        $this->routeVersion(0, [
            'source' => 'trial',
            'steps' => [
                ['id' => 'last', 'number' => 40, 'name' => '复装', 'station_id' => $other->id],
                ['id' => 'pack', 'number' => 20, 'name' => '新包装', 'station_id' => $station->id],
                ['id' => 'first', 'number' => 30, 'name' => '预装', 'station_id' => $station->id],
                ['id' => 'qa', 'number' => 50, 'name' => '终检', 'station_id' => 99999999],
            ],
            'bom' => [
                ['id' => $shared->id, 'step_id' => 'last', 'qty' => '0.75'],
                ['id' => $shared->id, 'step_id' => 'first', 'qty' => 1],
                ['id' => $shared->id, 'step_id' => 'last', 'qty' => '1.25'],
                ['id' => $single->id, 'step_id' => 'first', 'qty' => 2],
            ],
        ]);
        $this->actingAs($this->engineer);
        $response = $this->sync(['mode' => 'replace'])->assertOk()
            ->assertJsonPath('data.steps_created', 3)->assertJsonCount(5, 'data.steps')
            ->assertJsonPath('data.steps.1.id', $this->packing->id)->assertJsonPath('data.steps.1.kind', 'packing')
            ->assertJsonPath('data.steps.1.workstation_id', null)
            ->assertJsonPath('data.steps.2.kind', 'production')->assertJsonPath('data.steps.2.workstation_id', $station->id)
            ->assertJsonPath('data.steps.3.workstation_id', null)->assertJsonPath('data.steps.4.workstation_id', null)
            ->assertJsonPath('data.items.0.quantity_per_unit', '3.0000')
            ->assertJsonPath('data.items.0.template_step_id', null)->assertJsonPath('data.items.0.template_step', null)
            ->assertJsonPath('data.items.1.snapshot_steps', []);
        $this->assertSame([10, 20, 30, 40, 50], array_column($response->json('data.steps'), 'step_number'));
        $this->assertSame($before, $this->packing->refresh()->getAttributes());
        $this->assertNull($this->template->steps()->where('step_number', 40)->sole()->workstation_id);
        $step = $this->template->steps()->where('step_number', 30)->sole();
        $response->assertJsonPath('data.items.1.template_step_id', $step->id)
            ->assertJsonPath('data.items.1.template_step', ['id' => $step->id, 'step_number' => 30, 'name' => '预装']);
        $breakdown = [
            ['step_number' => 30, 'step_name' => '预装', 'qty' => 1],
            ['step_number' => 40, 'step_name' => '复装', 'qty' => 2],
        ];
        $this->assertEquals($breakdown, $response->json('data.items.0.snapshot_steps'));
        $this->assertEquals(['drawing' => 'A1', 'snapshot_steps' => $breakdown], $item->refresh()->extra_data);
        $this->assertNull($this->template->bomItems()->where('material_id', $single->id)->sole()->extra_data);
        $this->sync()->assertOk()->assertJsonPath('data.steps_created', 0)
            ->assertJsonPath('data.steps', $response->json('data.steps'))->assertJsonPath('data.updated', 2);
        $this->assertSame(5, $this->template->steps()->count());
        $this->getJson($this->bom)->assertOk()->assertJsonPath('data.0.snapshot_steps', $response->json('data.items.0.snapshot_steps'))
            ->assertJsonPath('data.1.template_step.id', $step->id);
    }

    public function test_only_explicit_step_overrides_or_a_new_single_step_snapshot_clear_the_breakdown(): void
    {
        $part = $this->material();
        $this->routeVersion(0, $this->trial([
            ['id' => $part->id, 'step_id' => 'build', 'qty' => 1],
            ['id' => $part->id, 'step_id' => 'pack', 'qty' => 2],
        ]));
        $foreign = TemplateStep::factory()->create(['process_template_id' => $this->makeTemplate(Tenant::factory()->create())->id]);
        $this->actingAs($this->engineer);
        $this->sync()->assertOk();
        $item = $this->template->bomItems()->sole();
        $path = $this->bom."/{$item->id}";
        $this->patchJson($path, ['template_step_id' => $foreign->id])->assertUnprocessable()->assertJsonValidationErrors('template_step_id');
        $this->patchJson($path, ['notes' => '保留工序'])->assertOk()->assertJsonCount(2, 'data.snapshot_steps');
        $this->patchJson($path, ['template_step_id' => null])->assertOk()->assertJsonPath('data.snapshot_steps', []);
        $this->assertNull($item->refresh()->extra_data);
        $item->update(['extra_data' => ['drawing' => 'A1']]);
        $this->sync()->assertOk()->assertJsonCount(2, 'data.items.0.snapshot_steps');
        $this->patchJson($path, ['template_step_id' => $this->packing->id])->assertOk()
            ->assertJsonPath('data.template_step.id', $this->packing->id)->assertJsonPath('data.snapshot_steps', []);
        $this->assertSame(['drawing' => 'A1'], $item->refresh()->extra_data);
        $this->sync()->assertOk()->assertJsonCount(2, 'data.items.0.snapshot_steps');
        $this->routeVersion(1, $this->trial([]), [
            'steps' => [['number' => 10, 'name' => '总装']],
            'bom' => [['id' => $part->id, 'step' => 10, 'qty' => 3]],
        ]);
        $this->sync()->assertOk()->assertJsonPath('data.items.0.template_step_id', $this->assembly->id)
            ->assertJsonPath('data.items.0.snapshot_steps', []);
        $this->assertSame(['drawing' => 'A1'], $item->refresh()->extra_data);
    }

    public function test_published_trial_uses_frozen_step_numbers_even_when_existing_names_are_similar(): void
    {
        $part = $this->material(['tracking_type' => 'none']);
        $other = $this->material();
        $this->step(30, '包 装');
        $draft = $this->trial([['id' => $part->id, 'qty' => 99, 'step_id' => 'pack']]);
        $this->routeVersion(0, $draft);
        $this->routeVersion(1, $draft, [
            'steps' => [['number' => 110, 'name' => '总-装'], ['number' => 120, 'name' => '包装']],
            'bom' => [
                ['id' => $part->id, 'step' => 110, 'qty' => 4, 'capture_mode' => 'none'],
                ['id' => $other->id, 'step' => 120, 'qty' => 2, 'supply_mode' => 'factory_consumable'],
            ],
        ]);
        $this->actingAs($this->engineer)->getJson($this->bom.'/snapshots')->assertOk()
            ->assertJsonPath('data.trial_route_boms.0.rows.0.step', 110)
            ->assertJsonPath('data.trial_route_boms.0.rows.0.code', $part->code)
            ->assertJsonPath('data.trial_route_boms.0.rows.0.name', $part->name)
            ->assertJsonPath('data.trial_route_boms.0.rows.0.tracking_type', 'none');
        $result = $this->sync()->assertOk()->assertJsonPath('data.version', 1)->assertJsonPath('data.created', 2)
            ->assertJsonMissingPath('data.items.0.capture_mode')
            ->assertJsonPath('data.steps_created', 2)->assertJsonCount(5, 'data.steps')
            ->assertJsonPath('data.items.0.quantity_per_unit', '4.0000')->assertJsonPath('data.items.0.supply_mode', 'factory_bind')
            ->assertJsonPath('data.items.0.template_step.step_number', 110)
            ->assertJsonPath('data.items.1.template_step.step_number', 120)->assertJsonPath('data.items.1.supply_mode', 'factory_consumable');
        $result->assertJsonPath('data.items.0.template_step_id', $result->json('data.steps.3.id'))
            ->assertJsonPath('data.items.1.template_step_id', $result->json('data.steps.4.id'));
        $this->sync(['version' => 0])->assertOk()->assertJsonPath('data.updated', 1)->assertJsonPath('data.items.0.quantity_per_unit', '99.0000');
        $this->sync(['version' => 1])->assertOk()->assertJsonPath('data.updated', 2)->assertJsonPath('data.items.0.quantity_per_unit', '4.0000');
    }

    public function test_unnumbered_draft_steps_only_match_unique_normalized_names(): void
    {
        $this->step(30, '包 装');
        $this->routeVersion(0, [
            'source' => 'trial',
            'steps' => [['id' => 'build', 'name' => '总-装'], ['id' => 'pack', 'name' => '包装']],
            'bom' => [
                ['id' => $this->material()->id, 'step_id' => 'build', 'qty' => 1],
                ['id' => $this->material()->id, 'step_id' => 'pack', 'qty' => 1],
            ],
        ]);
        $this->actingAs($this->engineer);
        $this->sync()->assertOk()->assertJsonPath('data.steps_created', 0)
            ->assertJsonPath('data.items.0.template_step_id', $this->assembly->id)
            ->assertJsonPath('data.items.1.template_step_id', null);
    }

    public function test_erp_inherits_live_tracking_except_for_explicit_overrides_on_original_snapshot_keys(): void
    {
        $bolt = $this->material(['tracking_type' => 'batch']);
        $part = $this->material();
        $station = Workstation::factory()->create(['line_id' => Line::factory()->create(['tenant_id' => $this->tenant->id])->id]);
        $rows = [
            ['id' => $bolt->id, 'step' => 10, 'qty' => 2],
            ['id' => $part->id, 'step' => 20, 'qty' => 1.5],
        ];
        DB::table('execution_boms')->insert([
            'product_revision_id' => $this->revision->id, 'materials' => Execution::json($rows),
            'source_ref' => 'ERP-7', 'snapshot_at' => now(),
        ]);
        $assignment = ['key' => "m{$part->id}_s20", 'step_id' => 'build', 'capture_mode' => 'none'];
        $this->routeVersion(0, ['source' => 'erp', 'bom' => [$assignment + ['supply_mode' => 'factory_consumable']]]);
        $this->actingAs($this->engineer)->getJson($this->bom.'/snapshots')->assertOk()
            ->assertJsonPath('data.execution_boms.0.rows.0.code', $bolt->code)
            ->assertJsonPath('data.execution_boms.0.rows.0.name', $bolt->name)
            ->assertJsonPath('data.execution_boms.0.rows.0.step', 10)
            ->assertJsonPath('data.execution_boms.0.rows.0.tracking_type', 'batch');
        $this->sync(['source' => 'erp'])->assertOk()->assertJsonPath('data.version', null)->assertJsonPath('data.created', 2)
            ->assertJsonPath('data.source_label', "产品版本 {$this->revision->revision_code} · ERP BOM（ERP-7）")
            ->assertJsonPath('data.items.0.supply_mode', null)->assertJsonPath('data.items.0.effective_supply_mode', 'factory_consumable')
            ->assertJsonPath('data.items.0.template_step_id', $this->assembly->id)
            ->assertJsonPath('data.items.1.quantity_per_unit', '1.5000')->assertJsonPath('data.items.1.template_step_id', $this->packing->id)
            ->assertJsonPath('data.items.1.supply_mode', 'factory_consumable');
        $this->routeVersion(1, ['source' => 'erp', 'bom' => [$assignment + ['supply_mode' => 'supplier_provided']]], [
            'steps' => [['number' => 30, 'name' => '调试', 'station' => $station->id]],
            'bom' => [['id' => $part->id, 'step' => 10, 'qty' => 0, 'supply_mode' => 'supplier_provided']],
        ]);
        $this->sync(['source' => 'erp', 'version' => 0])->assertOk()->assertJsonPath('data.updated', 2)
            ->assertJsonMissingPath('data.items.1.capture_mode')
            ->assertJsonPath('data.steps_created', 1)->assertJsonPath('data.steps.2.step_number', 30)
            ->assertJsonPath('data.steps.2.workstation_id', $station->id)
            ->assertJsonPath('data.items.1.supply_mode', 'supplier_provided')->assertJsonPath('data.items.1.quantity_per_unit', '1.5000');
        $this->assertEquals($rows, json_decode(DB::table('execution_boms')->where('product_revision_id', $this->revision->id)->value('materials'), true));
    }

    public function test_replace_audits_removed_materials_and_keeps_sub_products_and_other_templates(): void
    {
        $part = $this->material();
        $stale = $this->template->bomItems()->create(['material_id' => $this->material()->id, 'quantity_per_unit' => 3]);
        $sub = $this->makeTemplate($this->tenant);
        $child = $this->template->bomItems()->create(['product_type_id' => $sub->product_type_id, 'quantity_per_unit' => 1]);
        $other = $sub->bomItems()->create(['material_id' => $stale->material_id, 'quantity_per_unit' => 5]);
        $this->routeVersion(0, $this->trial([['id' => $part->id, 'step_id' => 'build', 'qty' => 8]]));
        $this->actingAs($this->engineer);
        $this->sync()->assertOk()->assertJsonCount(3, 'data.items')->assertJsonPath('data.removed', 0);
        $this->sync(['mode' => 'replace'])->assertOk()->assertJsonPath('data.removed', 1)
            ->assertJsonPath('data.updated', 1)->assertJsonCount(2, 'data.items');
        $this->assertSoftDeleted('bom_items', ['id' => $stale->id, 'deleted_by_id' => $this->engineer->id]);
        $this->assertNotSoftDeleted($child);
        $this->assertNotSoftDeleted($other);
    }

    public function test_new_erp_imports_fill_only_empty_templates_and_snapshot_replay_does_not_refill(): void
    {
        $material = $this->material(['tracking_type' => 'batch']);
        $maintained = $this->makeTemplate($this->tenant);
        $existing = $maintained->bomItems()->create([
            'material_id' => $material->id, 'quantity_per_unit' => 7, 'supply_mode' => 'factory_bind',
        ]);
        $withChild = $this->makeTemplate($this->tenant);
        $withChild->bomItems()->create(['product_type_id' => $maintained->product_type_id, 'quantity_per_unit' => 1]);
        $payload = [];
        foreach ([$this->revision, $this->makeRevision($maintained), $this->makeRevision($withChild)] as $revision) {
            $payload[] = [
                'product' => $revision->productType->code, 'revision' => $revision->revision_code, 'source_ref' => 'ERP-'.$revision->id,
                'materials' => [
                    ['code' => $material->code, 'revision' => null, 'qty' => '1.125', 'step' => 10],
                    ['code' => $material->code, 'revision' => null, 'qty' => '2.25', 'step' => 20],
                ],
            ];
        }
        $url = 'https://feed.example.test/bom';
        config(['execution.erp_snapshot_url' => $url, 'execution.erp_read_feeds' => [], 'execution.erp_read_token' => null]);
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake([$url => Http::response(['snapshot_at' => now()->toIso8601String(), 'boms' => $payload])]);
        $service = app(ErpReadSyncService::class);
        $run = $service->sync($this->tenant->id, 'bom');
        $this->assertSame('succeeded', $run->status, (string) $run->error_message);
        $this->assertSame(3, $run->summary['bom']['imported']);
        $seeded = $this->template->bomItems()->sole();
        $this->assertSame($material->id, $seeded->material_id);
        $this->assertSame('3.3750', $seeded->quantity_per_unit);
        $this->assertNull($seeded->template_step_id);
        $this->assertEquals([
            ['step_number' => 10, 'step_name' => '总装', 'qty' => 1.125],
            ['step_number' => 20, 'step_name' => '包装', 'qty' => 2.25],
        ], $seeded->extra_data['snapshot_steps']);
        $this->assertNull($seeded->supply_mode);
        $this->assertSame('7.0000', $existing->refresh()->quantity_per_unit);
        $this->assertSame('factory_bind', $existing->supply_mode);
        $this->assertSame(1, $withChild->bomItems()->count());
        $seeded->delete();
        $this->assertSame(3, $service->sync($this->tenant->id, 'bom')->summary['bom']['skipped']);
        $this->assertFalse($this->template->bomItems()->exists());
    }

    public function test_draft_sync_is_opt_in_and_rolls_back_the_save_and_receipt_on_quantity_overflow(): void
    {
        $part = $this->material();
        $large = $this->material();
        $draft = self::API."/routes/{$this->revision->id}/draft";
        $token = $this->actingAs($this->engineer)->postJson($draft)->assertCreated()->json('data.token');
        $design = $this->trial([['id' => $part->id, 'qty' => 2, 'step_id' => 'build']]);
        $this->putJson($draft, ['token' => $token, 'design' => $design, 'sync_template_bom' => 'yes'])
            ->assertUnprocessable()->assertJsonValidationErrors('sync_template_bom');
        $token = $this->putJson($draft, ['token' => $token, 'design' => $design])
            ->assertOk()->assertJsonMissingPath('data.template_bom_sync')->json('data.save.token');
        $this->assertFalse($this->template->bomItems()->exists());

        $design['bom'][0]['qty'] = 3;
        $token = $this->putJson($draft, ['token' => $token, 'design' => $design, 'sync_template_bom' => true, 'request_id' => 'apply-picking'])
            ->assertOk()->assertJsonPath('data.template_bom_sync.created', 1)
            ->assertJsonPath('data.template_bom_sync.version', 0)->json('data.save.token');
        $item = $this->template->bomItems()->sole();
        $this->assertSame('3.0000', $item->quantity_per_unit);
        $this->assertSame($this->assembly->id, $item->template_step_id);
        $this->assertDatabaseHas('mes_route_save_receipts', ['request_id' => 'apply-picking', 'token' => $token]);

        $overflow = $this->trial([
            ['id' => $part->id, 'qty' => 5, 'step_id' => 'pack'],
            ['id' => $large->id, 'qty' => 50000000, 'step_id' => 'build'],
            ['id' => $large->id, 'qty' => 50000000, 'step_id' => 'pack'],
        ]);
        $this->putJson($draft, ['token' => $token, 'design' => $overflow, 'sync_template_bom' => true, 'request_id' => 'overflow'])
            ->assertUnprocessable()->assertJsonValidationErrors('bom');
        $this->assertDatabaseMissing('mes_route_save_receipts', ['request_id' => 'overflow']);
        $this->assertDatabaseHas('execution_route_versions', ['product_revision_id' => $this->revision->id, 'edit_token' => $token]);
        $this->assertSame('3.0000', $item->refresh()->quantity_per_unit);
        $this->assertSame($this->assembly->id, $item->template_step_id);
        $this->putJson($draft, ['token' => $token, 'design' => $this->trial([]), 'sync_template_bom' => true])
            ->assertOk()->assertJsonPath('data.template_bom_sync.created', 0)
            ->assertJsonPath('data.template_bom_sync.updated', 0)->assertJsonPath('data.template_bom_sync.removed', 0);
        $this->assertNotSoftDeleted($item);
    }

    public function test_invalid_selection_missing_and_empty_snapshots_leave_template_unchanged(): void
    {
        $this->actingAs($this->engineer);
        $item = $this->template->bomItems()->create(['material_id' => $this->material()->id, 'quantity_per_unit' => 1]);
        $other = $this->makeRevision($this->makeTemplate($this->tenant));
        $this->sync(['revision_id' => $other->id])->assertUnprocessable()->assertJsonPath('errors.revision_id.0', '所选产品版本未关联当前工艺模板。');
        $this->sync(['source' => 'other', 'mode' => 'overwrite', 'version' => -1, 'revision_id' => 0])
            ->assertUnprocessable()->assertJsonValidationErrors(['source', 'mode', 'version', 'revision_id']);
        $this->sync(['source' => 'erp'])->assertUnprocessable()->assertJsonPath('errors.revision_id.0', '所选产品版本没有 ERP BOM 快照。');
        $this->sync()->assertUnprocessable()->assertJsonPath('errors.version.0', '所选产品版本没有试制路线 BOM。');
        $this->routeVersion(0, $this->trial([]));
        $this->routeVersion(1, $this->trial([]), [
            'steps' => [['number' => 30, 'name' => '应当回滚']],
            'bom' => [['id' => $this->material()->id, 'step' => 30, 'qty' => 0]],
        ]);
        foreach ([0, 1] as $version) {
            $this->sync(['mode' => 'replace', 'version' => $version])->assertUnprocessable()
                ->assertJsonPath('errors.bom.0', '所选快照中没有可同步的有效物料行。');
        }
        $this->sync(['version' => 2])->assertUnprocessable()->assertJsonValidationErrors('version');
        $this->assertSame(2, $this->template->steps()->count());
        $this->assertNotSoftDeleted($item);
    }

    public function test_invalid_foreign_zero_quantity_and_cycle_rows_are_skipped_before_aggregation(): void
    {
        $part = $this->material();
        $cycle = Material::factory()->manufactured($this->template->id)->create(['tenant_id' => $this->tenant->id]);
        $foreign = $this->material(['tenant_id' => Tenant::factory()->create()->id]);
        $this->routeVersion(0, $this->trial([
            ['id' => $foreign->id, 'qty' => 4],
            ['id' => 'invalid', 'qty' => 10],
            ['qty' => 5],
            ['id' => $cycle->id, 'qty' => 1],
            ['id' => $part->id, 'qty' => 0, 'supplier_qty' => 8],
            ['id' => $part->id, 'qty' => 2, 'step_id' => 'build', 'supply_mode' => 'supplier_provided', 'supplier_qty' => 7],
            ['id' => $part->id, 'qty' => 1, 'step_id' => 'build', 'supply_mode' => 'factory_consumable'],
        ]));
        $this->actingAs($this->engineer)->getJson($this->bom.'/snapshots')->assertOk()
            ->assertJsonPath('data.trial_route_boms.0.rows.0.code', null)->assertJsonPath('data.trial_route_boms.0.rows.0.name', null);
        $this->sync()->assertOk()->assertJsonPath('data.skipped.missing_material', 3)
            ->assertJsonPath('data.skipped.cycle', 1)->assertJsonPath('data.skipped.zero_qty', 1)->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.quantity_per_unit', '3.0000')->assertJsonPath('data.items.0.supply_mode', 'factory_consumable')
            ->assertJsonPath('data.items.0.template_step_id', $this->assembly->id);
    }

    public function test_engineering_grants_and_tenant_boundaries_are_enforced_before_sync(): void
    {
        $foreign = $this->makeTemplate(Tenant::factory()->create());
        $revision = $this->makeRevision($foreign);
        $draft = $this->trial([['id' => $this->material()->id, 'step_id' => 'test', 'qty' => 1]]);
        $draft['steps'][] = ['id' => 'test', 'number' => 30, 'name' => '测试'];
        $this->routeVersion(0, $draft);
        $this->sync()->assertUnauthorized();
        foreach (['tab:product_engineering' => 403, Execution::QUALITY => 200, 'tab:production' => 403] as $permission => $readStatus) {
            $this->actingAs($this->actor($permission))->getJson($this->bom.'/snapshots')->assertStatus($readStatus);
            $this->sync()->assertForbidden();
        }
        $this->actingAs($this->engineer)->postJson(self::API."/templates/{$foreign->id}/bom/sync-from-snapshot", [
            'revision_id' => $revision->id, 'source' => 'trial',
        ])->assertNotFound();
        $this->sync(['revision_id' => $revision->id])->assertNotFound();
        $this->assertFalse($this->template->bomItems()->exists());
        $this->assertSame(2, $this->template->steps()->count());
        $this->assertFalse($foreign->steps()->exists());

        $this->actingAs($this->actor('tab:product_engineering', Execution::QUALITY))->getJson($this->bom.'/snapshots')->assertOk();
        $this->sync()->assertOk()->assertJsonPath('data.created', 1)->assertJsonPath('data.steps_created', 1);
        $this->actingAs($this->engineer)->getJson($this->bom.'/snapshots')->assertOk();
        $this->sync()->assertOk()->assertJsonPath('data.updated', 1)->assertJsonPath('data.steps_created', 0);
    }

    private function actor(string ...$permissions): User
    {
        return User::factory()->create(['tenant_id' => $this->tenant->id])->givePermissionTo($permissions);
    }

    private function makeTemplate(Tenant $tenant): ProcessTemplate
    {
        return ProcessTemplate::factory()->create([
            'tenant_id' => $tenant->id, 'product_type_id' => ProductType::factory()->create(['tenant_id' => $tenant->id])->id,
        ]);
    }

    private function makeRevision(ProcessTemplate $template): ProductRevision
    {
        return ProductRevision::factory()->released()->create([
            'process_template_id' => $template->id, 'product_type_id' => $template->product_type_id,
        ]);
    }

    private function material(array $fields = []): Material
    {
        return Material::factory()->create($fields + ['tenant_id' => $this->tenant->id]);
    }

    private function step(int $number, string $name): TemplateStep
    {
        return TemplateStep::factory()->create([
            'process_template_id' => $this->template->id, 'step_number' => $number, 'name' => $name,
        ]);
    }

    private function trial(array $bom): array
    {
        return [
            'source' => 'trial', 'bom' => $bom,
            'steps' => [['id' => 'build', 'name' => '总装', 'number' => 10], ['id' => 'pack', 'name' => '包装', 'number' => 20]],
        ];
    }

    private function routeVersion(int $version, array $definition, ?array $frozen = null): void
    {
        DB::table('execution_route_versions')->insert([
            'product_revision_id' => $this->revision->id, 'version' => $version, 'source' => $definition['source'],
            'definition' => Execution::json($definition), 'frozen' => $frozen === null ? null : Execution::json($frozen),
            'edit_token' => (string) Str::ulid(), 'edited_by' => $this->engineer->id,
            'published_at' => $version > 0 ? now() : null, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function sync(array $fields = []): TestResponse
    {
        return $this->postJson($this->bom.'/sync-from-snapshot', $fields + ['source' => 'trial', 'revision_id' => $this->revision->id]);
    }
}
