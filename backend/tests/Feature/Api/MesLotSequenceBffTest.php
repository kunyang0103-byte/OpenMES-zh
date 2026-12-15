<?php

namespace Tests\Feature\Api;

use App\Models\LotSequence;
use App\Models\Material;
use App\Models\ProductType;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Execution\Execution;
use App\Services\Lot\LotService;
use App\Services\Traceability\ShippedUnitTrace;
use App\Support\TabRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class MesLotSequenceBffTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/mes/v1/settings/lot-sequences';

    public static function installations(): array
    {
        return ['tenant' => [true], 'standalone' => [false]];
    }

    #[DataProvider('installations')]
    public function test_manages_rules_and_uses_the_configured_counter_in_production(bool $multiTenant): void
    {
        $tenantId = $multiTenant ? Tenant::factory()->create()->id : null;
        $admin = $this->actor('Admin', ['tenant_id' => $tenantId]);
        $product = ProductType::factory()->create(['tenant_id' => $tenantId, 'code' => 'CDU125', 'name' => '控制器']);
        ProductType::factory()->inactive()->create(['tenant_id' => $tenantId]);
        $this->actingAs($admin)->travelTo(Carbon::create(2026, 12, 11, 12));

        $options = $this->withSession(['locale' => 'en'])->getJson(self::API.'/options')->assertOk()
            ->assertJsonCount(1, 'data.products')->assertJsonPath('data.products.0.code', 'CDU125')
            ->assertJsonPath('data.pattern_tokens.0.label', '流水号，按设置位数补零')
            ->assertJsonCount(12, 'data.pattern_tokens')->assertJsonCount(4, 'data.purposes')
            ->assertJsonCount(5, 'data.reset_periods')->json('data');
        $this->assertEqualsCanonicalizing(['lot', 'unit_serial', 'process_serial', 'material_serial'], array_keys($options['purposes']));
        $this->assertSame(['seq', 'year', 'year2', 'year1', 'month', 'day', 'doy', 'week', 'weekday', 'hour', 'product', 'date'],
            array_column($options['pattern_tokens'], 'token'));

        $pattern = 'CDU125-[year2][month]-[seq]';
        $this->postJson(self::API.'/preview', ['pattern' => $pattern])
            ->assertOk()->assertJsonPath('data.preview', 'CDU125-2612-0001');
        $this->postJson(self::API.'/preview', ['pattern' => '[product]-[seq]', 'product_type_id' => $product->id, 'next_number' => 50, 'pad_size' => 5])
            ->assertOk()->assertJsonPath('data.preview', 'CDU125-00050');
        $this->postJson(self::API.'/preview', ['prefix' => 'TEST', 'year_prefix' => true, 'suffix' => 'END'])
            ->assertOk()->assertJsonPath('data.preview', 'TEST-2026-0001-END');
        $this->assertDatabaseCount('lot_sequences', 0);

        $sn = ['name' => 'SN 主规则', 'product_type_id' => $product->id, 'purpose' => 'unit_serial', 'pattern' => $pattern,
            'next_number' => 50, 'reset_period' => 'monthly', 'prefix' => 'IGNORED', 'suffix' => 'IGNORED', 'year_prefix' => true];
        $snId = $this->postJson(self::API, $sn)->assertCreated()
            ->assertJsonPath('data.mode', 'pattern')->assertJsonPath('data.next_preview', 'CDU125-2612-0050')
            ->assertJsonPath('data.prefix', '')->assertJsonPath('data.suffix', null)->assertJsonPath('data.year_prefix', false)
            ->assertJsonPath('data.last_reset_key', '2026-12')->assertJsonPath('data.product_type.is_active', true)
            ->json('data.id');
        $this->postJson(self::API, ['name' => 'PSN 规则', 'product_type_id' => $product->id, 'purpose' => 'process_serial', 'prefix' => 'PSN'])
            ->assertCreated()->assertJsonPath('data.next_preview', 'PSN-0001');
        $this->postJson(self::API, ['name' => 'LOT 规则', 'product_type_id' => $product->id, 'pattern' => 'LOT-[seq]'])
            ->assertCreated()->assertJsonPath('data.purpose', 'lot');
        $fallback = $this->postJson(self::API, ['name' => '全局规则', 'product_type_id' => null, 'purpose' => 'unit_serial', 'pattern' => 'GLOBAL-[seq]'])
            ->assertCreated()->assertJsonPath('data.product_type', null)->json('data.id');
        $this->assertDatabaseHas('lot_sequences', ['id' => $snId, 'tenant_id' => $tenantId, 'next_number' => 50]);
        $lots = app(LotService::class);
        $this->assertSame('CDU125-2612-0050', $lots->generate($product, LotSequence::PURPOSE_UNIT_SERIAL));
        $this->assertSame('GLOBAL-0001', $lots->generate(null, LotSequence::PURPOSE_UNIT_SERIAL));
        $this->travelTo(Carbon::create(2027, 1, 11, 12));
        $this->assertSame('CDU125-2701-0001', $lots->generate($product, LotSequence::PURPOSE_UNIT_SERIAL));

        foreach (['SN 主规则', '[year2][month]'] as $term) {
            $this->getJson(self::API.'?'.http_build_query(['q' => $term]))->assertOk()
                ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $snId);
        }
        $this->getJson(self::API.'?q=CDU125')->assertOk()->assertJsonCount(3, 'data');
        $this->getJson(self::API.'?q='.rawurlencode('控制器'))->assertOk()->assertJsonCount(3, 'data');
        $this->getJson(self::API.'?q=PSN&scope=product')->assertOk()->assertJsonPath('data.0.purpose', 'process_serial');
        $this->getJson(self::API.'?product_type_id='.$product->id.'&purpose=unit_serial')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $snId);
        $this->getJson(self::API.'?scope=global')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $fallback);
        $this->getJson(self::API.'?scope=product&per_page=1&page=2')->assertOk()
            ->assertJsonPath('data.0.name', 'PSN 规则')->assertJsonPath('meta', ['page' => 2, 'per_page' => 1, 'total' => 3, 'last_page' => 3]);

        $path = self::API.'/'.$snId;
        $this->patchJson($path, ['pattern' => null, 'prefix' => 'SIMPLE', 'suffix' => 'END', 'year_prefix' => true, 'next_number' => 205])
            ->assertOk()->assertJsonPath('data.mode', 'simple')->assertJsonPath('data.next_preview', 'SIMPLE-2027-0205-END')
            ->assertJsonPath('data.last_reset_key', '2027-01');
        $this->getJson('/api/mes/v1/settings/audit-logs?entity_id='.$snId.'&action=updated')->assertOk()
            ->assertJsonFragment(['field' => 'next_number', 'before' => 2, 'after' => 205]);
        $this->travelTo(Carbon::create(2027, 2, 11, 12));
        $this->patchJson($path, ['name' => '改名规则'])->assertOk()
            ->assertJsonPath('data.last_reset_key', '2027-01')->assertJsonPath('data.next_preview', 'SIMPLE-2027-0001-END');

        $product->update(['is_active' => false]);
        $this->getJson(self::API.'/options')->assertOk()->assertJsonCount(0, 'data.products');
        $this->putJson($path, ['pattern' => '[product]-[seq]', 'reset_period' => 'none', 'pad_size' => 6])
            ->assertOk()->assertJsonPath('data.mode', 'pattern')->assertJsonPath('data.last_reset_key', null)
            ->assertJsonPath('data.product_type.is_active', false)->assertJsonPath('data.next_preview', 'CDU125-000205');
        $this->deleteJson($path)->assertOk()->assertJsonPath('data.deleted', true)->assertJsonPath('data.id', $snId);
        $this->assertSoftDeleted('lot_sequences', ['id' => $snId, 'deleted_by_id' => $admin->id]);
        $this->patchJson($path, ['name' => '已删除'])->assertNotFound();
        $this->deleteJson($path)->assertNotFound();
        $newId = $this->postJson(self::API, $sn)->assertCreated()->json('data.id');
        $this->assertNotEquals($snId, $newId);
        $this->travelBack();
    }

    #[DataProvider('installations')]
    public function test_validates_input_and_duplicate_slots(bool $multiTenant): void
    {
        $tenantId = $multiTenant ? Tenant::factory()->create()->id : null;
        $this->actingAs($this->actor('Admin', ['tenant_id' => $tenantId]));
        $product = ProductType::factory()->create(['tenant_id' => $tenantId]);
        $input = ['name' => '规则', 'product_type_id' => $product->id, 'purpose' => 'unit_serial', 'pattern' => 'A-[seq]'];
        $sequence = $this->postJson(self::API, $input)->assertCreated()->json('data.id');
        $path = self::API.'/'.$sequence;
        $this->postJson(self::API, $input)->assertUnprocessable()->assertJsonValidationErrors('product_type_id');
        $global = [...$input, 'product_type_id' => null];
        $this->postJson(self::API, $global)->assertCreated();
        $this->postJson(self::API, $global)->assertUnprocessable()->assertJsonValidationErrors('product_type_id');
        $this->patchJson($path, ['product_type_id' => null])->assertUnprocessable()->assertJsonValidationErrors('product_type_id');
        $this->patchJson($path, ['_token' => 'transport'])->assertUnprocessable()->assertJsonPath('errors._.0', '请至少提供一个需要更新的字段。');
        $this->patchJson($path, [])->assertUnprocessable()->assertJsonValidationErrors('_');

        foreach (['A-[year]', 'A-[seq][seq]', 'A-[YY][seq]'] as $pattern) {
            $this->postJson(self::API.'/preview', ['pattern' => $pattern])->assertUnprocessable()->assertJsonValidationErrors('pattern');
            $this->postJson(self::API, [...$input, 'pattern' => $pattern])->assertUnprocessable()->assertJsonValidationErrors('pattern');
            $this->patchJson($path, ['pattern' => $pattern])->assertUnprocessable()->assertJsonValidationErrors('pattern');
        }
        foreach ([null, ''] as $pattern) {
            $this->postJson(self::API.'/preview', ['pattern' => $pattern])->assertUnprocessable()->assertJsonValidationErrors('prefix');
            $this->postJson(self::API, [...$input, 'pattern' => $pattern])->assertUnprocessable()->assertJsonValidationErrors('prefix');
            $this->patchJson($path, ['pattern' => $pattern])->assertUnprocessable()->assertJsonValidationErrors('prefix');
        }

        $this->postJson(self::API, [...$input, 'tenant_id' => 999, 'pad_size' => 11, 'next_number' => 0,
            'purpose' => 'bad', 'reset_period' => 'bad'])->assertUnprocessable()
            ->assertJsonValidationErrors(['tenant_id', 'pad_size', 'next_number', 'purpose', 'reset_period'])
            ->assertJsonPath('errors.pad_size.0', '流水位数必须为 1 至 10 的整数。');
        $this->postJson(self::API.'/preview', ['pattern' => 'A-[seq]', 'next_number' => 1000000000000, 'pad_size' => 0])
            ->assertUnprocessable()->assertJsonValidationErrors(['next_number', 'pad_size']);
        $this->patchJson($path, ['tenant_id' => null, 'purpose' => null, 'reset_period' => null])
            ->assertUnprocessable()->assertJsonValidationErrors(['tenant_id', 'purpose', 'reset_period']);
        $this->assertDatabaseCount('lot_sequences', 2);
    }

    public function test_material_rules_are_unique_within_their_own_tenant_and_material(): void
    {
        $tenant = Tenant::factory()->create();
        $material = Material::factory()->create(['tenant_id' => $tenant->id, 'tracking_type' => 'serial']);
        $foreign = Material::factory()->create(['tenant_id' => Tenant::factory()->create()->id, 'tracking_type' => 'serial']);
        $this->actingAs($this->actor('Admin', ['tenant_id' => $tenant->id]));
        $data = ['name' => '核心件', 'purpose' => 'material_serial', 'material_id' => $material->id, 'pattern' => 'MSN-[seq]'];
        $id = $this->postJson(self::API, $data)->assertCreated()->assertJsonPath('data.material_id', $material->id)->json('data.id');
        $this->postJson(self::API, $data)->assertUnprocessable()->assertJsonValidationErrors('material_id');
        $this->postJson(self::API, [...$data, 'material_id' => $foreign->id])->assertNotFound();
        $this->patchJson(self::API.'/'.$id, ['material_id' => $foreign->id])->assertNotFound();
        $this->getJson(self::API.'?material_id='.$material->id)->assertOk()->assertJsonPath('data.0.id', $id);
        $this->getJson(self::API.'?material_id='.$foreign->id)->assertNotFound();
    }

    public function test_permissions_apply_to_every_endpoint(): void
    {
        $this->get(self::API, ['Accept' => 'text/html'])->assertUnauthorized()
            ->assertJsonPath('code', 'UNAUTHENTICATED')->assertHeaderMissing('Location');

        $forbidden = [
            $this->actor('Operator')->givePermissionTo(Permission::findOrCreate(Execution::OPERATE, 'web')),
            $this->actor('Tester')->givePermissionTo(Permission::findOrCreate(Execution::DEVICE, 'web')),
            $this->actor('Supervisor')->givePermissionTo(Permission::findOrCreate(Execution::SUPERVISE, 'web')),
            $this->actor('Admin', ['account_type' => 'workstation']),
            $this->actor('Admin', ['force_password_change' => true]),
            $this->actor('Admin')->assignRole(Role::findOrCreate(ShippedUnitTrace::ROLE, 'web')),
        ];
        $endpoints = [
            ['GET', ''], ['GET', '/options'], ['POST', '/preview'], ['POST', ''],
            ['PUT', '/1'], ['PATCH', '/1'], ['DELETE', '/1'],
        ];
        foreach ($forbidden as $actor) {
            $this->actingAs($actor);
            foreach ($endpoints as [$method, $path]) {
                $this->json($method, self::API.$path)->assertForbidden()->assertHeaderMissing('Location');
            }
        }
        foreach ([$this->actor('Admin'), $this->actor('Engineer'), $this->actor('Production Manager')] as $actor) {
            $permission = match ($actor->getRoleNames()->first()) {
                'Engineer' => Execution::ENGINEER,
                'Production Manager' => TabRegistry::permission('production'),
                default => null,
            };
            if ($permission !== null) {
                $actor->givePermissionTo(Permission::findOrCreate($permission, 'web'));
            }
            $this->actingAs($actor)->getJson(self::API.'/options')->assertOk();
            $this->postJson(self::API, ['name' => '规则', 'prefix' => 'ALL'])->assertCreated();
        }
    }

    public function test_resource_lookups_isolate_tenants_and_standalone(): void
    {
        $tenantIds = [null, Tenant::factory()->create()->id, Tenant::factory()->create()->id];
        $actors = $products = $sequences = [];
        foreach ($tenantIds as $index => $tenantId) {
            $actors[$index] = $this->actor('Admin', ['tenant_id' => $tenantId]);
            $products[$index] = ProductType::factory()->create(['tenant_id' => $tenantId]);
        }
        foreach ($actors as $index => $actor) {
            $this->actingAs($actor);
            $sequences[$index] = $this->postJson(self::API, ['name' => '规则', 'pattern' => 'A-[seq]'])
                ->assertCreated()->json('data.id');
        }

        foreach ($actors as $index => $actor) {
            $this->actingAs($actor)->getJson(self::API)->assertOk()->assertJsonCount(1, 'data')
                ->assertJsonPath('data.0.id', $sequences[$index]);
            $this->getJson(self::API.'/options')->assertOk()->assertJsonCount(1, 'data.products')
                ->assertJsonPath('data.products.0.id', $products[$index]->id);
            foreach (array_diff_key($products, [$index => true]) as $foreign => $product) {
                $other = self::API.'/'.$sequences[$foreign];
                $this->patchJson($other, ['name' => '越权更新'])->assertNotFound();
                $this->deleteJson($other)->assertNotFound();
                $this->getJson(self::API.'?product_type_id='.$product->id)->assertNotFound();
                $input = ['pattern' => '[product]-[seq]', 'product_type_id' => $product->id];
                $this->postJson(self::API.'/preview', $input)->assertNotFound();
                $this->postJson(self::API, ['name' => '越权创建', ...$input])->assertNotFound();
                $this->patchJson(self::API.'/'.$sequences[$index], $input)->assertNotFound();
            }
        }
        $this->assertDatabaseCount('lot_sequences', 3);
    }

    private function actor(string $role, array $attributes = []): User
    {
        $actor = User::factory()->create($attributes + [
            'tenant_id' => Tenant::factory()->create()->id,
            'account_type' => 'user',
        ]);

        return $actor->assignRole(Role::findOrCreate($role, 'web'));
    }
}
