<?php

namespace Tests\Feature\Api;

use App\Models\Batch;
use App\Models\LotSequence;
use App\Models\Material;
use App\Models\ProductRevision;
use App\Models\ProductType;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\Workstation;
use App\Services\Execution\Execution;
use App\Services\Execution\UnitLabelService;
use App\Services\Execution\UnitProductionService;
use App\Services\Lot\LotService;
use App\Services\Traceability\ShippedUnitTrace;
use App\Support\TabRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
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
            ->assertJsonCount(16, 'data.pattern_tokens')->assertJsonCount(5, 'data.purposes')
            ->assertJsonPath('data.purposes.work_order', '生产工单号（WO）')
            ->assertJsonPath('data.pattern_tokens.12.label', '工单 ERP 项目号')->assertJsonPath('data.pattern_tokens.12.example', 'PRJ-01')
            ->assertJsonCount(5, 'data.reset_periods')->json('data');
        $this->assertEqualsCanonicalizing(['lot', 'unit_serial', 'process_serial', 'material_serial', 'work_order'], array_keys($options['purposes']));
        $this->assertSame(['seq', 'year', 'year2', 'year1', 'month', 'day', 'doy', 'week', 'weekday', 'hour', 'product', 'date', 'project', 'isoyear', 'isoyear2', 'isoyear1'],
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
            ->assertUnprocessable()->assertJsonValidationErrors('reset_period');
        $this->patchJson($path, ['pattern' => null, 'prefix' => 'SIMPLE', 'suffix' => 'END', 'year_prefix' => true, 'reset_period' => 'yearly', 'next_number' => 205])
            ->assertOk()->assertJsonPath('data.mode', 'simple')->assertJsonPath('data.next_preview', 'SIMPLE-2027-0205-END')
            ->assertJsonPath('data.last_reset_key', '2027');
        $this->getJson('/api/mes/v1/settings/audit-logs?entity_id='.$snId.'&action=updated')->assertOk()
            ->assertJsonFragment(['field' => 'next_number', 'before' => 2, 'after' => 205]);
        $this->travelTo(Carbon::create(2028, 2, 11, 12));
        $this->patchJson($path, ['name' => '改名规则'])->assertOk()
            ->assertJsonPath('data.last_reset_key', '2027')->assertJsonPath('data.next_preview', 'SIMPLE-2028-0001-END');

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

    public function test_project_previews_are_examples_only_and_material_rules_reject_the_token_even_on_partial_updates(): void
    {
        $this->actingAs($this->actor('Admin'));
        $rule = ['purpose' => 'unit_serial', 'pattern' => 'SN-[project]-[seq]'];
        $this->postJson(self::API.'/preview', $rule)->assertOk()->assertJsonPath('data.preview', 'SN-PRJ-01-0001');
        $this->postJson(self::API.'/preview', [...$rule, 'project_code' => '  a-b.2_3  '])
            ->assertOk()->assertJsonPath('data.preview', 'SN-A-B.2_3-0001');
        foreach (['A/B', '项目', 'A B', str_repeat('A', 101)] as $invalid) {
            $this->postJson(self::API.'/preview', [...$rule, 'project_code' => $invalid])->assertUnprocessable()->assertJsonValidationErrors('project_code');
        }
        $id = $this->postJson(self::API, [...$rule, 'name' => '项目成品'])->assertCreated()
            ->assertJsonPath('data.next_preview', 'SN-PRJ-01-0001')->json('data.id');
        $this->getJson(self::API)->assertOk()->assertJsonPath('data.0.next_preview', 'SN-PRJ-01-0001');
        $this->patchJson(self::API.'/'.$id, ['purpose' => 'material_serial'])->assertUnprocessable()->assertJsonValidationErrors('pattern');
        $material = [...$rule, 'purpose' => 'material_serial'];
        $this->postJson(self::API.'/preview', $material)->assertUnprocessable()->assertJsonValidationErrors('pattern');
        $this->postJson(self::API, [...$material, 'name' => '原料'])->assertUnprocessable()->assertJsonValidationErrors('pattern');
        $msn = $this->postJson(self::API, [...$material, 'pattern' => 'M-[seq]', 'name' => '原料'])->assertCreated()->json('data.id');
        $this->patchJson(self::API.'/'.$msn, ['pattern' => $rule['pattern']])->assertUnprocessable()->assertJsonValidationErrors('pattern');
        $this->assertDatabaseHas('lot_sequences', ['id' => $id, 'next_number' => 1, 'purpose' => 'unit_serial']);
    }

    public function test_generation_checks_the_locked_template_and_candidate_before_increment_or_period_reset(): void
    {
        $sequence = LotSequence::factory()->create(['pattern' => 'SN-[seq]', 'purpose' => 'unit_serial',
            'next_number' => 42, 'reset_period' => 'daily', 'last_reset_key' => '2020-01-01']);
        $sequence->fresh()->update(['pattern' => 'SN-[project]-[seq]']);
        foreach ([null, ' ', 'x/y', '甲', 'x y'] as $project) {
            try {
                $sequence->generateNext($project);
                $this->fail('缺少合法项目号时不应发号。');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('project', $exception->errors());
            }
            $this->assertDatabaseHas('lot_sequences', ['id' => $sequence->id, 'next_number' => 42, 'last_reset_key' => '2020-01-01']);
        }
        $this->assertSame('SN-PRJ-02-0001', $sequence->generateNext(' prj-02 '));
        $sequence->delete();
        foreach (LotSequence::PURPOSES as $purpose) {
            $limit = match ($purpose) {
                'lot' => 50,
                'work_order' => 100,
                default => 128,
            };
            $rule = LotSequence::factory()->create([
                'purpose' => $purpose, 'pattern' => str_repeat('[date:c]', $limit === 50 ? 2 : 5).'[seq]',
            ]);
            try {
                $rule->generateNext();
                $this->fail('超长编号不应发号。');
            } catch (ValidationException $exception) {
                $this->assertStringContainsString((string) $limit, $exception->errors()['pattern'][0]);
            }
            $this->assertSame(1, $rule->fresh()->next_number);
        }
    }

    public function test_project_numbers_are_limited_to_the_operators_line_and_tenant(): void
    {
        $order = WorkOrder::factory()->create(['erp_project_no' => 'prj7', 'tenant_id' => null]);
        $foreign = WorkOrder::factory()->create(['tenant_id' => Tenant::factory()->create()->id, 'erp_project_no' => 'foreign']);
        $sequence = LotSequence::factory()->create(['purpose' => 'process_serial', 'pattern' => '[project]-[seq]']);
        $actor = $this->actor('Operator', ['tenant_id' => null]);
        $url = route('operator.unit-labels.issue');
        $body = ['work_order_id' => $order->id, 'purpose' => 'process_serial'];
        $this->actingAs($actor)->withSession(['selected_line_id' => $order->line_id + 1])->postJson($url, $body)->assertForbidden();
        $this->postJson($url, [...$body, 'work_order_id' => $foreign->id])->assertNotFound();
        $this->assertSame(1, $sequence->fresh()->next_number);
        $actor->lines()->attach($order->line_id);
        $this->withSession(['selected_line_id' => $order->line_id])->postJson($url, $body)->assertOk()->assertJsonPath('identifier', 'PRJ7-0001');
    }

    public function test_lot_assignment_uses_the_work_order_project_and_accepts_exactly_fifty_characters(): void
    {
        $order = WorkOrder::factory()->create(['erp_project_no' => str_repeat('p', 46)]);
        $batch = Batch::factory()->create(['work_order_id' => $order->id]);
        $sequence = LotSequence::factory()->create(['purpose' => 'lot', 'pattern' => '[project]-[seq]']);
        $lots = app(LotService::class);
        try {
            $lots->generateLot($order->productType, $order->erp_project_no);
            $this->fail('批次号超长时不应递增序号。');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('pattern', $exception->errors());
        }
        $this->assertSame(1, $sequence->fresh()->next_number);
        $order->update(['erp_project_no' => str_repeat('p', 45)]);
        $expected = str_repeat('P', 45).'-0001';
        $this->assertSame($expected, $lots->previewNext($order->productType, 'lot', $order->erp_project_no));
        $this->assertSame($expected, $lots->assignLotOnStart($batch->fresh(), $order->productType)->lot_number);
        $this->assertSame($expected, $lots->assignLotOnRelease($batch->fresh(), $order->productType)->lot_number);
        $this->assertSame(2, $sequence->fresh()->next_number);
    }

    public function test_batch_issues_both_serials_from_the_order_project_and_rolls_back_on_invalid_project(): void
    {
        $order = WorkOrder::factory()->inProgress()->create(['tenant_id' => null, 'erp_project_no' => 'a/b']);
        $this->actingAs($this->actor('Admin', ['tenant_id' => null]));
        foreach (['unit_serial' => 'SN', 'process_serial' => 'PSN'] as $purpose => $prefix) {
            $this->postJson(self::API, ['name' => $prefix, 'purpose' => $purpose, 'product_type_id' => $order->product_type_id,
                'pattern' => $prefix.'-[project]-[seq]'])->assertCreated();
        }
        $url = route('operator.unit-labels.issue-batch');
        $body = ['work_order_id' => $order->id, 'quantity' => 2];
        $this->postJson($url, $body)->assertUnprocessable()->assertJsonValidationErrors('project');
        $this->assertDatabaseCount('serial_units', 0);
        $this->assertSame([1, 1], LotSequence::pluck('next_number')->all());
        $order->update(['erp_project_no' => 'prj-09']);
        $this->postJson($url, $body)->assertCreated()
            ->assertJsonPath('units.0.serial_no', 'SN-PRJ-09-0001')->assertJsonPath('units.1.psn', 'PSN-PRJ-09-0002');
        $this->assertSame([3, 3], LotSequence::pluck('next_number')->all());
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_controlled_batch_launch_replays_the_original_project_serials_without_consuming_numbers(bool $label): void
    {
        $actor = $this->actor('Supervisor', ['tenant_id' => null])->givePermissionTo(Permission::findOrCreate(Execution::SUPERVISE, 'web'));
        $this->actingAs($actor);
        $order = WorkOrder::factory()->create(['planned_qty' => 2, 'erp_project_no' => 'ab-01']);
        $station = Workstation::factory()->create(['line_id' => $order->line_id]);
        $revision = ProductRevision::factory()->released()->create(['product_type_id' => $order->product_type_id]);
        $step = ['number' => 1, 'station' => $station->id, 'actions' => $label ? [['id' => 'label', 'kind' => UnitLabelService::KIND]] : []];
        $release = DB::table('execution_releases')->insertGetId([
            'work_order_id' => $order->id, 'product_revision_id' => $revision->id, 'version' => 1, 'created_at' => now(),
            'plan' => Execution::json(['version' => 1, 'steps' => [$step], 'bom' => [], 'fqc' => []]),
        ]);
        $order->forceFill(['execution_release_id' => $release, 'status' => WorkOrder::STATUS_ACCEPTED])->saveQuietly();
        Batch::factory()->create(['work_order_id' => $order->id, 'snapshot_version' => 1, 'target_qty' => 2]);
        $rule = LotSequence::factory()->create([
            'purpose' => $label ? 'unit_serial' : 'process_serial', 'pattern' => '[project]-[seq]',
        ]);
        $production = app(UnitProductionService::class);
        $key = (string) Str::uuid();
        $issued = $production->batchLaunch($order, 2, $actor, requestKey: $key);
        $this->assertSame(['AB-01-0001', 'AB-01-0002'], $issued->pluck($label ? 'serial_no' : 'psn')->all());
        $order->update(['erp_project_no' => 'next']);
        $replayed = $production->batchLaunch($order, 2, $actor, requestKey: $key);
        $this->assertSame($issued->pluck('id')->all(), $replayed->pluck('id')->all());
        $this->assertSame(3, $rule->fresh()->next_number);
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
