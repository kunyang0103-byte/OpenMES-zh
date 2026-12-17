<?php

namespace Tests\Feature\Api;

use App\Models\Issue;
use App\Models\Line;
use App\Models\LinesideStocktake;
use App\Models\LinesideWarehouse;
use App\Models\Material;
use App\Models\MaterialLot;
use App\Models\ScrapReason;
use App\Models\Shift;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\WorkstationType;
use App\Services\Traceability\ShippedUnitTrace;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use PragmaRX\Google2FA\Google2FA;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class MesTrashAndTwoFactorBffTest extends TestCase
{
    use RefreshDatabase;

    private const TRASH = '/api/mes/v1/settings/trash';

    private const TWO_FACTOR = '/api/mes/v1/settings/two-factor';

    private const PASSWORD = ['current_password' => 'password'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    public function test_trash_search_and_cascade_preserve_independently_deleted_children(): void
    {
        $admin = User::factory()->admin()->create(['name' => '回收管理员']);
        $this->actingAs($admin);
        $lot = MaterialLot::factory()->create(['lot_number' => 'LOT-RESTORE']);
        $earlier = $lot->sublots()->create(['sublot_number' => 'SUB-1', 'quantity' => 1, 'unit_of_measure' => 'pcs']);
        $child = $lot->sublots()->create(['sublot_number' => 'SUB-2', 'quantity' => 1, 'unit_of_measure' => 'pcs']);
        $earlier->delete();
        $this->travel(2)->seconds();
        $lot->delete();
        $this->assertSoftDeleted($child);

        $this->getJson(self::TRASH.'?type=material_lots&q=restore')->assertOk()
            ->assertJsonPath('data.selected_type', 'material_lots')->assertJsonMissingPath('data.counts.material_sublots')
            ->assertJsonPath('data.type_labels.material_lots', '物料批次')->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.label', 'LOT-RESTORE')->assertJsonPath('data.items.0.deleted_by', $admin->name);
        $this->getJson(self::TRASH.'?q='.rawurlencode('回收管理员'))->assertOk()->assertJsonCount(3, 'data.items');
        $this->getJson(self::TRASH.'?q=missing')->assertOk()->assertJsonCount(0, 'data.items');
        $path = self::TRASH."/material_lots/$lot->id/restore";
        $this->postJson($path)->assertOk()->assertJsonPath('data.id', $lot->id);
        $this->assertNotSoftDeleted($lot);
        $this->assertNotSoftDeleted($child);
        $this->assertSoftDeleted($earlier);
        $this->postJson($path)->assertNotFound();
    }

    public function test_lineside_trash_filters_counts_by_label_and_scopes_nested_restores(): void
    {
        $owner = User::factory()->admin()->create();
        $foreign = User::factory()->admin()->create(['tenant_id' => Tenant::factory()->create()->id]);
        $this->actingAs($owner);
        $line = Line::factory()->create();
        $warehouse = LinesideWarehouse::create(['code' => 'LS1', 'name' => '装配线边仓', 'scope' => 'workshop']);
        $material = Material::factory()->create();
        $common = ['lineside_warehouse_id' => $warehouse->id, 'line_id' => $line->id];
        $balance = DB::table('lineside_balances')->insertGetId([...$common, 'material_id' => $material->id, 'category' => 'consumable']);
        $stocktake = LinesideStocktake::create([...$common, 'stocktake_no' => 'ST-01', 'scope' => 'full']);
        $detail = $stocktake->lines()->create([
            'balance_id' => $balance, 'material_id' => $material->id, 'material_code' => 'MAT-1', 'material_name' => '耗材',
            'category' => 'consumable', 'book_qty' => 0,
        ]);
        $stocktake->delete();
        $warehouse->delete();
        LinesideWarehouse::create(['code' => 'LS2', 'name' => '测试仓', 'scope' => 'workshop'])->delete();
        $this->getJson(self::TRASH)->assertOk()->assertJsonPath('data.counts.lineside_warehouses', 2)
            ->assertJsonPath('data.counts.lineside_stocktakes', 1)->assertJsonPath('data.counts.lineside_stocktake_lines', 1)
            ->assertJsonFragment(['type_label' => '线边仓盘点明细', 'id' => $detail->id]);
        $this->getJson(self::TRASH.'?q='.rawurlencode('装配'))->assertOk()->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.counts.lineside_warehouses', 1)->assertJsonMissingPath('data.counts.lineside_stocktakes');
        $this->getJson(self::TRASH.'?type=lineside_warehouses&q=ST-01')->assertOk()->assertJsonCount(0, 'data.items')
            ->assertJsonPath('data.counts.lineside_stocktakes', 1)->assertJsonMissingPath('data.counts.lineside_warehouses');
        $path = self::TRASH."/lineside_stocktakes/$stocktake->id/restore";
        $this->actingAs($foreign)->getJson(self::TRASH)->assertOk()->assertJsonCount(0, 'data.items');
        $this->postJson($path)->assertNotFound();
        $this->actingAs($owner)->postJson(self::TRASH."/lineside_warehouses/$warehouse->id/restore")->assertOk();
        $this->postJson($path)->assertOk();
        $this->assertNotSoftDeleted($detail);
        $this->postJson($path)->assertNotFound();
    }

    public function test_unique_collision_rolls_back_and_invalid_filters_are_rejected(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $line = Line::factory()->create();
        $line->delete();
        Line::factory()->create(['code' => $line->code]);
        $this->postJson(self::TRASH."/lines/$line->id/restore")->assertUnprocessable()
            ->assertJsonPath('message', '恢复失败：当前已存在相同编码或名称的有效记录，请先处理冲突后再恢复。');
        $this->assertSoftDeleted($line);
        $this->getJson(self::TRASH.'?type=unlisted')->assertNotFound();
        $this->postJson(self::TRASH.'/unlisted/1/restore')->assertNotFound();
        $this->getJson(self::TRASH.'?q[]=1')->assertUnprocessable()->assertJsonValidationErrors('q');
    }

    public function test_trash_permission_and_account_rights_are_both_required(): void
    {
        $target = User::factory()->admin()->create();
        $target->delete();
        $path = self::TRASH."/users/$target->id/restore";
        $this->getJson(self::TRASH)->assertUnauthorized();
        $this->postJson($path)->assertUnauthorized();

        foreach (['Supervisor', 'Operator', 'workstation', ShippedUnitTrace::ROLE] as $role) {
            $user = User::factory()->create(['account_type' => $role === 'workstation' ? 'workstation' : 'user']);
            if ($role !== 'workstation') {
                $user->assignRole(Role::findOrCreate($role, 'web'));
            }
            $user->givePermissionTo('manage system settings');
            $this->actingAs($user)->getJson(self::TRASH)->assertForbidden();
            $this->postJson($path)->assertForbidden();
        }
        $editor = User::factory()->create();
        $this->actingAs($editor)->getJson(self::TRASH)->assertForbidden();
        $editor->givePermissionTo('manage system settings');
        $this->getJson(self::TRASH)->assertOk();
        $this->postJson($path)->assertForbidden();
        $this->assertSoftDeleted($target);
        $this->actingAs(User::factory()->admin()->create())->postJson($path)->assertOk();
    }

    public function test_deleted_ancestors_tenant_keys_and_unowned_dictionaries_are_isolated(): void
    {
        [$first, $second] = Tenant::factory()->count(2)->create();
        $admin = User::factory()->admin()->create(['tenant_id' => $first->id]);
        $standalone = User::factory()->admin()->create();
        $sets = [];
        foreach ([$first->id, $second->id, null] as $tenantId) {
            $lot = MaterialLot::factory()->create(['tenant_id' => $tenantId]);
            $child = $lot->sublots()->create(['sublot_number' => $lot->lot_number.'-1', 'quantity' => 1, 'unit_of_measure' => 'pcs']);
            $lot->delete();
            $line = Line::factory()->create(['tenant_id' => $tenantId]);
            $shift = Shift::create(['line_id' => $line->id, 'name' => '白班', 'start_time' => '08:00', 'end_time' => '16:00']);
            $shift->delete();
            $line->delete();
            $type = WorkstationType::factory()->create(['tenant_key' => $tenantId ?? 0]);
            $type->delete();
            $order = WorkOrder::factory()->create(['tenant_id' => $tenantId, 'process_snapshot' => []]);
            $issue = Issue::factory()->create(['work_order_id' => $order->id]);
            $action = $issue->actions()->create(['type' => 'corrective', 'title' => '纠正措施']);
            $order->delete();
            $sets[] = [
                'material_lots' => $lot, 'material_sublots' => $child, 'shifts' => $shift,
                'workstation_types' => $type, 'issue_actions' => $action,
            ];
        }
        $global = ScrapReason::factory()->create();
        $global->delete();
        $shared = Shift::create(['name' => '通用班', 'start_time' => '08:00', 'end_time' => '16:00']);
        $shared->delete();
        $this->actingAs($admin);
        $response = $this->getJson(self::TRASH)->assertOk()->assertJsonMissingPath('data.counts.scrap_reasons');
        foreach ($sets[0] as $type => $row) {
            $response->assertJsonPath("data.counts.$type", 1)->assertJsonFragment(['type' => $type, 'id' => $row->id]);
            foreach ([$sets[1][$type], $sets[2][$type]] as $foreign) {
                $this->postJson(self::TRASH."/$type/$foreign->id/restore")->assertNotFound();
                $this->assertSoftDeleted($foreign);
            }
        }
        $this->postJson(self::TRASH.'/material_sublots/'.$sets[0]['material_sublots']->id.'/restore')->assertOk();
        $this->postJson(self::TRASH."/scrap_reasons/$global->id/restore")->assertNotFound();
        $this->postJson(self::TRASH."/shifts/$shared->id/restore")->assertNotFound();
        $this->actingAs($standalone)->getJson(self::TRASH.'?type=material_sublots')->assertOk()
            ->assertJsonCount(1, 'data.items')->assertJsonPath('data.items.0.id', $sets[2]['material_sublots']->id);
        $this->postJson(self::TRASH.'/material_sublots/'.$sets[1]['material_sublots']->id.'/restore')->assertNotFound();
        $this->postJson(self::TRASH."/shifts/$shared->id/restore")->assertOk();
        $this->postJson(self::TRASH."/scrap_reasons/$global->id/restore")->assertOk();
    }

    public function test_shared_shift_cannot_restore_another_tenants_order_entry_by_cascade(): void
    {
        $shift = Shift::create(['name' => '通用班', 'start_time' => '08:00', 'end_time' => '16:00']);
        $order = WorkOrder::factory()->create(['tenant_id' => Tenant::factory(), 'process_snapshot' => []]);
        $entry = $shift->shiftEntries()->create(['work_order_id' => $order->id, 'quantity' => 1]);
        $shift->delete();

        $this->actingAs(User::factory()->admin()->create())->postJson(self::TRASH."/shifts/$shift->id/restore")->assertNotFound();
        $this->assertSoftDeleted($entry);
        $this->assertSoftDeleted($shift);
    }

    public function test_worker_line_changes_can_retain_an_inactive_assignment_but_cannot_add_one(): void
    {
        $admin = User::factory()->admin()->for(Tenant::factory())->create();
        $scope = ['tenant_id' => $admin->tenant_id];
        $existing = Line::factory()->create($scope + ['is_active' => true]);
        $active = Line::factory()->create($scope + ['is_active' => true]);
        $inactive = Line::factory()->inactive()->create($scope);
        $foreign = Line::factory()->create(['tenant_id' => Tenant::factory()->create()->id, 'is_active' => true]);
        $path = '/api/mes/v1/settings/workers';
        $this->actingAs($admin)->postJson($path, [
            'employee_code' => 'G0137', 'name' => '王工', 'line_ids' => [$existing->id],
        ])->assertCreated();
        $worker = User::where('username', 'G0137')->sole();
        $existing->update(['is_active' => false]);
        $path .= '/'.$worker->id;
        $this->patchJson($path, ['line_ids' => [$active->id, $existing->id]])->assertOk();
        foreach ([[], [$active->id, $inactive->id], [$foreign->id]] as $invalid) {
            $this->patchJson($path, ['line_ids' => $invalid])->assertUnprocessable()->assertJsonValidationErrors('line_ids');
        }
        $this->assertEqualsCanonicalizing([$active->id, $existing->id], $worker->lines()->pluck('lines.id')->all());
        $this->patchJson($path, ['line_ids' => [$active->id]])->assertOk();
        $this->patchJson($path, ['line_ids' => [$existing->id]])->assertUnprocessable()->assertJsonValidationErrors('line_ids');
    }

    public function test_personal_two_factor_setup_real_login_rotation_consumption_and_disable(): void
    {
        $user = User::factory()->operator()->create();
        $this->actingAs($user)->getJson(self::TWO_FACTOR)->assertOk()->assertJsonPath('data.enabled', false)
            ->assertJsonPath('data.pending_setup', false)->assertJsonPath('data.recovery_codes_remaining', 0);
        $setup = $this->postJson(self::TWO_FACTOR.'/setup')->assertOk()->json('data');
        $this->assertStringStartsWith('otpauth://totp/', $setup['otpauth_url']);
        $this->assertStringContainsString($setup['secret'], $setup['otpauth_url']);
        $this->postJson(self::TWO_FACTOR.'/setup')->assertOk()->assertJsonPath('data.secret', $setup['secret']);
        $this->getJson(self::TWO_FACTOR)->assertJsonPath('data.pending_setup', true)->assertJsonMissingPath('data.secret');

        $otp = (new Google2FA)->getCurrentOtp($setup['secret']);
        $codes = $this->postJson(self::TWO_FACTOR.'/confirm', ['code' => $otp])->assertOk()
            ->assertSessionMissing('mes_2fa_setup_secret')->assertJsonPath('data.enabled', true)
            ->assertJsonCount(8, 'data.recovery_codes')->json('data.recovery_codes');
        $this->assertCount(8, array_unique($codes));
        $this->assertSame(10, strlen($codes[0]));
        $user->refresh();
        $this->assertSame($setup['secret'], Crypt::decryptString($user->two_factor_secret));
        $hashes = json_decode(Crypt::decryptString($user->two_factor_recovery_codes), true, flags: JSON_THROW_ON_ERROR);
        $this->assertTrue(Hash::check($codes[0], $hashes[0]));
        $this->postJson(self::TWO_FACTOR.'/setup')->assertUnprocessable();
        $this->getJson(self::TWO_FACTOR)->assertJsonPath('data.recovery_codes_remaining', 8)
            ->assertJsonPath('data.pending_setup', false)->assertJsonMissingPath('data.recovery_codes');

        $this->challenge($user);
        $this->postJson('/api/mes/v1/auth/2fa', ['code' => $otp])->assertOk()->assertJsonPath('data.state', 'authenticated');
        $this->assertAuthenticatedAs($user);
        $this->postJson(self::TWO_FACTOR.'/recovery-codes', ['current_password' => 'wrong'])
            ->assertUnprocessable()->assertJsonValidationErrors('current_password');
        $new = $this->postJson(self::TWO_FACTOR.'/recovery-codes', self::PASSWORD)->assertOk()
            ->assertJsonCount(8, 'data.recovery_codes')->assertJsonPath('data.recovery_codes_remaining', 8)->json('data.recovery_codes');
        $this->challenge($user);
        $this->postJson('/api/mes/v1/auth/2fa', ['recovery_code' => $codes[0]])->assertUnauthorized();
        $this->postJson('/api/mes/v1/auth/2fa', ['recovery_code' => $new[0]])->assertOk();
        $this->assertAuthenticatedAs($user);
        $this->getJson(self::TWO_FACTOR)->assertJsonPath('data.recovery_codes_remaining', 7);
        $this->challenge($user);
        $this->postJson('/api/mes/v1/auth/2fa', ['recovery_code' => $new[0]])->assertUnauthorized();
        $this->postJson('/api/mes/v1/auth/2fa', ['recovery_code' => $new[1]])->assertOk();
        $this->deleteJson(self::TWO_FACTOR, ['current_password' => 'wrong'])->assertUnprocessable()
            ->assertJsonValidationErrors('current_password');
        $this->assertTrue($user->fresh()->two_factor_enabled);
        $this->deleteJson(self::TWO_FACTOR, self::PASSWORD)->assertOk()->assertJsonPath('data.enabled', false)
            ->assertJsonPath('data.recovery_codes_remaining', 0);
        $this->assertDatabaseHas('users', [
            'id' => $user->id, 'two_factor_enabled' => false, 'two_factor_confirmed_at' => null,
            'two_factor_secret' => null, 'two_factor_recovery_codes' => null,
        ]);
    }

    public function test_invalid_expired_and_cross_account_setup_does_not_enable_two_factor(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->deleteJson(self::TWO_FACTOR, self::PASSWORD)->assertUnprocessable();
        $this->postJson(self::TWO_FACTOR.'/recovery-codes', self::PASSWORD)->assertUnprocessable();
        $this->postJson(self::TWO_FACTOR.'/confirm', ['code' => '012345'])->assertUnprocessable()
            ->assertJsonPath('message', '配置会话已过期，请重新生成绑定二维码。');
        $this->postJson(self::TWO_FACTOR.'/confirm', ['code' => '12A456'])->assertUnprocessable()->assertJsonValidationErrors('code');
        $secret = $this->postJson(self::TWO_FACTOR.'/setup')->assertOk()->json('data.secret');
        $google = new Google2FA;
        $invalid = '000000';
        while ($google->verifyKey($secret, $invalid, 1)) {
            $invalid = str_pad((string) ((int) $invalid + 1), 6, '0', STR_PAD_LEFT);
        }
        $this->postJson(self::TWO_FACTOR.'/confirm', ['code' => $invalid])->assertUnprocessable()
            ->assertJsonPath('errors.code.0', '动态验证码无效，请核对设备时间后重试。');
        $other = User::factory()->create();
        $this->actingAs($other)->postJson(self::TWO_FACTOR.'/confirm', ['code' => $google->getCurrentOtp($secret)])->assertUnprocessable();
        $this->assertFalse($user->fresh()->two_factor_enabled);
        $this->assertFalse($other->fresh()->two_factor_enabled);
    }

    public function test_guest_and_station_cannot_manage_two_factor(): void
    {
        $station = User::factory()->create(['account_type' => 'workstation']);
        foreach ([401, 403] as $status) {
            if ($status === 403) {
                $this->actingAs($station);
            }
            $this->getJson(self::TWO_FACTOR)->assertStatus($status);
            $this->postJson(self::TWO_FACTOR.'/setup')->assertStatus($status);
            $this->postJson(self::TWO_FACTOR.'/confirm')->assertStatus($status);
            $this->postJson(self::TWO_FACTOR.'/recovery-codes')->assertStatus($status);
            $this->deleteJson(self::TWO_FACTOR)->assertStatus($status);
        }
    }

    private function challenge(User $user): void
    {
        $this->postJson('/api/mes/v1/auth/logout')->assertOk();
        $this->postJson('/api/mes/v1/auth/login', ['username' => $user->username, 'password' => 'password'])
            ->assertOk()->assertJsonPath('data.requires_2fa', true);
        $this->assertGuest();
    }
}
