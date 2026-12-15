<?php

namespace Tests\Feature\Api;

use App\Models\DowntimeReason;
use App\Models\Issue;
use App\Models\IssueType;
use App\Models\Line;
use App\Models\StationTerminal;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\Workstation;
use App\Services\Execution\Execution;
use App\Services\Execution\StationBadgeAccess;
use App\Services\Traceability\ShippedUnitTrace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class MesAndonDowntimeBffTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/mes/v1/andon';

    private const INLINE = '/station-terminal/inline/andon';

    private const TYPE = ['code' => 'AND-H', 'name' => '装配异常', 'severity' => 'HIGH', 'is_blocking' => true];

    private const REASON = ['code' => 'AND-S', 'name' => '设备故障', 'kind' => 'unplanned'];

    private const ACTION = ['title' => '核对装配规范', 'type' => 'corrective'];

    private function actor(string $role = 'Admin', ?int $tenant = null, string $account = 'user'): User
    {
        return User::factory()->create(['tenant_id' => $tenant, 'account_type' => $account])
            ->assignRole(Role::findOrCreate($role, 'web'));
    }

    private function factoryData(?int $tenant = null): array
    {
        $line = Line::factory()->create(['tenant_id' => $tenant]);
        $station = Workstation::factory()->create(['line_id' => $line->id]);
        $order = WorkOrder::factory()->create(['line_id' => $line->id, 'tenant_id' => $tenant]);
        $type = IssueType::create([...self::TYPE, 'code' => 'T'.$line->id, 'tenant_id' => $tenant]);
        $reason = DowntimeReason::create([...self::REASON, 'code' => 'R'.$line->id, 'tenant_id' => $tenant]);
        $report = ['title' => '装配间隙异常', 'work_order_id' => $order->id, 'issue_type_id' => $type->id];
        $start = ['line_id' => $line->id, 'workstation_id' => $station->id, 'downtime_reason_id' => $reason->id];

        return compact('line', 'station', 'order', 'type', 'reason', 'report', 'start');
    }

    public function test_issue_blocks_order_until_resolution_and_capa_requires_a_second_person_before_closure(): void
    {
        $data = $this->factoryData();
        $admin = $this->actor();
        $quality = $this->actor('质检员')->givePermissionTo(Permission::findOrCreate(Execution::QUALITY, 'web'));
        $this->actingAs($admin);
        $issues = self::API.'/issues';
        $this->postJson($issues, ['title' => ''])->assertUnprocessable()
            ->assertJsonValidationErrors(['work_order_id', 'issue_type_id', 'title']);
        $this->postJson($issues, [...$data['report'], 'reported_by_id' => $quality->id])->assertUnprocessable();
        $id = $this->postJson($issues, $data['report'])->assertCreated()->assertJsonPath('data.status', 'OPEN')
            ->assertJsonPath('data.reported_by_id', $admin->id)->json('data.id');
        $this->assertSame(WorkOrder::STATUS_BLOCKED, $data['order']->fresh()->status);
        $this->getJson($issues.'?status=open&line_id='.$data['line']->id)->assertOk()
            ->assertJsonPath('data.0.id', $id)->assertJsonPath('data.0.severity', 'HIGH');
        $this->getJson(self::API.'/summary')->assertOk()->assertJsonPath('data.open_issues', 1)->assertJsonPath('data.urgent_issues', 1);
        $this->deleteJson(self::API.'/issue-types/'.$data['type']->id)->assertUnprocessable();

        $issue = $issues.'/'.$id;
        $this->postJson($issue.'/close')->assertUnprocessable();
        $this->postJson($issue.'/acknowledge')->assertOk()->assertJsonPath('data.status', 'ACKNOWLEDGED');
        $this->postJson($issue.'/acknowledge')->assertUnprocessable();
        $this->postJson($issue.'/actions', ['type' => 'other'])->assertUnprocessable();
        $actionId = $this->postJson($issue.'/actions', self::ACTION)->assertCreated()->assertJsonPath('data.status', 'open')->json('data.id');
        $this->getJson($issue.'/actions')->assertOk()->assertJsonPath('data.0.id', $actionId);
        $this->postJson($issue.'/resolve', ['resolution_notes' => '已复核'])->assertOk()->assertJsonPath('data.status', 'RESOLVED');
        $this->assertSame(WorkOrder::STATUS_PENDING, $data['order']->fresh()->status);
        $this->postJson($issue.'/resolve')->assertUnprocessable();
        $this->postJson($issue.'/close')->assertUnprocessable();
        $action = self::API.'/actions/'.$actionId;
        $this->postJson($action.'/complete')->assertUnprocessable();
        $this->postJson($action.'/verify')->assertUnprocessable();
        $this->postJson($action.'/start')->assertOk()->assertJsonPath('data.status', 'in_progress');
        $this->postJson($action.'/start')->assertUnprocessable();
        $this->postJson($action.'/complete')->assertOk()->assertJsonPath('data.completed_by_id', $admin->id);
        $this->postJson($action.'/verify')->assertUnprocessable();
        $this->actingAs($quality)->postJson($action.'/verify')->assertOk()->assertJsonPath('data.status', 'verified')
            ->assertJsonPath('data.verified_by_id', $quality->id);
        $this->postJson($action.'/verify')->assertUnprocessable();
        $this->postJson($issue.'/close')->assertOk()->assertJsonPath('data.status', 'CLOSED');
        $this->postJson($issue.'/actions', self::ACTION)->assertUnprocessable();
        $this->getJson($issues.'?status=closed')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson(self::API.'/summary')->assertJsonPath('data.urgent_issues', 0);
        $next = $this->postJson($issues, $data['report'])->assertCreated()->json('data.id');
        $this->postJson($issues.'/'.$next.'/resolve')->assertOk()->assertJsonPath('data.status', 'RESOLVED');
    }

    public function test_single_active_stop_per_line_and_only_today_counts_for_an_overnight_stop(): void
    {
        $data = $this->factoryData();
        $other = $this->factoryData();
        $this->actingAs($this->actor('Supervisor'));
        $path = self::API.'/downtimes';
        $this->postJson($path.'/start', [])->assertUnprocessable();
        $this->postJson($path.'/start', [...$data['start'], 'workstation_id' => $other['station']->id])->assertNotFound();
        $this->travelTo(today()->subMinutes(8));
        $id = $this->postJson($path.'/start', $data['start'])->assertCreated()->json('data.id');
        $this->postJson($path.'/start', [...$data['start'], 'workstation_id' => null])->assertUnprocessable()
            ->assertJsonPath('message', '该产线当前已有进行中的停机记录。');
        $this->assertDatabaseCount('production_downtimes', 1);
        $this->travel(20)->minutes();
        $this->getJson(self::API.'/summary')->assertOk()->assertJsonPath('data.active_downtimes', 1)->assertJsonPath('data.today_minutes', 12);
        $this->getJson($path.'?line_id='.$data['line']->id)->assertOk()
            ->assertJsonPath('data.0.reason_name', self::REASON['name'])->assertJsonPath('data.0.duration_minutes', 20);
        $this->postJson($path.'/'.$id.'/stop')->assertOk()->assertJsonPath('data.duration_minutes', 20);
        $this->postJson($path.'/'.$id.'/stop')->assertUnprocessable();
        $this->getJson(self::API.'/summary')->assertJsonPath('data.active_downtimes', 0)->assertJsonPath('data.today_minutes', 12);
        $this->actingAs($this->actor())->deleteJson(self::API.'/downtime-reasons/'.$data['reason']->id)->assertUnprocessable();
        $this->postJson($path.'/start', $data['start'])->assertCreated();
    }

    public function test_dictionary_validation_crud_soft_deletes_and_disabled_options(): void
    {
        $data = $this->factoryData();
        $this->actingAs($this->actor());
        foreach (['issue-types' => self::TYPE, 'downtime-reasons' => self::REASON] as $name => $fields) {
            $path = self::API.'/'.$name;
            $this->postJson($path, [])->assertUnprocessable()->assertJsonValidationErrors(['code', 'name']);
            $id = $this->postJson($path, $fields)->assertCreated()->assertJsonPath('data.is_active', true)->json('data.id');
            $this->postJson($path, $fields)->assertUnprocessable()->assertJsonValidationErrors('code');
            $this->getJson($path)->assertOk()->assertJsonFragment(['code' => $fields['code']]);
            $record = $path.'/'.$id;
            $this->patchJson($record, [])->assertUnprocessable();
            $this->putJson($record, [...$fields, 'name' => '装配偏差'])->assertOk()->assertJsonPath('data.name', '装配偏差');
            $this->patchJson($record, ['name' => '复检'])->assertOk()->assertJsonPath('data.name', '复检');
            $this->postJson($record.'/toggle-active')->assertOk()->assertJsonPath('data.is_active', false);
            if ($name === 'issue-types') {
                $this->postJson(self::API.'/issues', [...$data['report'], 'issue_type_id' => $id])->assertUnprocessable();
            } else {
                $this->postJson(self::API.'/downtimes/start', [...$data['start'], 'downtime_reason_id' => $id])->assertUnprocessable();
            }
            $this->deleteJson($record)->assertOk();
            $this->assertSoftDeleted(str_replace('-', '_', $name), ['id' => $id]);
            $this->postJson($record.'/toggle-active')->assertNotFound();
        }
    }

    public function test_inbound_inspection_reference_prevents_deletion_without_becoming_an_andon_call(): void
    {
        $data = $this->factoryData();
        $this->actingAs($this->actor());
        Issue::create([
            'issue_type_id' => $data['type']->id, 'source' => Issue::SOURCE_INBOUND_INSPECTION,
            'status' => Issue::STATUS_OPEN, 'title' => '来料检查', 'blocks_work_order' => false,
        ]);
        $this->getJson(self::API.'/issues')->assertOk()->assertJsonCount(0, 'data');
        $this->deleteJson(self::API.'/issue-types/'.$data['type']->id)->assertUnprocessable();
    }

    public function test_workbench_rejects_guests_dedicated_accounts_and_unauthorized_writes(): void
    {
        $this->getJson(self::API.'/summary')->assertUnauthorized();
        $this->postJson(self::API.'/issues')->assertUnauthorized();
        $data = $this->factoryData();
        $manage = Permission::findOrCreate('manage system settings', 'web');
        $operator = $this->actor('Operator')->givePermissionTo(Permission::findOrCreate(Execution::OPERATE, 'web'));
        foreach ([$this->actor('Admin', account: 'workstation'), $this->actor(ShippedUnitTrace::ROLE)->givePermissionTo($manage), $this->actor('访客')] as $actor) {
            $this->actingAs($actor)->getJson(self::API.'/summary')->assertForbidden();
            $this->postJson(self::API.'/issues', $data['report'])->assertForbidden();
            $this->postJson(self::API.'/issue-types', self::TYPE)->assertForbidden();
        }
        $this->actingAs($this->actor('配置员')->givePermissionTo($manage))->getJson(self::API.'/summary')->assertOk()
            ->assertJsonPath('data.can_manage', true)->assertJsonPath('data.can_respond', false);
        $this->postJson(self::API.'/issue-types', self::TYPE)->assertCreated();
        $this->actingAs($operator)->getJson(self::API.'/summary')->assertOk()->assertJsonPath('data.can_manage', false);
        $id = $this->postJson(self::API.'/issues', $data['report'])->assertCreated()->json('data.id');
        $this->getJson(self::API.'/issues/'.$id.'/actions')->assertOk();
        $this->postJson(self::API.'/issues/'.$id.'/acknowledge')->assertForbidden();
        $this->postJson(self::API.'/issues/'.$id.'/actions', self::ACTION)->assertForbidden();
        $this->postJson(self::API.'/downtime-reasons', self::REASON)->assertForbidden();
        $this->actingAs($this->actor('Supervisor'))->deleteJson(self::API.'/issue-types/'.$data['type']->id)->assertForbidden();
    }

    public function test_work_order_and_tenant_scopes_isolate_standalone_and_two_tenants(): void
    {
        $tenants = [null, Tenant::factory()->create()->id, Tenant::factory()->create()->id];
        foreach ($tenants as $i => $tenant) {
            $actors[$i] = $this->actor(tenant: $tenant);
            $fixtures[$i] = $this->factoryData($tenant);
        }
        foreach ($actors as $i => $actor) {
            $this->actingAs($actor);
            $issues[$i] = $this->postJson(self::API.'/issues', $fixtures[$i]['report'])->assertCreated()->json('data.id');
            $actions[$i] = $this->postJson(self::API.'/issues/'.$issues[$i].'/actions', self::ACTION)->assertCreated()->json('data.id');
            $stops[$i] = $this->postJson(self::API.'/downtimes/start', $fixtures[$i]['start'])->assertCreated()->json('data.id');
        }
        foreach ($actors as $i => $actor) {
            $this->actingAs($actor)->getJson(self::API.'/issues')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $issues[$i]);
            $this->getJson(self::API.'/downtimes')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $stops[$i]);
            $this->getJson(self::API.'/summary')->assertJsonPath('data.open_issues', 1)->assertJsonPath('data.active_downtimes', 1);
            foreach (array_diff_key($fixtures, [$i => true]) as $j => $other) {
                $issue = self::API.'/issues/'.$issues[$j];
                $this->getJson($issue.'/actions')->assertNotFound();
                $this->postJson($issue.'/actions', self::ACTION)->assertNotFound();
                $this->postJson($issue.'/resolve')->assertNotFound();
                $this->postJson(self::API.'/actions/'.$actions[$j].'/start')->assertNotFound();
                $this->getJson(self::API.'/issues?line_id='.$other['line']->id)->assertNotFound();
                $this->postJson(self::API.'/issues', $other['report'])->assertNotFound();
                $this->postJson(self::API.'/issues', [...$fixtures[$i]['report'], 'issue_type_id' => $other['type']->id])->assertNotFound();
                $this->postJson(self::API.'/downtimes/start', $other['start'])->assertNotFound();
                $this->postJson(self::API.'/downtimes/'.$stops[$j].'/stop')->assertNotFound();
                $this->patchJson(self::API.'/issue-types/'.$other['type']->id, ['name' => '越权'])->assertNotFound();
                $this->deleteJson(self::API.'/downtime-reasons/'.$other['reason']->id)->assertNotFound();
            }
        }
    }

    public function test_badge_session_pins_operator_station_and_line_and_rejects_stale_writes(): void
    {
        $tenant = Tenant::factory()->create()->id;
        $data = $this->factoryData($tenant);
        $other = $this->factoryData($tenant);
        $admin = $this->actor(tenant: $tenant);
        $operator = $this->actor('Operator', $tenant)->givePermissionTo(Permission::findOrCreate(Execution::OPERATE, 'web'));
        $operator->lines()->attach($data['line']->id);
        $otherStop = $this->actingAs($admin)->postJson(self::API.'/downtimes/start', $other['start'])->assertCreated()->json('data.id');
        app(StationBadgeAccess::class)->assign($admin, $operator->id, '70000961');
        $token = bin2hex(random_bytes(32));
        StationTerminal::create([
            'workstation_id' => $data['station']->id, 'tenant_id' => $tenant,
            'token_hash' => hash('sha256', $token), 'bound_at' => now(),
        ]);
        $this->actingAsGuest('web')->withCredentials()->withCookie(StationBadgeAccess::COOKIE, $token);
        $this->getJson(self::INLINE.'/options')->assertUnauthorized();
        $session = $this->postJson('/station-terminal/badge', ['code' => '70000961', 'revision' => 0, 'intent' => 'enter'])
            ->assertOk()->assertJsonPath('worker.user_id', $operator->id)->json('worker.session_id');
        $headers = ['X-Station-Session' => $session];
        $this->getJson(self::INLINE.'/options', $headers)->assertOk()->assertJsonPath('data.station_id', $data['station']->id)
            ->assertJsonCount(1, 'data.work_orders')->assertJsonPath('data.active_downtime', null);
        $this->postJson(self::INLINE.'/issues', $data['report'], ['X-Station-Session' => 'stale'])->assertConflict();
        $this->postJson(self::INLINE.'/issues', $other['report'], $headers)->assertNotFound();
        $this->postJson(self::INLINE.'/issues', $data['report'], $headers)->assertCreated()->assertJsonPath('data.reported_by_id', $operator->id);
        $this->postJson(self::INLINE.'/downtime/start', $other['start'], $headers)->assertUnprocessable();
        $this->postJson(self::INLINE.'/downtime/'.$otherStop.'/stop', [], $headers)->assertNotFound();
        $start = ['downtime_reason_id' => $data['reason']->id];
        $stop = $this->postJson(self::INLINE.'/downtime/start', $start, $headers)->assertCreated()
            ->assertJsonPath('data.line_id', $data['line']->id)->assertJsonPath('data.workstation_id', $data['station']->id)
            ->assertJsonPath('data.reported_by', $operator->id)->json('data.id');
        $this->getJson(self::INLINE.'/options', $headers)->assertJsonPath('data.active_downtime.id', $stop);
        $this->postJson(self::INLINE.'/downtime/start', $start, $headers)->assertUnprocessable();
        $this->postJson(self::INLINE.'/downtime/'.$stop.'/stop', [], $headers)->assertOk();
        $this->postJson(self::INLINE.'/downtime/'.$stop.'/stop', [], $headers)->assertUnprocessable();
    }
}
