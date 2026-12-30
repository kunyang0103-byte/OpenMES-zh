<?php

namespace Tests\Feature\Auth;

use App\Models\Line;
use App\Models\Material;
use App\Models\ProductType;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\Workstation;
use App\Services\Execution\Execution;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Tests\TestCase;

class StandalonePgUniquenessAndTrashTest extends TestCase
{
    use RefreshDatabase;

    private const TRASH = '/api/mes/v1/settings/trash';

    private const PRODUCTS = '/api/mes/v1/engineering/products';

    private const CONFLICT = '无法恢复：系统中已存在相同编码或账号的启用记录，请先处理冲突后再恢复。';

    public function test_standalone_keys_reject_duplicates_and_release_only_soft_deleted_rows(): void
    {
        $material = Material::factory()->create();
        $product = ProductType::factory()->create();
        $tenant = Tenant::factory()->create();
        $rows = [
            'materials' => ['code' => 'SKU-A', 'name' => '阀门', 'material_type_id' => $material->material_type_id],
            'material_types' => ['code' => 'TYPE-A', 'name' => '密封件'],
            'material_lots' => [
                'lot_number' => 'LOT-A', 'material_id' => $material->id, 'quantity_received' => 1,
                'quantity_available' => 1, 'unit_of_measure' => 'pcs', 'received_at' => now(),
            ],
            'serial_units' => ['serial_no' => 'SN-A'],
            'unit_cartons' => ['carton_no' => 'CARTON-A'],
            'process_segments' => ['code' => 'SEG-A', 'name' => '装配'],
            'integration_configs' => ['system_type' => 'erp_custom', 'system_name' => '测试系统'],
            'custom_field_definitions' => ['entity_type' => 'material', 'key' => 'grade', 'label' => '等级', 'type' => 'text'],
            'employee_activity_custom_types' => ['code' => 'ACT-A', 'label' => '调整'],
            'lot_sequences' => ['product_type_id' => $product->id, 'purpose' => 'lot', 'name' => '批号', 'prefix' => 'LA'],
        ];

        foreach ($rows as $table => $row) {
            $id = DB::table($table)->insertGetId($row);
            if (DB::getDriverName() === 'pgsql' && in_array($table, ['materials', 'material_types'], true)) {
                $this->assertCompetingInsertWaits($table, $row['code']);
            }
            // Roll back to a savepoint before issuing the next statement on PostgreSQL.
            $this->assertThrows(fn () => DB::transaction(fn () => DB::table($table)->insert($row)), UniqueConstraintViolationException::class);
            $this->assertTrue(DB::table($table)->insert($row + ['tenant_id' => $tenant->id]));
            if (! in_array($table, ['material_types', 'serial_units', 'unit_cartons', 'employee_activity_custom_types'], true)) {
                DB::table($table)->where('id', $id)->update(['deleted_at' => now()]);
                $this->assertTrue(DB::table($table)->insert($row));
            }
        }

        $this->assertTrue(DB::table('serial_units')->insert([['serial_no' => null], ['serial_no' => null]]));
        $this->assertTrue(DB::table('custom_field_definitions')->insert(['entity_type' => 'work_order'] + $rows['custom_field_definitions']));
        $this->assertTrue(DB::table('lot_sequences')->insert(['purpose' => 'unit_serial'] + $rows['lot_sequences']));
        $generic = ['product_type_id' => null] + $rows['lot_sequences'];
        $genericId = DB::table('lot_sequences')->insertGetId($generic);
        $this->assertThrows(fn () => DB::transaction(fn () => DB::table('lot_sequences')->insert($generic)), UniqueConstraintViolationException::class);
        $this->assertTrue(DB::table('lot_sequences')->insert($generic + ['tenant_id' => $tenant->id]));
        DB::table('lot_sequences')->where('id', $genericId)->update(['deleted_at' => now()]);
        $this->assertTrue(DB::table('lot_sequences')->insert($generic));
    }

    private function assertCompetingInsertWaits(string $table, string $code): void
    {
        // RefreshDatabase keeps the winning insert uncommitted. The second connection has no
        // foreign key to that transaction, so only the duplicate code should block it.
        $other = DB::build(['name' => 'standalone_competitor'] + DB::connection()->getConfig());
        $other->beginTransaction();
        try {
            $other->statement("SET LOCAL lock_timeout = '300ms'");
            $this->assertTrue($other->table($table)->insert(['code' => $code.'-OTHER', 'name' => '不同编码']));
            $this->assertThrows(fn () => $other->table($table)->insert(['code' => $code, 'name' => '重复编码']),
                fn (QueryException $error) => $error->getCode() === '55P03');
        } finally {
            $other->rollBack();
            DB::purge('standalone_competitor');
        }
    }

    public function test_migration_preserves_existing_conflicts_and_can_be_retried_after_resolution(): void
    {
        $migration = require database_path('migrations/2026_12_29_210000_enforce_standalone_nullable_tenant_uniques.php');
        $migration->down();
        $type = ['code' => 'PRE-EXISTING', 'name' => '旧类型'];
        $first = DB::table('material_types')->insertGetId($type);
        $second = DB::table('material_types')->insertGetId($type);
        $this->assertThrows(fn () => $migration->up(), fn (RuntimeException $error) => str_contains($error->getMessage(), 'material_types 表存在重复记录'));
        $this->assertSame(2, DB::table('material_types')->whereIn('id', [$first, $second])->where('code', $type['code'])->count());

        DB::table('material_types')->where('id', $second)->update(['code' => 'RESOLVED']);
        $migration->up();
        $migration->up();
        $this->assertThrows(fn () => DB::transaction(fn () => DB::table('material_types')->insert($type)), UniqueConstraintViolationException::class);
    }

    public function test_restore_collision_is_atomic_across_all_three_entry_points_and_can_be_resolved(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $admin = User::factory()->admin()->create();
        $deleted = Material::factory()->create(['code' => 'SAME-SKU']);
        $deleted->delete();
        $live = Material::factory()->create(['code' => $deleted->code]);
        $path = "/materials/$deleted->id/restore";

        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/trash'.$path)->assertUnprocessable()->assertJsonPath('message', self::CONFLICT);
        $this->actingAs($admin, 'web')->post('/admin/trash'.$path)->assertRedirect('/admin/trash')->assertSessionHas('error', self::CONFLICT);
        $this->actingAs($admin, 'web')->postJson(self::TRASH.$path)->assertUnprocessable()->assertJsonPath('ok', false);
        $this->assertSoftDeleted($deleted);
        $this->assertSame($live->id, Material::where('code', $deleted->code)->sole()->id);

        $live->delete();
        $this->actingAs($admin, 'web')->postJson(self::TRASH.$path)->assertOk()->assertJsonPath('data.id', $deleted->id);
        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/trash'.$path)->assertNotFound();
        $this->assertSame($deleted->id, Material::where('code', $deleted->code)->sole()->id);
    }

    public function test_trash_matches_codes_and_account_identifiers_without_changing_labels_or_tenant_scope(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $admin = User::factory()->admin()->create();
        $line = Line::factory()->create(['code' => 'QZ-LINE']);
        $station = Workstation::factory()->create(['line_id' => $line->id, 'code' => 'QZ-STATION']);
        $user = User::factory()->create([
            'name' => '质检员', 'username' => 'QZ-Inspector', 'email' => 'QA-Search@example.test', 'employee_no' => 'EMP-312',
        ]);
        $material = Material::factory()->create(['code' => 'QZ-SKU', 'name' => '进水阀']);
        $foreign = Material::factory()->create(['tenant_id' => Tenant::factory(), 'code' => $material->code]);
        $foreign->delete();
        $this->actingAs($admin);
        foreach ([$station, $line, $material, ProductType::factory()->create(['code' => 'QZ-PRODUCT']),
            Warehouse::factory()->create(['code' => 'QZ-WAREHOUSE']), $user] as $row) {
            $row->delete();
            $type = $row->getTable();
            $terms = $row instanceof User ? ['qz-inspector', 'qa-search@', 'emp-312', '质检'] : [strtolower($row->code)];
            foreach ($terms as $term) {
                $this->getJson(self::TRASH.'?type='.$type.'&q='.rawurlencode($term))->assertOk()
                    ->assertJsonPath("data.counts.$type", 1)->assertJsonCount(1, 'data.items')
                    ->assertJsonPath('data.items.0.id', $row->id)->assertJsonPath('data.items.0.label', $row->name);
            }
        }
        $this->getJson(self::TRASH.'?q='.rawurlencode('进水阀'))->assertOk()->assertJsonPath('data.items.0.id', $material->id);
        $this->postJson(self::TRASH."/materials/$foreign->id/restore")->assertNotFound();
        $this->assertSoftDeleted($foreign);
    }

    public function test_product_create_and_rename_racing_with_validation_return_field_errors_without_logging(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $engineer = User::factory()->create();
        $engineer->givePermissionTo(Execution::ENGINEER);
        $this->actingAs($engineer);
        $product = $this->postJson(self::PRODUCTS, ['code' => 'ORIGINAL', 'name' => '原产品'])->assertCreated()->json('data.id');
        $url = self::PRODUCTS."/$product";

        // The competing writer wins just after the form request's uniqueness check.
        $pending = ['RACE-CREATE', 'RACE-UPDATE'];
        DB::listen(function (QueryExecuted $query) use (&$pending) {
            if ($pending && str_contains($query->sql, 'count(*)') && str_contains($query->sql, 'product_types')
                && in_array($pending[0], $query->bindings, true)) {
                DB::table('product_types')->insert(['code' => array_shift($pending), 'name' => '并发创建']);
            }
        });
        Log::spy();
        $this->postJson(self::PRODUCTS, ['code' => 'RACE-CREATE', 'name' => '新产品'])->assertUnprocessable()
            ->assertJsonPath('errors.code.0', '该产品编码已存在。');
        $this->patchJson($url, ['code' => 'RACE-UPDATE', 'name' => '修改名称'])->assertUnprocessable()
            ->assertJsonPath('errors.code.0', '该产品编码已存在。');
        Log::shouldNotHaveReceived('error');
        $this->assertSame([], $pending);
        $this->assertDatabaseHas('product_types', ['id' => $product, 'code' => 'ORIGINAL', 'name' => '原产品']);
        $this->assertSame(2, ProductType::where('name', '并发创建')->count());
        $this->patchJson($url, ['code' => 'RENAMED'])->assertOk()->assertJsonPath('data.code', 'RENAMED');
    }
}
