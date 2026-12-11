<?php

namespace Tests\Feature\Api;

use App\Models\Line;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Workstation;
use App\Services\Execution\Execution;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\TestWith;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class MesAccountProvisioningTest extends TestCase
{
    use RefreshDatabase;

    private const USERS = '/api/mes/v1/settings/users';

    private const PASSWORD = 'Provisioned-password-123';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->admin = User::factory()->admin()->for(Tenant::factory())->create();
    }

    public function test_mes_accounts_accept_multiple_missing_emails_and_can_log_in_by_username(): void
    {
        $this->actingAs($this->admin);
        $defaults = ['account_type' => 'user', 'role' => 'Operator', 'password' => self::PASSWORD];
        $first = $this->postJson(self::USERS, $this->account('emailomitted') + $defaults)
            ->assertCreated()->assertJsonPath('data.email', null)->json('data.id');
        $second = $this->postJson(self::USERS, $this->account('emailblank') + $defaults + ['email' => '   '])
            ->assertCreated()->assertJsonPath('data.email', null)->json('data.id');
        $this->putJson(self::USERS.'/'.$second, ['email' => '  legacy@example.test  '])
            ->assertOk()->assertJsonPath('data.email', 'legacy@example.test');
        $this->patchJson(self::USERS.'/'.$second, ['name' => 'Renamed Account'])
            ->assertOk()->assertJsonPath('data.email', 'legacy@example.test');
        $this->patchJson(self::USERS.'/'.$first, ['email' => 'legacy@example.test'])
            ->assertUnprocessable()->assertJsonValidationErrors('email');
        $this->patchJson(self::USERS.'/'.$first, ['email' => 'invalid-email'])
            ->assertUnprocessable()->assertJsonValidationErrors('email');

        $this->postJson('/api/mes/v1/auth/logout')->assertOk();
        $this->postJson('/api/mes/v1/auth/login', ['username' => 'legacy@example.test', 'password' => self::PASSWORD])
            ->assertOk()->assertJsonPath('data.user.id', $second);
        $this->postJson('/api/mes/v1/auth/logout')->assertOk();
        $this->actingAs($this->admin)->patchJson(self::USERS.'/'.$second, ['email' => null])->assertOk()->assertJsonPath('data.email', null);
        $this->postJson('/api/mes/v1/auth/logout')->assertOk();
        $this->postJson('/api/mes/v1/auth/login', ['username' => 'legacy@example.test', 'password' => self::PASSWORD])->assertUnauthorized();
        $this->postJson('/api/mes/v1/auth/login', ['username' => 'emailblank', 'password' => self::PASSWORD])
            ->assertOk()->assertJsonPath('data.user.id', $second);
        $this->assertDatabaseHas('users', ['id' => $first, 'email' => null]);
        $this->assertDatabaseHas('users', ['id' => $second, 'email' => null]);
    }

    public function test_self_registration_without_email_records_the_account_and_registration_log(): void
    {
        DB::table('system_settings')->updateOrInsert(['key' => 'allow_registration'], ['value' => 'true']);

        $this->post('/register', $this->account('registeredwithoutemail') + [
            'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD,
        ])->assertRedirect(route('operator.select-line'));

        $user = User::where('username', 'registeredwithoutemail')->sole();
        $this->assertAuthenticatedAs($user);
        $this->assertNull($user->email);
        $this->assertDatabaseHas('registration_logs', ['username' => $user->username, 'email' => null]);
    }

    public function test_v1_user_api_accepts_missing_email_and_clears_it_on_a_blank_update(): void
    {
        $fields = ['account_type' => 'user', 'role' => 'Operator', 'password' => self::PASSWORD];
        $token = $this->admin->createToken('account-provisioning-test')->plainTextToken;
        $apiAccount = $this->withToken($token)->postJson('/api/v1/users', $this->account('v1emailomitted') + $fields)
            ->assertCreated()->assertJsonPath('data.email', null)->json('data.id');
        $this->patchJson('/api/v1/users/'.$apiAccount, ['email' => 'v1@example.test'])->assertOk();
        $this->patchJson('/api/v1/users/'.$apiAccount, ['email' => '   '])->assertOk()->assertJsonPath('data.email', null);
        $this->assertDatabaseHas('users', ['id' => $apiAccount, 'email' => null]);
    }

    public function test_web_administration_accepts_a_blank_email(): void
    {
        $this->actingAs($this->admin)->post(route('admin.users.store'), $this->account('webemailblank') + [
            'account_type' => 'user', 'role' => 'Operator', 'email' => '   ',
            'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD,
        ])->assertSessionHasNoErrors()->assertRedirect(route('admin.users.index'));
        $this->assertDatabaseHas('users', ['username' => 'webemailblank', 'email' => null]);
    }

    public function test_batch_sets_defaults_and_honors_row_overrides_across_account_types(): void
    {
        $line = Line::factory()->create(['tenant_id' => $this->admin->tenant_id]);
        $otherLine = Line::factory()->create(['tenant_id' => $this->admin->tenant_id]);
        $station = Workstation::factory()->create(['line_id' => $line->id]);
        $operator = Role::findByName('Operator', 'web');
        $overridePassword = 'Individual-password-456';

        $this->actingAs($this->admin)->postJson(self::USERS.'/batch', [
            'account_type' => 'workstation', 'workstation_id' => $station->id, 'role_ids' => [$operator->id],
            'line_ids' => [$line->id], 'default_password' => self::PASSWORD,
            'users' => [
                $this->account('batchterminal') + ['password' => '   '],
                $this->account('batchperson') + [
                    'account_type' => 'user', 'roles' => ['Supervisor'], 'line_ids' => [$otherLine->id],
                    'execution_grants' => [Execution::QUALITY], 'force_password_change' => false,
                    'password' => $overridePassword, 'email' => '   ',
                ],
            ],
        ])->assertCreated()->assertJsonPath('data.created_count', 2)
            ->assertJsonPath('data.users.0.account_type', 'workstation')->assertJsonPath('data.users.0.workstation_id', $station->id)
            ->assertJsonPath('data.users.0.email', null)->assertJsonPath('data.users.0.force_password_change', true)
            ->assertJsonPath('data.users.0.roles.0.name', 'Operator')->assertJsonPath('data.users.0.line_ids', [$line->id])
            ->assertJsonPath('data.users.1.account_type', 'user')->assertJsonPath('data.users.1.workstation_id', null)
            ->assertJsonPath('data.users.1.email', null)->assertJsonPath('data.users.1.force_password_change', false)
            ->assertJsonPath('data.users.1.roles.0.name', 'Supervisor')->assertJsonPath('data.users.1.line_ids', [$otherLine->id])
            ->assertJsonPath('data.users.1.execution_grants', [Execution::QUALITY])
            ->assertJsonMissingPath('data.users.0.password')->assertJsonMissingPath('data.users.1.password');

        $terminal = User::where('username', 'batchterminal')->sole();
        $person = User::where('username', 'batchperson')->sole();
        $this->assertSame($this->admin->tenant_id, $terminal->tenant_id);
        $this->assertSame($this->admin->tenant_id, $person->tenant_id);
        $this->assertTrue(Hash::check(self::PASSWORD, $terminal->password));
        $this->assertTrue(Hash::check($overridePassword, $person->password));
        $this->assertFalse(Hash::check(self::PASSWORD, $person->password));
    }

    public function test_batch_rejects_duplicates_unknown_row_fields_and_missing_passwords(): void
    {
        $existing = User::factory()->create(['tenant_id' => $this->admin->tenant_id]);
        $this->actingAs($this->admin)->postJson(self::USERS.'/batch', [
            'users' => [
                $this->account('batchduplicate') + ['email' => ' duplicate@example.test ', 'password' => self::PASSWORD],
                $this->account('batchduplicate') + ['email' => 'DUPLICATE@example.test', 'tenant_id' => $this->admin->tenant_id, 'password' => '　'],
                $this->account($existing->username) + ['password' => self::PASSWORD],
            ],
        ])->assertUnprocessable()->assertJsonValidationErrors([
            'users.1', 'users.1.username', 'users.1.email', 'users.1.password', 'users.2.username',
        ]);
        $this->assertDatabaseMissing('users', ['username' => 'batchduplicate']);
        $this->assertSame($existing->password, $existing->fresh()->password);
    }

    public function test_non_admin_cannot_create_a_batch(): void
    {
        $operator = User::factory()->operator()->create(['tenant_id' => $this->admin->tenant_id]);
        $this->actingAs($operator)->postJson(self::USERS.'/batch', [
            'default_password' => self::PASSWORD, 'users' => [$this->account('batchdenied')],
        ])->assertForbidden();
        $this->assertDatabaseMissing('users', ['username' => 'batchdenied']);
    }

    public function test_personal_accounts_accept_crafts_and_capability_packs_but_workstation_accounts_reject_them(): void
    {
        $settings = '/api/mes/v1/settings';
        $this->actingAs($this->admin);
        $wiring = $this->postJson("$settings/crafts", ['name' => '接线'])->assertCreated()->json('data.id');
        $testing = $this->postJson("$settings/crafts", ['name' => '检测'])->assertCreated()->json('data.id');
        $pack = $this->postJson("$settings/capability-packs", [
            'name' => '接线岗位', 'role_ids' => [Role::findByName('Operator', 'web')->id],
            'execution_grants' => [Execution::OPERATE], 'craft_ids' => [$wiring],
        ])->assertCreated()->json('data.id');
        $person = $this->postJson(self::USERS, $this->account('singlecraft') + [
            'account_type' => 'user', 'password' => self::PASSWORD, 'capability_pack_ids' => [$pack], 'craft_ids' => [$testing],
        ])->assertCreated()->assertJsonPath('data.roles.0.name', 'Operator')
            ->assertJsonPath('data.execution_grants', [Execution::OPERATE])->json('data');
        $this->assertEqualsCanonicalizing([$wiring, $testing], $person['craft_ids']);
        $this->assertEqualsCanonicalizing([$wiring, $testing], array_column($person['crafts'], 'id'));

        $userUrl = self::USERS.'/'.$person['id'];
        $this->patchJson($userUrl, ['craft_ids' => []])->assertOk()->assertJsonPath('data.craft_ids', []);
        $this->patchJson($userUrl, ['capability_pack_ids' => [$pack]])->assertOk()->assertJsonPath('data.craft_ids', [$wiring]);
        $this->patchJson($userUrl, ['name' => '更名'])->assertOk()->assertJsonPath('data.craft_ids', [$wiring]);

        $line = Line::factory()->create(['tenant_id' => $this->admin->tenant_id]);
        $station = Workstation::factory()->for($line)->create();
        $fields = $this->account('singleworkstation') + [
            'account_type' => 'workstation', 'workstation_id' => $station->id,
            'role' => 'Operator', 'password' => self::PASSWORD,
        ];
        $this->postJson(self::USERS, $fields + ['craft_ids' => [$wiring]])->assertUnprocessable()->assertJsonValidationErrors('craft_ids');
        $this->postJson(self::USERS, $fields + ['capability_pack_ids' => [$pack]])->assertUnprocessable()
            ->assertJsonValidationErrors('capability_pack_ids');
        $workstation = $this->postJson(self::USERS, $fields)->assertCreated()->assertJsonPath('data.craft_ids', [])->json('data.id');
        $this->patchJson(self::USERS.'/'.$workstation, ['craft_ids' => [$testing]])
            ->assertUnprocessable()->assertJsonValidationErrors('craft_ids');
        $this->patchJson(self::USERS.'/'.$workstation, ['capability_pack_ids' => [$pack]])
            ->assertUnprocessable()->assertJsonValidationErrors('capability_pack_ids');
        $this->assertDatabaseMissing('execution_user_crafts', ['user_id' => $workstation]);
    }

    #[TestWith(['line_ids', 404])]
    #[TestWith(['workstation_id', 404])]
    #[TestWith(['execution_grants', 422])]
    public function test_a_later_invalid_row_fails_the_whole_batch(string $field, int $status): void
    {
        $ownLine = Line::factory()->create(['tenant_id' => $this->admin->tenant_id]);
        $foreignLine = Line::factory()->create(['tenant_id' => Tenant::factory()->create()->id]);
        $ownStation = Workstation::factory()->create(['line_id' => $ownLine->id]);
        $foreignStation = Workstation::factory()->create(['line_id' => $foreignLine->id]);
        $invalid = match ($field) {
            'line_ids' => ['line_ids' => [$foreignLine->id]],
            'workstation_id' => ['account_type' => 'workstation', 'workstation_id' => $foreignStation->id],
            'execution_grants' => ['account_type' => 'workstation', 'workstation_id' => $ownStation->id],
        };
        $tables = ['users', 'line_user', 'model_has_roles', 'model_has_permissions'];
        $counts = array_map(fn ($table) => DB::table($table)->count(), $tables);
        $payload = [
            'default_password' => self::PASSWORD, 'role' => 'Operator',
            'line_ids' => [$ownLine->id], 'execution_grants' => [Execution::OPERATE],
            'users' => [$this->account('batchfirst'), $this->account('batchinvalid') + $invalid],
        ];

        $response = $this->actingAs($this->admin)->postJson(self::USERS.'/batch', $payload)->assertStatus($status);
        if ($status === 422) {
            $response->assertJsonValidationErrors('users.1.'.$field);
        }
        foreach (array_combine($tables, $counts) as $table => $count) {
            $this->assertDatabaseCount($table, $count);
        }
        $this->assertDatabaseMissing('users', ['username' => 'batchfirst']);
        $this->assertDatabaseMissing('users', ['username' => 'batchinvalid']);
    }

    private function account(string $username): array
    {
        return ['username' => $username, 'name' => 'Provisioned Account'];
    }
}
