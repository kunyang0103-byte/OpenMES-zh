<?php

namespace Tests\Feature\Runtime;

use App\Models\MachineEvent;
use App\Models\Material;
use App\Models\Tenant;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class OperationalMaintenanceTest extends TestCase
{
    use RefreshDatabase;

    public function test_prune_batches_expired_rows_and_protects_live_deliveries_and_the_cutoff(): void
    {
        $this->freezeSecond();
        $boundary = now()->subDays(30);
        $old = now()->subDays(31);
        $request = ['method' => 'GET', 'path' => '/probe', 'status' => 200, 'duration_ms' => 1];
        foreach ([100, 100, 100, 100, 100, 1] as $count) {
            DB::table('request_logs')->insert(array_fill(0, $count, $request + ['created_at' => $old]));
        }
        DB::table('request_logs')->insert($request + ['created_at' => $boundary]);

        $hook = Webhook::factory()->create();
        foreach (['pending', 'delivering', 'success', 'failed'] as $status) {
            WebhookDelivery::factory()->for($hook)->create(['status' => $status, 'created_at' => $old, 'updated_at' => $old]);
        }
        $recent = WebhookDelivery::factory()->for($hook)->success()->create(['created_at' => $old]);
        foreach ([$old, $boundary, now()] as $date) {
            MachineEvent::create(['event_type' => MachineEvent::TYPE_COUNTER, 'event_timestamp' => $date]);
        }

        $this->artisan('mes:prune-operational-logs')
            ->expectsOutputToContain('request_logs 已清理 501 条')
            ->expectsOutputToContain('webhook_deliveries 已清理 2 条')
            ->expectsOutputToContain('machine_events 已清理 1 条')
            ->assertSuccessful();
        $this->assertDatabaseCount('request_logs', 1);
        $this->assertDatabaseCount('machine_events', 2);
        $this->assertDatabaseHas('webhook_deliveries', ['id' => $recent->id]);
        $this->assertSame(['pending', 'delivering', 'success'], WebhookDelivery::orderBy('id')->pluck('status')->all());
        $this->artisan('mes:prune-operational-logs')
            ->expectsOutputToContain('webhook_deliveries 已清理 0 条')
            ->expectsOutputToContain('machine_events 已清理 0 条')
            ->assertSuccessful();
    }

    public function test_prune_validates_all_windows_before_deletion_and_allows_longer_machine_retention(): void
    {
        $old = now()->subDays(45);
        DB::table('request_logs')->insert([
            'method' => 'GET', 'path' => '/probe', 'status' => 200, 'duration_ms' => 1, 'created_at' => $old,
        ]);
        MachineEvent::create(['event_type' => MachineEvent::TYPE_TELEMETRY, 'event_timestamp' => $old]);
        foreach ([['--days' => 0], ['--days' => -1], ['--days' => 'bad'], ['--machine-days' => '1.5']] as $options) {
            $this->artisan('mes:prune-operational-logs', $options)->assertExitCode(2);
        }
        $this->assertDatabaseCount('request_logs', 1);
        $this->artisan('mes:prune-operational-logs', ['--days' => 20, '--machine-days' => 60])->assertSuccessful();
        $this->assertDatabaseCount('request_logs', 0);
        $this->assertDatabaseCount('machine_events', 1);
    }

    public function test_scheduled_maintenance_tasks_are_non_overlapping(): void
    {
        $events = collect(app(Schedule::class)->events());
        foreach ([
            'mes:prune-operational-logs', 'oee:calculate', 'maintenance:generate-events',
            'quality:notify-overdue-actions', 'imports:prune-uploads', 'webhooks:sweep-pending',
        ] as $name) {
            $task = $events->sole(fn ($event) => str_contains((string) $event->command, $name));
            $this->assertTrue($task->withoutOverlapping, $name);
            if ($name === 'mes:prune-operational-logs') {
                $this->assertSame('10 3 * * *', $task->expression);
            }
        }
    }

    public function test_inventory_scan_warns_only_for_selected_tenant_and_batches_the_aggregate_queries(): void
    {
        $tenant = Tenant::factory()->create();
        $other = Tenant::factory()->create();
        Material::factory()->count(8)->create(['tenant_id' => $tenant->id, 'stock_quantity' => 0, 'reserved_quantity' => 0]);
        $bad = Material::factory()->create(['tenant_id' => $tenant->id, 'stock_quantity' => 5, 'reserved_quantity' => 2]);
        Material::factory()->create(['tenant_id' => $other->id, 'stock_quantity' => 9]);
        Log::spy();
        DB::enableQueryLog();
        $this->artisan('mes:reconcile-inventory', ['--tenant' => $tenant->id])->assertFailed();
        $queries = collect(DB::getQueryLog())->pluck('query')
            ->filter(fn ($sql) => preg_match('/stock_movements|material_allocations|warehouse_stocks/', $sql));
        DB::disableQueryLog();
        $this->assertCount(2, $queries);
        Log::shouldHaveReceived('warning')->once()->with('库存守恒核对发现差异', \Mockery::on(
            fn ($context) => $context['tenant_id'] === $tenant->id && $context['material_id'] === $bad->id
                && count($context['issues']) === 2 && ! $context['fix_requested']
        ));
        $this->assertSame(5.0, (float) $bad->fresh()->stock_quantity);
    }
}
