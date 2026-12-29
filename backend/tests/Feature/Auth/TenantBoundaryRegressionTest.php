<?php

namespace Tests\Feature\Auth;

use App\Http\Controllers\Api\V1\PackagingApiController;
use App\Models\Batch;
use App\Models\Issue;
use App\Models\Line;
use App\Models\MaintenanceEvent;
use App\Models\ProcessTemplate;
use App\Models\QualityCheckTemplate;
use App\Models\QualityControlTask;
use App\Models\QualityControlTrigger;
use App\Models\Tenant;
use App\Models\Tool;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\WorkOrderEan;
use App\Models\Workstation;
use App\Models\WorkstationType;
use App\Services\Quality\QualityTriggerService;
use App\Support\TenantContext;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class TenantBoundaryRegressionTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Line $line;

    private Line $sibling;

    private Line $foreign;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $tenant = Tenant::factory()->create();
        $this->admin = User::factory()->admin()->create(['tenant_id' => $tenant->id]);
        $this->line = Line::factory()->create(['tenant_id' => $tenant->id]);
        $this->sibling = Line::factory()->create(['tenant_id' => $tenant->id]);
        $this->foreign = Line::factory()->create(['tenant_id' => Tenant::factory()]);
        $this->admin->lines()->attach($this->line->id);
    }

    private function order(Line $line): WorkOrder
    {
        return WorkOrder::factory()->inProgress()->create([
            'tenant_id' => $line->tenant_id, 'line_id' => $line->id, 'process_snapshot' => [], 'due_date' => null, 'priority' => 1,
        ]);
    }

    public function test_unbound_request_does_not_construct_a_session_guard_and_explicit_context_still_scopes(): void
    {
        $request = app('request');
        $this->app['auth']->forgetGuards();
        $this->app->forgetInstance('request');
        try {
            $this->assertSame(3, Line::whereIn('id', [$this->line->id, $this->sibling->id, $this->foreign->id])->count());
            app(TenantContext::class)->within($this->admin->tenant_id, function () {
                $this->assertFalse(Line::whereKey($this->foreign->id)->exists());
                $this->assertTrue(Line::whereKey($this->line->id)->exists());
            });
        } finally {
            $this->app->instance('request', $request);
        }
        $this->assertFalse(app(TenantContext::class)->isEstablished());
    }

    public function test_scheduled_and_batch_triggers_never_cross_tenants_or_mix_scope_owners(): void
    {
        $own = Batch::factory()->inProgress()->create(['work_order_id' => $this->order($this->line)->id]);
        $foreign = Batch::factory()->inProgress()->create(['work_order_id' => $this->order($this->foreign)->id]);
        $template = QualityCheckTemplate::create([
            'tenant_id' => $this->admin->tenant_id, 'name' => '首检', 'parameters' => [],
            'process_template_id' => ProcessTemplate::factory()->create(['tenant_id' => $this->admin->tenant_id])->id,
        ]);
        $scope = ['quality_check_template_id' => $template->id];
        $timer = QualityControlTrigger::factory()->everyNMinutes(10)->blocking()->create($scope);
        QualityControlTrigger::factory()->everyNMinutes(10)->blocking()->create($scope + ['line_id' => $this->foreign->id]);
        QualityControlTrigger::factory()->everyNMinutes(10)->blocking()->create();
        $start = QualityControlTrigger::factory()->blocking()->create($scope);
        $service = app(QualityTriggerService::class);
        $this->assertSame(1, $service->fireDueTimeTriggers());
        $this->assertSame(0, $service->fireDueTimeTriggers());
        $service->fireInProduction($foreign);
        $service->fireInProduction($own);
        $this->assertEqualsCanonicalizing([$timer->id, $start->id], QualityControlTask::pluck('quality_control_trigger_id')->all());
        $this->assertTrue(QualityControlTask::hasOpenBlockingForBatch($own->id));
        $this->assertFalse(QualityControlTask::hasOpenBlockingForBatch($foreign->id));
    }

    public function test_quality_queue_metadata_and_transitions_share_the_line_and_tenant_scope(): void
    {
        $tasks = [];
        foreach ([$this->line, $this->sibling, $this->foreign] as $line) {
            $batch = Batch::factory()->inProgress()->create(['work_order_id' => $this->order($line)->id]);
            $trigger = QualityControlTrigger::factory()->roaming()->create(['line_id' => $line->id]);
            $tasks[] = QualityControlTask::factory()->create([
                'batch_id' => $batch->id, 'work_order_id' => $batch->work_order_id,
                'quality_control_trigger_id' => $trigger->id, 'line_id' => $line->id,
            ]);
        }
        [$own, $other, $foreign] = $tasks;
        $path = '/api/v1/quality-control-tasks';
        $this->actingAs($this->admin)->getJson($path)->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $own->id)->assertJsonCount(1, 'meta.roaming_triggers')
            ->assertJsonCount(1, 'meta.active_batches');
        $this->actingAs($this->admin, 'web')->get('/admin/quality-tasks')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('lineNames', 1)->has('workOrderNos', 1)->has('batchNumbers', 1)
            ->has('triggers', 1)->has('activeBatches', 1)->has('roamingTriggers', 1));
        foreach ([$other, $foreign] as $hidden) {
            $this->postJson("$path/$hidden->id/skip")->assertNotFound();
            $this->actingAs($this->admin, 'web')->postJson("/admin/quality-tasks/$hidden->id/skip")->assertNotFound();
            $this->postJson($path, ['quality_control_trigger_id' => $own->quality_control_trigger_id,
                'batch_id' => $hidden->batch_id])->assertNotFound();
            $this->assertSame(QualityControlTask::STATUS_DUE, $hidden->fresh()->status);
        }
        $this->postJson($path, ['quality_control_trigger_id' => $own->quality_control_trigger_id,
            'batch_id' => $own->batch_id, 'line_id' => $other->line_id])->assertUnprocessable();
        $this->actingAs($this->admin, 'web')->post('/admin/quality-tasks/'.$own->id.'/skip')->assertRedirect()->assertSessionHas('success');
        $this->postJson("$path/$own->id/skip")->assertUnprocessable();
        $this->assertDatabaseCount('quality_control_tasks', 3);
    }

    public function test_alerts_badges_and_polling_check_every_non_null_anchor(): void
    {
        foreach ([$this->line, $this->sibling, $this->foreign] as $line) {
            Issue::factory()->create(['work_order_id' => $this->order($line)->id, 'blocks_work_order' => false]);
            MaintenanceEvent::create(['line_id' => $line->id, 'title' => $line->name, 'event_type' => 'planned',
                'scheduled_at' => now()->addHour(), 'status' => 'pending']);
        }
        $station = Workstation::factory()->create(['line_id' => $this->foreign->id]);
        MaintenanceEvent::create(['line_id' => $this->line->id, 'workstation_id' => $station->id,
            'title' => '异常关联', 'event_type' => 'planned', 'status' => 'pending', 'scheduled_at' => now()->addHour()]);
        $this->actingAs($this->admin)->getJson('/api/v1/system/alerts/counts')->assertOk()
            ->assertJsonPath('data.issues', 1)->assertJsonPath('data.maintenance', 1);
        $this->getJson('/api/v1/system/alerts')->assertOk()->assertJsonCount(2, 'data');
        $this->actingAs($this->admin, 'web')->getJson('/admin/alerts/check')->assertOk()->assertJsonPath('total', 1);
        $this->getJson('/maintenance/upcoming-count')->assertOk()->assertJsonPath('count', 1);
        $operator = User::factory()->operator()->create(['tenant_id' => $this->line->tenant_id]);
        $this->actingAs($operator, 'web')->getJson('/maintenance/upcoming-count')->assertOk()->assertJsonPath('count', 0);
    }

    public function test_tenant_admin_cannot_control_installation_settings_or_backup_files(): void
    {
        $this->actingAs($this->admin)->getJson('/api/v1/system/settings')->assertForbidden();
        $this->getJson('/api/v1/system/settings/allow_overproduction')->assertForbidden();
        $this->putJson('/api/v1/system/settings/allow_overproduction', ['value' => true])->assertForbidden();
        $this->actingAs($this->admin, 'web')->get('/settings/backups/download/archive.zip')->assertForbidden();
        $this->post('/settings/backups/restore/archive.zip')->assertForbidden();
        $this->delete('/settings/backups/archive.zip')->assertForbidden();
        foreach (['backups/full', 'backups/data', 'backups/upload', 'reset'] as $path) {
            $this->post('/settings/'.$path)->assertForbidden();
        }
    }

    public function test_ean_binding_page_and_trash_use_the_order_even_when_no_tenant_column_exists(): void
    {
        $local = $this->order($this->line);
        $second = $this->order($this->line);
        $foreign = $this->order($this->foreign);
        $one = $local->eans()->create(['ean' => 'OWN-A']);
        $second->eans()->create(['ean' => 'OWN-B']);
        $hidden = $foreign->eans()->create(['ean' => 'OTHER']);
        $this->actingAs($this->admin)->post('/packaging/eans', ['work_order_id' => $foreign->id, 'ean' => 'INVALID'])
            ->assertSessionHasErrors('work_order_id');
        $this->delete("/packaging/eans/$hidden->id")->assertNotFound();
        $this->assertSame(2, WorkOrderEan::count());
        $this->assertFalse(WorkOrderEan::where('ean', $hidden->ean)->exists());

        // The legacy packaging controller has no public routes on this installation.
        $result = app(PackagingApiController::class)->items(Request::create('/', 'GET', ['per_page' => 1]))->getData(true);
        $this->assertCount(1, $result['data']);
        $this->assertSame(2, $result['meta']['total']);
        $this->assertSame(['OWN-B'], $result['data'][0]['eans']);

        $one->delete();
        $hidden->delete();
        $this->getJson('/api/v1/trash?type=work_order_eans')->assertOk()
            ->assertJsonCount(1, 'data.items')->assertJsonPath('data.items.0.id', $one->id);
        $this->postJson("/api/v1/trash/work_order_eans/$hidden->id/restore")->assertNotFound();
        $this->actingAs($this->admin, 'web')->postJson("/admin/trash/work_order_eans/$hidden->id/restore")->assertNotFound();
        $this->postJson("/api/v1/trash/work_order_eans/$one->id/restore")->assertOk();
        $this->assertSoftDeleted($hidden);
    }

    public function test_standalone_admin_sees_tool_maintenance_events_linked_to_shared_workstation_types(): void
    {
        $standalone = User::factory()->admin()->create(['tenant_id' => null]);
        $sharedType = WorkstationType::create([
            'code' => 'SHARED-WT', 'name' => '通用工位类型', 'tenant_key' => null, 'is_active' => true,
        ]);
        $tool = Tool::create([
            'code' => 'T-SHARED', 'name' => '通用工装', 'workstation_type_id' => $sharedType->id, 'status' => Tool::STATUS_AVAILABLE,
        ]);
        MaintenanceEvent::create([
            'tool_id' => $tool->id,
            'title' => '工装定保',
            'event_type' => 'planned',
            'scheduled_at' => now()->addHour(),
            'status' => 'pending',
        ]);

        $this->actingAs($standalone, 'web')->getJson('/maintenance/upcoming-count')->assertOk()->assertJsonPath('count', 1);
        $this->actingAs($standalone, 'sanctum')->getJson('/api/v1/system/alerts/counts')->assertOk()->assertJsonPath('data.maintenance', 1);
    }
}
