<?php

namespace Tests\Feature;

use App\Models\Material;
use App\Models\MaterialLot;
use App\Models\ProcessTemplate;
use App\Models\ProductRevision;
use App\Models\ProductType;
use App\Models\SerialUnit;
use App\Models\SerialUnitComponent;
use App\Models\Tenant;
use App\Support\TenantContext;

trait SemiFinishedEngineeringScenarios
{
    private const ENGINEERING = '/api/mes/v1/engineering';

    public function test_semi_finished_product_creates_a_serial_material_and_links_the_first_template(): void
    {
        $this->useFixtureRole('engineer');
        $products = self::ENGINEERING.'/products';
        $row = ['code' => 'CTRL-BOX', 'name' => '控制箱', 'unit_of_measure' => '套', 'product_kind' => 'semi_finished'];
        $product = $this->postJson($products, $row)->assertCreated()
            ->assertJsonPath('data.product_kind', 'semi_finished')
            ->assertJsonPath('data.manufactured_material.code', $row['code'])
            ->assertJsonPath('data.manufactured_material.name', $row['name'])
            ->assertJsonPath('data.manufactured_material.tracking_type', 'serial')
            ->assertJsonPath('data.manufactured_material.producing_process_template_id', null)->json('data');
        $id = $product['id'];
        $material = $product['manufactured_material']['id'];
        $this->assertTrue(ProductType::findOrFail($id)->isSemiFinished());
        $this->assertDatabaseHas('materials', [
            'id' => $material, 'code' => $row['code'], 'tenant_id' => $this->admin->tenant_id,
            'unit_of_measure' => '套', 'tracking_type' => 'serial', 'is_manufactured' => true, 'is_active' => true,
        ]);
        $template = $this->postJson("$products/$id/templates", ['name' => '控制箱装配'])->assertCreated()->json('data.id');
        $this->getJson("$products/$id")->assertOk()->assertJsonPath('data.manufactured_material.id', $material)
            ->assertJsonPath('data.manufactured_material.producing_process_template_id', $template);
        $this->getJson($products.'?q=CTRL-BOX')->assertOk()->assertJsonPath('data.0.product_kind', 'semi_finished')
            ->assertJsonPath('data.0.manufactured_material.id', $material);
        $this->getJson($products.'?product_kind=semi_finished')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $id);
        $this->getJson($products.'?product_kind=finished')->assertOk()->assertJsonPath('data.0.manufactured_material', null);
        $revision = $this->postJson("$products/$id/revisions", [
            'revision_code' => 'A1', 'process_template_id' => $template,
        ])->assertCreated()->json('data.id');
        $this->postJson(self::ENGINEERING."/revisions/$revision/release")->assertOk();
        $this->postJson(self::ENGINEERING."/routes/$revision/draft")->assertCreated()
            ->assertJsonPath('data.design.end_mode', 'semi_finished');
    }

    public function test_quick_start_links_the_producer_and_presents_the_released_revision_for_parent_boms(): void
    {
        $this->useFixtureRole('engineer');
        $quick = self::ENGINEERING.'/products/quick-start';
        $body = ['code' => 'EXCHANGER', 'name' => '换热器', 'revision_code' => 'A1', 'product_kind' => 'semi_finished'];
        $created = $this->postJson($quick, $body)->assertCreated()
            ->assertJsonPath('data.product.product_kind', 'semi_finished')->json('data');
        $template = $created['template']['id'];
        $material = $created['product']['manufactured_material'];
        $this->assertSame($template, $material['producing_process_template_id']);
        $this->assertDatabaseHas('materials', [
            'id' => $material['id'], 'code' => $body['code'], 'tracking_type' => 'serial', 'unit_of_measure' => 'pcs',
        ]);
        $this->getJson(self::ENGINEERING.'/routes/'.$created['route_revision_id'])->assertOk()
            ->assertJsonPath('data.draft.design.end_mode', 'semi_finished');
        $this->postJson($quick, $body)->assertConflict();
        $this->assertSame(1, Material::where('code', $body['code'])->count());

        $product = $created['product']['id'];
        $link = ['product_type_id' => $product, 'process_template_id' => $template];
        ProductRevision::factory()->released()->create($link + ['revision_code' => 'A2', 'released_at' => now()->addMinute()]);
        ProductRevision::factory()->create($link + ['revision_code' => 'A3']);
        $templates = $this->getJson(self::ENGINEERING.'/materials/reference')->assertOk()->json('data.process_templates');
        $this->assertContains([
            'id' => $template, 'name' => $created['template']['name'], 'product_type_id' => $product,
            'product_code' => $body['code'], 'product_name' => $body['name'], 'latest_released_revision' => 'A2',
        ], $templates);
        $parent = $this->fixture['revisions']['A']->id;
        foreach (['', '/options'] as $path) {
            $options = $this->getJson(self::ENGINEERING."/routes/$parent".$path)->assertOk()->json('data.materials');
            $serial = collect($options)->sole('id', $material['id']);
            $this->assertTrue($serial['is_manufactured']);
            $this->assertSame($template, $serial['producing_process_template_id']);
            $this->assertSame('A2', $serial['producing_revision']);
        }
        $this->postJson($quick, ['reuse_existing_product' => true, 'code' => $body['code'], 'revision_code' => 'B1'])
            ->assertCreated()->assertJsonPath('data.product.product_kind', 'semi_finished')
            ->assertJsonPath('data.product.manufactured_material.id', $material['id'])
            ->assertJsonPath('data.product.manufactured_material.producing_process_template_id', $template);
    }

    public function test_switching_product_kind_upgrades_only_unused_tracking_and_preserves_other_tenants(): void
    {
        $this->useFixtureRole('engineer');
        $products = self::ENGINEERING.'/products';
        $existing = Material::factory()->create(['code' => 'TANK', 'tracking_type' => 'batch']);
        $foreign = app(TenantContext::class)->within(Tenant::factory()->create()->id,
            fn () => Material::factory()->create(['code' => 'TANK', 'tracking_type' => 'batch']));
        $id = $this->postJson($products, ['code' => 'TANK', 'name' => '储液罐'])->assertCreated()
            ->assertJsonPath('data.product_kind', 'finished')->json('data.id');
        $this->assertFalse($existing->refresh()->is_manufactured);
        $this->patchJson("$products/$id", ['product_kind' => 'semi_finished'])->assertOk()
            ->assertJsonPath('data.manufactured_material.id', $existing->id)
            ->assertJsonPath('data.manufactured_material.tracking_type', 'serial');
        $this->assertTrue($existing->refresh()->is_manufactured);
        $this->getJson(self::ENGINEERING."/materials/$existing->id/tracking-changes")->assertOk()
            ->assertJsonPath('data.0.source', 'product_sync')->assertJsonPath('data.0.to_type', 'serial');
        $this->patchJson("$products/$id", ['code' => 'TANK-1'])->assertOk()
            ->assertJsonPath('data.manufactured_material.id', $existing->id)
            ->assertJsonPath('data.manufactured_material.code', 'TANK-1');
        $this->assertDatabaseHas('materials', ['id' => $foreign->id, 'is_manufactured' => false, 'tracking_type' => 'batch']);
        $used = Material::factory()->create(['code' => 'PIPE', 'tracking_type' => 'batch']);
        MaterialLot::factory()->create(['material_id' => $used->id]);
        $stock = Material::factory()->create(['code' => 'VALVE', 'tracking_type' => 'batch', 'stock_quantity' => 5]);
        $bound = Material::factory()->create(['code' => 'PUMP', 'tracking_type' => 'batch']);
        SerialUnitComponent::create([
            'serial_unit_id' => SerialUnit::factory()->create()->id, 'material_id' => $bound->id,
            'identifier' => 'PUMP-01', 'bound_at' => now(),
        ]);
        foreach ([$used, $stock, $bound] as $part) {
            $this->postJson($products, ['code' => $part->code, 'name' => $part->name, 'product_kind' => 'semi_finished'])
                ->assertCreated()->assertJsonPath('data.manufactured_material.id', $part->id)
                ->assertJsonPath('data.manufactured_material.tracking_type', 'batch');
        }
    }

    public function test_auto_sync_rejects_product_conflicts_and_never_partially_creates_products(): void
    {
        $this->useFixtureRole('engineer');
        $products = self::ENGINEERING.'/products';
        $template = $this->fixture['revisions']['A']->process_template_id;
        $material = Material::factory()->manufactured($template)->create(['code' => 'OCCUPIED']);
        $payload = ['code' => $material->code, 'name' => '阀组', 'product_kind' => 'semi_finished'];
        $this->postJson($products, $payload)->assertUnprocessable();
        $this->postJson("$products/quick-start", $payload + ['revision_code' => 'B1'])->assertUnprocessable();
        $this->assertDatabaseMissing('product_types', ['code' => $material->code]);
        $this->assertSame($template, $material->refresh()->producing_process_template_id);
        $this->assertDatabaseMissing('material_tracking_changes', ['material_id' => $material->id]);

        $deleted = Material::factory()->create(['code' => 'REMOVED']);
        $deleted->delete();
        $this->postJson($products, [...$payload, 'code' => $deleted->code])->assertUnprocessable();
        $this->assertSoftDeleted($deleted);
        $this->assertDatabaseMissing('product_types', ['code' => $deleted->code]);
    }

    public function test_material_master_producer_crud_blocks_ambiguity_even_across_template_versions(): void
    {
        $this->useFixtureRole('engineer');
        $url = self::ENGINEERING.'/materials';
        $first = $this->fixture['revisions']['A']->process_template_id;
        $second = $this->fixture['revisions']['B']->process_template_id;
        $data = ['code' => 'M-CABINET', 'name' => '电控柜', 'tracking_type' => 'serial',
            'is_manufactured' => true, 'producing_process_template_id' => $first];
        $id = $this->postJson($url, $data)->assertCreated()->assertJson(['data' => $data])->json('data.id');
        $this->getJson("$url/$id")->assertOk()->assertJson(['data' => $data]);
        $this->getJson($url.'?q=M-CABINET')->assertOk()->assertJson(['data' => [$data]]);
        $this->patchJson("$url/$id", ['producing_process_template_id' => $second])->assertOk()
            ->assertJsonPath('data.is_manufactured', true)->assertJsonPath('data.producing_process_template_id', $second);
        $other = [...$data, 'code' => 'M-SECOND'];
        $this->postJson($url, $other)->assertUnprocessable();
        $this->postJson($url, [...$other, 'producing_process_template_id' => $second])->assertUnprocessable();
        $this->postJson("$url/$id/toggle-active")->assertOk()->assertJsonPath('data.is_active', false);
        $replacement = $this->postJson($url, $other)->assertCreated()->json('data.id');
        $this->postJson("$url/$id/toggle-active")->assertUnprocessable();
        $this->patchJson("$url/$id", ['is_active' => true])->assertUnprocessable();
        $this->assertDatabaseHas('materials', ['id' => $id, 'is_active' => false]);
        $this->deleteJson("$url/$replacement")->assertOk();
        $this->assertSoftDeleted('materials', ['id' => $replacement]);
        $this->postJson("$url/$id/toggle-active")->assertOk()->assertJsonPath('data.is_active', true);
        $this->patchJson("$url/$id", ['is_manufactured' => false])->assertUnprocessable();
        $this->putJson("$url/$id", ['is_manufactured' => false, 'producing_process_template_id' => null])
            ->assertOk()->assertJsonPath('data.is_manufactured', false)->assertJsonPath('data.producing_process_template_id', null);
    }

    public function test_producer_must_stay_active_until_the_material_is_retired_or_unlinked(): void
    {
        $this->useFixtureRole('engineer');
        $template = $this->fixture['revisions']['A']->processTemplate;
        $material = Material::factory()->manufactured($template->id)->create();
        $producer = self::ENGINEERING."/templates/$template->id";
        $part = self::ENGINEERING."/materials/$material->id";
        $this->patchJson($producer, ['is_active' => false, 'name' => '不应保存'])
            ->assertUnprocessable()->assertJsonValidationErrors('is_active');
        $this->postJson("$producer/toggle-active")->assertUnprocessable()->assertJsonValidationErrors('is_active');
        $this->assertDatabaseHas('process_templates', ['id' => $template->id, 'is_active' => true, 'name' => $template->name]);
        $this->postJson("$part/toggle-active")->assertOk()->assertJsonPath('data.is_active', false);
        $this->postJson("$producer/toggle-active")->assertOk()->assertJsonPath('data.is_active', false);
        $this->postJson("$part/toggle-active")->assertUnprocessable()->assertJsonValidationErrors('producing_process_template_id');

        // Simulate a legacy link to a template that was disabled before these safeguards existed.
        $material->refresh()->update(['is_active' => true]);
        $this->patchJson($part, ['is_active' => false])->assertOk()->assertJsonPath('data.is_active', false);
        $this->patchJson($part, ['producing_process_template_id' => null, 'is_active' => true])
            ->assertOk()->assertJsonPath('data.producing_process_template_id', null);
    }

    public function test_a_material_code_taken_after_lookup_returns_a_validation_error_and_rolls_back_the_product(): void
    {
        $this->useFixtureRole('engineer');
        Material::creating(function (Material $material) {
            if ($material->code === 'SF-CODE-RACE') {
                $material->replicate()->saveQuietly();
            }
        });
        $this->postJson(self::ENGINEERING.'/products', [
            'code' => 'SF-CODE-RACE', 'name' => '物料编码冲突', 'product_kind' => 'semi_finished',
        ])->assertUnprocessable()->assertJsonValidationErrors('code');
        $this->assertDatabaseMissing('product_types', ['code' => 'SF-CODE-RACE']);
    }

    public function test_producing_templates_are_active_tenant_local_and_cannot_consume_their_own_material(): void
    {
        $this->useFixtureRole('engineer');
        $url = self::ENGINEERING.'/materials';
        [$foreign, $hidden] = app(TenantContext::class)->within(Tenant::factory()->create()->id,
            fn () => [ProcessTemplate::factory()->create(), Material::factory()->create()]);
        $inactive = ProcessTemplate::factory()->inactive()->create();
        $visibleIds = collect($this->getJson("$url/reference")->assertOk()->json('data.process_templates'))->pluck('id');
        $template = $this->fixture['revisions']['A']->process_template_id;
        $this->assertTrue($visibleIds->contains($template));
        $this->assertFalse($visibleIds->contains($foreign->id));
        $this->assertFalse($visibleIds->contains($inactive->id));
        $this->getJson("$url/$hidden->id")->assertNotFound();
        $this->patchJson("$url/$hidden->id", ['is_manufactured' => true])->assertNotFound();
        $local = Material::factory()->create(['tracking_type' => 'serial']);
        foreach ([$foreign->id, $inactive->id] as $badId) {
            $values = ['is_manufactured' => true, 'producing_process_template_id' => $badId];
            $this->postJson($url, $values + ['code' => 'INVALID', 'name' => '无效物料'])->assertUnprocessable();
            $this->patchJson("$url/$local->id", $values)->assertUnprocessable();
        }
        $this->patchJson("$url/$local->id", ['is_manufactured' => false, 'producing_process_template_id' => $template])
            ->assertUnprocessable();
        $component = $this->fixture['material'];
        $this->patchJson("$url/$component->id", ['is_manufactured' => true, 'producing_process_template_id' => $template])
            ->assertUnprocessable()->assertJsonValidationErrors('producing_process_template_id');
        $this->assertFalse($component->refresh()->is_manufactured);
        $this->assertNull($component->producing_process_template_id);
    }

    public function test_product_kind_and_producer_changes_require_authorized_users_and_valid_values(): void
    {
        $products = self::ENGINEERING.'/products';
        $material = self::ENGINEERING.'/materials/'.$this->fixture['material']->id;
        $invalid = ['code' => 'INVALID', 'name' => '无效产品', 'product_kind' => 'other'];
        $this->postJson($products, $invalid)->assertUnauthorized();
        $this->getJson(self::ENGINEERING.'/materials/reference')->assertUnauthorized();
        $this->getJson($material)->assertUnauthorized();
        $this->useFixtureRole('quality')->postJson($products, $invalid)->assertForbidden();
        $this->patchJson($material, ['is_manufactured' => true])->assertForbidden();
        $this->useFixtureRole('engineer')->postJson($products, $invalid)->assertUnprocessable()->assertJsonValidationErrors('product_kind');
        $this->getJson($products.'?product_kind=other')->assertUnprocessable()->assertJsonValidationErrors('product_kind');
        $this->postJson("$products/quick-start", $invalid + ['revision_code' => 'A1'])->assertUnprocessable()->assertJsonValidationErrors('product_kind');
        $this->patchJson($products.'/'.$this->fixture['product']->id, ['product_kind' => 'other'])
            ->assertUnprocessable()->assertJsonValidationErrors('product_kind');
        $this->patchJson($material, ['is_manufactured' => 'maybe'])->assertUnprocessable()->assertJsonValidationErrors('is_manufactured');
    }
}
