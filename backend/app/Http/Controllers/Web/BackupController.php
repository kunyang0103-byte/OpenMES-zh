<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureStandaloneAdmin;
use App\Http\Requests\ResetSystemRequest;
use App\Http\Requests\UploadBackupRequest;
use App\Models\AuditLog;
use App\Models\Tenant;
use App\Models\User;
use App\Support\SafeZipExtractor;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

class BackupController extends Controller implements HasMiddleware
{
    private const TRANSIENT_TABLES = [
        'station_operations', 'request_logs', 'cache', 'cache_locks', 'sessions', 'jobs',
    ];

    // Creation and extraction must accept the same uncompressed archive.
    private const RESTORE_LIMITS = [
        'max_files' => 50000,
        'max_file_bytes' => 4 * 1024 ** 3,
        'max_total_bytes' => 8 * 1024 ** 3,
    ];

    private const SIZE_ERROR = '备份超过还原上限（最多 50000 项、单个文件 4 GiB、解压总量 8 GiB）。请归档历史数据或改用数据库原生备份工具。';

    private const MAX_JSON_BYTES = 16 * 1024 ** 2;

    public static function middleware(): array
    {
        return [EnsureStandaloneAdmin::class];
    }

    private function getBackupsDir(): string
    {
        $dir = storage_path('app/backups');
        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        return $dir;
    }

    /**
     * Create a full backup (database + uploads).
     */
    public function createFullBackup(Request $request)
    {
        try {
            $filename = $this->runBackupInternal(false);

            AuditLog::create([
                'user_id' => $request->user()->id,
                'entity_type' => null,
                'entity_id' => null,
                'action' => 'backup_create_full',
                'after_state' => ['filename' => $filename],
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);

            return redirect()->route('settings.system', ['tab' => 'data'])
                ->with('success', __('Full website backup created successfully.').$this->uploadSizeNotice($filename));
        } catch (\Exception $e) {
            return redirect()->route('settings.system', ['tab' => 'data'])->with('error', __('Error creating backup: ').$e->getMessage());
        }
    }

    /**
     * Create a data-only backup.
     */
    public function createDataBackup(Request $request)
    {
        try {
            $filename = $this->runBackupInternal(true);

            AuditLog::create([
                'user_id' => $request->user()->id,
                'entity_type' => null,
                'entity_id' => null,
                'action' => 'backup_create_data',
                'after_state' => ['filename' => $filename],
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);

            return redirect()->route('settings.system', ['tab' => 'data'])
                ->with('success', __('Data backup created successfully.').$this->uploadSizeNotice($filename));
        } catch (\Exception $e) {
            return redirect()->route('settings.system', ['tab' => 'data'])->with('error', __('Error creating data backup: ').$e->getMessage());
        }
    }

    /**
     * Upload a backup file.
     */
    public function uploadBackup(UploadBackupRequest $request)
    {
        try {
            $file = $request->file('backup_file');
            $backupsDir = $this->getBackupsDir();

            $safeName = 'uploaded_'.date('Ymd_His').'_'.preg_replace('/[^a-zA-Z0-9_.-]/', '', $file->getClientOriginalName());
            $file->move($backupsDir, $safeName);

            AuditLog::create([
                'user_id' => $request->user()?->id,
                'entity_type' => null,
                'entity_id' => null,
                'action' => 'backup_upload',
                'after_state' => ['filename' => $safeName],
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);

            if ($request->wantsJson() || $request->ajax()) {
                return response()->json([
                    'success' => true,
                    'filename' => $safeName,
                    'message' => __('Backup file uploaded successfully.'),
                ]);
            }

            return redirect()->route('settings.system', ['tab' => 'data'])->with('success', __('Backup file uploaded successfully.'));
        } catch (\Exception $e) {
            if ($request->wantsJson() || $request->ajax()) {
                return response()->json([
                    'success' => false,
                    'message' => __('Error uploading backup: ').$e->getMessage(),
                ], 500);
            }

            return redirect()->route('settings.system', ['tab' => 'data'])->with('error', __('Error uploading backup: ').$e->getMessage());
        }
    }

    /**
     * Download a backup.
     */
    public function downloadBackup(Request $request, string $filename)
    {
        $filePath = $this->resolveBackupPath($filename);
        if ($filePath === null) {
            abort(400, __('Invalid path.'));
        }

        if (! file_exists($filePath)) {
            abort(404, __('Backup file not found.'));
        }

        return response()->download($filePath, basename($filePath));
    }

    /**
     * Delete a backup.
     */
    public function deleteBackup(Request $request, string $filename)
    {
        $filePath = $this->resolveBackupPath($filename);
        if ($filePath === null) {
            return redirect()->route('settings.system', ['tab' => 'data'])->with('error', __('Invalid path.'));
        }

        if (! file_exists($filePath)) {
            return redirect()->route('settings.system', ['tab' => 'data'])->with('error', __('Backup file not found.'));
        }

        unlink($filePath);

        AuditLog::create([
            'tenant_id' => $request->user()?->tenant_id,
            'user_id' => $request->user()->id,
            'entity_type' => null,
            'entity_id' => null,
            'action' => 'backup_delete',
            'before_state' => ['filename' => basename($filePath)],
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return redirect()->route('settings.system', ['tab' => 'data'])->with('success', __('Backup deleted successfully.'));
    }

    /**
     * Restore from a backup file (Streaming parse).
     */
    public function restoreBackup(Request $request, string $filename)
    {
        $filePath = $this->resolveBackupPath($filename);
        if ($filePath === null) {
            return redirect()->route('settings.system', ['tab' => 'data'])->with('error', __('Invalid path.'));
        }

        if (! file_exists($filePath)) {
            return redirect()->route('settings.system', ['tab' => 'data'])->with('error', __('Backup file not found.'));
        }

        $tempDir = storage_path('app/temp_restore_'.bin2hex(random_bytes(12)));
        $archive = $tempDir.'/archive';
        $staging = $tempDir.'/staging';
        mkdir($tempDir, 0700, true);

        // Capture request details before logout/restore
        $userId = $request->user()?->id;
        $tenantId = $request->user()?->tenant_id;
        $ipAddress = $request->ip();
        $userAgent = $request->userAgent();

        $restored = false;

        try {
            // Safely extract the Zip with streaming quotas, Zip-Slip, and symlink checks
            try {
                app(SafeZipExtractor::class)->extract($filePath, $archive, self::RESTORE_LIMITS);
            } catch (\RuntimeException $e) {
                if (str_contains($e->getMessage(), 'exceeds maximum')) {
                    throw new \RuntimeException(self::SIZE_ERROR, previous: $e);
                }

                throw new \RuntimeException('备份压缩包无效或无法解压，请核对文件和存储空间。', previous: $e);
            }

            $jsonPath = $archive.'/db_backup.json';
            if (! file_exists($jsonPath)) {
                throw new \Exception(__('Backup file does not contain database data (missing db_backup.json).'));
            }

            $syncWatermark = $this->validateBackupManifest($archive, $jsonPath, $staging);

            $handle = fopen($jsonPath, 'rb');
            if (! $handle) {
                throw new \RuntimeException('无法读取备份中的数据库文件。');
            }
            $swapped = [];
            try {
                $sections = $this->indexBackup($handle);
                $this->restoreDatabase($handle, $sections, $syncWatermark, function () use ($staging, &$swapped) {
                    $this->publishStorage($staging, $swapped);
                });
                $restored = true;
            } catch (\Throwable $error) {
                // Keep any unrecovered original outside the temporary tree.
                foreach (array_reverse($swapped, true) as $destination => $previous) {
                    if (is_dir($destination)) {
                        rename($destination, $staging.'/'.basename($destination));
                    }
                    if ($previous !== null) {
                        rename($previous, $destination);
                    }
                }

                throw $error;
            } finally {
                fclose($handle);
            }

            // No identity from the old database should survive a successful restore.
            auth()->logoutCurrentDevice();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
            Cache::flush();
            // Spatie registers its console command only when running in console.
            if (isset(Artisan::all()['permission:cache-reset'])) {
                Artisan::call('permission:cache-reset');
            } else {
                app(PermissionRegistrar::class)->forgetCachedPermissions();
            }

            foreach ($swapped as $previous) {
                if ($previous !== null) {
                    File::deleteDirectory($previous);
                }
            }

            // Log activity. The restored data may not contain the user who ran
            // the restore (a backup from another install, or one taken before
            // the account existed), and audit_logs.user_id is a foreign key — so
            // keep the id only when it still exists, as resetSystem() does.
            AuditLog::create([
                'tenant_id' => ($tenantId && Tenant::whereKey($tenantId)->exists()) ? $tenantId : null,
                'user_id' => User::where('id', $userId)->exists() ? $userId : null,
                'entity_type' => null,
                'entity_id' => null,
                'action' => 'backup_restore',
                'after_state' => ['filename' => basename($filePath), 'initiating_user_id' => $userId],
                'ip_address' => $ipAddress,
                'user_agent' => $userAgent,
            ]);

            if ($request->wantsJson() || $request->ajax()) {
                return response()->json([
                    'success' => true,
                    'message' => __('System restored successfully.'),
                ]);
            }

            return redirect('/')->with('success', __('System restored successfully.'));
        } catch (\Throwable $e) {
            // A failed INSERT exception contains bindings, possibly entire
            // account records. Do not echo SQL or local file paths to the UI.
            $message = match (true) {
                $restored => '备份数据已还原，后续会话、缓存清理或审计记录失败。请联系管理员检查，勿重复还原。',
                $e instanceof \PDOException => '数据库还原失败，请核对备份与目标数据库的表结构、约束和权限。',
                $e instanceof \ErrorException => '还原文件操作失败，请检查存储空间及目录权限。',
                $e instanceof \JsonException => '数据库备份中的记录格式错误，已取消还原。',
                default => __('Restore error: ').$e->getMessage(),
            };
            if ($request->wantsJson() || $request->ajax()) {
                return response()->json([
                    'success' => false,
                    'message' => $message,
                ], 500);
            }

            return redirect()->route('settings.system', ['tab' => 'data'])->with('error', $message);
        } finally {
            // Clean up tempDir
            File::deleteDirectory($tempDir);
        }
    }

    /**
     * Version 1 has one object per line. Index the offsets only, so old archives
     * can be replayed in a different order without materializing whole tables.
     *
     * @return array<string, int> offsets of non-empty tables
     */
    private function indexBackup($handle): array
    {
        $sections = [];
        $table = null;
        $opened = $closed = false;
        while (($line = $this->backupLine($handle)) !== null) {
            if ($line === '') {
                continue;
            }
            if (! $opened && $line === '{') {
                $opened = true;
            } elseif ($opened && ! $closed && $table === null && $line === '}') {
                $closed = true;
            } elseif ($opened && ! $closed && $table === null && preg_match('/^"([^"]+)"\s*:\s*\[$/', $line, $matches)
                && ! array_key_exists($matches[1], $sections)) {
                $table = $matches[1];
                $sections[$table] = null;
                $offset = ftell($handle);
            } elseif ($table !== null && ($line === ']' || $line === '],')) {
                $table = null;
            } elseif ($table !== null && str_starts_with($line, '{')) {
                $sections[$table] = $offset;
            } else {
                throw new \RuntimeException('数据库备份格式错误，已取消还原。');
            }
        }
        if (! $closed || ! isset($sections['users'])) {
            throw new \RuntimeException('数据库备份不完整或缺少用户记录，已取消还原。');
        }

        return array_filter($sections, 'is_int');
    }

    private function backupLine($handle): ?string
    {
        $line = stream_get_line($handle, self::MAX_JSON_BYTES + 1, "\n");
        if ($line === false) {
            if (! feof($handle)) {
                throw new \RuntimeException('数据库备份读取失败，已取消还原。');
            }

            return null;
        }
        if (strlen($line) > self::MAX_JSON_BYTES) {
            throw new \RuntimeException('数据库备份单行超过 16 MiB，无法安全还原。');
        }

        return trim($line);
    }

    private function restoreBatches($handle, int $offset): iterable
    {
        if (fseek($handle, $offset) !== 0) {
            throw new \RuntimeException('无法定位备份数据，已取消还原。');
        }
        $rows = [];
        $bytes = 0;
        while (($line = $this->backupLine($handle)) !== null) {
            if ($line === ']' || $line === '],') {
                if ($rows) {
                    yield $rows;
                }

                return;
            }
            if ($line === '') {
                continue;
            }
            $rows[] = json_decode(str_ends_with($line, ',') ? substr($line, 0, -1) : $line, true, flags: JSON_THROW_ON_ERROR);
            $bytes += strlen($line);
            if (count($rows) >= 100 || $bytes >= 4 * 1024 ** 2) {
                yield $rows;
                $rows = [];
                $bytes = 0;
            }
        }

        throw new \RuntimeException('数据库备份读取不完整，已取消还原。');
    }

    private function restoreDatabase($handle, array $sections, int $syncWatermark, callable $publishFiles): void
    {
        // Include sessions and transient tables in TRUNCATE, never in INSERT.
        $tables = array_values(array_diff(Schema::getTableListing('public', false), ['migrations']));
        $restore = array_values(array_diff(array_intersect($tables, array_keys($sections)), self::TRANSIENT_TABLES));
        if (! in_array('users', $restore, true)) {
            throw new \RuntimeException('目标数据库缺少用户表，无法还原。');
        }

        DB::transaction(function () use ($handle, $tables, $restore, $sections, $syncWatermark, $publishFiles) {
            $quoted = array_map($this->quoteIdentifier(...), $tables);
            DB::statement('TRUNCATE TABLE '.implode(', ', $quoted).' RESTART IDENTITY');
            [$order, $deferred, $replica] = $this->restoreOrder($restore);
            $generated = collect(DB::select("SELECT table_name, column_name FROM information_schema.columns
                WHERE table_schema = 'public' AND is_generated = 'ALWAYS'"))
                ->groupBy('table_name')->map(fn ($columns) => $columns->pluck('column_name')->all());

            $legacyIssueRows = false;
            foreach ($order as $table) {
                $columns = Schema::getColumnListing($table);
                if (isset($replica[$table])) {
                    DB::statement("SET LOCAL session_replication_role = 'replica'");
                }
                foreach ($this->restoreBatches($handle, $sections[$table]) as $rows) {
                    if ($table === 'issues' && ! array_key_exists('blocks_work_order', $rows[0])) {
                        $legacyIssueRows = true;
                    }
                    $this->bulkInsertSafe($table, $rows, $generated[$table] ?? [], $columns, $deferred[$table] ?? []);
                }
                if (isset($replica[$table])) {
                    DB::statement("SET LOCAL session_replication_role = 'origin'");
                }
            }
            foreach ($deferred as $table => $columns) {
                $this->restoreReferences($table, $columns, $this->restoreBatches($handle, $sections[$table]));
            }
            foreach ($replica as $table => $keys) {
                $this->verifyReferences($table, $keys);
            }

            if ($legacyIssueRows) {
                DB::table('issues')
                    ->whereIn('issue_type_id', DB::table('issue_types')->where('is_blocking', true)->select('id'))
                    ->update(['blocks_work_order' => true]);
            }
            DB::table('users')->whereNotNull('remember_token')->update(['remember_token' => null]);

            // Only synchronize owned serials after all data has passed validation.
            $serials = DB::select("SELECT table_name, pg_get_serial_sequence(quote_ident(table_name), 'id') AS seq
                FROM information_schema.columns WHERE table_schema = 'public' AND column_name = 'id'");
            foreach ($serials as $serial) {
                if ($serial->seq && in_array($serial->table_name, $tables, true)) {
                    $table = $this->quoteIdentifier($serial->table_name);
                    DB::statement("SELECT setval(?, GREATEST(MAX(id), 1), COALESCE(MAX(id), 0) > 0) FROM {$table}", [$serial->seq]);
                }
            }
            $publishFiles();
            $this->alignStandaloneSequences($syncWatermark);
        });
    }

    /**
     * Remove parents before children. If no node is ready, follow one chain
     * until it repeats and break only an edge in that cycle (including self FKs).
     *
     * @return array{list<string>, array<string, list<string>>, array<string, list<object>>}
     */
    private function restoreOrder(array $tables): array
    {
        $keys = DB::select(<<<'SQL'
            SELECT DISTINCT tc.table_name, kcu.column_name, ccu.table_name AS parent_table,
                ccu.column_name AS parent_column, col.is_nullable
            FROM information_schema.table_constraints tc
            JOIN information_schema.key_column_usage kcu
                USING (constraint_catalog, constraint_schema, constraint_name, table_schema, table_name)
            JOIN information_schema.constraint_column_usage ccu
                ON ccu.constraint_schema = tc.constraint_schema AND ccu.constraint_name = tc.constraint_name
            JOIN information_schema.columns col ON col.table_schema = tc.table_schema
                AND col.table_name = tc.table_name AND col.column_name = kcu.column_name
            WHERE tc.constraint_type = 'FOREIGN KEY' AND tc.table_schema = 'public' AND ccu.table_schema = 'public'
            SQL);
        $pending = array_fill_keys($tables, []);
        $references = [];
        foreach ($keys as $key) {
            $references[$key->table_name][] = $key;
            if (isset($pending[$key->table_name], $pending[$key->parent_table])) {
                $pending[$key->table_name][$key->parent_table][$key->column_name] = $key->is_nullable === 'YES';
            }
        }

        $order = $deferred = $replica = [];
        while ($pending) {
            foreach ($pending as $table => $parents) {
                if (! array_intersect_key($parents, $pending)) {
                    $order[] = $table;
                    unset($pending[$table]);

                    continue 2;
                }
            }

            $chain = [];
            $node = array_key_first($pending);
            while (! isset($chain[$node])) {
                $parent = array_key_first(array_intersect_key($pending[$node], $pending));
                $chain[$node] = $parent;
                $node = $parent;
            }
            $child = $node;
            do {
                $parent = $chain[$child];
                $columns = $pending[$child][$parent];
                if (! in_array(false, $columns, true) && Schema::hasColumn($child, 'id')) {
                    $deferred[$child] = array_merge($deferred[$child] ?? [], array_keys($columns));
                    unset($pending[$child][$parent]);

                    continue 2;
                }
                $child = $parent;
            } while ($child !== $node);

            // Required circular references cannot be set to NULL. Restrict the
            // fallback to one table and validate its FKs before committing.
            if (DB::scalar("SELECT current_setting('is_superuser')") !== 'on') {
                throw new \RuntimeException('备份中存在无法分步写入的非空循环外键，已回滚还原。');
            }
            $replica[$node] = $references[$node];
            $pending[$node] = [];
        }

        return [$order, $deferred, $replica];
    }

    private function restoreReferences(string $table, array $columns, iterable $batches): void
    {
        $foreignKeys = array_flip($columns);
        $fields = array_flip(['id', ...$columns]);
        $assignments = implode(', ', array_map(function ($column) {
            $name = $this->quoteIdentifier($column);

            return "{$name} = src.{$name}";
        }, $columns));
        $target = $this->quoteIdentifier($table);
        foreach ($batches as $rows) {
            $updates = [];
            foreach ($rows as $row) {
                if (array_filter(array_intersect_key($row, $foreignKeys), fn ($value) => $value !== null)) {
                    if (! isset($row['id'])) {
                        throw new \RuntimeException('循环引用记录缺少主键，已取消还原。');
                    }
                    $updates[] = array_intersect_key($row, $fields);
                }
            }
            if ($updates) {
                DB::update("UPDATE {$target} AS dest SET {$assignments}
                    FROM json_populate_recordset(NULL::{$target}, ?::json) AS src WHERE dest.id = src.id",
                    [json_encode($updates, JSON_THROW_ON_ERROR)]);
            }
        }
    }

    private function verifyReferences(string $table, array $keys): void
    {
        foreach ($keys as $key) {
            $child = $this->quoteIdentifier($table);
            $parent = $this->quoteIdentifier($key->parent_table);
            $source = $this->quoteIdentifier($key->column_name);
            $target = $this->quoteIdentifier($key->parent_column);
            if (DB::scalar("SELECT EXISTS (SELECT 1 FROM {$child} c WHERE c.{$source} IS NOT NULL
                AND NOT EXISTS (SELECT 1 FROM {$parent} p WHERE p.{$target} = c.{$source}))")) {
                throw new \RuntimeException('还原数据中的循环外键校验失败，已回滚还原。');
            }
        }
    }

    private function hasSequence(string $name): bool
    {
        return DB::getDriverName() === 'pgsql'
            && DB::selectOne("SELECT oid FROM pg_class WHERE oid = to_regclass(?) AND relkind = 'S'", [$name]) !== null;
    }

    private function alignStandaloneSequences(int $syncWatermark): void
    {
        // These are not owned by an id column. Include deleted rows and all tenants,
        // ignoring custom labels and numeric strings outside the sequence's range.
        foreach ([
            'pallets_pallet_no_seq' => ['pallets', 'pallet_no', 'PAL'],
            'unit_cartons_carton_no_seq' => ['unit_cartons', 'carton_no', 'CTN'],
        ] as $sequence => [$table, $column, $prefix]) {
            if (! $this->hasSequence($sequence) || ! Schema::hasColumn($table, $column)) {
                continue;
            }
            $numbers = DB::table($table)->selectRaw("substring({$column} from '^{$prefix}-([0-9]+)$')::numeric as n");
            $max = DB::query()->fromSub($numbers, 'numbers')->whereBetween('n', [1, PHP_INT_MAX - 1])->max('n');
            DB::statement("SELECT setval('{$sequence}', ?, ?)", [$max ?? 1, $max !== null]);
        }

        if ($this->hasSequence('collection_sync_seq')) {
            // Serialize with the broadcaster and leave a gap for pre-restore clients.
            DB::statement("SELECT pg_advisory_xact_lock(hashtext('collection_sync_seq'))");
            DB::statement("SELECT setval('collection_sync_seq', GREATEST(last_value, ?::bigint) + 1000, true)
                FROM collection_sync_seq", [$syncWatermark]);
        }
    }

    /**
     * Reset the system (Wipe + Seed + Re-create Admin + Delete Uploads).
     */
    public function resetSystem(ResetSystemRequest $request)
    {
        try {
            // Capture request details for logging later before session is invalidated
            $ipAddress = $request->ip();
            $userAgent = $request->userAgent();
            $initiatingUserId = $request->user()?->id;
            $initiatingTenantId = $request->user()?->tenant_id;
            $initiatingUsername = $request->user()?->username;

            // Read via config() (not env()) so the values still resolve once
            // config is cached in production. The reset refuses to run unless
            // all three are explicitly configured — never a predictable default.
            $adminUsername = config('openmmes.admin.username');
            $adminEmail = config('openmmes.admin.email');
            $adminPassword = config('openmmes.admin.password');

            if (empty($adminUsername) || empty($adminEmail) || empty($adminPassword)) {
                throw new \Exception(__('Admin creation failed: ADMIN_USERNAME, ADMIN_EMAIL, or ADMIN_PASSWORD is not configured.'));
            }

            // 1. Log out the user and invalidate session first to prevent session middleware querying the database at the end of the request
            auth()->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            // 2. Purge and reconnect to database to clear any cached plans or connections in Octane/Roadrunner worker
            DB::purge();
            DB::reconnect();

            // 3. Wipe and re-migrate & seed
            Artisan::call('migrate:fresh', ['--force' => true]);
            Artisan::call('db:seed', ['--force' => true]);

            // 4. Reconnect again after migrations to ensure fresh schema states
            DB::purge();
            DB::reconnect();

            // 5. Recreate admin user using explicitly configured values
            $admin = User::create([
                'name' => 'Administrator',
                'username' => $adminUsername,
                'email' => $adminEmail,
                'password' => bcrypt($adminPassword),
                'force_password_change' => false,
                'email_verified_at' => now(),
            ]);
            $admin->assignRole('Admin');

            // 6. Clear uploads/attachments
            $this->clearDirectorySafe(storage_path('app/private'));
            $this->clearDirectorySafe(storage_path('app/public'));

            // 7. Log activity
            AuditLog::create([
                'tenant_id' => ($initiatingTenantId && Tenant::whereKey($initiatingTenantId)->exists()) ? $initiatingTenantId : null,
                'user_id' => User::where('id', $initiatingUserId)->exists() ? $initiatingUserId : null,
                'entity_type' => null,
                'entity_id' => null,
                'action' => 'system_reset',
                'after_state' => [
                    'initiating_user_id' => $initiatingUserId,
                    'initiating_username' => $initiatingUsername,
                ],
                'ip_address' => $ipAddress,
                'user_agent' => $userAgent,
            ]);

            if ($request->wantsJson() || $request->ajax()) {
                return response()->json([
                    'success' => true,
                    'message' => __('System has been reset to its initial state. Please log in again using the default Admin account.'),
                ]);
            }

            return redirect('/')->with('success', __('System has been reset to its initial state. Please log in again using the default Admin account.'));
        } catch (\Throwable $e) {
            if ($request->wantsJson() || $request->ajax()) {
                return response()->json([
                    'success' => false,
                    'message' => __('System reset error: ').$e->getMessage(),
                ], 500);
            }

            return redirect()->route('settings.system', ['tab' => 'data'])->with('error', __('System reset error: ').$e->getMessage());
        }
    }

    /**
     * Internal implementation of streaming backup.
     */
    private function runBackupInternal(bool $dataOnly): string
    {
        $tempDir = storage_path('app/temp_backup_'.bin2hex(random_bytes(12)));
        mkdir($tempDir, 0700, true);

        try {
            $jsonPath = $tempDir.'/db_backup.json';
            $handle = fopen($jsonPath, 'w');
            if (! $handle) {
                throw new \Exception(__('Could not create db_backup.json.'));
            }

            try {
                DB::transaction(fn () => $this->writeDatabaseBackup($handle));
            } finally {
                fclose($handle);
            }

            // Publish only a complete archive. An over-limit backup must never
            // appear as a successful restore point in the settings page.
            $backupsDir = $this->getBackupsDir();
            $zipName = ($dataOnly ? 'backup_data_' : 'backup_full_').date('Ymd_His').'.zip';
            $zipPath = $tempDir.'/'.$zipName;

            $zip = new \ZipArchive;
            if ($zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
                throw new \Exception(__('Could not create backup zip file.'));
            }

            // Add database json
            $bytes = filesize($jsonPath);
            if (! $zip->addFile($jsonPath, 'db_backup.json')) {
                throw new \RuntimeException('无法将数据库文件写入备份。');
            }

            $fileChecksums = [];
            // Add storage files recursively if not dataOnly
            if (! $dataOnly) {
                $storageAppPath = storage_path('app');
                $fileChecksums = $this->addDirectoryToZip($zip, $storageAppPath, 'storage_app', $backupsDir, $bytes);
            }

            $manifest = [
                'format_version' => 1,
                'app_version' => (string) config('version.current', 'v0.0.0'),
                'type' => $dataOnly ? 'data' : 'full',
                'created_at' => now()->toIso8601String(),
                'collection_sync_seq' => $this->hasSequence('collection_sync_seq')
                    ? (int) DB::scalar('SELECT last_value FROM collection_sync_seq') : 0,
                'checksum_algo' => 'sha256',
                'db_backup_sha256' => hash_file('sha256', $jsonPath),
                'files' => $fileChecksums,
            ];
            $json = json_encode($manifest, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            if (strlen($json) > self::MAX_JSON_BYTES) {
                throw new \RuntimeException('备份清单超过 16 MiB，请先归档历史附件。');
            }
            if ($bytes + strlen($json) > self::RESTORE_LIMITS['max_total_bytes']) {
                throw new \RuntimeException(self::SIZE_ERROR);
            }
            if (! $zip->addFromString('manifest.json', $json) || ! $zip->close() || ! rename($zipPath, $backupsDir.'/'.$zipName)) {
                throw new \RuntimeException('备份写入失败，请检查可用磁盘空间和目录权限。');
            }

            return $zipName;
        } finally {
            unset($zip);
            File::deleteDirectory($tempDir);
        }
    }

    private function uploadSizeNotice(string $filename): string
    {
        return filesize($this->getBackupsDir().'/'.$filename) > 500 * 1024 ** 2
            ? ' 备份已超过网页上传上限（500 MiB），请保留服务器上的备份并从备份列表还原。' : '';
    }

    private function writeDatabaseBackup($handle): void
    {
        $pgsql = DB::getDriverName() === 'pgsql';
        if ($pgsql && DB::transactionLevel() === 1) {
            DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        }
        $tables = Schema::getTableListing($pgsql ? 'public' : null, false);
        $tables = array_values(array_diff($tables, ['migrations'], self::TRANSIENT_TABLES));
        $bytes = 0;
        $write = static function (string $data) use ($handle, &$bytes): void {
            $bytes += strlen($data);
            if ($bytes > self::RESTORE_LIMITS['max_file_bytes']) {
                throw new \RuntimeException(self::SIZE_ERROR);
            }
            if (fwrite($handle, $data) !== strlen($data)) {
                throw new \RuntimeException('数据库备份写入失败，请检查可用磁盘空间。');
            }
        };
        $write("{\n");
        foreach ($tables as $index => $table) {
            $write(($index ? ",\n" : '').'  '.json_encode($table, JSON_THROW_ON_ERROR).": [\n");
            $first = true;
            foreach ($this->backupRows($table) as $row) {
                $json = json_encode($row, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                if (strlen($json) + 6 > self::MAX_JSON_BYTES) {
                    throw new \RuntimeException('数据库备份单行超过 16 MiB，请改用数据库原生备份工具。');
                }
                $write(($first ? '' : ",\n").'    '.$json);
                $first = false;
            }
            $write("\n  ]");
        }
        $write("\n}\n");
    }

    private function backupRows(string $table): iterable
    {
        if (DB::getDriverName() !== 'pgsql') {
            yield from DB::table($table)->cursor();

            return;
        }

        // PDO_PGSQL buffers a SELECT even when Laravel iterates it via cursor().
        // Fetch from a server-side cursor so tables without an id also stay bounded.
        DB::statement('DECLARE backup_rows NO SCROLL CURSOR FOR SELECT * FROM '.$this->quoteIdentifier($table));
        while ($rows = DB::select('FETCH FORWARD 100 FROM backup_rows')) {
            yield from $rows;
        }
        DB::statement('CLOSE backup_rows');
    }

    /**
     * @return array<string, string> relative zip path => sha256
     */
    private function addDirectoryToZip(\ZipArchive $zip, string $sourcePath, string $zipPathPrefix, string $excludePath, int &$bytes): array
    {
        if (! is_dir($sourcePath)) {
            return [];
        }

        $sourceReal = realpath($sourcePath);
        if (! $sourceReal) {
            return [];
        }
        $sourcePrefix = rtrim($sourceReal, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR;
        $excludeReal = realpath($excludePath);
        $excludePrefix = $excludeReal ? rtrim($excludeReal, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR : null;

        // Prune hidden directories before descent, including credentials and
        // temporary key files created by the container entrypoint.
        $files = new \RecursiveIteratorIterator(new \RecursiveCallbackFilterIterator(
            new \RecursiveDirectoryIterator($sourceReal, \RecursiveDirectoryIterator::SKIP_DOTS),
            static function (\SplFileInfo $file) use ($excludeReal): bool {
                $basename = $file->getFilename();

                return ! $file->isLink() && ! str_starts_with($basename, '.')
                    && $file->getPathname() !== $excludeReal
                    && ! preg_match('/^temp_(backup|restore)_/', $basename);
            }
        ));

        $checksums = [];
        foreach ($files as $file) {
            if (! $file->isFile()) {
                continue;
            }

            $filePath = $file->getRealPath();
            if ($filePath === false || ! str_starts_with($filePath, $sourcePrefix)) {
                continue;
            }

            // Skip the backups folder (strict boundary with DIRECTORY_SEPARATOR)
            if ($excludeReal !== false && ($filePath === $excludeReal || ($excludePrefix !== null && str_starts_with($filePath, $excludePrefix)))) {
                continue;
            }

            $relativePath = substr($filePath, strlen($sourcePrefix));
            $zipPath = $zipPathPrefix.'/'.str_replace('\\', '/', $relativePath);

            $size = $file->getSize();
            $bytes += $size;
            // Reserve one entry each for db_backup.json and manifest.json.
            if (count($checksums) + 3 > self::RESTORE_LIMITS['max_files']
                || $size > self::RESTORE_LIMITS['max_file_bytes'] || $bytes > self::RESTORE_LIMITS['max_total_bytes']) {
                throw new \RuntimeException(self::SIZE_ERROR);
            }
            $hash = hash_file('sha256', $filePath);
            if ($hash === false || ! $zip->addFile($filePath, $zipPath)) {
                throw new \RuntimeException('附件读取失败，未生成备份。');
            }
            $checksums[$zipPath] = $hash;
        }

        return $checksums;
    }

    private function resolveBackupPath(string $filename): ?string
    {
        if ($filename === '' || basename($filename) !== $filename || str_contains($filename, '..')) {
            return null;
        }

        $baseDir = realpath($this->getBackupsDir());
        if ($baseDir === false) {
            return null;
        }

        $filePath = realpath($baseDir.DIRECTORY_SEPARATOR.$filename);
        if ($filePath === false) {
            return null;
        }

        $basePrefix = rtrim($baseDir, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR;
        if (! str_starts_with($filePath, $basePrefix)) {
            return null;
        }

        return $filePath;
    }

    private function quoteIdentifier(string $identifier): string
    {
        return '"'.str_replace('"', '""', $identifier).'"';
    }

    private function validateBackupManifest(string $tempDir, string $jsonPath, ?string $staging = null): int
    {
        $manifestPath = $tempDir.'/manifest.json';
        if (! is_file($manifestPath)) {
            throw new \Exception(__('Backup archive is missing manifest.json.'));
        }
        if (filesize($manifestPath) > self::MAX_JSON_BYTES) {
            throw new \RuntimeException('备份清单超过 16 MiB，无法安全还原。');
        }

        $manifest = json_decode((string) file_get_contents($manifestPath), true);
        if (! is_array($manifest)) {
            throw new \Exception(__('Backup manifest.json is invalid.'));
        }

        if ((int) ($manifest['format_version'] ?? 0) !== 1) {
            throw new \Exception(__('Unsupported backup format version.'));
        }
        $watermark = $manifest['collection_sync_seq'] ?? 0;
        if (! is_int($watermark) || $watermark < 0 || $watermark >= 9007199254740991 - 1000) {
            throw new \RuntimeException('备份中的实时同步序列值无效。');
        }

        $appVersion = $manifest['app_version'] ?? null;
        if (! is_string($appVersion) || trim($appVersion) === '') {
            throw new \Exception(__('Backup manifest is missing app_version.'));
        }

        $currentVersion = (string) config('version.current', 'v0.0.0');
        if (version_compare(ltrim($appVersion, 'v'), ltrim($currentVersion, 'v'), '>')) {
            throw new \Exception(__('Backup was created by a newer application version (:version).', ['version' => $appVersion]));
        }

        $expectedDbHash = $manifest['db_backup_sha256'] ?? null;
        if (! is_string($expectedDbHash) || preg_match('/^[a-f0-9]{64}$/i', $expectedDbHash) !== 1) {
            throw new \Exception(__('Backup manifest is missing a valid db_backup.json SHA-256 checksum.'));
        }

        $actualDbHash = hash_file('sha256', $jsonPath);
        if ($actualDbHash === false || ! hash_equals(strtolower($expectedDbHash), strtolower($actualDbHash))) {
            throw new \Exception(__('Backup db_backup.json checksum verification failed.'));
        }

        if ($staging && ($manifest['type'] ?? 'full') === 'full') {
            foreach (['private', 'public', 'modules'] as $directory) {
                File::ensureDirectoryExists($staging.'/'.$directory);
            }
        }

        if (isset($manifest['files']) && is_array($manifest['files'])) {
            $tempReal = realpath($tempDir);
            $tempPrefix = $tempReal ? rtrim($tempReal, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR : null;

            foreach ($manifest['files'] as $relPath => $expectedHash) {
                if (! is_string($relPath) || ! is_string($expectedHash) || preg_match('/^[a-f0-9]{64}$/i', $expectedHash) !== 1) {
                    throw new \Exception(__('Backup manifest contains an invalid file checksum entry.'));
                }

                $normalized = str_replace('\\', '/', $relPath);
                if (str_contains($normalized, '..') || str_starts_with($normalized, '/')) {
                    throw new \Exception(__('Backup manifest contains an unsafe file path.'));
                }

                $fullPath = realpath($tempDir.'/'.$normalized);
                if (! $fullPath || ! $tempPrefix || ! str_starts_with($fullPath, $tempPrefix) || ! is_file($fullPath)) {
                    throw new \Exception(__('Backup archive is missing file referenced in manifest: :file', ['file' => $relPath]));
                }

                $actualHash = hash_file('sha256', $fullPath);
                if ($actualHash === false || ! hash_equals(strtolower($expectedHash), strtolower($actualHash))) {
                    throw new \Exception(__('Backup file checksum mismatch: :file', ['file' => $relPath]));
                }

                // Stage only verified files. Old archives may include dotfiles,
                // and a ZIP can contain entries not mentioned by its manifest.
                if ($staging && ($manifest['type'] ?? 'full') === 'full'
                    && preg_match('~^storage_app/(private|public|modules)/~', $normalized)
                    && ! str_contains($normalized, '/.')) {
                    $target = $staging.'/'.substr($normalized, strlen('storage_app/'));
                    File::ensureDirectoryExists(dirname($target));
                    if (! rename($fullPath, $target)) {
                        throw new \RuntimeException('准备还原附件失败，请检查存储权限。');
                    }
                }
            }
        }

        return $watermark;
    }

    /**
     * @param  list<string>  $skipColumns  columns the database fills itself (generated)
     */
    private function bulkInsertSafe(string $table, array $rows, array $skipColumns = [], ?array $columns = null, array $deferred = []): void
    {
        $allowed = array_flip(array_diff($columns ?? Schema::getColumnListing($table), $skipColumns));
        $postponed = array_fill_keys($deferred, null);
        $batch = [];
        foreach ($rows as $row) {
            $row = array_intersect_key($row, $allowed);
            if (! $row) {
                throw new \RuntimeException('备份记录与当前表结构不兼容，已取消还原。');
            }
            // A multi-row INSERT has one column list. Never shift values between
            // columns when a legacy record omits a field supplied by other rows.
            if ($batch && (count($batch) >= 100 || array_keys($batch[0]) !== array_keys($row))) {
                DB::table($table)->insert($batch);
                $batch = [];
            }
            $batch[] = array_replace($row, array_intersect_key($postponed, $row));
        }
        if ($batch) {
            DB::table($table)->insert($batch);
        }
    }

    private function clearDirectorySafe(string $dir)
    {
        if (! is_dir($dir)) {
            return;
        }

        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($files as $fileinfo) {
            $todo = ($fileinfo->isDir() ? 'rmdir' : 'unlink');
            if ($fileinfo->isFile() && $fileinfo->getFilename() === '.gitignore') {
                continue;
            }
            @$todo($fileinfo->getRealPath());
        }
    }

    /**
     * All trees live on the same storage volume. Swap them only after the rows
     * have passed FK validation, retaining originals until the DB commit.
     *
     * @param  array<string, string|null>  $swapped
     */
    private function publishStorage(string $staging, array &$swapped): void
    {
        foreach (['private', 'public', 'modules'] as $directory) {
            $source = $staging.'/'.$directory;
            if (! is_dir($source)) {
                continue;
            }

            $destination = storage_path('app/'.$directory);
            if (is_link($destination) || (file_exists($destination) && ! is_dir($destination))) {
                throw new \RuntimeException('还原目标必须是存储卷内的普通目录。');
            }

            $previous = null;
            if (is_dir($destination)) {
                $ignore = $destination.'/.gitignore';
                if (! is_link($ignore) && is_file($ignore)) {
                    copy($ignore, $source.'/.gitignore');
                }
                $previous = storage_path('app/.restore_'.bin2hex(random_bytes(12)).'_'.$directory);
                if (! rename($destination, $previous)) {
                    throw new \RuntimeException('无法保留原附件目录，已取消还原。');
                }
            }
            $swapped[$destination] = $previous;
            if (! rename($source, $destination)) {
                throw new \RuntimeException('切换附件目录失败，已取消还原。');
            }
        }
    }
}
