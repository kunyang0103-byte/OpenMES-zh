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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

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

        $tempDir = storage_path('app/temp_restore_'.uniqid());
        mkdir($tempDir, 0755, true);

        // Capture request details before logout/restore
        $userId = $request->user()?->id;
        $tenantId = $request->user()?->tenant_id;
        $ipAddress = $request->ip();
        $userAgent = $request->userAgent();

        // Session will be invalidated after restore succeeds

        try {
            // Safely extract the Zip with streaming quotas, Zip-Slip, and symlink checks
            try {
                app(SafeZipExtractor::class)->extract($filePath, $tempDir, self::RESTORE_LIMITS);
            } catch (\RuntimeException $e) {
                if (str_contains($e->getMessage(), 'exceeds maximum')) {
                    throw new \RuntimeException(self::SIZE_ERROR, previous: $e);
                }

                throw $e;
            }

            $jsonPath = $tempDir.'/db_backup.json';
            if (! file_exists($jsonPath)) {
                throw new \Exception(__('Backup file does not contain database data (missing db_backup.json).'));
            }

            $syncWatermark = $this->validateBackupManifest($tempDir, $jsonPath);

            // Get tables list in database (excluding migrations and sessions)
            $tables = collect(DB::select("SELECT table_name FROM information_schema.tables WHERE table_schema = 'public' AND table_type = 'BASE TABLE'"))
                ->pluck('table_name')
                ->reject(fn ($name) => in_array($name, ['migrations', 'sessions'], true))
                ->filter(fn ($name) => is_string($name) && preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name) === 1)
                ->values()
                ->toArray();

            // Columns the database computes itself (GENERATED ALWAYS AS … STORED,
            // e.g. packaging_checklists.all_passed). The backup holds their
            // values like any other column, but PostgreSQL rejects any value for
            // them on insert — which failed, and so rolled back, every restore
            // of a database with such a row. Left out, they are recomputed from
            // the restored columns, exactly as they were when backed up.
            $generatedColumns = collect(DB::select("SELECT table_name, column_name FROM information_schema.columns WHERE table_schema = 'public' AND is_generated = 'ALWAYS'"))
                ->groupBy('table_name')
                ->map(fn ($columns) => $columns->pluck('column_name')->all())
                ->all();

            // Perform DB Restore in a Transaction
            DB::transaction(function () use ($jsonPath, $tables, $generatedColumns, $syncWatermark) {
                // 1. Truncate all tables in a single statement to acquire locks instantly and avoid deadlocks/disk sync overhead
                if (! empty($tables)) {
                    $quotedTables = array_map(fn ($t) => $this->quoteIdentifier($t), $tables);
                    $tablesList = implode(', ', $quotedTables);
                    DB::statement("TRUNCATE TABLE {$tablesList} RESTART IDENTITY CASCADE;");
                }

                // 2. Disable triggers to skip foreign key validation during data restoration
                foreach ($tables as $table) {
                    $quotedTable = $this->quoteIdentifier($table);
                    DB::statement("ALTER TABLE {$quotedTable} DISABLE TRIGGER ALL;");
                }

                // 3. Streaming read and restore of table data
                $handle = fopen($jsonPath, 'r');
                if (! $handle) {
                    throw new \Exception(__('Could not open db_backup.json.'));
                }

                $currentTable = null;
                $buffer = [];
                // Set when the backup predates issues.blocks_work_order (see below).
                $legacyIssueRows = false;

                $bufferBytes = 0;
                while (($line = stream_get_line($handle, self::MAX_JSON_BYTES + 1, "\n")) !== false) {
                    if (strlen($line) > self::MAX_JSON_BYTES) {
                        throw new \RuntimeException('数据库备份单行超过 16 MiB，无法安全还原。');
                    }
                    $line = trim($line);
                    if (empty($line)) {
                        continue;
                    }

                    // Check for table start: "table_name": [
                    if (preg_match('/^"([^"]+)"\s*:\s*\[$/', $line, $matches)) {
                        if ($currentTable && ! empty($buffer)) {
                            $this->bulkInsertSafe($currentTable, $buffer, $generatedColumns[$currentTable] ?? []);
                            $buffer = [];
                        }
                        $tableName = $matches[1];
                        // Clear stale runtime state, but never replay it from older archives.
                        $currentTable = in_array($tableName, $tables, true) && ! in_array($tableName, self::TRANSIENT_TABLES, true)
                            ? $tableName : null;
                        $bufferBytes = 0;

                        continue;
                    }

                    // Check for table end: ] or ],
                    if ($line === ']' || $line === '],') {
                        if ($currentTable && ! empty($buffer)) {
                            $this->bulkInsertSafe($currentTable, $buffer, $generatedColumns[$currentTable] ?? []);
                            $buffer = [];
                        }
                        $currentTable = null;

                        continue;
                    }

                    // If we are reading rows for a table
                    if ($currentTable) {
                        if (str_ends_with($line, ',')) {
                            $line = substr($line, 0, -1);
                        }

                        $row = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
                        if (is_array($row)) {
                            if ($currentTable === 'issues' && ! array_key_exists('blocks_work_order', $row)) {
                                $legacyIssueRows = true;
                            }
                            $buffer[] = $row;
                            $bufferBytes += strlen($line);
                            if (count($buffer) >= 500 || $bufferBytes >= 4 * 1024 ** 2) {
                                $this->bulkInsertSafe($currentTable, $buffer, $generatedColumns[$currentTable] ?? []);
                                $buffer = [];
                                $bufferBytes = 0;
                            }
                        }
                    }
                }

                $complete = feof($handle) && $currentTable === null;
                fclose($handle);
                if (! $complete) {
                    throw new \RuntimeException('数据库备份读取不完整，已取消还原。');
                }

                // A backup taken before issues carried their own blocking flag
                // restores every row with the column's default (false); derive
                // it from the type, exactly as the migration that added it did.
                if ($legacyIssueRows) {
                    DB::table('issues')
                        ->whereIn('issue_type_id', DB::table('issue_types')->where('is_blocking', true)->select('id'))
                        ->update(['blocks_work_order' => true]);
                }

                // 4. Re-enable triggers
                foreach ($tables as $table) {
                    $quotedTable = $this->quoteIdentifier($table);
                    DB::statement("ALTER TABLE {$quotedTable} ENABLE TRIGGER ALL;");
                }

                // 5. Align auto-increment sequences (PostgreSQL setval)
                foreach ($tables as $table) {
                    if (! Schema::hasColumn($table, 'id')) {
                        continue;
                    }
                    $quotedTable = $this->quoteIdentifier($table);
                    $sequence = DB::scalar("SELECT pg_get_serial_sequence(?, 'id')", [$quotedTable]);
                    if ($sequence) {
                        DB::statement("SELECT setval(?, GREATEST(MAX(id), 1), COALESCE(MAX(id), 0) > 0) FROM {$quotedTable}", [$sequence]);
                    }
                }
                $this->alignStandaloneSequences($syncWatermark);
            });

            // 6. Restore uploaded files if they exist in zip
            $sourceStorageApp = $tempDir.'/storage_app';
            if (is_dir($sourceStorageApp)) {
                $this->clearDirectorySafe(storage_path('app/private'));
                $this->clearDirectorySafe(storage_path('app/public'));

                $this->copyDirectorySafe($sourceStorageApp.'/private', storage_path('app/private'));
                $this->copyDirectorySafe($sourceStorageApp.'/public', storage_path('app/public'));
            }

            // Log out the user and invalidate session after restore succeeds
            auth()->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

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
            if ($request->wantsJson() || $request->ajax()) {
                return response()->json([
                    'success' => false,
                    'message' => __('Restore error: ').$e->getMessage(),
                ], 500);
            }

            return redirect()->route('settings.system', ['tab' => 'data'])->with('error', __('Restore error: ').$e->getMessage());
        } finally {
            // Clean up tempDir
            $this->removeDirectoryRecursive($tempDir);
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
            if ($max !== null) {
                DB::statement("SELECT setval('{$sequence}', ?, true) FROM {$sequence} WHERE last_value <= ?", [$max, $max]);
            }
        }

        if ($this->hasSequence('collection_sync_seq')) {
            // Collection deltas have no backing PG table. Share the broadcaster's
            // lock and use a millisecond floor for backups predating the watermark.
            DB::statement("SELECT pg_advisory_xact_lock(hashtext('collection_sync_seq'))");
            DB::statement("SELECT setval('collection_sync_seq', GREATEST(last_value, ?), true) FROM collection_sync_seq", [
                max($syncWatermark, now()->getTimestampMs()),
            ]);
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
        $tempDir = storage_path('app/temp_backup_'.uniqid());
        mkdir($tempDir, 0755, true);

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
            $this->removeDirectoryRecursive($tempDir);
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

        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($sourceReal, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::LEAVES_ONLY
        );

        $checksums = [];
        foreach ($files as $file) {
            if ($file->isLink() || $file->isDir()) {
                continue;
            }

            $filePath = $file->getRealPath();
            if ($filePath === false) {
                continue;
            }

            // Skip the backups folder (strict boundary with DIRECTORY_SEPARATOR)
            if ($excludeReal !== false && ($filePath === $excludeReal || ($excludePrefix !== null && str_starts_with($filePath, $excludePrefix)))) {
                continue;
            }

            // Skip temporary folders
            if (preg_match('/temp_(backup|restore)_/', $filePath)) {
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

    private function validateBackupManifest(string $tempDir, string $jsonPath): int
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
        if (! is_int($watermark) || $watermark < 0 || $watermark >= 9007199254740991) {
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
            }
        }

        return $watermark;
    }

    /**
     * @param  list<string>  $skipColumns  columns the database fills itself (generated)
     */
    private function bulkInsertSafe(string $table, array $rows, array $skipColumns = [])
    {
        if (empty($rows)) {
            return;
        }
        if ($skipColumns !== []) {
            $skip = array_flip($skipColumns);
            $rows = array_map(fn (array $row) => array_diff_key($row, $skip), $rows);
        }
        // In PostgreSQL, some column definitions might require type casting. Standard insert is sufficient.
        // We run in chunks of 100 to make it extra safe.
        foreach (array_chunk($rows, 100) as $chunk) {
            DB::table($table)->insert($chunk);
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

    private function copyDirectorySafe(string $src, string $dst)
    {
        if (! is_dir($src) || is_link($src)) {
            return;
        }
        @mkdir($dst, 0755, true);
        $dstRealPath = realpath($dst);
        if ($dstRealPath === false) {
            return;
        }
        $dstPrefix = rtrim($dstRealPath, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR;

        $files = new \RecursiveDirectoryIterator($src, \RecursiveDirectoryIterator::SKIP_DOTS);
        foreach ($files as $file) {
            if ($file->isLink()) {
                continue;
            }

            $name = $file->getFilename();
            if ($name === '' || $name === '..' || str_contains($name, '/') || str_contains($name, '\\')) {
                continue;
            }

            $target = $dstRealPath.DIRECTORY_SEPARATOR.$name;
            if ($file->isDir()) {
                $this->copyDirectorySafe($file->getRealPath(), $target);
            } else {
                $parentReal = realpath(dirname($target));
                if ($parentReal !== false && ($parentReal === $dstRealPath || str_starts_with($parentReal.DIRECTORY_SEPARATOR, $dstPrefix))) {
                    copy($file->getRealPath(), $target);
                }
            }
        }
    }

    private function removeDirectoryRecursive(string $dir)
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
            @$todo($fileinfo->getRealPath());
        }

        rmdir($dir);
    }
}
