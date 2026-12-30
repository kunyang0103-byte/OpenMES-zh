<?php

namespace Tests\Feature;

use App\Models\Line;
use App\Models\Pallet;
use App\Models\UnitCarton;
use App\Models\User;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use App\Models\WorkOrder;
use App\Services\Execution\Execution;
use App\Support\SafeZipExtractor;
use App\Sync\CollectionBroadcaster;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Symfony\Component\Process\Process;
use Tests\TestCase;
use ZipArchive;

class ScaleOpsPruningBackupTest extends TestCase
{
    use RefreshDatabase;

    private const PRUNE = 'mes:prune-operational-logs';

    public function test_scale_indexes_are_reversible_and_only_pg_gets_upper_indexes(): void
    {
        $migration = require database_path('migrations/2026_12_30_100000_add_long_running_scale_indexes.php');
        $migration->up();
        $migration->down();
        $this->assertFalse(Schema::hasIndex('station_operations', ['recorded_at']));
        $this->assertFalse(Schema::hasIndex('work_orders', ['deleted_at']));
        $this->assertTrue(Schema::hasIndex('work_orders', ['line_id', 'status']));
        $this->assertFalse(Schema::hasIndex('pallets', 'mes_pallet_no_upper'));
        $migration->up();

        foreach ([
            'station_operations' => [['recorded_at']],
            'audit_logs' => [['tenant_id', 'created_at'], ['tenant_id', 'action'], ['tenant_id', 'entity_type']],
            'event_logs' => [['tenant_id', 'created_at']],
            'batches' => [['status', 'completed_at']],
            'batch_steps' => [['completed_at']],
            'work_orders' => [['tenant_id', 'status', 'completed_at'], ['due_date']],
            'issues' => [['reported_at']],
            'execution_bad_part_cases' => [['tenant_id', 'work_order_id', 'reported_at'], ['material_lot_id']],
            'machine_events' => [['event_timestamp']],
            'machine_messages' => [['machine_connection_id', 'id']],
            'failed_jobs' => [['failed_at']],
            'execution_erp_sync_runs' => [['created_at']],
            'ad_sync_runs' => [['created_at']],
            'packaging_scan_logs' => [['created_at']],
        ] as $table => $indexes) {
            foreach ($indexes as $columns) {
                $this->assertTrue(Schema::hasIndex($table, $columns), $table.' '.implode(',', $columns));
            }
        }

        $pgsql = DB::getDriverName() === 'pgsql';
        $definitions = $pgsql
            ? DB::table('pg_indexes')->where('schemaname', 'public')->pluck('indexdef', 'indexname')
            : DB::table('sqlite_master')->where('type', 'index')->pluck('sql', 'name');
        foreach ([
            'work_orders', 'batches', 'batch_steps', 'material_lots', 'pallets', 'shipments',
            'shipment_items', 'shipment_scans', 'stock_documents', 'stock_document_lines',
            'execution_bad_part_cases', 'execution_material_vouchers', 'issues', 'scrap_entries',
            'maintenance_events', 'batch_step_time_entries',
        ] as $table) {
            $this->assertMatchesRegularExpression('/WHERE \(?deleted_at IS NOT NULL/i', $definitions["mes_{$table}_deleted"], $table);
        }
        foreach (['pallet_no', 'carton_no', 'order_no'] as $column) {
            $name = "mes_{$column}_upper";
            $this->assertSame($pgsql, $definitions->has($name));
            if ($pgsql) {
                $this->assertMatchesRegularExpression("/upper\(\(*{$column}/i", $definitions[$name]);
            }
        }
    }

    public function test_station_pruning_batches_composite_keys_and_keeps_in_progress_and_boundary_rows(): void
    {
        $this->freezeSecond();
        [$actor, $other] = User::factory()->count(2)->create();
        $row = [
            'tenant_key' => 0, 'actor_id' => $actor->id, 'fingerprint' => str_repeat('a', 64),
            'recorded_at' => now()->subDays(31),
        ];
        $rows = [];
        for ($i = 0; $i < 501; $i++) {
            $rows[] = $row + ['operation_id' => (string) Str::uuid()];
        }
        foreach (array_chunk($rows, 100) as $batch) {
            DB::table('station_operations')->insert($batch);
        }
        DB::table('station_operations')->insert([
            [...$rows[0], 'tenant_key' => 1, 'recorded_at' => now()->subDays(30)],
            [...$rows[0], 'actor_id' => $other->id, 'recorded_at' => now()->subDays(29)],
            [...$rows[1], 'actor_id' => $other->id, 'recorded_at' => null],
        ]);

        $this->artisan(self::PRUNE)->expectsOutputToContain('station_operations 已清理 501 条')->assertSuccessful();
        $this->assertDatabaseCount('station_operations', 3);
        $this->artisan(self::PRUNE, ['--station-ops-days' => 29])->assertSuccessful();
        $this->assertDatabaseCount('station_operations', 2);
        $this->assertDatabaseHas('station_operations', ['operation_id' => $rows[1]['operation_id'], 'recorded_at' => null]);
    }

    public function test_operational_windows_protect_running_syncs_and_require_explicit_audit_retention(): void
    {
        $this->freezeSecond();
        Schema::create('ad_directory_sync_logs', function (Blueprint $table) {
            $table->id();
            $table->timestamp('created_at');
        });
        $order = WorkOrder::factory()->create();
        foreach ([90, 91] as $age) {
            $at = now()->subDays($age);
            DB::table('event_logs')->insert(['event_type' => 'scale_test', 'created_at' => $at]);
            DB::table('ad_directory_sync_logs')->insert(['created_at' => $at]);
            $run = [
                'tenant_key' => 0, 'trigger' => 'manual', 'status' => 'succeeded',
                'started_at' => $at, 'finished_at' => $at, 'created_at' => $at,
            ];
            DB::table('ad_sync_runs')->insert($run);
            DB::table('execution_erp_sync_runs')->insert($run + ['source_scope' => 'all']);
            $scan = now()->subDays($age + 90);
            DB::table('packaging_scan_logs')->insert([
                'work_order_id' => $order->id, 'ean' => 'TEST', 'scanned_at' => $scan, 'created_at' => $scan,
            ]);
            DB::table('audit_logs')->insert(['action' => 'scale_test', 'created_at' => now()->subDays($age + 275)]);
        }
        DB::table('ad_sync_runs')->insert([...$run, 'status' => 'running', 'finished_at' => null]);
        DB::table('execution_erp_sync_runs')->insert([...$run, 'status' => 'running', 'finished_at' => null, 'source_scope' => 'all']);

        $this->artisan(self::PRUNE)->assertSuccessful();
        $this->assertSame(1, DB::table('event_logs')->where('event_type', 'scale_test')->count());
        $this->assertDatabaseCount('packaging_scan_logs', 1);
        $this->assertDatabaseCount('ad_directory_sync_logs', 1);
        $this->assertSame(2, DB::table('audit_logs')->where('action', 'scale_test')->count());
        foreach (['ad_sync_runs', 'execution_erp_sync_runs'] as $table) {
            $this->assertDatabaseCount($table, 2);
            $this->assertDatabaseHas($table, ['status' => 'running']);
        }

        $this->artisan(self::PRUNE, [
            '--event-days' => 89, '--sync-days' => 89, '--scan-days' => 179, '--audit-days' => 365,
        ])->assertSuccessful();
        $this->assertDatabaseMissing('event_logs', ['event_type' => 'scale_test']);
        $this->assertDatabaseCount('packaging_scan_logs', 0);
        $this->assertDatabaseCount('ad_directory_sync_logs', 0);
        foreach (['ad_sync_runs', 'execution_erp_sync_runs'] as $table) {
            $this->assertSame(['running'], DB::table($table)->pluck('status')->all());
        }
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'scale_test')->count());
        $this->assertDatabaseHas('audit_logs', ['action' => 'scale_test', 'created_at' => now()->subDays(365)]);
    }

    public function test_invalid_windows_fail_before_any_deletion(): void
    {
        DB::table('request_logs')->insert([
            'method' => 'GET', 'path' => '/test', 'status' => 200, 'duration_ms' => 1, 'created_at' => now()->subDays(91),
        ]);
        DB::table('audit_logs')->insert(['action' => 'scale_test', 'created_at' => now()->subYears(2)]);
        foreach (['station-ops-days', 'event-days', 'scan-days', 'sync-days', 'audit-days'] as $option) {
            foreach (['-1', '1.5', '1e3', '36501', $option === 'audit-days' ? '364' : '0'] as $bad) {
                $this->artisan(self::PRUNE, ['--'.$option => $bad])->assertExitCode(2);
            }
        }
        $this->assertDatabaseCount('request_logs', 1);
        $this->artisan(self::PRUNE, ['--audit-days' => 0])->assertSuccessful();
        $this->assertDatabaseHas('audit_logs', ['action' => 'scale_test']);
    }

    public function test_stalled_webhooks_respect_ninety_days_and_any_longer_override(): void
    {
        $this->freezeSecond();
        $hook = Webhook::factory()->create();
        foreach ([['delivering', 121], ['pending', 120], ['delivering', 91], ['pending', 90], ['failed', 31], ['success', 30]] as [$status, $age]) {
            WebhookDelivery::factory()->for($hook)->create([
                'status' => $status, 'created_at' => now()->subDays(150), 'updated_at' => now()->subDays($age),
            ]);
        }
        $this->artisan(self::PRUNE, ['--days' => 120])->assertSuccessful();
        $this->assertDatabaseCount('webhook_deliveries', 5);
        $this->artisan(self::PRUNE)->assertSuccessful();
        $this->assertSame(['pending', 'success'], DB::table('webhook_deliveries')->orderBy('id')->pluck('status')->all());
        $this->assertDatabaseHas('webhook_deliveries', ['status' => 'pending', 'updated_at' => now()->subDays(90)]);
    }

    public function test_daily_non_overlapping_token_and_failed_job_pruning_keeps_recent_records(): void
    {
        $events = collect(app(Schedule::class)->events());
        foreach (['sanctum:prune-expired --hours=24', 'queue:prune-failed --hours=720'] as $command) {
            $task = $events->sole(fn ($event) => str_contains((string) $event->command, $command));
            $this->assertTrue($task->withoutOverlapping);
            $this->assertMatchesRegularExpression('/^\d+ \d+ \* \* \*$/', $task->expression);
        }
        $user = User::factory()->create();
        foreach ([23, 25] as $age) {
            $user->createToken('scale-test', expiresAt: now()->subHours($age));
            DB::table('failed_jobs')->insert([
                'uuid' => (string) Str::uuid(), 'connection' => 'database', 'queue' => 'default',
                'payload' => '{}', 'exception' => 'test', 'failed_at' => now()->subHours(696 + $age),
            ]);
        }
        $this->artisan('sanctum:prune-expired', ['--hours' => 24])->assertSuccessful();
        $this->artisan('queue:prune-failed', ['--hours' => 720])->assertSuccessful();
        $this->assertDatabaseCount('personal_access_tokens', 1);
        $this->assertDatabaseCount('failed_jobs', 1);
    }

    public function test_staffing_receipts_replay_until_expiry_and_cleanup_is_scoped(): void
    {
        $this->freezeSecond();
        $this->seed(RolesAndPermissionsSeeder::class);
        $actor = User::factory()->admin()->create(['tenant_id' => null]);
        $actor->givePermissionTo(Permission::findOrCreate(Execution::SUPERVISE, 'web'));
        $line = Line::factory()->create(['tenant_id' => null]);
        $path = '/api/mes/v1/wallboard/staffing';
        $input = ['line_id' => $line->id, 'business_date' => '2026-12-07', 'crew_multiplier' => 1];
        $key = ['Idempotency-Key' => (string) Str::uuid()];
        $created = $this->actingAs($actor)->putJson($path, $input, $key)->assertCreated();
        $receipts = fn () => DB::table('cache')->where('key', 'like', 'mes-staffing-receipt:%');
        $expiry = now()->addDays(30)->timestamp;
        $this->assertSame($expiry, (int) $receipts()->sole()->expiration);
        $this->travel(1)->day();
        $this->putJson($path, $input, $key)->assertCreated()->assertExactJson($created->json());
        $this->assertSame($expiry, (int) $receipts()->sole()->expiration);
        $change = [...$input, 'crew_multiplier' => 2, 'version' => $created->json('data.version')];
        $this->putJson($path, $change, $key)->assertConflict()->assertJsonPath('code', 'IDEMPOTENCY_MISMATCH');

        $receipts()->update(['expiration' => now()->timestamp]);
        $this->putJson($path, $change, $key)->assertOk()->assertJsonPath('data.crew_multiplier', 2);
        $this->assertSame(now()->addDays(30)->timestamp, (int) $receipts()->sole()->expiration);
        DB::table('cache')->insert([
            ['key' => 'mes-staffing-receipt:legacy', 'value' => 'old', 'expiration' => 2147483647],
            ['key' => 'mes-staffing-receipt:expired', 'value' => 'expired', 'expiration' => now()->timestamp],
            ['key' => 'other:expired', 'value' => 'other', 'expiration' => now()->timestamp],
        ]);
        $this->artisan(self::PRUNE)->assertSuccessful();
        $this->assertDatabaseHas('cache', ['key' => 'mes-staffing-receipt:legacy', 'expiration' => now()->addDays(30)->timestamp]);
        $this->assertDatabaseMissing('cache', ['key' => 'mes-staffing-receipt:expired']);
        $this->assertDatabaseHas('cache', ['key' => 'other:expired']);
        $this->travel(31)->days();
        $this->artisan(self::PRUNE)->assertSuccessful();
        $this->assertSame(0, $receipts()->count());
    }

    public function test_full_and_data_backups_keep_business_data_and_pg_restores_all_number_sequences(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $admin = User::factory()->admin()->create(['tenant_id' => null]);
        $order = WorkOrder::factory()->create();
        DB::table('audit_logs')->insert(['action' => 'scale_test']);
        DB::table('event_logs')->insert(['event_type' => 'scale_test']);
        DB::table('pallets')->insert([
            ['work_order_id' => $order->id, 'pallet_no' => 'PAL-009999', 'deleted_at' => now()],
            ['work_order_id' => $order->id, 'pallet_no' => 'PAL-custom', 'deleted_at' => null],
        ]);
        DB::table('unit_cartons')->insert([['carton_no' => 'CTN-012345'], ['carton_no' => 'CTN-external']]);
        $pgsql = DB::getDriverName() === 'pgsql';
        $watermark = now()->addDays(2)->getTimestampMs();
        if ($pgsql) {
            // RESTART is transactional, so the test does not leak sequence changes.
            DB::statement("ALTER SEQUENCE collection_sync_seq RESTART WITH {$watermark}");
            DB::statement("SELECT nextval('collection_sync_seq')");
        }

        $root = $this->isolatedStorage();
        try {
            file_put_contents(storage_path('app/private/probe.txt'), 'original');
            $this->actingAs($admin);
            foreach (['data', 'full'] as $type) {
                $this->post('/settings/backups/'.$type)->assertSessionHas('success')->assertSessionMissing('error');
                $archive = collect(glob(storage_path("app/backups/backup_{$type}_*.zip")))->sole();
                $zip = new ZipArchive;
                $this->assertTrue($zip->open($archive));
                $json = $zip->getFromName('db_backup.json');
                $manifest = json_decode($zip->getFromName('manifest.json'), true, flags: JSON_THROW_ON_ERROR);
                $this->assertSame($type, $manifest['type']);
                $this->assertSame(hash('sha256', $json), $manifest['db_backup_sha256']);
                $this->assertSame($type === 'full' ? 'original' : false, $zip->getFromName('storage_app/private/probe.txt'));
                $zip->close();
                $data = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
                foreach (['station_operations', 'request_logs', 'cache', 'cache_locks', 'sessions', 'jobs', 'migrations'] as $table) {
                    $this->assertArrayNotHasKey($table, $data);
                }
                foreach (['users', 'audit_logs', 'event_logs', 'work_orders', 'pallets', 'unit_cartons'] as $table) {
                    $this->assertNotEmpty($data[$table], $table);
                }
                $this->assertArrayHasKey('packaging_scan_logs', $data);
                $this->assertArrayHasKey('webhook_deliveries', $data);
            }

            if ($pgsql) {
                $this->assertGreaterThanOrEqual($watermark, $manifest['collection_sync_seq']);
                DB::statement('ALTER SEQUENCE pallets_pallet_no_seq RESTART WITH 1');
                DB::statement('ALTER SEQUENCE unit_cartons_carton_no_seq RESTART WITH 1');
                DB::statement('ALTER SEQUENCE collection_sync_seq RESTART WITH 1');
                DB::table('unit_cartons')->delete();
                DB::table('pallets')->delete();
                file_put_contents(storage_path('app/private/probe.txt'), 'changed');
                $this->postJson('/settings/backups/restore/'.basename($archive))->assertOk()->assertJsonPath('success', true);
                $this->assertSame('original', file_get_contents(storage_path('app/private/probe.txt')));
                $this->assertDatabaseHas('audit_logs', ['action' => 'scale_test']);
                $this->assertDatabaseHas('audit_logs', ['action' => 'backup_restore']);
                $this->assertGreaterThan($watermark, CollectionBroadcaster::nextSequence());
                $this->assertSame('PAL-010000', Pallet::create(['work_order_id' => $order->id])->pallet_no);
                $this->assertSame('CTN-012346', UnitCarton::create(['work_order_id' => $order->id])->carton_no);
            } else {
                $this->assertArrayHasKey('collection_sync_sequences', $data);
                $this->assertSame(0, $manifest['collection_sync_seq']);
            }
        } finally {
            File::deleteDirectory($root);
        }
    }

    public function test_oversized_archives_fail_in_chinese_before_restore_or_publication(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $admin = User::factory()->admin()->create(['tenant_id' => null]);
        $root = $this->isolatedStorage();
        try {
            // A sparse file exercises the quota without allocating or compressing 4 GiB.
            $file = fopen(storage_path('app/private/oversized.bin'), 'w');
            $this->assertTrue(ftruncate($file, 4 * 1024 ** 3 + 1));
            fclose($file);
            $this->actingAs($admin)->post('/settings/backups/full')
                ->assertSessionHas('error', fn ($message) => str_contains($message, '备份超过还原上限'));
            $this->assertSame([], glob(storage_path('app/backups/*.zip')));

            $this->mock(SafeZipExtractor::class)->shouldReceive('extract')->once()
                ->withArgs(function ($source, $target, $options) {
                    $this->assertSame(4 * 1024 ** 3, $options['max_file_bytes']);
                    $this->assertSame(8 * 1024 ** 3, $options['max_total_bytes']);
                    $this->assertSame(50000, $options['max_files']);

                    return true;
                })->andThrow(new \RuntimeException('ZIP archive exceeds maximum total extracted size limit.'));
            touch(storage_path('app/backups/oversized.zip'));
            $response = $this->postJson('/settings/backups/restore/oversized.zip')->assertStatus(500)->assertJsonPath('success', false);
            $this->assertStringContainsString('备份超过还原上限', $response->json('message'));
            $this->assertDatabaseHas('users', ['id' => $admin->id]);
            $this->assertSame([], glob(storage_path('app/temp_*')));
        } finally {
            File::deleteDirectory($root);
        }
    }

    public function test_worker_log_rotation_handles_startup_and_long_running_processes(): void
    {
        $entrypoint = file_get_contents(base_path('docker-entrypoint.sh'));
        $this->assertStringContainsString('php artisan schedule:work', $entrypoint);
        $this->assertStringNotContainsString('php artisan schedule:run', $entrypoint);
        $this->assertStringNotContainsString('sleep 60', $entrypoint);
        $start = strpos($entrypoint, 'WORKER_LOG_LIMIT=');
        $end = strpos($entrypoint, 'if [ "$IS_PRIMARY"', $start);
        $script = "set -e\n".substr($entrypoint, $start, $end - $start);
        $root = $this->isolatedStorage();
        try {
            $limit = 20 * 1024 ** 2;
            foreach (['scheduler.log' => $limit + 1, 'queue-worker.log' => $limit] as $file => $size) {
                $log = fopen($root.'/'.$file, 'w');
                $this->assertTrue(ftruncate($log, $size));
                fclose($log);
            }
            $script .= "prepare_worker_log scheduler.log\nprepare_worker_log queue-worker.log\n";
            $script .= "printf '%s\\n' '甲' '乙' | write_worker_log queue-worker.log\n";
            (new Process(['sh', '-c', $script], $root))->mustRun();
            $this->assertSame($limit + 1, filesize($root.'/scheduler.log.1'));
            $this->assertSame(0, filesize($root.'/scheduler.log'));
            $this->assertSame($limit + 4, filesize($root.'/queue-worker.log.1'));
            $this->assertSame("乙\n", file_get_contents($root.'/queue-worker.log'));
        } finally {
            File::deleteDirectory($root);
        }
    }

    private function isolatedStorage(): string
    {
        $root = sys_get_temp_dir().'/scale-ops-'.Str::uuid();
        $this->app->useStoragePath($root);
        File::ensureDirectoryExists(storage_path('app/private'));
        File::ensureDirectoryExists(storage_path('app/public'));

        return $root;
    }
}
