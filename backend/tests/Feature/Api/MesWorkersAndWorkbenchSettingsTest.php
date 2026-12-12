<?php

namespace Tests\Feature\Api;

use App\Models\Line;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Workstation;
use App\Services\Execution\StationBadgeAccess;
use App\Services\Execution\UnitQualitySignature;
use App\Services\Traceability\ShippedUnitTrace;
use App\Support\LoginPin;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\TestWith;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class MesWorkersAndWorkbenchSettingsTest extends TestCase
{
    use RefreshDatabase;

    private const SETTINGS = '/api/mes/v1/settings';

    private User $admin;

    private Line $line;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->admin = User::factory()->admin()->for(Tenant::factory())->create();
        $this->line = Line::factory()->create(['tenant_id' => $this->admin->tenant_id, 'is_active' => true]);
    }

    private function createWorker(array $overrides = []): User
    {
        $data = $overrides + ['employee_code' => 'G0108', 'name' => '刘师傅', 'line_ids' => [$this->line->id]];
        $this->actingAs($this->admin)->postJson(self::SETTINGS.'/workers', $data)->assertCreated();

        return User::where('username', $data['employee_code'])->sole();
    }

    public function test_badge_only_worker_can_be_edited_reissued_revoked_and_promoted(): void
    {
        $worker = $this->createWorker();
        $this->assertSame('G0108', $worker->worker->code);
        $this->assertNull($worker->email);
        $this->assertFalse($worker->canLoginWorkbench());
        $this->assertTrue($worker->hasRole('Operator'));
        $this->assertTrue($worker->can('execution.operate'));

        $this->getJson(self::SETTINGS.'/workers?q=G0108&badge_status=assigned&line_id='.$this->line->id)
            ->assertOk()->assertJsonCount(1, 'data.items')->assertJsonPath('data.items.0.user_id', $worker->id)
            ->assertJsonPath('data.items.0.badge_assigned', true)->assertJsonPath('data.can_manage_workers', true);
        $url = self::SETTINGS.'/workers/'.$worker->id;
        $this->patchJson($url, ['name' => '刘工', 'can_operate_station' => false, 'can_material_sign' => true])->assertOk();
        $this->assertSame('刘工', $worker->worker->refresh()->name);
        $this->assertTrue($worker->fresh()->can('execution.material_sign'));
        $this->patchJson($url, ['can_material_sign' => false])->assertUnprocessable();
        $badge = self::SETTINGS.'/badges/'.$worker->id;
        $this->postJson($badge, ['badge_code' => '00001234'])->assertOk();
        $this->deleteJson($badge)->assertOk();
        $this->getJson(self::SETTINGS.'/workers?q=G0108&badge_status=unassigned')->assertOk()->assertJsonPath('data.items.0.badge_assigned', false);

        $password = 'Updated-worker-12345';
        $this->postJson($url.'/enable-workbench', ['password' => $password, 'force_password_change' => false])->assertSuccessful();
        $this->postJson('/api/mes/v1/auth/logout')->assertOk();
        $this->postJson('/api/mes/v1/auth/login', ['username' => 'G0108', 'password' => $password])->assertOk()->assertJsonPath('data.user.id', $worker->id);
    }

    public function test_expiry_boundary_and_disabled_badge_issuance_in_the_roster(): void
    {
        $worker = $this->createWorker(['issue_badge' => false]);
        foreach (['有效' => today(), '过期' => today()->subDay()] as $label => $expiry) {
            DB::table('execution_user_certifications')->insert([
                'tenant_key' => $worker->tenant_id, 'user_id' => $worker->id, 'cert_code' => $label,
                'cert_name' => $label, 'valid_until' => $expiry->toDateString(),
            ]);
        }
        $this->getJson(self::SETTINGS.'/workers?badge_status=unassigned')->assertOk()
            ->assertJsonPath('data.items.0.badge_assigned', false)->assertJsonCount(1, 'data.items.0.certifications')
            ->assertJsonPath('data.items.0.certifications.0.cert_name', '有效');
    }

    public function test_invalid_codes_inactive_lines_and_protected_accounts_cannot_be_provisioned(): void
    {
        $this->actingAs($this->admin);
        $endpoint = self::SETTINGS.'/workers';
        $data = ['employee_code' => 'G0999', 'name' => '王工', 'line_ids' => [$this->line->id]];
        foreach (['   ', "G\n0999", str_repeat('A', 51)] as $code) {
            $this->postJson($endpoint, ['employee_code' => $code] + $data)->assertUnprocessable()->assertJsonValidationErrors('employee_code');
        }
        $this->postJson($endpoint, ['can_operate_station' => false] + $data)->assertUnprocessable();
        $this->line->update(['is_active' => false]);
        $this->postJson($endpoint, $data)->assertUnprocessable()->assertJsonValidationErrors('line_ids');
        $this->patchJson($endpoint.'/'.$this->admin->id, ['name' => '变更'])->assertNotFound();
        $this->patchJson(self::SETTINGS.'/users/'.$this->admin->id, ['workbench_login_enabled' => false])->assertUnprocessable();
        $this->assertTrue($this->admin->fresh()->canLoginWorkbench());
    }

    #[TestWith(['/api/mes/v1/auth/login', false, 401])]
    #[TestWith(['/api/mes/v1/auth/pin', true, 401])]
    #[TestWith(['/login', false, 422])]
    #[TestWith(['/login/pin', true, 422])]
    #[TestWith(['/api/auth/login', false, 422])]
    public function test_disabled_account_rejects_known_credentials(string $endpoint, bool $usePin, int $status): void
    {
        LoginPin::setEnabled(true);
        $worker = $this->createWorker(['badge_code' => 'B00001']);
        $worker->forceFill(['password' => Hash::make('Password-12345'), 'pin' => Hash::make('321765')])->save();
        $this->postJson('/api/mes/v1/auth/logout')->assertOk();
        $credentials = $usePin ? ['pin' => '321765'] : ['password' => 'Password-12345'];
        $this->postJson($endpoint, $credentials + ['username' => $worker->username])->assertStatus($status);
        $this->assertGuest('web');
        $this->assertSame(0, $worker->tokens()->count());
    }

    #[TestWith(['employee_code', 'G0110'])]
    #[TestWith(['badge_code', 'G0110'])]
    #[TestWith(['badge_code', 'assigned-badge'])]
    public function test_batch_conflicts_identify_the_row_and_roll_back_workers(string $field, string $value): void
    {
        $this->createWorker(['badge_code' => 'assigned-badge']);
        $this->postJson(self::SETTINGS.'/workers/batch', [
            'line_ids' => [$this->line->id],
            'workers' => [
                ['employee_code' => 'G0110', 'name' => '甲'],
                [$field => $value] + ['employee_code' => 'G0111', 'name' => '乙'],
            ],
        ])->assertUnprocessable()->assertJsonValidationErrors('workers.1.'.$field);
        $this->assertDatabaseMissing('users', ['username' => 'G0110']);
        $this->assertDatabaseMissing('workers', ['code' => 'G0110']);
    }

    public function test_batch_signing_pins_support_defaults_and_overrides_without_workbench_login(): void
    {
        $this->actingAs($this->admin)->postJson(self::SETTINGS.'/workers/batch', [
            'line_ids' => [$this->line->id], 'default_pin' => '062147',
            'workers' => [
                ['employee_code' => 'G0121', 'name' => '甲'],
                ['employee_code' => 'G0122', 'name' => '乙', 'pin' => '059328'],
            ],
        ])->assertCreated()->assertJsonPath('data.created_count', 2)
            ->assertDontSee('062147')->assertDontSee('059328');

        $signatures = app(UnitQualitySignature::class);
        foreach (['G0121' => '062147', 'G0122' => '059328'] as $code => $pin) {
            $worker = User::where('username', $code)->sole();
            $this->assertFalse($worker->canLoginWorkbench());
            $this->assertTrue(Hash::check($pin, $worker->pin));
            $this->assertTrue($signatures->verifyInspectionCredential($this->admin, $worker->id, 'pin', $pin)->is($worker));
        }
    }

    public function test_batch_inherits_defaults_and_bulk_edits_only_requested_fields(): void
    {
        $this->actingAs($this->admin);
        $craft = $this->postJson(self::SETTINGS.'/crafts', ['name' => '氩弧焊'])->assertCreated()->json('data.id');
        $other = Line::factory()->create(['tenant_id' => $this->line->tenant_id, 'is_active' => true]);
        $this->postJson(self::SETTINGS.'/workers/batch', [
            'line_ids' => [$this->line->id], 'craft_ids' => [$craft],
            'workers' => [
                ['employee_code' => 'G0110', 'name' => '甲'],
                ['employee_code' => 'G0111', 'name' => '乙', 'craft_ids' => [], 'line_ids' => [$other->id]],
            ],
        ])->assertCreated();
        $ids = User::whereIn('username', ['G0110', 'G0111'])->pluck('id');
        $this->getJson(self::SETTINGS.'/workers?craft_id='.$craft)->assertOk()->assertJsonCount(1, 'data.items');
        $this->postJson(self::SETTINGS.'/workers/batch-update', [
            'user_ids' => $ids, 'line_mode' => 'replace', 'line_ids' => [$other->id], 'craft_mode' => 'add', 'craft_ids' => [$craft],
        ])->assertOk();
        $this->getJson(self::SETTINGS.'/workers?craft_id='.$craft.'&line_id='.$other->id)->assertOk()->assertJsonCount(2, 'data.items');
    }

    public function test_supervisor_can_manage_skills_but_cannot_provision_workers(): void
    {
        $worker = $this->createWorker();
        $supervisor = User::factory()->supervisor()->create(['tenant_id' => $this->line->tenant_id, 'account_type' => 'user']);
        $this->actingAs($supervisor)->getJson(self::SETTINGS.'/workers')->assertOk()->assertJsonPath('data.can_manage_workers', false);
        $presets = self::SETTINGS.'/crafts/presets';
        $this->postJson($presets)->assertSuccessful()->assertJsonCount(4, 'data.created');
        $craft = $this->postJson($presets)->assertSuccessful()->assertJsonCount(0, 'data.created')
            ->assertJsonCount(4, 'data.skipped')->json('data.items.0.id');
        $this->putJson(self::SETTINGS.'/user-crafts/'.$worker->id, ['craft_ids' => [$craft]])->assertOk();
        $certificate = $this->postJson(self::SETTINGS.'/certifications', [
            'user_id' => $worker->id, 'cert_code' => 'WELD', 'cert_name' => '焊工证', 'valid_until' => today()->addYear()->toDateString(),
        ])->assertOk()->json('data.id');
        $this->getJson(self::SETTINGS.'/certifications')->assertOk()->assertJsonFragment(['cert_code' => 'WELD']);
        $this->deleteJson(self::SETTINGS.'/certifications/'.$certificate)->assertOk();
        foreach (['/workers', '/workers/batch', '/workers/batch-update', '/workers/'.$worker->id.'/enable-workbench'] as $path) {
            $this->postJson(self::SETTINGS.$path)->assertForbidden();
        }
        $this->patchJson(self::SETTINGS.'/workers/'.$worker->id, ['name' => '变更'])->assertForbidden();
        $this->patchJson(self::SETTINGS.'/users/'.$worker->id, ['name' => '变更'])->assertForbidden();
    }

    public function test_foreign_worker_line_and_skill_are_isolated(): void
    {
        $worker = $this->createWorker();
        $craft = $this->postJson(self::SETTINGS.'/crafts', ['name' => '高压测试'])->assertCreated()->json('data.id');
        $foreign = User::factory()->admin()->for(Tenant::factory())->create();
        $localLine = Line::factory()->create(['tenant_id' => $foreign->tenant_id, 'is_active' => true]);
        $this->actingAs($foreign)->getJson(self::SETTINGS.'/workers?q=G0108')->assertOk()->assertJsonCount(0, 'data.items');
        $this->patchJson(self::SETTINGS.'/workers/'.$worker->id, ['name' => '越界'])->assertNotFound();
        $this->postJson(self::SETTINGS.'/badges/'.$worker->id, ['badge_code' => '123456'])->assertNotFound();
        $data = ['employee_code' => 'G0120', 'name' => '张师傅'];
        $this->postJson(self::SETTINGS.'/workers', $data + ['line_ids' => [$this->line->id]])->assertUnprocessable();
        $this->postJson(self::SETTINGS.'/workers', $data + ['line_ids' => [$localLine->id], 'craft_ids' => [$craft]])->assertUnprocessable();
        $this->assertDatabaseMissing('users', ['username' => 'G0120']);
    }

    #[TestWith([['create work orders', 'edit work orders', 'view work orders']])]
    #[TestWith([['receiving.receive', 'tab:warehouse', 'warehouse.inventory']])]
    #[TestWith([['execution.quality', 'inspections.perform', 'inspections.disposition']])]
    public function test_workbench_permissions_and_account_views(array $permissions): void
    {
        $worker = $this->createWorker();
        $users = self::SETTINGS.'/users';
        $payload = ['role' => 'Operator', 'name' => '计划员', 'username' => 'planner', 'password' => 'Planner-password-123',
            'account_type' => 'user', 'workbench_permissions' => $permissions];
        $id = $this->postJson($users, $payload)->assertCreated()->json('data.id');
        $user = User::findOrFail($id);
        foreach ($permissions as $permission) {
            $this->assertTrue($user->hasDirectPermission($permission));
        }
        $this->getJson($users.'?access_mode=workbench')->assertOk()->assertJsonFragment(['username' => 'planner'])->assertJsonMissing(['username' => $worker->username]);
        $this->getJson($users.'?access_mode=badge_only')->assertOk()->assertJsonFragment(['username' => $worker->username])->assertJsonMissing(['username' => 'planner']);
        $this->getJson($users.'?access_mode=workstation')->assertOk()->assertJsonMissing(['username' => 'planner']);
        $this->patchJson($users.'/'.$id, ['role' => 'After Sales', 'workbench_permissions' => $permissions])->assertUnprocessable();
        $user->createToken('workbench');
        $this->patchJson($users.'/'.$id, ['workbench_login_enabled' => false])->assertOk();
        $this->assertSame(0, $user->tokens()->count());
        $this->assertFalse($user->fresh()->canLoginWorkbench());
    }

    #[TestWith(['me'])]
    #[TestWith(['quality/summary'])]
    #[TestWith(['planning/options'])]
    #[TestWith(['engineering/products'])]
    public function test_disabling_login_invalidates_an_existing_personal_session(string $path): void
    {
        $this->postJson('/api/mes/v1/auth/login', ['username' => $this->admin->username, 'password' => 'password'])
            ->assertOk();
        $this->assertAuthenticatedAs($this->admin, 'web');
        $sessionId = session()->getId();
        $csrf = session()->token();
        $this->admin->update(['workbench_login_enabled' => false]);
        Auth::forgetGuards();

        $response = $this->withCredentials()->withCookie(config('session.cookie'), $sessionId)
            ->getJson('/api/mes/v1/'.$path)->assertUnauthorized();
        if ($path !== 'me') {
            $response->assertJsonPath('code', 'UNAUTHENTICATED');
        }
        $this->assertGuest('web');
        $this->assertNotSame($sessionId, session()->getId());
        $this->assertNotSame($csrf, session()->token());
    }

    public function test_disabled_personal_account_cannot_complete_a_pending_two_factor_challenge(): void
    {
        $codes = Crypt::encryptString(json_encode([Hash::make('unused-recovery')], JSON_THROW_ON_ERROR));
        $this->admin->update([
            'two_factor_enabled' => true, 'two_factor_secret' => Crypt::encryptString('TESTSECRET'),
            'two_factor_recovery_codes' => $codes,
        ]);
        $this->postJson('/api/mes/v1/auth/login', ['username' => $this->admin->username, 'password' => 'password'])
            ->assertOk()->assertJsonPath('data.requires_2fa', true);
        $this->admin->update(['workbench_login_enabled' => false]);
        $this->postJson('/api/mes/v1/auth/2fa', ['recovery_code' => 'unused-recovery'])->assertUnauthorized();
        $this->assertSame($codes, $this->admin->fresh()->two_factor_recovery_codes);
        $this->assertGuest('web');
    }

    public function test_inspection_password_and_badge_respect_their_separate_access_rules(): void
    {
        $signer = $this->createWorker();
        $signer->update(['workbench_login_enabled' => true, 'password' => 'Quality-password-123']);
        $signatures = app(UnitQualitySignature::class);
        $this->assertTrue($signatures->verifyInspectionCredential($this->admin, $signer->id, 'password', 'Quality-password-123')->is($signer));
        $signer->update(['workbench_login_enabled' => false]);
        $this->assertTrue($signatures->verifyBadge($this->admin, $signer->username)->is($signer));
        $this->expectException(ValidationException::class);
        $signatures->verifyInspectionCredential($this->admin, $signer->id, 'password', 'Quality-password-123');
    }

    public function test_unissued_legacy_operator_retains_configured_uses_without_runtime_badge_eligibility(): void
    {
        $user = User::factory()->operator()->create(['tenant_id' => $this->admin->tenant_id, 'account_type' => 'user']);
        $user->givePermissionTo(['execution.operate', 'execution.material_sign']);
        $list = $this->actingAs($this->admin)->getJson(self::SETTINGS.'/workers?q='.$user->username)->assertOk();
        foreach (['badge_eligible', 'can_operate_station', 'can_material_sign', 'can_countersign'] as $field) {
            $list->assertJsonPath('data.items.0.'.$field, true);
        }
        $this->patchJson(self::SETTINGS.'/workers/'.$user->id, ['name' => '更新姓名', 'can_operate_station' => true, 'can_material_sign' => true])->assertOk();
        $badges = app(StationBadgeAccess::class);
        $this->assertNull($user->fresh()->worker_id);
        $this->assertFalse($badges->eligible($user));
        $this->assertFalse($badges->canMaterialSign($user));
        $this->assertFalse($badges->canCountersign($user));
    }

    public function test_promotion_invalidates_existing_persistent_credentials(): void
    {
        $user = $this->createWorker();
        $user->forceFill(['pin' => Hash::make('321765'), 'remember_token' => 'old-remember-token'])->save();
        $user->createToken('legacy');
        $this->postJson(self::SETTINGS.'/workers/'.$user->id.'/enable-workbench', ['password' => 'New-login-password-123'])->assertOk();
        $user->refresh();
        $this->assertTrue($user->canLoginWorkbench());
        $this->assertDatabaseHas('users', ['id' => $user->id, 'remember_token' => null]);
        $this->assertNull($user->pin);
        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_blank_and_implicit_badge_codes_report_only_relevant_row_errors(): void
    {
        $response = $this->actingAs($this->admin)->postJson(self::SETTINGS.'/workers/batch', [
            'line_ids' => [$this->line->id],
            'workers' => [
                ['employee_code' => '  ', 'name' => '甲'], ['employee_code' => '　', 'name' => '乙'],
                ['employee_code' => 'G0090', 'name' => '丙'], ['employee_code' => 'G0090', 'name' => '丁'],
            ],
        ])->assertUnprocessable()->assertJsonValidationErrors(['workers.0.employee_code', 'workers.1.employee_code', 'workers.3.employee_code']);
        foreach ([0, 1] as $i) {
            $this->assertStringNotContainsString('重复', implode('', $response->json('errors')["workers.$i.employee_code"]));
        }
        $response->assertJsonMissingValidationErrors(['workers.0.badge_code', 'workers.1.badge_code', 'workers.3.badge_code']);
    }

    public function test_null_batch_mode_fails_even_when_another_mode_is_valid(): void
    {
        $user = $this->createWorker();
        foreach (['line', 'craft'] as $invalid) {
            $other = $invalid === 'craft' ? 'line' : 'craft';
            $this->postJson(self::SETTINGS.'/workers/batch-update', [
                'user_ids' => [$user->id], $invalid.'_mode' => null, $invalid.'_ids' => [],
                $other.'_mode' => 'replace', $other.'_ids' => [],
            ])->assertUnprocessable()->assertJsonValidationErrors($invalid.'_mode');
        }
        $this->assertSame([$this->line->id], $user->lines()->pluck('lines.id')->all());
    }

    #[TestWith(['line_ids'])]
    #[TestWith(['craft_ids'])]
    public function test_batch_union_validation_preserves_the_row_index_and_rolls_back(string $field): void
    {
        $craft = $this->actingAs($this->admin)->postJson(self::SETTINGS.'/crafts', ['name' => '气密试验'])->assertCreated()->json('data.id');
        $secondLine = Line::factory()->create(['tenant_id' => $this->line->tenant_id]);
        $this->postJson(self::SETTINGS.'/workers/batch', [
            'line_ids' => [$secondLine->id, $this->line->id], 'craft_ids' => [$craft],
            'workers' => [
                ['employee_code' => 'G0800', 'name' => '甲', 'line_ids' => [$this->line->id, $secondLine->id]],
                ['employee_code' => 'G0801', 'name' => '乙', $field => [2147483647]],
            ],
        ])->assertUnprocessable()->assertJsonValidationErrors('workers.1.'.$field);
        $this->assertDatabaseMissing('users', ['username' => 'G0800']);
        $this->assertDatabaseMissing('workers', ['code' => 'G0801']);
    }

    public function test_soft_deleted_worker_and_user_numbers_can_be_reused(): void
    {
        $old = $this->createWorker(['issue_badge' => false]);
        $worker = $old->worker;
        $old->delete();
        $worker->delete();
        $replacement = $this->createWorker();
        $this->assertNotEquals($old->id, $replacement->id);
        $this->assertNotEquals($worker->id, $replacement->worker_id);
        $this->assertSoftDeleted($worker);
    }

    public function test_after_sales_person_is_excluded_even_with_old_badge_grants(): void
    {
        $user = $this->createWorker();
        $user->syncRoles([Role::findOrCreate(ShippedUnitTrace::ROLE, 'web')]);
        $this->getJson(self::SETTINGS.'/workers?q='.$user->username)->assertOk()->assertJsonCount(0, 'data.items');
        $this->patchJson(self::SETTINGS.'/workers/'.$user->id, ['name' => '更新'])->assertNotFound();
        $this->postJson(self::SETTINGS.'/workers/batch-update', [
            'user_ids' => [$user->id], 'line_mode' => 'remove', 'line_ids' => [$this->line->id],
        ])->assertNotFound();
        $this->postJson(self::SETTINGS.'/workers/'.$user->id.'/enable-workbench', ['password' => 'Sales-login-123'])->assertNotFound();
    }

    public function test_worker_endpoints_enforce_actor_type_password_change_and_id_boundaries(): void
    {
        $path = self::SETTINGS.'/workers';
        $this->getJson($path)->assertUnauthorized();
        $this->postJson($path, [])->assertUnauthorized();
        $user = User::factory()->operator()->create(['account_type' => 'user', 'tenant_id' => $this->line->tenant_id]);
        $this->actingAs($user)->getJson($path)->assertForbidden();
        $this->postJson($path, [])->assertForbidden();
        $user->syncRoles([Role::findOrCreate(ShippedUnitTrace::ROLE, 'web')]);
        $user->givePermissionTo('execution.supervise');
        $this->getJson($path)->assertForbidden();
        $user->syncRoles(['Supervisor']);
        $user->update(['account_type' => 'workstation']);
        $this->getJson($path)->assertForbidden();
        $user->update(['account_type' => 'user', 'force_password_change' => true]);
        $this->getJson($path)->assertForbidden();
        $this->actingAs($this->admin)->patchJson($path.'/invalid-id')->assertNotFound();
        $this->postJson($path.'/invalid-id/enable-workbench')->assertNotFound();
    }

    public function test_foreign_selections_and_promotions_are_not_found(): void
    {
        $person = $this->createWorker();
        $craft = $this->postJson(self::SETTINGS.'/crafts', ['name' => '技术'])->assertCreated()->json('data.id');
        $actor = User::factory()->admin()->for(Tenant::factory())->create();
        $this->actingAs($actor);
        $path = self::SETTINGS.'/workers';
        $this->getJson($path.'?line_id='.$this->line->id)->assertNotFound();
        $this->getJson($path.'?craft_id='.$craft)->assertNotFound();
        $this->postJson($path.'/'.$person->id.'/enable-workbench', ['password' => 'Promotion-password-123'])->assertNotFound();
        $this->postJson($path.'/batch-update', ['user_ids' => [$person->id], 'craft_mode' => 'replace', 'craft_ids' => []])->assertNotFound();
    }

    public function test_converting_a_badge_only_person_to_a_workstation_requires_working_login_credentials(): void
    {
        $person = $this->createWorker();
        $station = Workstation::factory()->for($this->line)->create();
        $url = self::SETTINGS.'/users/'.$person->id;
        $change = ['account_type' => 'workstation', 'workstation_id' => $station->id];
        $this->patchJson($url, $change)->assertUnprocessable()->assertJsonValidationErrors('password');
        $this->patchJson($url, $change + ['password' => 'Station-password-123'])->assertOk()
            ->assertJsonPath('data.workbench_login_enabled', true)->assertJsonPath('data.account_type', 'workstation');
        $this->patchJson($url, ['workbench_login_enabled' => false])->assertUnprocessable()->assertJsonValidationErrors('workbench_login_enabled');
        $this->assertTrue(Hash::check('Station-password-123', $person->fresh()->password));
    }

    #[TestWith(['execution_grants'])]
    #[TestWith(['permissions'])]
    public function test_workbench_grants_conflict_with_legacy_grants(string $legacy): void
    {
        $person = $this->createWorker();
        $this->patchJson(self::SETTINGS.'/users/'.$person->id, [
            'workbench_permissions' => ['view work orders'], $legacy => ['execution.operate'],
        ])->assertUnprocessable();
    }

    public function test_admin_can_revoke_but_cannot_overwrite_a_workbench_users_personal_pin(): void
    {
        $worker = $this->createWorker();
        $url = self::SETTINGS.'/workers/'.$worker->id;
        $this->postJson($url.'/enable-workbench', ['password' => 'New-login-password-123'])->assertOk();
        $worker->forceFill(['pin' => Hash::make('072615')])->save();
        $this->assertTrue($worker->refresh()->canLoginWorkbench());

        $this->patchJson($url, ['pin' => '084321'])->assertUnprocessable()->assertJsonValidationErrors('pin')
            ->assertJsonPath('errors.pin.0', '已开通工作台登录的账号请由本人前往「账号安全」设置签名 PIN。');
        $this->assertTrue(Hash::check('072615', $worker->refresh()->pin));
        $this->patchJson($url, ['clear_pin' => true])->assertOk()->assertJsonPath('data.has_pin', false);
        $this->assertNull($worker->refresh()->pin);
    }

    public function test_signature_pin_preserves_leading_zeroes_and_can_be_replaced_and_cleared_without_login(): void
    {
        $worker = $this->createWorker(['pin' => '0123']);
        $this->assertTrue(Hash::check('0123', $worker->pin));
        $url = self::SETTINGS.'/workers/'.$worker->id;
        foreach (['123', '123456789', '12a4'] as $invalid) {
            $this->patchJson($url, ['pin' => $invalid])->assertUnprocessable()->assertJsonValidationErrors('pin');
        }
        $this->assertTrue(Hash::check('0123', $worker->refresh()->pin));
        $this->patchJson($url, ['pin' => '01234567'])->assertOk();
        $this->assertTrue(Hash::check('01234567', $worker->refresh()->pin));
        $this->assertFalse($worker->canLoginWorkbench());
        $this->getJson(self::SETTINGS.'/workers?q=G0108')->assertOk()->assertJsonPath('data.items.0.has_pin', true)
            ->assertJsonMissingPath('data.items.0.pin')->assertDontSee($worker->pin)->assertDontSee('01234567');
        $this->patchJson($url, ['clear_pin' => true])->assertOk();
        $this->assertNull($worker->refresh()->pin);
        $this->getJson(self::SETTINGS.'/workers?q=G0108')->assertOk()->assertJsonPath('data.items.0.has_pin', false);
    }
}
