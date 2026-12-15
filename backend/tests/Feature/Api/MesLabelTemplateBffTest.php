<?php

namespace Tests\Feature\Api;

use App\Models\LabelTemplate;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Execution\Execution;
use App\Services\Traceability\ShippedUnitTrace;
use App\Support\TabRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class MesLabelTemplateBffTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/mes/v1/settings/label-templates';

    private const INPUT = [
        'name' => '工单贴纸',
        'type' => 'work_order',
        'size' => '100x50',
        'barcode_format' => 'code128',
    ];

    public static function installations(): array
    {
        return ['tenant' => [true], 'standalone' => [false]];
    }

    #[DataProvider('installations')]
    public function test_manages_and_previews_templates_in_each_scope(bool $multiTenant): void
    {
        $tenantId = $multiTenant ? Tenant::factory()->create()->id : null;
        $admin = $this->actor('Admin', $tenantId);
        $this->actingAs($admin);
        $options = $this->getJson(self::API.'/options')->assertOk()
            ->assertJsonPath('data.types.work_order', '生产工单')
            ->assertJsonPath('data.sizes.100x50', '100 × 50 mm（标准）')
            ->assertJsonPath('data.barcode_formats.code128', 'CODE 128')
            ->assertJsonPath('data.available_fields.wo_number', '工单号')
            ->assertJsonPath('data.can_manage', true)->json('data');
        foreach (array_keys(LabelTemplate::TYPES) as $type) {
            $this->assertSame(LabelTemplate::fieldsForType($type), $options['fields_by_type'][$type]);
            $this->assertSame(LabelTemplate::defaultFieldsFor($type), $options['default_fields_by_type'][$type]);
        }
        if (! $multiTenant) {
            $this->getJson(self::API)->assertOk()->assertJsonCount(count(LabelTemplate::TYPES), 'data');
        }

        $first = $this->postJson(self::API, self::INPUT + ['is_default' => true])
            ->assertCreated()->assertJsonPath('data.is_active', true)->assertJsonPath('data.fields_config.product', true)
            ->json('data.id');
        $second = $this->postJson(self::API, [...self::INPUT, 'name' => '备用工单', 'fields' => ['wo_number' => 1], 'is_active' => false])
            ->assertCreated()->assertJsonPath('data.is_default', false)->assertJsonPath('data.fields_config.product', false)
            ->assertJsonPath('data.fields_config.wo_number', true)->assertJsonMissingPath('data.fields_config.pallet_no')
            ->json('data.id');
        $this->assertDatabaseHas('label_templates', ['id' => $second, 'tenant_id' => $tenantId]);
        $this->getJson(self::API.'?type=work_order&q='.rawurlencode('备用').'&page=1&per_page=1')
            ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $second)
            ->assertJsonPath('data.0.fields_config.wo_number', true);

        $path = self::API.'/'.$second;
        $edit = [...self::INPUT, 'size' => '80x40', 'barcode_format' => 'code39', 'fields_config' => ['barcode' => true]];
        $this->putJson($path, $edit)->assertOk()->assertJsonPath('data.size', '80x40')
            ->assertJsonPath('data.fields_config.barcode', true)->assertJsonPath('data.fields_config.wo_number', false)
            ->assertJsonPath('data.is_active', false);
        $this->patchJson($path, self::INPUT)->assertOk()->assertJsonPath('data.fields_config.wo_number', false);
        $this->postJson($path.'/default')->assertOk()->assertJsonPath('data.is_default', true)->assertJsonPath('data.is_active', true);
        $this->assertDatabaseHas('label_templates', ['id' => $first, 'is_default' => false]);
        $this->assertSame($second, LabelTemplate::defaultFor('work_order', $tenantId)->id);

        $before = LabelTemplate::forScope($tenantId)->count();
        $this->assertPdf($this->getJson($path.'/preview'));
        $this->assertPdf($this->postJson(self::API.'/preview-draft', [...$edit, 'name' => null]));
        $this->assertSame($before, LabelTemplate::forScope($tenantId)->count());
        $this->assertDatabaseHas('label_templates', ['id' => $second, 'size' => '100x50']);

        $this->deleteJson(self::API.'/'.$first)->assertOk()->assertJsonPath('data.deleted', true);
        $this->assertSoftDeleted('label_templates', ['id' => $first, 'deleted_by_id' => $admin->id]);
        $this->getJson(self::API.'/'.$first.'/preview')->assertNotFound();
        $this->deleteJson(self::API.'/'.$first)->assertNotFound();
    }

    public function test_rejects_invalid_configuration_and_unknown_fields_before_rendering_or_saving(): void
    {
        $this->actingAs($this->actor());
        foreach (['', '/preview-draft'] as $suffix) {
            $this->postJson(self::API.$suffix, ['type' => 'unknown', 'size' => '0x0', 'barcode_format' => 'other', 'name' => str_repeat('纸', 101)])
                ->assertUnprocessable()->assertJsonValidationErrors(['type', 'size', 'barcode_format', 'name']);
            foreach (['fields', 'fields_config'] as $key) {
                $this->postJson(self::API.$suffix, self::INPUT + [$key => ['pallet_no' => true]])
                    ->assertUnprocessable()->assertJsonValidationErrors('fields_config');
            }
            $this->postJson(self::API.$suffix, self::INPUT + ['fields_config' => ['barcode' => 'false']])
                ->assertUnprocessable()->assertJsonValidationErrors('fields_config.barcode');
        }
        $this->postJson(self::API, self::INPUT + ['is_default' => true, 'is_active' => false])
            ->assertUnprocessable()->assertJsonPath('errors.is_active.0', '默认模板必须处于启用状态');
        $this->postJson(self::API, [...self::INPUT, 'name' => null, 'tenant_id' => 1, 'is_active' => 'yes'])
            ->assertUnprocessable()->assertJsonValidationErrors(['name', 'tenant_id', 'is_active']);
    }

    #[DataProvider('installations')]
    public function test_repeated_default_changes_and_deletion_guards(bool $multiTenant): void
    {
        $tenantId = $multiTenant ? Tenant::factory()->create()->id : null;
        $this->actingAs($this->actor('Admin', $tenantId));
        $defaults = fn () => LabelTemplate::forScope($tenantId)->forType('work_order')->where('is_default', true)->pluck('id')->all();
        $ids = [];
        foreach (range(1, 3) as $i) {
            $id = $this->postJson(self::API, [...self::INPUT, 'name' => '工单'.$i, 'is_default' => true])->assertCreated()->json('data.id');
            $ids[] = $id;
            $this->assertSame([$id], $defaults());
        }
        foreach ([$ids[1], $ids[0], $ids[0]] as $id) {
            $this->postJson(self::API.'/'.$id.'/default')->assertOk();
            $this->assertSame([$id], $defaults());
        }
        $path = self::API.'/'.$ids[2];
        $this->patchJson($path, self::INPUT + ['is_default' => true])->assertOk();
        $this->patchJson($path, self::INPUT + ['is_default' => false])->assertUnprocessable()->assertJsonValidationErrors('is_default');
        $this->patchJson($path, self::INPUT + ['is_active' => false])->assertUnprocessable()->assertJsonValidationErrors('is_active');
        $this->patchJson($path, [...self::INPUT, 'type' => 'pallet'])->assertUnprocessable()->assertJsonValidationErrors('type');
        $this->deleteJson($path)->assertUnprocessable()->assertJsonPath('errors.is_default.0', '请先将其他模板设为默认后再删除');
        foreach (LabelTemplate::forScope($tenantId)->forType('work_order')->where('is_default', false)->pluck('id') as $id) {
            $this->deleteJson(self::API.'/'.$id)->assertOk();
        }
        $this->deleteJson($path)->assertUnprocessable()->assertJsonPath('errors.type.0', '每种标签类型至少需保留一个模板');
        $this->assertSame([$ids[2]], $defaults());
    }

    public function test_read_and_write_permissions_are_separate(): void
    {
        $admin = $this->actor();
        $read = [['GET', '/options'], ['GET', '/1/preview']];
        $write = [['POST', ''], ['POST', '/preview-draft'], ['PUT', '/1'], ['PATCH', '/1'], ['POST', '/1/default'], ['DELETE', '/1']];
        foreach ([...$read, ...$write] as [$method, $suffix]) {
            $this->json($method, self::API.$suffix)->assertUnauthorized();
        }
        foreach ([
            $this->actor('Operator'),
            $this->actor('Admin', null, 'workstation'),
            $admin->assignRole(Role::findOrCreate(ShippedUnitTrace::ROLE, 'web')),
        ] as $actor) {
            $this->actingAs($actor);
            foreach ([...$read, ...$write] as [$method, $suffix]) {
                $this->json($method, self::API.$suffix)->assertForbidden();
            }
        }
        $manager = $this->actor('Operator')->givePermissionTo(Permission::findOrCreate('manage system settings', 'web'));
        $id = $this->actingAs($manager)->postJson(self::API, self::INPUT)->assertCreated()->json('data.id');
        foreach ([
            $this->actor('Supervisor'),
            $this->actor('Engineer')->givePermissionTo(Permission::findOrCreate(Execution::ENGINEER, 'web')),
            $this->actor('Production Manager')->givePermissionTo(Permission::findOrCreate(TabRegistry::permission('production'), 'web')),
        ] as $reader) {
            $this->actingAs($reader)->getJson(self::API.'/options')->assertOk()->assertJsonPath('data.can_manage', false);
            $this->assertPdf($this->getJson(self::API.'/'.$id.'/preview'));
            foreach ($write as [$method, $suffix]) {
                $this->json($method, self::API.$suffix)->assertForbidden();
            }
        }
    }

    public function test_tenant_and_standalone_templates_are_isolated(): void
    {
        $actors = [$this->actor(), $this->actor('Admin', Tenant::factory()->create()->id), $this->actor('Admin', Tenant::factory()->create()->id)];
        $ids = [];
        foreach ($actors as $actor) {
            $ids[] = $this->actingAs($actor)->postJson(self::API, self::INPUT + ['is_default' => true])->assertCreated()->json('data.id');
        }
        foreach ($actors as $index => $actor) {
            $this->actingAs($actor)->getJson(self::API.'?q='.rawurlencode(self::INPUT['name']))
                ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $ids[$index])->assertJsonPath('data.0.is_default', true);
            foreach (array_diff($ids, [$ids[$index]]) as $id) {
                $path = self::API.'/'.$id;
                $this->getJson($path.'/preview')->assertNotFound();
                $this->patchJson($path, self::INPUT)->assertNotFound();
                $this->postJson($path.'/default')->assertNotFound();
                $this->deleteJson($path)->assertNotFound();
            }
        }
    }

    private function actor(string $role = 'Admin', ?int $tenantId = null, string $accountType = 'user'): User
    {
        $actor = User::factory()->create(['tenant_id' => $tenantId, 'account_type' => $accountType]);

        return $actor->assignRole(Role::findOrCreate($role, 'web'));
    }

    private function assertPdf(TestResponse $response): void
    {
        $response->assertOk()->assertHeader('Content-Type', 'application/pdf')->assertHeader('Cache-Control', 'no-store, private');
        $this->assertStringStartsWith('%PDF-', $response->getContent());
    }
}
