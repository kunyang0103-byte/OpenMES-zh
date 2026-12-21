<?php

namespace Tests\Feature\Api;

use App\Models\AuditLog;
use App\Models\Batch;
use App\Models\Material;
use App\Models\MaterialAllocation;
use App\Models\MaterialLot;
use App\Models\MaterialSublot;
use App\Models\MaterialTrackingChange;
use App\Models\ProductRevision;
use App\Models\ProductType;
use App\Models\SerialUnit;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WorkOrder;
use App\Services\Erp\MaterialImportService;
use App\Services\Execution\Execution;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use LogicException;
use Tests\TestCase;

class MaterialTrackingChangeTest extends TestCase
{
    use RefreshDatabase;

    private const MATERIALS = '/api/mes/v1/engineering/materials';

    private const ACTION = 'material.tracking_type_changed';

    private User $actor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->actor = User::factory()->create(['tenant_id' => Tenant::factory()->create()->id])
            ->givePermissionTo(Execution::ENGINEER);
    }

    public function test_preview_and_confirm_capture_inventory_orders_receipts_and_route_versions(): void
    {
        $this->actingAs($this->actor);
        $material = Material::factory()->create(['tracking_type' => 'serial']);
        $url = self::MATERIALS.'/'.$material->id;
        $lot = MaterialLot::factory()->create(['material_id' => $material->id, 'quantity_received' => '12.3456']);
        MaterialLot::factory()->expired()->create(['material_id' => $material->id]);
        MaterialLot::factory()->rejected()->create(['material_id' => $material->id]);
        MaterialLot::factory()->create(['material_id' => $material->id, 'quantity_available' => 0]);
        MaterialLot::factory()->create(['material_id' => $material->id, 'tenant_id' => Tenant::factory()->create()->id]);
        $deleted = MaterialLot::factory()->create(['material_id' => $material->id]);
        $sublot = ['parent_lot_id' => $lot->id, 'quantity' => 1, 'unit_of_measure' => 'pcs', 'status' => 'available'];
        MaterialSublot::create([...$sublot, 'sublot_number' => 'A']);
        MaterialSublot::create([...$sublot, 'sublot_number' => 'B'])->delete();
        MaterialSublot::create([...$sublot, 'sublot_number' => 'C', 'parent_lot_id' => $deleted->id]);
        $deleted->delete();
        SerialUnit::factory()->count(2)->create(['material_id' => $material->id]);
        SerialUnit::factory()->create(['material_id' => $material->id, 'status' => SerialUnit::STATUS_SHIPPED]);
        $this->addProductionAndReceipts($material);
        $this->addRoutes($material);

        $preview = $this->getJson($url.'/tracking-impact?to=batch')->assertOk()
            ->assertJsonPath('data.material_id', $material->id)->assertJsonPath('data.material_code', $material->code)
            ->assertJsonPath('data.material_name', $material->name)->assertJsonPath('data.from_type', 'serial')
            ->assertJsonPath('data.to_type', 'batch')->assertJsonPath('data.changed', true)
            ->assertJsonPath('data.has_impact', true)->assertJsonCount(8, 'data.items')
            ->assertJsonPath('data.items.0.level', 'warning')->json('data');
        $this->assertEquals([
            'active_lots_count' => 1, 'active_lots_qty' => 12.3456, 'available_sublots_count' => 1,
            'serial_units_count' => 3, 'serial_units_by_status' => ['in_production' => 2, 'shipped' => 1],
            'open_voucher_lines_count' => 1, 'running_batch_allocations_count' => 1, 'pending_receipts_count' => 1,
            'draft_routes_count' => 3, 'published_routes_exceeding_target_count' => 1,
        ], $preview['counts']);
        $this->getJson($url.'/tracking-impact?to=none')->assertOk()
            ->assertJsonPath('data.counts.published_routes_exceeding_target_count', 2);
        $this->getJson($url.'/tracking-impact?to=serial')->assertOk()->assertJsonPath('data.changed', false)
            ->assertJsonPath('data.counts.published_routes_exceeding_target_count', 0);
        $this->assertLedgers(0);

        $payload = ['tracking_type' => 'batch', 'tracking_reason' => '  改用批号  ', 'name' => '新名称'];
        $this->patchJson($url, $payload)->assertUnprocessable()->assertJsonValidationErrors('confirm_impact');
        $this->assertSame('serial', $material->fresh()->tracking_type);
        $this->assertSame($material->name, $material->fresh()->name);
        $this->assertLedgers(0);
        $this->patchJson($url, [...$payload, 'confirm_impact' => true])->assertOk()
            ->assertJsonPath('data.tracking_type', 'batch')->assertJsonPath('data.name', '新名称')
            ->assertJsonMissingPath('data.confirm_impact')->assertJsonMissingPath('data.tracking_reason');

        $change = MaterialTrackingChange::sole();
        $this->assertEquals($preview, $change->impact);
        $this->assertSame('改用批号', $change->reason);
        $this->assertSame('manual', $change->source);
        $this->assertTrue($change->material->is($material));
        $this->assertTrue($change->performer->is($this->actor));
        $audit = AuditLog::where('action', self::ACTION)->sole();
        $this->assertSame($this->actor->tenant_id, $audit->tenant_id);
        $this->assertSame($this->actor->id, $audit->user_id);
        $this->assertSame(Material::class, $audit->entity_type);
        $this->assertSame($material->id, $audit->entity_id);
        $this->assertSame(['tracking_type' => 'serial'], $audit->before_state);
        $this->assertEquals([
            'tracking_type' => 'batch', 'reason' => '改用批号', 'source' => 'manual', 'impact' => $preview['counts'],
        ], $audit->after_state);

        $this->patchJson($url, ['tracking_type' => 'batch'])->assertOk();
        $this->assertLedgers(1);
        $this->putJson($url, ['tracking_type' => 'none', 'tracking_reason' => '调整规则', 'confirm_impact' => true])->assertOk();
        $this->getJson($url.'/tracking-changes?per_page=1')->assertOk()->assertJsonPath('meta.total', 2)
            ->assertJsonPath('data.0.to_type', 'none')->assertJsonPath('data.0.performer_name', $this->actor->name)
            ->assertJsonMissingPath('data.0.tenant_id')->assertJsonMissingPath('data.0.performer.email');
        $this->getJson($url.'/tracking-changes?per_page=1&page=2')->assertOk()
            ->assertJsonPath('data.0.id', $change->id)->assertJsonPath('data.0.from_type', 'serial')
            ->assertJsonPath('data.0.to_type', 'batch')->assertJsonPath('data.0.impact.counts.serial_units_count', 3);
    }

    private function addProductionAndReceipts(Material $material): void
    {
        $order = WorkOrder::factory()->inProgress()->create();
        foreach ([Batch::factory()->inProgress(), Batch::factory()->done()] as $batch) {
            MaterialAllocation::factory()->create([
                'work_order_id' => $order->id, 'material_id' => $material->id,
                'batch_id' => $batch->create(['work_order_id' => $order->id])->id,
            ]);
        }
        $cancelled = WorkOrder::factory()->cancelled()->create();
        foreach (['open', 'closed', 'cancelled', 'deleted', 'line-deleted', 'terminal'] as $case) {
            $voucherId = DB::table('execution_material_vouchers')->insertGetId([
                'tenant_id' => $material->tenant_id, 'voucher_no' => 'TEST-'.$case, 'voucher_type' => 'production_request',
                'work_order_id' => $case === 'terminal' ? $cancelled->id : $order->id, 'requested_at' => now(),
                'status' => in_array($case, ['closed', 'cancelled'], true) ? $case : 'requested',
                'deleted_at' => $case === 'deleted' ? now() : null,
            ]);
            DB::table('execution_material_voucher_lines')->insert([
                'tenant_id' => $material->tenant_id, 'voucher_id' => $voucherId, 'line_no' => 1,
                'material_id' => $material->id, 'material_code' => $material->code, 'material_name' => $material->name,
                'qty_requested' => 1, 'deleted_at' => $case === 'line-deleted' ? now() : null,
            ]);
        }

        $lineId = DB::table('purchase_order_lines')->insertGetId([
            'tenant_id' => $material->tenant_id, 'organization_code' => 'PLANT', 'supplier_code' => 'SUP',
            'order_no' => 'PO-1', 'line_no' => '1', 'material_id' => $material->id, 'ordered_qty' => 2, 'snapshot_at' => now(),
        ]);
        foreach ([1, 2] as $line) {
            DB::table('purchase_receipts')->insert([
                'tenant_id' => $material->tenant_id, 'purchase_order_line_id' => $lineId, 'supplier_code' => 'SUP',
                'delivery_no' => 'DO-1', 'delivery_line_no' => (string) $line, 'received_qty' => 1,
                'received_by_id' => $this->actor->id, 'put_away_at' => $line === 2 ? now() : null,
            ]);
        }
    }

    private function addRoutes(Material $material): void
    {
        $row = ['id' => $material->id];
        $serial = [...$row, 'capture_mode' => 'serial'];
        $batch = [...$row, 'capture_mode' => 'batch'];
        $trial = ProductRevision::factory()->create();
        $this->routeVersion($trial, 0, [$row, $row]);
        $this->routeVersion($trial, 1, [$serial]);
        $this->routeVersion($trial, 2, [$batch, $serial, $serial]);

        $erp = ProductRevision::factory()->create();
        $this->routeVersion($erp, 0, [['key' => 'm'.$material->id.'_s10']], 'erp');
        $this->routeVersion($erp, 1, [$serial], 'erp');
        $this->routeVersion($erp, 2, [$batch], 'erp');

        $snapshot = ProductRevision::factory()->create();
        $this->routeVersion($snapshot, 0, [], 'erp');
        DB::table('execution_boms')->insert([
            'product_revision_id' => $snapshot->id, 'source_ref' => 'BOM-1', 'snapshot_at' => now(),
            'materials' => Execution::json([[...$row, 'step' => 1]]),
        ]);
        $this->routeVersion($snapshot, 1, [$row], 'erp'); // Legacy publications have no explicit capture mode.

        $deleted = ProductRevision::factory()->create();
        $this->routeVersion($deleted, 0, [$row]);
        $this->routeVersion($deleted, 1, [$serial]);
        $deleted->delete();

        $other = ProductType::factory()->create(['tenant_id' => Tenant::factory()->create()->id]);
        $foreign = ProductRevision::factory()->create(['product_type_id' => $other->id]);
        $this->routeVersion($foreign, 0, [$row]);
        $this->routeVersion($foreign, 1, [$serial]);
    }

    private function routeVersion(ProductRevision $revision, int $version, array $bom, string $source = 'trial'): void
    {
        $payload = Execution::json(['source' => $source, 'bom' => $bom]);
        DB::table('execution_route_versions')->insert([
            'product_revision_id' => $revision->id, 'version' => $version, 'source' => $source,
            'definition' => $payload, 'frozen' => $version > 0 ? $payload : null,
            'edit_token' => (string) Str::ulid(), 'edited_by' => $this->actor->id,
            'published_at' => $version > 0 ? now() : null,
        ]);
    }

    public function test_batch_rechecks_under_lock_before_any_write_and_replay_adds_no_history(): void
    {
        $this->actingAs($this->actor);
        $first = Material::factory()->create();
        $second = Material::factory()->create(['tracking_type' => 'serial']);
        $same = Material::factory()->create(['tracking_type' => 'batch']);
        MaterialLot::factory()->create(['material_id' => $same->id]);
        $batch = self::MATERIALS.'/batch-tracking';
        $selection = ['material_ids' => [$second->id, $same->id, $first->id], 'tracking_type' => 'batch'];
        $this->postJson($batch.'-impact', $selection)->assertOk()
            ->assertJsonPath('data.has_impact', false)->assertJsonPath('data.affected_count', 2)
            ->assertJsonPath('data.totals.active_lots_count', 0)->assertJsonCount(2, 'data.items');

        // Stock arrived after preview and before the client submitted its unconfirmed update.
        MaterialLot::factory()->create(['material_id' => $second->id, 'quantity_received' => 2.625]);
        $payload = [...$selection, 'reason' => '按供应批号记录'];
        $this->postJson($batch, $payload)->assertUnprocessable()->assertJsonValidationErrors('confirm_impact');
        $this->assertSame('none', $first->fresh()->tracking_type);
        $this->assertSame('serial', $second->fresh()->tracking_type);
        $this->assertLedgers(0);

        MaterialLot::factory()->create(['material_id' => $first->id, 'quantity_received' => 3.625]);
        $this->postJson($batch.'-impact', $selection)->assertOk()
            ->assertJsonPath('data.has_impact', true)->assertJsonPath('data.affected_count', 2)
            ->assertJsonPath('data.totals.active_lots_count', 2)->assertJsonPath('data.totals.active_lots_qty', 6.25)
            ->assertJsonPath('data.items.0.material_id', $first->id)->assertJsonPath('data.items.1.material_id', $second->id);
        $confirmed = [...$payload, 'confirm_impact' => true];
        $response = $this->postJson($batch, $confirmed)->assertOk()->assertJsonPath('data.updated_count', 3);
        $this->assertLedgers(2);
        $this->assertSame([$first->id, $second->id], MaterialTrackingChange::where('source', 'batch')->orderBy('id')->pluck('material_id')->all());
        $this->postJson($batch, $confirmed)->assertOk()->assertExactJson($response->json());
        $this->postJson($batch.'-impact', $selection)->assertOk()->assertJsonPath('data.has_impact', false)
            ->assertJsonPath('data.affected_count', 0)->assertJsonPath('data.totals.active_lots_count', 0)->assertJsonCount(0, 'data.items');
        $this->assertLedgers(2);
    }

    private function assertLedgers(int $count): void
    {
        $this->assertDatabaseCount('material_tracking_changes', $count);
        $this->assertSame($count, AuditLog::where('action', self::ACTION)->count());
    }

    public function test_omitted_and_blank_tracking_reasons_still_record_each_change_in_both_ledgers(): void
    {
        $this->actingAs($this->actor);
        $material = Material::factory()->create(['tracking_type' => 'none']);
        $url = self::MATERIALS.'/'.$material->id;
        $this->patchJson($url, ['tracking_type' => 'batch'])->assertOk()->assertJsonPath('data.tracking_type', 'batch');
        $this->patchJson($url, ['tracking_type' => 'serial', 'tracking_reason' => '   '])
            ->assertOk()->assertJsonPath('data.tracking_type', 'serial');
        $this->postJson(self::MATERIALS.'/batch-tracking', ['material_ids' => [$material->id], 'tracking_type' => 'none'])
            ->assertOk()->assertJsonPath('data.tracking_type', 'none');

        $this->assertLedgers(3);
        $this->assertSame(['', '', ''], MaterialTrackingChange::forMaterial($material)->pluck('reason')->all());
        $this->assertSame(['', '', ''], AuditLog::where('action', self::ACTION)->get()->pluck('after_state.reason')->all());
    }

    public function test_validation_and_non_tracking_updates_never_create_ledger_entries(): void
    {
        $this->actingAs($this->actor);
        $material = Material::factory()->create();
        $url = self::MATERIALS.'/'.$material->id;
        $batch = self::MATERIALS.'/batch-tracking';
        $selection = ['material_ids' => [$material->id], 'tracking_type' => 'serial'];
        foreach (['', '?to=unknown'] as $query) {
            $this->getJson($url.'/tracking-impact'.$query)->assertUnprocessable()->assertJsonValidationErrors('to');
        }
        $this->getJson($url.'/tracking-changes?page=0&per_page=101')->assertUnprocessable()
            ->assertJsonValidationErrors(['page', 'per_page']);
        $this->patchJson($url, ['tracking_type' => 'invalid'])->assertUnprocessable()
            ->assertJsonPath('errors.tracking_type.0', '追溯方式须为无需追溯、批次或序列号。');
        foreach ([
            [['tracking_type' => 'batch', 'tracking_reason' => ['invalid']], 'tracking_reason'],
            [['tracking_type' => 'serial', 'tracking_reason' => str_repeat('件', 501)], 'tracking_reason'],
            [['tracking_type' => 'batch', 'tracking_reason' => '调整', 'confirm_impact' => 'yes'], 'confirm_impact'],
        ] as [$input, $key]) {
            $this->patchJson($url, $input)->assertUnprocessable()->assertJsonValidationErrors($key);
        }
        $this->postJson($batch, [...$selection, 'reason' => ['调整']])->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->postJson($batch, [...$selection, 'reason' => str_repeat('件', 501)])
            ->assertUnprocessable()->assertJsonValidationErrors('reason');
        foreach ([
            [['material_ids' => []], 'material_ids'],
            [['material_ids' => [$material->id, $material->id]], 'material_ids.1'],
            [['material_ids' => range(1, 201)], 'material_ids'],
            [['material_ids' => ['wrong']], 'material_ids.0'],
            [['tracking_type' => 'invalid'], 'tracking_type'],
            [['reason' => '预览不应接受修改参数'], 'reason'],
        ] as [$input, $key]) {
            $this->postJson($batch.'-impact', [...$selection, ...$input])->assertUnprocessable()->assertJsonValidationErrors($key);
        }
        $this->putJson($url, ['name' => '仅改名称'])->assertOk()->assertJsonPath('data.name', '仅改名称');
        $this->patchJson($url, ['tracking_type' => 'none'])->assertOk()->assertJsonPath('data.tracking_type', 'none');
        $this->assertLedgers(0);
    }

    public function test_missing_or_blank_tracking_reasons_still_preserve_history_and_require_impact_confirmation(): void
    {
        $this->actingAs($this->actor);
        $material = Material::factory()->create(['tracking_type' => 'none']);
        $url = self::MATERIALS.'/'.$material->id;
        $this->patchJson($url, ['tracking_type' => 'batch'])->assertOk()->assertJsonPath('data.tracking_type', 'batch');
        $this->patchJson($url, ['tracking_type' => 'serial', 'tracking_reason' => '   '])
            ->assertOk()->assertJsonPath('data.tracking_type', 'serial');
        $this->assertLedgers(2);
        MaterialLot::factory()->create(['material_id' => $material->id]);
        $batch = self::MATERIALS.'/batch-tracking';
        $selection = ['material_ids' => [$material->id], 'tracking_type' => 'none'];
        $this->postJson($batch, $selection)->assertUnprocessable()->assertJsonValidationErrors('confirm_impact');
        $this->assertLedgers(2);
        $this->postJson($batch, [...$selection, 'confirm_impact' => true])->assertOk();
        $this->assertSame('none', $material->fresh()->tracking_type);
        $this->assertLedgers(3);
        $this->assertSame(['', '', ''], MaterialTrackingChange::orderBy('id')->pluck('reason')->all());
    }

    public function test_all_tracking_routes_require_the_correct_grant_and_hide_foreign_ids(): void
    {
        $own = Material::factory()->create(['tenant_id' => $this->actor->tenant_id]);
        $foreign = Material::factory()->create(['tenant_id' => Tenant::factory()->create()->id]);
        $url = self::MATERIALS.'/'.$foreign->id;
        $batch = self::MATERIALS.'/batch-tracking';
        $selection = ['material_ids' => [$own->id, $foreign->id], 'tracking_type' => 'batch'];
        $requests = [
            ['GET', $url.'/tracking-impact?to=batch', []],
            ['GET', $url.'/tracking-changes', []],
            ['POST', $batch.'-impact', $selection],
            ['PATCH', $url, ['tracking_type' => 'batch', 'tracking_reason' => '改用批次']],
            ['POST', $batch, [...$selection, 'reason' => '改用批次']],
        ];
        $operator = User::factory()->operator()->create(['tenant_id' => $this->actor->tenant_id]);
        foreach ([401 => null, 403 => $operator, 404 => $this->actor] as $status => $actor) {
            if ($actor) {
                $this->actingAs($actor);
            }
            foreach ($requests as [$method, $path, $data]) {
                $this->json($method, $path, $data)->assertStatus($status);
            }
        }
        $quality = User::factory()->create(['tenant_id' => $this->actor->tenant_id])->givePermissionTo(Execution::QUALITY);
        $this->actingAs($quality)->getJson(self::MATERIALS.'/'.$own->id.'/tracking-impact?to=batch')->assertOk();
        $this->getJson(self::MATERIALS.'/'.$own->id.'/tracking-changes')->assertOk()->assertJsonCount(0, 'data');
        $this->postJson($batch.'-impact', ['material_ids' => [$own->id], 'tracking_type' => 'batch'])->assertForbidden();
        $this->patchJson(self::MATERIALS.'/'.$own->id, ['tracking_type' => 'batch', 'tracking_reason' => '按批管理'])->assertForbidden();
        $this->postJson($batch, ['material_ids' => [$own->id], 'tracking_type' => 'batch', 'reason' => '按批管理'])->assertForbidden();
        $admin = User::factory()->admin()->create(['tenant_id' => $this->actor->tenant_id]);
        $this->actingAs($admin)->get('/admin/materials/'.$foreign->id)->assertNotFound();
        $this->put('/admin/materials/'.$foreign->id, [...$foreign->only('code', 'name', 'unit_of_measure', 'is_active'),
            'tracking_type' => 'serial', 'tracking_reason' => '逐件管理'])->assertNotFound();
        $this->actingAs($admin, 'sanctum')->patchJson('/api/v1/materials/'.$foreign->id, [
            'tracking_type' => 'serial', 'tracking_reason' => '逐件管理',
        ])->assertNotFound();
        $this->assertLedgers(0);
    }

    public function test_admin_v1_and_erp_changes_share_the_ledger_and_admin_history(): void
    {
        $this->withoutVite();
        $admin = User::factory()->admin()->create(['tenant_id' => $this->actor->tenant_id]);
        $this->actingAs($admin);
        $material = Material::factory()->create();
        MaterialLot::factory()->create(['material_id' => $material->id]);
        $url = '/admin/materials/'.$material->id;
        $fields = [...$material->only('code', 'name', 'unit_of_measure', 'is_active'), 'tracking_type' => 'batch'];
        $this->put($url, [...$fields, 'tracking_type' => ['batch']])->assertSessionHasErrors('tracking_type');
        $this->put($url, [...$fields, 'tracking_reason' => str_repeat('件', 501)])->assertSessionHasErrors('tracking_reason');
        $this->put($url, $fields)->assertSessionHasErrors('confirm_impact')->assertSessionDoesntHaveErrors('tracking_reason');
        $this->put($url, [...$fields, 'tracking_reason' => '按批次管理'])->assertSessionHasErrors('confirm_impact');
        $this->put($url, [...$fields, 'confirm_impact' => true])
            ->assertSessionHasNoErrors()->assertRedirect(route('admin.materials.index'));
        $this->get($url)->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->has('trackingChanges', 1)->where('trackingChanges.0.source', 'admin')->where('trackingChanges.0.reason', '')
            ->where('trackingChanges.0.performer_name', $admin->name)
            ->where('trackingChanges.0.impact.counts.active_lots_count', 1));

        $result = app(MaterialImportService::class)->import([['code' => $material->code, 'tracking_type' => 'serial']]);
        $this->assertSame(1, $result['updated']);
        $this->assertSame('serial', $material->fresh()->tracking_type);
        $this->actingAs($admin, 'sanctum')->patchJson('/api/v1/materials/'.$material->id, [
            'tracking_type' => 'none', 'tracking_reason' => '取消追溯', 'confirm_impact' => true,
        ])->assertOk()->assertJsonPath('data.tracking_type', 'none');
        $this->assertLedgers(3);
        $changes = MaterialTrackingChange::forMaterial($material)->get();
        $this->assertSame(['api_v1', 'erp_import', 'admin'], $changes->pluck('source')->all());
        $this->assertSame(['serial', 'batch', 'none'], $changes->pluck('from_type')->all());
        $this->assertSame('ERP 主数据导入', $changes[1]->reason);
        $this->assertTrue($changes->every(fn ($change) => $change->performed_by === $admin->id && $change->impact['has_impact']));
    }

    public function test_history_preserves_a_deleted_performer_but_never_resolves_another_tenants_user(): void
    {
        $this->actingAs($this->actor);
        $material = Material::factory()->create(['tracking_type' => 'batch']);
        $url = self::MATERIALS.'/'.$material->id;
        $this->patchJson($url, ['tracking_type' => 'serial', 'tracking_reason' => '逐件追溯'])->assertOk();
        $viewer = User::factory()->create(['tenant_id' => $this->actor->tenant_id])->givePermissionTo(Execution::QUALITY);
        $this->actingAs($viewer);
        $this->actor->delete();
        $this->assertSoftDeleted($this->actor);
        $this->getJson($url.'/tracking-changes')->assertOk()->assertJsonPath('data.0.performer_name', $this->actor->name);
        $foreign = User::factory()->create(['tenant_id' => Tenant::factory()->create()->id]);
        DB::table('users')->where('id', $this->actor->id)->update(['tenant_id' => $foreign->tenant_id]);
        $this->getJson($url.'/tracking-changes')->assertOk()->assertJsonPath('data.0.performer_name', null);
    }

    public function test_ledger_survives_physical_deletion_attempts_on_both_parents(): void
    {
        $this->actingAs($this->actor);
        $material = Material::factory()->create(['tracking_type' => 'batch']);
        $this->patchJson(self::MATERIALS.'/'.$material->id, ['tracking_type' => 'serial', 'tracking_reason' => '逐件追溯'])->assertOk();
        foreach (['materials' => $material->id, 'tenants' => $material->tenant_id] as $table => $id) {
            $this->assertThrows(fn () => DB::transaction(fn () => DB::table($table)->where('id', $id)->delete()), QueryException::class);
            $this->assertDatabaseHas('material_tracking_changes', ['tenant_id' => $material->tenant_id, 'material_id' => $material->id]);
        }
    }

    public function test_ledger_cannot_be_updated_or_deleted(): void
    {
        $this->actingAs($this->actor);
        $material = Material::factory()->create(['tracking_type' => 'lot']);
        $this->patchJson(self::MATERIALS.'/'.$material->id, ['tracking_type' => 'serial', 'tracking_reason' => '逐件追溯'])->assertOk();
        $this->getJson(self::MATERIALS.'/'.$material->id.'/tracking-changes')->assertOk()
            ->assertJsonPath('data.0.from_type', 'lot')->assertJsonPath('data.0.from_label', '批次');
        $change = MaterialTrackingChange::sole();
        try {
            $change->update(['reason' => '覆盖历史']);
            $this->fail('修改变更记录应失败。');
        } catch (LogicException) {
            $this->assertSame('逐件追溯', $change->fresh()->reason);
        }
        $this->expectException(LogicException::class);
        $change->delete();
    }
}
