<?php

namespace Tests\Feature\Api;

use App\Models\Line;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Execution\Execution;
use App\Services\Execution\InspectionSampleTemplates;
use App\Services\Execution\StationBadgeAccess;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\ProcessInspectionFixture;
use Tests\Support\SerialExecutionFixture;
use Tests\TestCase;

class MesAdExecutionTest extends TestCase
{
    use RefreshDatabase;

    private const WORKERS = '/api/mes/v1/settings/workers';

    private const QUALITY = '/api/mes/v1/quality';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->admin = User::factory()->admin()->create();
    }

    private function employee(array $attributes = []): User
    {
        return User::factory()->create($attributes + [
            'auth_source' => 'ad', 'employee_no' => 'EX-'.Str::random(12), 'workbench_login_enabled' => false,
            'ad_matched_rule' => '示例规则',
        ])->refresh();
    }

    public function test_roster_distinguishes_login_denial_from_badge_eligibility_and_skips_disabled_signers(): void
    {
        $line = Line::factory()->create(['is_active' => true]);
        $local = User::factory()->create(['workbench_login_enabled' => false]);
        $this->employee();
        $this->employee(['tenant_id' => Tenant::factory()->create()->id])->givePermissionTo(Execution::OPERATE);
        $candidate = $this->employee()->givePermissionTo(Execution::OPERATE);
        $signer = $this->employee();
        $disabled = $this->employee();
        $badged = $this->employee();
        foreach ([$signer, $disabled, $badged] as $person) {
            $person->givePermissionTo(Execution::MATERIAL_SIGN);
            $person->lines()->attach($line);
            app(StationBadgeAccess::class)->assign($this->admin, $person->id, Str::random(24));
        }
        $badged->revokePermissionTo(Execution::MATERIAL_SIGN);
        $disabled->update(['ad_disabled' => true]);
        $response = $this->actingAs($this->admin)->getJson(self::WORKERS)->assertOk()
            ->assertJsonPath('meta.total', 4)->assertJsonPath('data.lines.0.material_signer_count', 1);
        $this->assertEqualsCanonicalizing([$local->id, $candidate->id, $signer->id, $badged->id],
            array_column($response->json('data.items'), 'user_id'));
        $this->getJson(self::WORKERS.'?badge_status=assigned')->assertOk()->assertJsonPath('meta.total', 2);
        $signer->update(['ad_disabled' => true]);
        $this->getJson(self::WORKERS)->assertOk()->assertJsonPath('data.lines.0.material_signer_count', 0)
            ->assertJsonPath('meta.total', 3);
    }

    public function test_single_worker_changes_protect_manual_ad_assignments_but_not_no_ops_or_local_accounts(): void
    {
        $line = Line::factory()->create(['is_active' => true]);
        $foreign = Line::factory()->create(['tenant_id' => Tenant::factory()->create()->id]);
        $ad = $this->employee();
        $grant = $this->employee();
        $local = User::factory()->create();
        $url = self::WORKERS.'/'.$ad->id;
        $this->actingAs($local)->patchJson($url, ['line_ids' => [$line->id]])->assertForbidden();
        $this->actingAs($this->admin)->patchJson($url, ['line_ids' => [$foreign->id]])->assertUnprocessable();
        $this->patchJson($url, ['name' => '示例员工'])->assertOk();
        $this->assertFalse($ad->fresh()->ad_rights_customized);
        $this->patchJson($url, ['line_ids' => [$line->id]])->assertOk()->assertJsonPath('data.line_ids', [$line->id]);
        $this->assertTrue($ad->fresh()->ad_rights_customized);
        $this->assertNull($ad->fresh()->ad_matched_rule);
        $grant->givePermissionTo(Execution::OPERATE);
        $this->patchJson(self::WORKERS.'/'.$grant->id, ['can_operate_station' => true])->assertOk();
        $this->assertFalse($grant->fresh()->ad_rights_customized);
        $this->patchJson(self::WORKERS.'/'.$grant->id, ['can_material_sign' => true])->assertOk();
        $this->assertTrue($grant->fresh()->ad_rights_customized);
        $this->assertTrue($grant->fresh()->hasDirectPermission(Execution::MATERIAL_SIGN));
        $this->patchJson(self::WORKERS.'/'.$local->id, ['line_ids' => [$line->id], 'can_material_sign' => true])->assertOk();
        $this->assertFalse($local->fresh()->ad_rights_customized);

        $this->postJson('/api/mes/v1/settings/ad-directory/apply-role-rules')->assertOk()
            ->assertJsonPath('data.skipped_customized_count', 2);
        $this->assertSame([$line->id], $ad->fresh()->lines->modelKeys());
        $this->assertTrue($grant->fresh()->hasDirectPermission(Execution::MATERIAL_SIGN));
    }

    #[TestWith(['replace'])]
    #[TestWith(['add'])]
    #[TestWith(['remove'])]
    public function test_batch_changes_mark_only_affected_ad_users_and_roll_back_on_invalid_assignments(string $mode): void
    {
        $line = Line::factory()->create(['is_active' => true]);
        $ad = $this->employee();
        $unchanged = $this->employee();
        $local = User::factory()->create();
        ($mode === 'remove' ? $ad : $unchanged)->lines()->attach($line);
        $url = self::WORKERS.'/batch-update';
        $data = ['user_ids' => [$local->id, $ad->id, $unchanged->id], 'line_ids' => [$line->id], 'line_mode' => $mode];
        $this->actingAs($this->admin)->postJson($url, $data + ['craft_mode' => 'add', 'craft_ids' => [123456]])
            ->assertUnprocessable();
        $this->assertFalse($ad->fresh()->ad_rights_customized);
        $this->assertSame($mode === 'remove' ? [$line->id] : [], $ad->fresh()->lines->modelKeys());
        $this->postJson($url, $data)->assertOk()->assertJsonPath('data.updated_count', 3);
        $this->assertTrue($ad->fresh()->ad_rights_customized);
        $this->assertNull($ad->fresh()->ad_matched_rule);
        $this->assertSame($mode === 'remove' ? [] : [$line->id], $ad->fresh()->lines->modelKeys());
        $this->assertFalse($unchanged->fresh()->ad_rights_customized);
        $this->assertFalse($local->fresh()->ad_rights_customized);
    }

    public function test_ipqc_detail_only_offers_ad_pin_and_rework_excludes_disabled_operators(): void
    {
        $fixture = SerialExecutionFixture::install(Str::random(32));
        ProcessInspectionFixture::qualify($fixture);
        ProcessInspectionFixture::publish($fixture, ProcessInspectionFixture::design($fixture, [
            ['station' => 0, 'actions' => [['label', 'unit_label_confirm', []], ['install', 'material_bind', []]]],
            ['station' => 1, 'actions' => [['water', 'inspection_sheet', InspectionSampleTemplates::waterRefillUnit()], ['finish', 'finish_step', []]]],
        ]));
        [$order] = ProcessInspectionFixture::order($fixture, 'AD-IPQC');
        $unit = $this->actingAs($fixture['users']['operator'])->postJson("/api/mes/v1/orders/$order->id/units/launch", [
            'station_id' => $fixture['stations'][0]->id, 'sn' => 'EX-IPQC', 'request_key' => (string) Str::uuid(),
        ])->assertCreated()->json('data.id');
        $this->app['session']->flush();
        $this->app['auth']->forgetGuards();
        $actor = $fixture['users']['quality'];
        $url = self::QUALITY.'/ipqc-units/'.$unit.'?all_steps=1';
        $this->actingAs($actor)->getJson($url)->assertOk()->assertJsonPath('data.mutual_reauth_methods', ['password']);
        $actor->update(['auth_source' => 'ad']);
        $this->getJson($url)->assertOk()->assertJsonPath('data.mutual_reauth_methods', []);
        $actor->update(['pin' => Hash::make((string) random_int(100000, 999999))]);
        $this->getJson(self::QUALITY.'/ipqc-lookup?q=EX-IPQC&all_steps=1')->assertOk()->assertJsonPath('data.mutual_reauth_methods', ['pin']);
        $eligible = $this->employee()->givePermissionTo(Execution::OPERATE);
        $disabled = $this->employee(['ad_disabled' => true])->givePermissionTo(Execution::OPERATE);
        $operators = $this->getJson(self::QUALITY.'/holds')->assertOk()->json('meta.rework_operators');
        $this->assertContains($eligible->id, array_column($operators, 'id'));
        $this->assertNotContains($disabled->id, array_column($operators, 'id'));
    }
}
