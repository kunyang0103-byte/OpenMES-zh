<?php

namespace Tests\Feature\Api;

use App\Models\Batch;
use App\Models\BatchStep;
use App\Models\Line;
use App\Models\ProcessSegment;
use App\Models\ProductRevision;
use App\Models\ProductType;
use App\Models\SerialUnit;
use App\Models\Shift;
use App\Models\StationTerminal;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Worker;
use App\Models\WorkOrder;
use App\Models\Workstation;
use App\Services\Execution\Execution;
use App\Services\Execution\ShiftSupport;
use App\Services\Execution\StationBadgeAccess;
use App\Services\Execution\StationTerminalWork;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\TestWith;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class MesPersonnelCapabilitiesTest extends TestCase
{
    use RefreshDatabase;

    private const SETTINGS = '/api/mes/v1/settings';

    private const API = '/api/mes/v1';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->travelTo(now()->setDate(2026, 12, 3)->setTime(10, 0));
        $this->admin = User::factory()->admin()->for(Tenant::factory())->create(['account_type' => 'user']);
    }

    public function test_permanent_line_access_allows_ordinary_and_critical_terminal_work_without_direct_qualifications(): void
    {
        $line = Line::factory()->create(['tenant_id' => $this->admin->tenant_id]);
        $this->actingAs($this->admin)->postJson(self::SETTINGS.'/workers', [
            'employee_code' => '70000601', 'name' => '装配工', 'line_ids' => [$line->id],
        ])->assertCreated();
        $worker = User::where('username', '70000601')->sole();
        $this->assertFalse($worker->canLoginWorkbench());
        $this->postJson(self::API.'/auth/logout')->assertOk();

        $stations = Workstation::factory()->count(2)->for($line)->create();
        foreach ($stations as $index => $station) {
            $critical = $index === 1;
            $unit = $this->unit($station, $critical);
            $headers = $this->terminalHeaders($station, '70000601');
            $this->getJson('/station-terminal/work?unit='.$unit->id, $headers)->assertOk()->assertJsonPath('job.unit', $unit->id);
            $this->scan($unit, $headers)->assertOk()->assertJsonPath('status', 'started');
            $this->travel(2)->seconds();
            $this->scan($unit, $headers)->assertOk()->assertJsonPath('status', 'completed');
            $this->assertNotNull(DB::table('execution_passes')->where('card_id', Execution::card($unit)->id)->value('finished_at'));
        }
        $this->assertDatabaseCount('execution_qualifications', 0);

        $station->update(['is_active' => false]);
        $this->assertSame('当前人员未分配至本工位所属产线，或本工位未启用。',
            app(StationTerminalWork::class)->desk($station, $worker, $unit->id)['waiting']);
        $station->update(['is_active' => true]);
        $worker->lines()->detach($line);
        $this->assertSame([
            'job' => null, 'waiting' => '当前人员未分配至本工位所属产线，或本工位未启用。', 'queue' => [],
            'station_exceptions' => [],
        ], app(StationTerminalWork::class)->desk($station, $worker, $unit->id));
        $this->scan($unit, $headers)->assertUnauthorized();
    }

    public function test_badge_only_operator_needs_the_special_skill_for_the_requested_operation(): void
    {
        $line = Line::factory()->create(['tenant_id' => $this->admin->tenant_id]);
        $station = Workstation::factory()->for($line)->create();
        $this->actingAs($this->admin);
        $craft = $this->createCraft('高压接线');
        $userId = $this->postJson(self::SETTINGS.'/workers', [
            'employee_code' => 'G0199', 'badge_code' => '00009001', 'name' => '接线工', 'line_ids' => [$line->id],
        ])->assertCreated()->json('data.user_id');
        $this->postJson(self::API.'/auth/logout')->assertOk();
        $unit = $this->unit($station, true, $craft);
        $headers = $this->terminalHeaders($station, '00009001');
        $this->scan($unit, $headers)->assertUnprocessable();
        $this->assertDatabaseCount('execution_passes', 0);
        $this->actingAs($this->admin)->putJson(self::SETTINGS.'/user-crafts/'.$userId, ['craft_ids' => [$craft]])->assertOk();
        $this->app['auth']->guard('web')->logout();
        $this->travel(2)->seconds();
        $this->scan($unit, $headers)->assertOk()->assertJsonPath('status', 'started');
    }

    public function test_shift_support_allows_terminal_work_and_invalidates_replay_when_the_supported_lines_change(): void
    {
        $home = Line::factory()->create(['tenant_id' => $this->admin->tenant_id]);
        $borrowed = Line::factory()->create(['tenant_id' => $this->admin->tenant_id]);
        $bench = Workstation::factory()->for($home)->create();
        $borrowedBench = Workstation::factory()->for($borrowed)->create();
        $worker = $this->operator($this->admin->tenant_id, ['worker_id' => Worker::factory()->create(['tenant_id' => $this->admin->tenant_id])->id]);
        $worker->givePermissionTo([Execution::OPERATE, Execution::FINAL]);
        $worker->lines()->attach($home);
        app(StationBadgeAccess::class)->assign($this->admin, $worker->id, '70000602');
        Shift::create(['line_id' => $borrowed->id, 'name' => '支援班次', 'start_time' => '06:00', 'end_time' => '18:00', 'is_active' => true]);
        $unit = $this->unit($bench, true);
        $headers = $this->terminalHeaders($bench, '70000602');
        $operation = (string) Str::uuid();
        $this->scan($unit, $headers, $operation)->assertOk()->assertJsonPath('status', 'started');
        $this->scan($unit, $headers, $operation)->assertOk()->assertJsonPath('replayed', true);

        $support = app(ShiftSupport::class);
        $support->grant($this->admin, $borrowed->id, $worker->id, '支援邻线');
        $this->scan($unit, $headers, $operation)->assertForbidden();
        $grant = $support->active($worker)->where('line_id', $borrowed->id)->sole();
        $support->revoke($this->admin, (int) $grant->id);
        $this->scan($unit, $headers, $operation)->assertOk()->assertJsonPath('replayed', true);
        $support->grant($this->admin, $borrowed->id, $worker->id, '恢复邻线支援');
        $this->assertFalse($support->permanent($worker, $borrowed->id));
        $borrowedUnit = $this->unit($borrowedBench, true);
        $borrowedHeaders = $this->terminalHeaders($borrowedBench, '70000602');
        $this->getJson('/station-terminal/work?unit='.$borrowedUnit->id, $borrowedHeaders)
            ->assertOk()->assertJsonPath('job.unit', $borrowedUnit->id);
        $this->scan($borrowedUnit, $borrowedHeaders)->assertOk()->assertJsonPath('status', 'started');
        $this->travel(2)->seconds();
        $this->scan($borrowedUnit, $borrowedHeaders)->assertOk()->assertJsonPath('status', 'completed');

        $this->actingAs($worker)->postJson(self::API.'/quality/fqc/signature', [
            'unit_id' => $borrowedUnit->id, 'checks' => [],
        ])->assertNotFound();
        $this->postJson(self::API.'/quality/rework/repair', [
            'unit_id' => $borrowedUnit->id, 'reason' => '登记返工',
        ])->assertNotFound();
        $this->assertDatabaseCount('execution_signatures', 0);
    }

    public function test_personal_craft_grant_travels_between_stations_and_revocation_blocks_command_replay(): void
    {
        $line = Line::factory()->create(['tenant_id' => $this->admin->tenant_id]);
        $operator = $this->operator($this->admin->tenant_id);
        $operator->lines()->attach($line);
        $operator->givePermissionTo(Execution::OPERATE);
        $this->actingAs($this->admin);
        $craft = $this->createCraft('电气接线');
        $first = Workstation::factory()->for($line)->create();
        $second = Workstation::factory()->for($line)->create();
        $firstUnit = $this->unit($first, false, $craft);
        $secondUnit = $this->unit($second, true, $craft);
        $key = ['Idempotency-Key' => (string) Str::uuid()];
        $grant = self::SETTINGS.'/user-crafts/'.$operator->id;

        $this->actingAs($operator)->command('start', $firstUnit, $first, $key)->assertUnprocessable()
            ->assertJsonPath('errors.execution.0', fn (string $error) => str_contains($error, '操作人缺少当前工序所需的小能力'));
        $this->assertDatabaseCount('execution_passes', 0);
        $this->actingAs($this->admin)->putJson($grant, ['craft_ids' => [$craft]])->assertOk();
        $firstResult = $this->actingAs($operator)->command('start', $firstUnit, $first, $key)->assertOk();
        $this->command('start', $firstUnit, $first, $key)->assertOk()->assertExactJson($firstResult->json());
        $this->command('finish', $firstUnit, $first)->assertOk();
        $this->command('start', $secondUnit, $second)->assertOk();
        $this->command('finish', $secondUnit, $second)->assertOk();
        $this->assertDatabaseCount('execution_qualifications', 0);

        $this->actingAs($this->admin)->putJson($grant, ['craft_ids' => []])->assertOk();
        $this->actingAs($operator)->command('start', $firstUnit, $first, $key)->assertForbidden();
        $this->actingAs($this->admin)->putJson($grant, ['craft_ids' => [$craft]])->assertOk();
        $this->actingAs($operator)->command('start', $firstUnit, $first, $key)->assertOk()->assertExactJson($firstResult->json());
        $this->assertDatabaseCount('execution_passes', 2);
        $this->assertSame(2, DB::table('execution_passes')->whereNotNull('finished_at')->count());
    }

    #[TestWith(['legacy'])]
    #[TestWith(['draft'])]
    #[TestWith(['published'])]
    #[TestWith(['standard_action'])]
    public function test_craft_dictionary_prevents_deletion_while_grants_or_engineering_versions_reference_it(string $reference): void
    {
        $this->actingAs($this->admin);
        $craft = $this->createCraft('管路装配');
        $url = self::SETTINGS.'/crafts';
        $this->postJson($url, ['name' => '管路装配'])->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->patchJson("$url/$craft", ['name' => '管路连接', 'description' => '装配和检查管路'])
            ->assertOk()->assertJsonPath('data.name', '管路连接')->assertJsonPath('data.description', '装配和检查管路');
        $this->getJson($url)->assertOk()->assertJsonPath('data.items.0.id', $craft);

        if ($reference === 'legacy') {
            $operator = $this->operator($this->admin->tenant_id);
            $line = Line::factory()->create(['tenant_id' => $this->admin->tenant_id]);
            $station = Workstation::factory()->for($line)->create();
            $qualification = DB::table('execution_qualifications')->insertGetId([
                'user_id' => $operator->id, 'workstation_id' => $station->id,
                'assigned_by' => $this->admin->id, 'valid_until' => today()->addDay()->toDateString(),
            ]);
            DB::table('execution_qualification_crafts')->insert([
                'qualification_id' => $qualification, 'craft_id' => $craft, 'assigned_by' => $this->admin->id, 'created_at' => now(),
            ]);
            $referenceQuery = DB::table('execution_qualification_crafts')->where('qualification_id', $qualification);
        } elseif ($reference === 'standard_action') {
            $segment = ProcessSegment::factory()->create(['tenant_id' => $this->admin->tenant_id]);
            $action = DB::table('execution_action_versions')->insertGetId([
                'process_segment_id' => $segment->id, 'version' => 1, 'created_by' => $this->admin->id, 'created_at' => now(),
                'definition' => Execution::json(['kind' => 'inspection_sheet', 'parameters' => ['mutual_craft' => $craft]]),
            ]);
            $referenceQuery = DB::table('execution_action_versions')->where('id', $action);
        } else {
            $product = ProductType::factory()->create(['tenant_id' => $this->admin->tenant_id]);
            $revision = ProductRevision::factory()->for($product)->create();
            $draft = $reference === 'draft';
            $route = Execution::json(['steps' => [['id' => 'assembly', 'number' => 1, 'craft_id' => $craft]]]);
            $version = DB::table('execution_route_versions')->insertGetId([
                'product_revision_id' => $revision->id, 'version' => $draft ? 0 : 1, 'source' => 'trial',
                'definition' => $draft ? $route : Execution::json(['steps' => []]), 'frozen' => $draft ? null : $route,
                'edit_token' => (string) Str::ulid(), 'edited_by' => $this->admin->id,
                'published_by' => $draft ? null : $this->admin->id, 'published_at' => $draft ? null : now(),
            ]);
            $referenceQuery = DB::table('execution_route_versions')->where('id', $version);
        }

        $this->deleteJson("$url/$craft")->assertUnprocessable();
        $this->assertDatabaseHas('execution_crafts', ['id' => $craft, 'name' => '管路连接']);
        $referenceQuery->delete();
        $this->deleteJson("$url/$craft")->assertOk();
        $this->assertDatabaseMissing('execution_crafts', ['id' => $craft]);
        $this->deleteJson("$url/$craft")->assertNotFound();
    }

    public function test_pack_crud_is_admin_only_and_deleting_a_pack_preserves_materialized_user_crafts(): void
    {
        $this->actingAs($this->admin);
        $craft = $this->createCraft('设备调试');
        $packs = self::SETTINGS.'/capability-packs';
        $operator = $this->operator($this->admin->tenant_id);
        $operatorRole = Role::findByName('Operator', 'web')->id;
        $data = ['name' => '调试员', 'craft_ids' => [$craft], 'role_ids' => [$operatorRole], 'execution_grants' => [Execution::OPERATE]];
        $this->postJson($packs, array_replace($data, ['role_ids' => [Role::findByName('Admin', 'web')->id]]))
            ->assertUnprocessable()->assertJsonValidationErrors('role_ids');
        $this->postJson($packs, array_replace($data, ['role_ids' => [$operatorRole, Role::findByName('After Sales', 'web')->id]]))
            ->assertUnprocessable()->assertJsonValidationErrors('role_ids');
        $pack = $this->postJson($packs, $data)->assertCreated()->assertJsonPath('data.craft_ids', [$craft])->json('data.id');
        $this->postJson($packs, $data)->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->putJson("$packs/$pack", [...$data, 'description' => '调试与上电检查'])->assertOk()
            ->assertJsonPath('data.description', '调试与上电检查');
        $this->deleteJson(self::SETTINGS.'/crafts/'.$craft)->assertUnprocessable();

        $supervisor = $this->operator($this->admin->tenant_id)->givePermissionTo(Execution::SUPERVISE);
        $this->actingAs($supervisor)->getJson($packs)->assertOk()->assertJsonPath('data.items.0.id', $pack);
        $this->postJson($packs, ['name' => '无权创建'])->assertForbidden();
        $this->patchJson("$packs/$pack", ['name' => '无权修改'])->assertForbidden();
        $this->deleteJson("$packs/$pack")->assertForbidden();
        $this->postJson(self::SETTINGS.'/user-crafts/batch', [
            'mode' => 'add', 'user_ids' => [$operator->id], 'capability_pack_ids' => [$pack],
        ])->assertOk();
        $userCraft = ['user_id' => $operator->id, 'craft_id' => $craft];
        $this->assertDatabaseHas('execution_user_crafts', $userCraft);

        $this->actingAs($this->admin)->patchJson("$packs/$pack", ['is_active' => false])
            ->assertOk()->assertJsonPath('data.is_active', false);
        $this->getJson("$packs?active_only=1")->assertOk()->assertJsonPath('data.items', []);
        $this->postJson(self::SETTINGS.'/user-crafts/batch', [
            'mode' => 'remove', 'user_ids' => [$operator->id], 'capability_pack_ids' => [$pack],
        ])->assertUnprocessable()->assertJsonValidationErrors('capability_pack_ids');
        $this->deleteJson("$packs/$pack")->assertOk();
        $this->assertDatabaseMissing('execution_capability_pack_crafts', ['pack_id' => $pack]);
        $this->assertDatabaseHas('execution_user_crafts', $userCraft);
        $this->deleteJson(self::SETTINGS.'/crafts/'.$craft)->assertUnprocessable();
        $this->putJson(self::SETTINGS.'/user-crafts/'.$operator->id, ['craft_ids' => []])->assertOk();
        $this->deleteJson(self::SETTINGS.'/crafts/'.$craft)->assertOk();
    }

    public function test_craft_read_permissions_and_updates_are_tenant_scoped(): void
    {
        $line = Line::factory()->create(['tenant_id' => $this->admin->tenant_id]);
        $operator = $this->operator($this->admin->tenant_id);
        $operator->lines()->attach($line);
        $foreignAdmin = User::factory()->admin()->for(Tenant::factory())->create(['account_type' => 'user']);
        $foreign = $this->operator($foreignAdmin->tenant_id);
        $foreignLine = Line::factory()->create(['tenant_id' => $foreignAdmin->tenant_id]);
        $this->actingAs($foreignAdmin);
        $foreignCraft = $this->createCraft('电气接线');
        $foreignPack = $this->postJson(self::SETTINGS.'/capability-packs', ['name' => '外部岗位', 'craft_ids' => [$foreignCraft]])
            ->assertCreated()->json('data.id');

        $this->actingAs($this->admin);
        $ownCraft = $this->createCraft('电气接线');
        $this->assertNotSame($foreignCraft, $ownCraft);
        $this->getJson(self::SETTINGS.'/crafts')->assertOk()->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.id', $ownCraft);
        $this->getJson(self::SETTINGS.'/capability-packs')->assertOk()->assertJsonPath('data.items', []);
        $this->patchJson(self::SETTINGS.'/crafts/'.$foreignCraft, ['name' => '外部小能力'])->assertNotFound();
        $this->deleteJson(self::SETTINGS.'/capability-packs/'.$foreignPack)->assertNotFound();
        foreach (['user_id' => $foreign->id, 'line_id' => $foreignLine->id, 'craft_id' => $foreignCraft] as $filter => $id) {
            $this->getJson(self::SETTINGS."/user-crafts?$filter=$id")->assertNotFound();
        }
        $this->putJson(self::SETTINGS.'/user-crafts/'.$foreign->id, ['craft_ids' => [$ownCraft]])->assertNotFound();
        $this->putJson(self::SETTINGS.'/user-crafts/'.$operator->id, ['craft_ids' => [$foreignCraft]])
            ->assertUnprocessable()->assertJsonValidationErrors('craft_ids');
        $this->postJson(self::SETTINGS.'/user-crafts/batch', [
            'mode' => 'add', 'user_ids' => [$operator->id], 'capability_pack_ids' => [$foreignPack],
        ])->assertUnprocessable()->assertJsonValidationErrors('capability_pack_ids');
        $this->assertDatabaseCount('execution_user_crafts', 0);

        $manager = $this->operator($this->admin->tenant_id)->givePermissionTo(Execution::SUPERVISE);
        $this->actingAs($manager)->putJson(self::SETTINGS.'/user-crafts/'.$operator->id, ['craft_ids' => [$ownCraft]])
            ->assertOk();
        $this->getJson(self::SETTINGS.'/user-crafts?'.http_build_query(['line_id' => $line->id, 'craft_id' => $ownCraft]))
            ->assertOk()->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.user_id', $operator->id)->assertJsonPath('data.items.0.craft_ids', [$ownCraft]);
    }

    public function test_batch_craft_add_replace_and_remove_are_repeatable_and_validate_all_users_before_writes(): void
    {
        $this->actingAs($this->admin);
        $wiring = $this->createCraft('安装电缆');
        $testing = $this->createCraft('通电测试');
        $first = $this->operator($this->admin->tenant_id);
        $second = $this->operator($this->admin->tenant_id);
        $foreign = $this->operator(Tenant::factory()->create()->id);
        $workstation = $this->operator($this->admin->tenant_id, ['account_type' => 'workstation']);
        $url = self::SETTINGS.'/user-crafts/batch';
        $both = [$first->id, $second->id];

        $this->putJson(self::SETTINGS.'/user-crafts/'.$first->id, ['craft_ids' => [$wiring]])->assertOk();
        $add = ['mode' => 'add', 'user_ids' => $both, 'craft_ids' => [$testing]];
        $this->postJson($url, $add)->assertOk();
        $this->postJson($url, $add)->assertOk();
        $this->assertCrafts($first, [$wiring, $testing]);
        $this->assertCrafts($second, [$testing]);
        $this->postJson($url, ['mode' => 'replace', 'user_ids' => $both, 'craft_ids' => [$wiring, $testing]])->assertOk();
        $this->postJson($url, ['mode' => 'remove', 'user_ids' => $both, 'craft_ids' => [$testing]])->assertOk();
        $this->assertCrafts($first, [$wiring]);
        $this->assertCrafts($second, [$wiring]);

        foreach (['add', 'remove'] as $mode) {
            $this->postJson($url, ['mode' => $mode, 'user_ids' => $both, 'craft_ids' => []])->assertUnprocessable();
        }
        $this->putJson(self::SETTINGS.'/user-crafts/'.$workstation->id, ['craft_ids' => [$wiring]])
            ->assertUnprocessable()->assertJsonValidationErrors('user_id');
        $invalid = ['mode' => 'replace', 'craft_ids' => []];
        $this->postJson($url, $invalid + ['user_ids' => [$first->id, $foreign->id]])->assertNotFound();
        $this->postJson($url, $invalid + ['user_ids' => [$first->id, $workstation->id]])->assertUnprocessable();
        $this->postJson($url, $invalid + ['user_ids' => []])->assertUnprocessable()->assertJsonValidationErrors('user_ids');
        $this->postJson($url, $invalid + ['user_ids' => range(1, 201)])->assertUnprocessable()->assertJsonValidationErrors('user_ids');
        $this->assertCrafts($first, [$wiring]);
        $this->assertCrafts($second, [$wiring]);
        $this->postJson($url, $invalid + ['user_ids' => $both])->assertOk();
        $this->assertDatabaseCount('execution_user_crafts', 0);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_batch_provisioning_materializes_pack_roles_grants_and_personal_crafts_before_the_first_operation(bool $standalone): void
    {
        $admin = $standalone ? User::factory()->admin()->create(['tenant_id' => null, 'account_type' => 'user']) : $this->admin;
        $line = Line::factory()->create(['tenant_id' => $admin->tenant_id]);
        $first = Workstation::factory()->for($line)->create();
        $second = Workstation::factory()->for($line)->create();
        $this->actingAs($admin);
        $wiring = $this->createCraft('接线');
        $defaults = $this->createCraft('装配');
        $override = $this->createCraft('检测');
        $pack = $this->postJson(self::SETTINGS.'/capability-packs', [
            'name' => '电气岗位', 'role_ids' => [Role::findByName('Operator', 'web')->id],
            'execution_grants' => [Execution::OPERATE], 'craft_ids' => [$wiring],
        ])->assertCreated()->json('data.id');
        $batch = [
            'default_password' => 'Synthetic-personnel-test-123', 'force_password_change' => false,
            'line_ids' => [$line->id], 'capability_pack_ids' => [$pack], 'craft_ids' => [$defaults],
        ];
        $firstRow = ['name' => '电气装配员', 'username' => 'craftassembler'];
        $secondRow = ['name' => '电气检测员', 'username' => 'craftinspector', 'craft_ids' => [$override]];
        $terminalRow = ['name' => '线边终端', 'username' => 'craftterminal', 'account_type' => 'workstation',
            'workstation_id' => $first->id, 'role' => 'Operator'];
        $url = self::SETTINGS.'/users/batch';

        $this->postJson($url, $batch + ['users' => [$firstRow, $terminalRow + ['craft_ids' => [$wiring]]]])
            ->assertUnprocessable()->assertJsonValidationErrors('users.1.craft_ids');
        $this->assertDatabaseMissing('users', ['username' => $firstRow['username']]);
        $this->assertDatabaseCount('execution_user_crafts', 0);

        $users = $this->postJson($url, $batch + ['users' => [$firstRow, $secondRow, $terminalRow]])
            ->assertCreated()->assertJsonPath('data.created_count', 3)->assertJsonPath('data.users.2.account_type', 'workstation')
            ->assertJsonPath('data.users.2.craft_ids', [])->assertJsonPath('data.users.2.execution_grants', [])->json('data.users');

        foreach ([[$users[0], $defaults, $first], [$users[1], $override, $second]] as [$row, $extra, $station]) {
            $this->assertEqualsCanonicalizing([$wiring, $extra], $row['craft_ids']);
            $this->assertSame(['Operator'], array_column($row['roles'], 'name'));
            $this->assertSame([Execution::OPERATE], $row['execution_grants']);
            $this->assertSame([$line->id], $row['line_ids']);
            $user = User::findOrFail($row['id']);
            $this->assertSame($admin->tenant_id, $user->tenant_id);
            $this->assertCrafts($user, [$wiring, $extra]);
            $unit = $this->unit($station, true, $wiring);
            $this->flushSession();
            $this->actingAs($user)->command('start', $unit, $station)->assertOk();
            $this->command('finish', $unit, $station)->assertOk();
        }

        $this->assertDatabaseCount('execution_qualifications', 0);
        $this->assertSame(2, DB::table('execution_passes')->whereNotNull('finished_at')->count());
    }

    #[TestWith([null, 401])]
    #[TestWith([['account_type' => 'workstation'], 403])]
    #[TestWith([['force_password_change' => true], 403])]
    public function test_personnel_capability_routes_require_an_authenticated_personal_account_without_a_password_reset(?array $attributes, int $status): void
    {
        if ($attributes !== null) {
            $this->actingAs(User::factory()->admin()->create($attributes + [
                'tenant_id' => $this->admin->tenant_id, 'account_type' => 'user',
            ]));
        }

        foreach ([
            ['GET', '/crafts'], ['POST', '/crafts'], ['PUT', '/crafts/1'], ['PATCH', '/crafts/1'], ['DELETE', '/crafts/1'],
            ['GET', '/user-crafts'], ['PUT', '/user-crafts/1'], ['POST', '/user-crafts/batch'],
            ['GET', '/capability-packs'], ['POST', '/capability-packs'], ['PUT', '/capability-packs/1'],
            ['PATCH', '/capability-packs/1'], ['DELETE', '/capability-packs/1'],
        ] as [$method, $path]) {
            $this->json($method, self::SETTINGS.$path)->assertStatus($status);
        }
    }

    public function test_engineer_manages_only_own_tenant_crafts_and_presets_without_roster_access(): void
    {
        $catalog = self::SETTINGS.'/crafts';
        $roster = self::SETTINGS.'/user-crafts';
        $this->actingAs(User::factory()->admin()->for(Tenant::factory())->create());
        $foreign = $this->createCraft('工艺检查');

        $engineer = $this->catalogUser('Engineer', Execution::ENGINEER);
        $this->actingAs($engineer)->getJson($catalog)->assertOk()->assertJsonCount(0, 'data.items');
        $craft = $this->createCraft('工艺检查');
        $this->postJson($catalog, ['name' => '工艺检查'])->assertUnprocessable();
        $this->putJson("$catalog/$craft", ['name' => '电气检查'])->assertOk()->assertJsonPath('data.name', '电气检查');
        $this->postJson("$catalog/presets")->assertOk()->assertJsonCount(4, 'data.created');
        $this->postJson("$catalog/presets")->assertOk()->assertJsonCount(0, 'data.created')->assertJsonCount(4, 'data.skipped');
        $this->getJson($catalog)->assertOk()->assertJsonCount(5, 'data.items')->assertJsonMissing(['id' => $foreign]);
        $this->putJson("$catalog/$foreign", ['name' => '越权修改'])->assertNotFound();
        $this->deleteJson("$catalog/$foreign")->assertNotFound();
        $this->getJson($roster)->assertForbidden();
        $this->putJson("$roster/$engineer->id", ['craft_ids' => [$craft]])->assertForbidden();
        $this->postJson("$roster/batch", ['mode' => 'add', 'user_ids' => [$engineer->id], 'craft_ids' => [$craft]])->assertForbidden();
        $this->getJson(self::SETTINGS.'/capability-packs')->assertForbidden();
        $this->deleteJson("$catalog/$craft")->assertOk();
        $this->assertDatabaseMissing('execution_crafts', ['id' => $craft]);
        $this->assertDatabaseHas('execution_crafts', ['id' => $foreign, 'name' => '工艺检查']);
    }

    private function catalogUser(string $roleName, string $permission): User
    {
        $role = Role::findOrCreate($roleName, 'web');
        $role->givePermissionTo(Permission::findOrCreate($permission, 'web'));

        return User::factory()->create(['tenant_id' => $this->admin->tenant_id, 'account_type' => 'user'])->assignRole($role);
    }

    public function test_quality_can_read_the_craft_catalog_only(): void
    {
        $reader = $this->catalogUser('Quality', Execution::QUALITY);
        $this->actingAs($this->admin);
        $craft = $this->createCraft('工艺检查');
        $catalog = self::SETTINGS.'/crafts';
        $roster = self::SETTINGS.'/user-crafts';

        $this->actingAs($reader)->getJson($catalog)->assertOk()->assertJsonPath('data.items.0.id', $craft);
        $this->postJson($catalog, ['name' => '仅可读取'])->assertForbidden();
        $this->postJson("$catalog/presets")->assertForbidden();
        $this->putJson("$catalog/$craft", ['name' => '仅可读取'])->assertForbidden();
        $this->patchJson("$catalog/$craft", ['name' => '仅可读取'])->assertForbidden();
        $this->deleteJson("$catalog/$craft")->assertForbidden();
        $this->getJson($roster)->assertForbidden();
        $this->putJson("$roster/$reader->id", ['craft_ids' => [$craft]])->assertForbidden();
        $this->postJson("$roster/batch", ['mode' => 'add', 'user_ids' => [$reader->id], 'craft_ids' => [$craft]])->assertForbidden();
        $this->getJson(self::SETTINGS.'/capability-packs')->assertForbidden();
    }

    public function test_capability_packs_accept_role_names_and_validate_role_selectors_on_create_and_update(): void
    {
        $this->actingAs($this->admin);
        $url = self::SETTINGS.'/capability-packs';
        $operator = Role::findByName('Operator', 'web');
        $supervisor = Role::findByName('Supervisor', 'web');
        $unknownId = Role::max('id') + 1;
        $pack = $this->postJson($url, ['name' => '工艺岗位', 'role_names' => [$operator->name]])->assertCreated()
            ->assertJsonPath('data.role_names', [$operator->name])->assertJsonPath('data.role_ids', [$operator->id])->json('data.id');

        foreach ([['POST', $url, ['name' => '新岗位']], ['PATCH', "$url/$pack", []]] as [$method, $path, $payload]) {
            $this->json($method, $path, $payload + ['role_ids' => [$operator->id], 'role_names' => [$operator->name]])
                ->assertUnprocessable()->assertJsonValidationErrors(['role_ids', 'role_names']);
            $this->json($method, $path, $payload + ['role_ids' => [$unknownId]])->assertNotFound();
            $this->json($method, $path, $payload + ['role_names' => ['Unknown capability role']])
                ->assertUnprocessable()->assertJsonValidationErrors('role_names');
        }

        $this->getJson($url)->assertOk()->assertJsonCount(1, 'data.items')->assertJsonPath('data.items.0.role_names', [$operator->name]);
        $this->patchJson("$url/$pack", ['role_names' => [$supervisor->name]])->assertOk()
            ->assertJsonPath('data.role_names', [$supervisor->name])->assertJsonPath('data.role_ids', [$supervisor->id]);
    }

    public function test_workstation_batch_defaults_reject_personal_crafts_and_packs(): void
    {
        $line = Line::factory()->create(['tenant_id' => $this->admin->tenant_id]);
        $station = Workstation::factory()->for($line)->create(['is_active' => true]);
        $this->actingAs($this->admin);
        $craft = $this->createCraft('设备巡查');
        $pack = $this->postJson(self::SETTINGS.'/capability-packs', ['name' => '设备巡查员', 'craft_ids' => [$craft]])
            ->assertCreated()->json('data.id');
        $username = 'inspectionterminal';
        $batch = [
            'account_type' => 'workstation', 'workstation_id' => $station->id, 'default_password' => 'Synthetic-personnel-test-123',
            'users' => [['name' => '巡查终端', 'username' => $username]],
        ];

        foreach (['craft_ids' => [$craft], 'capability_pack_ids' => [$pack]] as $field => $ids) {
            $this->postJson(self::SETTINGS.'/users/batch', $batch + [$field => $ids])
                ->assertUnprocessable()->assertJsonValidationErrors($field);
        }
        $this->assertDatabaseMissing('users', ['username' => $username]);
        $this->assertDatabaseCount('execution_user_crafts', 0);
    }

    public function test_converting_a_personal_account_to_a_workstation_clears_personal_crafts(): void
    {
        $line = Line::factory()->create(['tenant_id' => $this->admin->tenant_id]);
        $station = Workstation::factory()->for($line)->create(['is_active' => true]);
        $operator = $this->operator($this->admin->tenant_id);
        $this->actingAs($this->admin);
        $craft = $this->createCraft('设备巡查');
        $this->putJson(self::SETTINGS.'/user-crafts/'.$operator->id, ['craft_ids' => [$craft]])->assertOk();
        $this->assertCrafts($operator, [$craft]);

        $this->patchJson(self::SETTINGS.'/users/'.$operator->id, ['account_type' => 'workstation', 'workstation_id' => $station->id])
            ->assertOk()->assertJsonPath('data.account_type', 'workstation')->assertJsonPath('data.craft_ids', []);
        $this->assertCrafts($operator, []);
    }

    public function test_standalone_craft_catalog_and_roster_are_isolated_from_named_tenants(): void
    {
        $standaloneAdmin = User::factory()->admin()->create(['tenant_id' => null, 'account_type' => 'user']);
        $line = Line::factory()->create(['tenant_id' => null]);
        $operator = $this->operator(null, ['name' => '独立装配员', 'username' => 'standaloneassembler']);
        $helper = $this->operator(null, ['name' => '独立测试员', 'username' => 'standalonetester']);
        $operator->lines()->attach($line);
        $namedLine = Line::factory()->create(['tenant_id' => $this->admin->tenant_id]);
        $namedUser = $this->operator($this->admin->tenant_id, ['name' => '租户装配员']);
        $namedUser->lines()->attach($namedLine);
        $catalog = self::SETTINGS.'/crafts';
        $roster = self::SETTINGS.'/user-crafts';

        $this->actingAs($this->admin);
        $namedCraft = $this->createCraft('设备装配');
        $this->putJson("$roster/$namedUser->id", ['craft_ids' => [$namedCraft]])->assertOk();

        $this->actingAs($standaloneAdmin);
        $craft = $this->createCraft('设备装配');
        $this->putJson("$catalog/$craft", ['name' => '整机装配', 'description' => '独立装配能力'])->assertOk()
            ->assertJsonPath('data.id', $craft)->assertJsonPath('data.name', '整机装配')->assertJsonPath('data.description', '独立装配能力');
        $secondCraft = $this->createCraft('通电验证');
        $this->putJson("$roster/$operator->id", ['craft_ids' => [$craft]])->assertOk()
            ->assertJsonPath('data.user_id', $operator->id)->assertJsonPath('data.craft_ids', [$craft]);
        $this->postJson("$roster/batch", ['mode' => 'add', 'user_ids' => [$operator->id, $helper->id], 'craft_ids' => [$secondCraft]])
            ->assertOk()->assertJsonPath('data.updated_count', 2);

        $this->assertDatabaseHas('execution_crafts', ['tenant_key' => 0, 'id' => $craft]);
        $this->assertDatabaseHas('execution_crafts', ['tenant_key' => $this->admin->tenant_id, 'id' => $namedCraft]);
        $this->assertDatabaseHas('execution_user_crafts', ['tenant_key' => 0, 'user_id' => $operator->id, 'craft_id' => $craft]);
        $this->assertDatabaseHas('execution_user_crafts', ['tenant_key' => 0, 'user_id' => $helper->id, 'craft_id' => $secondCraft]);
        $this->assertDatabaseHas('execution_user_crafts', [
            'tenant_key' => $this->admin->tenant_id, 'user_id' => $namedUser->id, 'craft_id' => $namedCraft,
        ]);
        $items = $this->getJson($catalog)->assertOk()->assertJsonCount(2, 'data.items')->json('data.items');
        $this->assertEqualsCanonicalizing([$craft, $secondCraft], array_column($items, 'id'));
        $response = $this->getJson($roster)->assertOk()->assertJsonCount(1, 'data.lines')->assertJsonPath('data.lines.0.id', $line->id);
        $this->assertEqualsCanonicalizing([$standaloneAdmin->id, $operator->id, $helper->id], array_column($response->json('data.items'), 'user_id'));
        $this->assertEqualsCanonicalizing([$standaloneAdmin->id, $operator->id, $helper->id], array_column($response->json('data.users'), 'id'));
        $this->assertEqualsCanonicalizing([$craft, $secondCraft], array_column($response->json('data.crafts'), 'id'));

        foreach ([['user_id' => $operator->id], ['line_id' => $line->id], ['craft_id' => $craft], ['q' => '装配员'], ['q' => 'aloneassembler']] as $filter) {
            $this->getJson($roster.'?'.http_build_query($filter))->assertOk()->assertJsonCount(1, 'data.items')
                ->assertJsonPath('data.items.0.user_id', $operator->id)->assertJsonPath('data.items.0.craft_ids', [$craft, $secondCraft]);
        }
        foreach (['user_id' => $namedUser->id, 'line_id' => $namedLine->id, 'craft_id' => $namedCraft] as $filter => $id) {
            $this->getJson("$roster?$filter=$id")->assertNotFound();
        }
        $this->putJson("$roster/$namedUser->id", ['craft_ids' => []])->assertNotFound();
        $this->postJson("$roster/batch", ['mode' => 'replace', 'user_ids' => [$operator->id, $namedUser->id], 'craft_ids' => []])
            ->assertNotFound();
        $this->deleteJson("$catalog/$namedCraft")->assertNotFound();
        $this->assertCrafts($operator, [$craft, $secondCraft]);

        $this->actingAs($this->admin)->getJson($catalog)->assertOk()->assertJsonCount(1, 'data.items')->assertJsonPath('data.items.0.id', $namedCraft);
        $this->getJson($roster.'?'.http_build_query(['q' => '装配员']))->assertOk()->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.user_id', $namedUser->id)->assertJsonPath('data.items.0.craft_ids', [$namedCraft]);
        $this->deleteJson("$catalog/$craft")->assertNotFound();
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_deleting_a_craft_cleans_assignments_held_only_by_soft_deleted_users(bool $standalone): void
    {
        $admin = $standalone ? User::factory()->admin()->create(['tenant_id' => null, 'account_type' => 'user']) : $this->admin;
        $operator = $this->operator($admin->tenant_id);
        $this->actingAs($admin);
        $craft = $this->createCraft('线束装配');
        $this->putJson(self::SETTINGS.'/user-crafts/'.$operator->id, ['craft_ids' => [$craft]])->assertOk();
        $url = self::SETTINGS.'/crafts/'.$craft;
        $this->deleteJson($url)->assertUnprocessable()->assertJsonValidationErrors('craft');

        $operator->delete();
        $this->assertSoftDeleted($operator);
        $this->assertCrafts($operator, [$craft]);
        $this->deleteJson($url)->assertOk()->assertJsonPath('data.id', $craft);
        $this->assertDatabaseMissing('execution_crafts', ['id' => $craft]);
        $this->assertCrafts($operator, []);
    }

    public function test_standalone_route_and_action_versions_block_craft_deletion(): void
    {
        $admin = User::factory()->admin()->create(['tenant_id' => null, 'account_type' => 'user']);
        $product = ProductType::factory()->create(['tenant_id' => null]);
        $revision = ProductRevision::factory()->for($product)->create();
        $segment = ProcessSegment::factory()->create(['tenant_id' => null]);
        $this->actingAs($admin);
        $routeCraft = $this->createCraft('焊接装配');
        $actionCraft = $this->createCraft('质量互检');
        $route = DB::table('execution_route_versions')->insertGetId([
            'product_revision_id' => $revision->id, 'version' => 0, 'source' => 'trial',
            'definition' => Execution::json(['steps' => [['id' => 'welding', 'number' => 1, 'craft_id' => $routeCraft]]]),
            'edit_token' => (string) Str::ulid(), 'edited_by' => $admin->id,
        ]);
        $action = DB::table('execution_action_versions')->insertGetId([
            'process_segment_id' => $segment->id, 'version' => 1, 'created_by' => $admin->id, 'created_at' => now(),
            'definition' => Execution::json(['kind' => 'inspection_sheet', 'parameters' => ['mutual_craft' => $actionCraft]]),
        ]);

        foreach ([['execution_route_versions', $route, $routeCraft], ['execution_action_versions', $action, $actionCraft]] as [$table, $id, $craft]) {
            $url = self::SETTINGS.'/crafts/'.$craft;
            $this->deleteJson($url)->assertUnprocessable()->assertJsonValidationErrors('craft');
            $this->assertDatabaseHas('execution_crafts', ['tenant_key' => 0, 'id' => $craft]);
            DB::table($table)->where('id', $id)->delete();
            $this->deleteJson($url)->assertOk()->assertJsonPath('data.id', $craft);
            $this->assertDatabaseMissing('execution_crafts', ['id' => $craft]);
        }
    }

    private function assertCrafts(User $user, array $crafts): void
    {
        $this->assertEqualsCanonicalizing($crafts, DB::table('execution_user_crafts')->where('user_id', $user->id)
            ->pluck('craft_id')->map(fn ($id) => (int) $id)->all());
    }

    private function operator(?int $tenantId, array $attributes = []): User
    {
        return User::factory()->operator()->create(['tenant_id' => $tenantId, 'account_type' => 'user', ...$attributes]);
    }

    private function createCraft(string $name): int
    {
        return $this->postJson(self::SETTINGS.'/crafts', ['name' => $name])->assertCreated()->json('data.id');
    }

    private function terminalHeaders(Workstation $station, string $badge): array
    {
        $token = bin2hex(random_bytes(32));
        StationTerminal::create([
            'workstation_id' => $station->id, 'tenant_id' => $station->tenant_id,
            'token_hash' => hash('sha256', $token), 'bound_at' => now(),
        ]);
        $session = $this->withCredentials()->withCookie(StationBadgeAccess::COOKIE, $token)
            ->postJson('/station-terminal/badge', ['code' => $badge, 'revision' => 0, 'intent' => 'auto'])
            ->assertOk()->assertJsonPath('status', 'entered')->json('worker.session_id');

        return ['X-Station-Session' => $session];
    }

    private function scan(SerialUnit $unit, array $headers, ?string $operation = null): TestResponse
    {
        return $this->postJson('/station-terminal/scan', ['code' => $unit->serial_no, 'operation' => $operation ?? (string) Str::uuid()], $headers);
    }

    private function command(string $action, SerialUnit $unit, Workstation $station, array $headers = []): TestResponse
    {
        $data = ['unit_id' => $unit->id, 'step' => 1, 'station_id' => $station->id, 'serial' => $unit->serial_no];

        return $this->postJson(self::API.'/orders/execution/'.$action,
            $data + ($action === 'start' ? ['time_mode' => 'scan'] : ['checks' => []]), $headers);
    }

    private function unit(Workstation $station, bool $critical, ?int $craft = null): SerialUnit
    {
        $product = ProductType::factory()->create(['tenant_id' => $station->tenant_id]);
        $revision = ProductRevision::factory()->released()->for($product)->create();
        $order = WorkOrder::factory()->inProgress()->create([
            'line_id' => $station->line_id, 'tenant_id' => $station->tenant_id,
            'product_type_id' => $product->id, 'product_revision_id' => $revision->id, 'planned_qty' => 1, 'planned_start_at' => null,
        ]);
        $step = [
            'number' => 1, 'name' => '电气装配', 'station' => $station->id, 'stations' => [$station->id],
            'critical' => $critical, 'timed' => true, 'test' => false, 'sop' => false, 'ipqc_every' => 0, 'checks' => [],
        ];
        if ($craft !== null) {
            $step['craft_id'] = $craft;
        }
        $release = DB::table('execution_releases')->insertGetId([
            'work_order_id' => $order->id, 'product_revision_id' => $revision->id, 'version' => 1, 'created_at' => now(),
            'plan' => Execution::json(['version' => 1, 'steps' => [$step], 'bom' => [], 'fqc' => []]),
        ]);
        $order->forceFill(['execution_release_id' => $release])->saveQuietly();
        $batch = Batch::factory()->inProgress()->create(['work_order_id' => $order->id, 'target_qty' => 1]);
        BatchStep::factory()->create(['batch_id' => $batch->id, 'step_number' => 1, 'workstation_id' => $station->id]);
        $serial = 'PERSONNEL-'.Str::upper(Str::random(12));
        $unit = SerialUnit::create([
            'work_order_id' => $order->id, 'batch_id' => $batch->id, 'tenant_id' => $station->tenant_id,
            'psn' => $serial, 'serial_no' => $serial, 'status' => SerialUnit::STATUS_IN_PRODUCTION,
        ]);
        DB::table('execution_cards')->insert([
            'work_order_id' => $order->id, 'release_id' => $release, 'batch_id' => $batch->id,
            'serial_unit_id' => $unit->id, 'ordinal' => 1, 'created_at' => now(),
        ]);

        return $unit;
    }
}
