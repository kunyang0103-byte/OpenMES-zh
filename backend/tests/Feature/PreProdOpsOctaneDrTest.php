<?php

namespace Tests\Feature;

use App\Http\Controllers\Web\Admin\UpdateController;
use App\Http\Controllers\Web\BackupController;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WorkOrder;
use App\Services\UpdateApplier;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Inertia\Inertia;
use ReflectionMethod;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\TestCase;
use ZipArchive;

class PreProdOpsOctaneDrTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_probe_reports_storage_and_database_failures_without_rendering_html(): void
    {
        $this->get('/up')->assertOk()->assertHeader('Content-Type', 'application/json')
            ->assertJsonPath('checks.database', true)->assertJsonPath('checks.storage', true)
            ->assertDontSee('fonts.bunny.net');
        $storage = storage_path();
        $connection = DB::getDefaultConnection();
        try {
            $this->app->useStoragePath(sys_get_temp_dir().'/missing-'.Str::uuid());
            $this->get('/up')->assertStatus(503)->assertJsonPath('checks.storage', false);
            $this->app->useStoragePath($storage);
            DB::setDefaultConnection('unconfigured_connection');
            $this->get('/up')->assertStatus(503)->assertJsonPath('checks.database', false)
                ->assertJsonPath('checks.storage', true)->assertDontSee('unconfigured_connection');
        } finally {
            DB::setDefaultConnection($connection);
            $this->app->useStoragePath($storage);
        }
    }

    public function test_proxy_allowlist_is_explicit_and_security_headers_cover_api_errors_and_preflight(): void
    {
        Route::get('/ops-proxy', fn (Request $request) => response()->json(['ip' => $request->ip()]));
        $forwarded = ['X-Forwarded-For' => '203.0.113.43'];
        $this->assertSame('127.0.0.1,::1', config('app.trusted_proxies'));
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.9'])->getJson('/ops-proxy', $forwarded)
            ->assertJsonPath('ip', '198.51.100.9');
        $this->withServerVariables(['REMOTE_ADDR' => '::1'])->getJson('/ops-proxy', $forwarded)
            ->assertJsonPath('ip', '203.0.113.43');

        foreach (['' => false, 'none' => false, '*' => true, ' 198.51.100.0/24 , ::1 ' => true] as $list => $trusted) {
            config(['app.trusted_proxies' => $list]);
            $this->app->forgetInstance(Kernel::class);
            $remote = $trusted ? '198.51.100.9' : '127.0.0.1';
            $this->withServerVariables(['REMOTE_ADDR' => $remote])->getJson('/ops-proxy', $forwarded)
                ->assertOk()->assertJsonPath('ip', $trusted ? '203.0.113.43' : $remote);
        }
        $this->getJson('/api/health')->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->getJson('/api/mes/v1/me')->assertUnauthorized()->assertHeader('Referrer-Policy', 'no-referrer');
        $this->withHeaders(['Access-Control-Request-Method' => 'GET'])->options('/api/health')
            ->assertNoContent()->assertHeader('X-Frame-Options', 'SAMEORIGIN');
    }

    public function test_null_bytes_are_rejected_before_trimming_even_for_badges_without_scanning_binary_uploads(): void
    {
        $this->postJson('/api/mes/v1/ops-input', ['nested' => [['code' => "A\0"]]])
            ->assertUnprocessable()->assertJsonPath('ok', false)->assertJsonValidationErrors('nested.0.code');
        $this->postJson('/station-terminal/badge', ['code' => "\0badge"])
            ->assertUnprocessable()->assertJsonValidationErrors('code');
        $this->getJson('/api/health?name=a%00b')->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->postJson('/api/mes/v1/ops-input', ["bad\0key" => 1])->assertUnprocessable();
        Route::post('/ops-upload', fn (Request $request) => response()->json(['value' => $request->input('name')]));
        $this->post('/ops-upload', ['name' => '  正常  ', 'file' => UploadedFile::fake()->createWithContent('a.bin', "a\0b")])
            ->assertOk()->assertJsonPath('value', '正常');
    }

    public function test_inertia_resets_private_history_and_both_shells_receive_the_runtime_key_and_mount(): void
    {
        $this->withoutVite();
        $key = Str::random();
        config(['session.path' => '/factory/', 'reverb.apps.apps.0.key' => $key]);
        foreach (['/operator/ops-history', '/ops-history'] as $path) {
            Route::get($path, fn () => Inertia::render('Error', ['status' => 404]))->middleware('web');
        }
        $private = $this->get('/operator/ops-history')->assertOk();
        $this->assertTrue($private->viewData('page')['encryptHistory']);
        $public = $this->get('/ops-history')->assertOk();
        $this->assertFalse($public->viewData('page')['encryptHistory'] ?? false);
        foreach ([$public, $this->get('/mes')->assertOk()] as $shell) {
            $shell->assertSee('<meta name="reverb-key" content="'.$key.'">', false)
                ->assertSee('/factory/favicon.ico')->assertSee('/factory/manifest.json')
                ->assertDontSee('/factory/factory/');
        }
        $this->view('offline')->assertSee('重试')->assertDontSee('Try again');
    }

    public function test_update_checks_default_off_and_cache_negative_results_until_expiry(): void
    {
        $this->assertFalse(config('app.update_check_enabled'));
        Http::fake(['*' => Http::failedConnection()]);
        Cache::forget(UpdateApplier::CHECK_CACHE_KEY);
        $controller = app(UpdateController::class);
        $local = ['available' => false, 'current' => config('version.current')];
        $this->assertSame($local, $controller->check()->getData(true));
        Http::assertNothingSent();
        config(['app.update_check_enabled' => true]);
        $this->assertSame($local, $controller->check()->getData(true));
        $this->assertSame($local, $controller->check()->getData(true));
        Http::assertSentCount(1);
        $this->assertTrue(Cache::get(UpdateApplier::CHECK_CACHE_KEY)['unreachable']);
        $this->travel(61)->minutes();
        $this->assertSame($local, $controller->check()->getData(true));
        Http::assertSentCount(2);
    }

    public function test_octane_lifecycle_and_container_request_and_worker_limits(): void
    {
        $default = require base_path('vendor/laravel/octane/config/octane.php');
        foreach (['listeners', 'warm', 'flush'] as $key) {
            $this->assertSame($default[$key], config('octane.'.$key));
        }
        $this->assertSame(120, config('octane.max_execution_time'));
        $this->assertStringContainsString('max_request_size: 512', File::get(base_path('.rr.yaml')));
        $compose = File::get(dirname(base_path()).'/docker-compose.yml');
        $this->assertMatchesRegularExpression('/\n  reverb:\n(?:(?!\n  \S).)*backend_storage:\/var\/www\/html\/storage/s', $compose);
        $this->assertStringContainsString('"--memory=220", "--max-time=3600"', $compose);
        $entrypoint = File::get(base_path('docker-entrypoint.sh'));
        $this->assertStringContainsString('--memory=220 --max-time=3600', $entrypoint);
        $this->assertStringContainsString('php artisan schedule:work', $entrypoint);
        $this->assertStringContainsString('kill -TERM "$child"', $entrypoint);
    }

    public function test_entrypoint_forwards_term_to_all_three_processes_and_waits_for_queue_cleanup(): void
    {
        $root = sys_get_temp_dir().'/ops-signals-'.Str::uuid();
        File::ensureDirectoryExists($root.'/storage/logs');
        $entrypoint = File::get(base_path('docker-entrypoint.sh'));
        $script = "set -e\nIS_PRIMARY=1\n".substr($entrypoint, strpos($entrypoint, 'WORKER_LOG_LIMIT='));
        // Exercise just the real supervision code with local stand-ins for
        // artisan commands. No server, migrations or real jobs are started.
        File::put($root.'/php', <<<'SH'
            #!/bin/sh
            finish() {
                if [ "$2" = queue:work ]; then sleep 0.2; fi
                touch "finished.$2"
                exit 0
            }
            trap 'finish "$@"' TERM
            touch "started.$2"
            for i in $(seq 1 100); do sleep 0.1; done
            exit 1
            SH);
        chmod($root.'/php', 0755);
        $process = new Process(['sh', '-c', $script, 'entrypoint', 'php', 'artisan', 'octane:start'], $root, [
            'PATH' => $root.PATH_SEPARATOR.getenv('PATH'),
            'TMPDIR' => $root,
        ], timeout: 8);
        try {
            $process->start();
            $deadline = microtime(true) + 4;
            while ($process->isRunning() && count(glob($root.'/started.*')) < 3 && microtime(true) < $deadline) {
                usleep(20000);
            }
            $this->assertCount(3, glob($root.'/started.*'), $process->getErrorOutput());
            $process->signal(15);
            $this->assertSame(0, $process->wait(), $process->getErrorOutput());
            foreach (['queue:work', 'schedule:work', 'octane:start'] as $command) {
                $this->assertFileExists($root.'/finished.'.$command);
            }
        } finally {
            $process->stop(1);
            File::deleteDirectory($root);
        }
    }

    public function test_global_numbering_is_unique_per_tenant_and_purpose_and_round_trips_without_merging_live_counters(): void
    {
        $migration = require database_path('migrations/2026_12_30_110000_add_global_lot_sequence_unique_index.php');
        $row = ['name' => '批号', 'prefix' => 'L', 'purpose' => 'lot'];
        $insert = fn (array $data) => DB::table('lot_sequences')->insertOrIgnore($data);
        $this->assertSame(1, $insert($row));
        $this->assertSame(0, $insert($row));
        $tenant = Tenant::factory()->create();
        $this->assertSame(1, $insert($row + ['tenant_id' => $tenant->id]));
        $this->assertSame(0, $insert($row + ['tenant_id' => $tenant->id]));
        $this->assertSame(1, $insert(['purpose' => 'unit_serial'] + $row));
        $this->assertSame(1, $insert($row + ['deleted_at' => now()]));

        $migration->down();
        $this->assertSame(1, $insert(['prefix' => 'D'] + $row));
        $this->assertThrows(fn () => $migration->up(), RuntimeException::class, '同一租户和用途存在多条有效的全局发号规则，请核对已发号码并合并规则后重新迁移。');
        $this->assertDatabaseHas('lot_sequences', ['prefix' => 'D']);
        DB::table('lot_sequences')->where('prefix', 'D')->delete();
        $migration->up();
        $this->assertSame(0, $insert($row));
    }

    public function test_restore_filters_removed_and_generated_columns_without_shifting_heterogeneous_rows(): void
    {
        $insert = new ReflectionMethod(BackupController::class, 'bulkInsertSafe');
        $insert->invoke(app(BackupController::class), 'lot_sequences', [
            ['name' => '甲', 'prefix' => 'A', 'obsolete' => '旧字段', 'next_number' => 40, 'purpose' => 'lot'],
            ['name' => '乙', 'suffix' => 'Z', 'prefix' => 'B', 'purpose' => 'work_order'],
        ], ['next_number']);
        $this->assertDatabaseHas('lot_sequences', ['name' => '甲', 'prefix' => 'A', 'next_number' => 1]);
        $this->assertDatabaseHas('lot_sequences', ['name' => '乙', 'prefix' => 'B', 'suffix' => 'Z']);
    }

    public function test_restore_stages_only_verified_non_hidden_files_in_permitted_directories(): void
    {
        $root = sys_get_temp_dir().'/ops-manifest-'.Str::uuid();
        $archive = $root.'/archive';
        $staging = $root.'/staging';
        try {
            File::ensureDirectoryExists($archive.'/storage_app/modules/demo');
            $json = $archive.'/db_backup.json';
            File::put($json, '{}');
            $files = [];
            foreach (['.app_key', 'modules/.hidden', 'modules/demo/file.txt'] as $name) {
                $relative = 'storage_app/'.$name;
                File::put($archive.'/'.$relative, Str::random());
                $files[$relative] = hash_file('sha256', $archive.'/'.$relative);
            }
            File::put($archive.'/storage_app/modules/unlisted.txt', Str::random());
            File::put($archive.'/manifest.json', json_encode([
                'format_version' => 1,
                'type' => 'full',
                'app_version' => config('version.current'),
                'db_backup_sha256' => hash_file('sha256', $json),
                'files' => $files,
            ], JSON_THROW_ON_ERROR));
            $validate = new ReflectionMethod(BackupController::class, 'validateBackupManifest');
            $this->assertSame(0, $validate->invoke(app(BackupController::class), $archive, $json, $staging));
            $this->assertFileExists($staging.'/modules/demo/file.txt');
            $this->assertFileDoesNotExist($staging.'/.app_key');
            $this->assertFileDoesNotExist($staging.'/modules/.hidden');
            $this->assertFileDoesNotExist($staging.'/modules/unlisted.txt');
        } finally {
            File::deleteDirectory($root);
        }
    }

    public function test_full_archive_omits_hidden_paths_and_restores_foreign_keys_modules_sessions_and_sequences_on_postgres(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $admin = User::factory()->admin()->create(['tenant_id' => null]);
        $this->actingAs($admin);
        $storage = storage_path();
        $root = sys_get_temp_dir().'/ops-backup-'.Str::uuid();
        $this->app->useStoragePath($root);
        try {
            File::ensureDirectoryExists(storage_path('app/private/.hidden'));
            File::ensureDirectoryExists(storage_path('app/modules/demo'));
            foreach (['.app_key', '.app_key.partial', 'private/.hidden/nested', 'private/.env'] as $file) {
                File::put(storage_path('app/'.$file), Str::random());
            }
            File::put(storage_path('app/modules/demo/probe.txt'), '原始模块');
            File::put(storage_path('app/private/probe.txt'), '原始文件');
            DB::table('sessions')->insert(['id' => Str::random(40), 'payload' => '', 'last_activity' => time()]);
            $pgsql = DB::getDriverName() === 'pgsql';
            if ($pgsql) {
                $this->prepareRestoreGraph();
            }

            $this->post('/settings/backups/full')->assertSessionHas('success')->assertSessionMissing('error');
            $path = collect(glob(storage_path('app/backups/backup_full_*.zip')))->sole();
            $zip = new ZipArchive;
            $this->assertTrue($zip->open($path));
            $manifest = json_decode($zip->getFromName('manifest.json'), true, flags: JSON_THROW_ON_ERROR);
            $data = json_decode($zip->getFromName('db_backup.json'), true, flags: JSON_THROW_ON_ERROR);
            $this->assertArrayNotHasKey('sessions', $data);
            $this->assertCount(2, $manifest['files']);
            $this->assertSame(4, $zip->numFiles);
            $this->assertFalse($zip->locateName('storage_app/.app_key'));
            $this->assertSame('原始模块', $zip->getFromName('storage_app/modules/demo/probe.txt'));
            $this->assertSame('原始文件', $zip->getFromName('storage_app/private/probe.txt'));
            $zip->close();
            if ($pgsql) {
                $this->assertGreaterThanOrEqual(8000, $manifest['collection_sync_seq']);
                $this->verifyPostgresRestore($path, $admin, $manifest['collection_sync_seq']);
            } else {
                $this->assertSame(0, $manifest['collection_sync_seq']);
                $this->assertArrayHasKey('collection_sync_sequences', $data);
            }
        } finally {
            $this->app->useStoragePath($storage);
            File::deleteDirectory($root);
        }
    }

    private function prepareRestoreGraph(): void
    {
        // The child sorts before its parent in the archive. Both a self FK and
        // a nullable reverse edge must be filled after the initial inserts.
        DB::statement('CREATE TABLE ops_z_parent (id bigserial PRIMARY KEY, parent_id bigint REFERENCES ops_z_parent(id), child_id bigint)');
        DB::statement('CREATE TABLE ops_a_child (id bigserial PRIMARY KEY, parent_id bigint NOT NULL REFERENCES ops_z_parent(id),
            obsolete text, derived bigint GENERATED ALWAYS AS (parent_id + 1) STORED)');
        DB::statement('ALTER TABLE ops_z_parent ADD FOREIGN KEY (child_id) REFERENCES ops_a_child(id)');
        DB::statement('CREATE TABLE ops_empty (id bigserial PRIMARY KEY)');
        DB::table('ops_z_parent')->insert(['id' => 17]);
        DB::table('ops_z_parent')->insert(['id' => 20, 'parent_id' => 17]);
        DB::table('ops_a_child')->insert(['id' => 31, 'parent_id' => 20, 'obsolete' => '旧版']);
        DB::table('ops_z_parent')->where('id', 17)->update(['child_id' => 31]);
        $order = WorkOrder::factory()->create();
        DB::table('pallets')->insert(['pallet_no' => 'PAL-009999', 'work_order_id' => $order->id]);
        DB::table('unit_cartons')->insert(['carton_no' => 'CTN-012345']);
        // RESTART keeps test sequence changes inside RefreshDatabase's transaction.
        DB::statement('ALTER SEQUENCE collection_sync_seq RESTART WITH 8000');
        DB::statement("SELECT nextval('collection_sync_seq')");
        DB::statement('ALTER SEQUENCE pallets_pallet_no_seq RESTART WITH 1');
        DB::statement('ALTER SEQUENCE unit_cartons_carton_no_seq RESTART WITH 1');
    }

    private function verifyPostgresRestore(string $path, User $admin, int $watermark): void
    {
        DB::statement('ALTER TABLE ops_a_child DROP COLUMN obsolete');
        DB::statement('ALTER SEQUENCE collection_sync_seq RESTART WITH 1');
        DB::table('ops_empty')->insert(['id' => 5]);
        DB::table('ops_z_parent')->update(['child_id' => null, 'parent_id' => null]);
        DB::table('ops_a_child')->delete();
        // Fail after swapping the first directory. Neither the new rows nor
        // the first tree may survive a failure publishing the second tree.
        File::put(storage_path('app/private/probe.txt'), '还原前');
        File::deleteDirectory(storage_path('app/modules'));
        File::put(storage_path('app/modules'), '目录被占用');
        $restore = '/settings/backups/restore/'.basename($path);
        $this->postJson($restore)->assertStatus(500)->assertJsonPath('success', false)
            ->assertJsonFragment(['message' => __('Restore error: ').'还原目标必须是存储卷内的普通目录。']);
        $this->assertDatabaseHas('ops_empty', ['id' => 5]);
        $this->assertDatabaseCount('ops_a_child', 0);
        $this->assertAuthenticatedAs($admin);
        $this->assertSame('还原前', File::get(storage_path('app/private/probe.txt')));
        File::delete(storage_path('app/modules'));
        File::ensureDirectoryExists(storage_path('app/modules/demo'));
        File::put(storage_path('app/modules/demo/probe.txt'), '改动');
        $key = Str::random();
        File::put(storage_path('app/.app_key'), $key);
        Cache::put('ops-stale-data', true);
        $bypasses = [];
        DB::listen(function (QueryExecuted $event) use (&$bypasses) {
            if (preg_match('/disable trigger|session_replication_role/i', $event->sql)) {
                $bypasses[] = $event->sql;
            }
        });
        $this->postJson($restore)->assertOk()->assertJsonPath('success', true);
        $this->assertSame([], $bypasses);
        $this->assertGuest();
        $this->assertDatabaseCount('sessions', 0);
        $this->assertDatabaseHas('users', ['id' => $admin->id, 'remember_token' => null]);
        $this->assertFalse(Cache::has('ops-stale-data'));
        $this->assertDatabaseHas('ops_z_parent', ['id' => 17, 'child_id' => 31]);
        $this->assertDatabaseHas('ops_z_parent', ['id' => 20, 'parent_id' => 17]);
        $this->assertDatabaseHas('ops_a_child', ['id' => 31, 'parent_id' => 20, 'derived' => 21]);
        $this->assertSame('原始文件', File::get(storage_path('app/private/probe.txt')));
        $this->assertSame('原始模块', File::get(storage_path('app/modules/demo/probe.txt')));
        $this->assertSame($key, File::get(storage_path('app/.app_key')));
        $this->assertSame(1, (int) DB::scalar("SELECT nextval('ops_empty_id_seq')"));
        $this->assertSame(32, (int) DB::scalar("SELECT nextval('ops_a_child_id_seq')"));
        $this->assertSame(10000, (int) DB::scalar("SELECT nextval('pallets_pallet_no_seq')"));
        $this->assertSame(12346, (int) DB::scalar("SELECT nextval('unit_cartons_carton_no_seq')"));
        $this->assertGreaterThanOrEqual($watermark + 1000, (int) DB::scalar('SELECT last_value FROM collection_sync_seq'));

        DB::table('pallets')->delete();
        DB::table('unit_cartons')->delete();
        $current = (int) DB::scalar('SELECT last_value FROM collection_sync_seq');
        (new ReflectionMethod(BackupController::class, 'alignStandaloneSequences'))->invoke(app(BackupController::class), 1);
        $this->assertSame($current + 1000, (int) DB::scalar('SELECT last_value FROM collection_sync_seq'));
        $this->assertSame(1, (int) DB::scalar("SELECT nextval('pallets_pallet_no_seq')"));
        $this->assertSame(1, (int) DB::scalar("SELECT nextval('unit_cartons_carton_no_seq')"));
    }
}
