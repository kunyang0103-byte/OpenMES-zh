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

            return redirect()->route('settings.system', ['tab' => 'data'])->with('success', __('Full website backup created successfully.'));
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

            return redirect()->route('settings.system', ['tab' => 'data'])->with('success', __('Data backup created successfully.'));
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
            app(SafeZipExtractor::class)->extract($filePath, $tempDir, [
                'max_files' => 20000,
                'max_total_bytes' => 1073741824,
                'max_file_bytes' => 536870912,
            ]);

            $jsonPath = $tempDir.'/db_backup.json';
            if (! file_exists($jsonPath)) {
                throw new \Exception(__('Backup file does not contain database data (missing db_backup.json).'));
            }

            $this->validateBackupManifest($tempDir, $jsonPath);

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
            DB::transaction(function () use ($jsonPath, $tables, $generatedColumns) {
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

                while (($line = fgets($handle)) !== false) {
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
                        $currentTable = in_array($tableName, $tables, true) ? $tableName : null;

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

                        $row = json_decode($line, true);
                        if (is_array($row)) {
                            if ($currentTable === 'issues' && ! array_key_exists('blocks_work_order', $row)) {
                                $legacyIssueRows = true;
                            }
                            $buffer[] = $row;
                            if (count($buffer) >= 500) {
                                $this->bulkInsertSafe($currentTable, $buffer, $generatedColumns[$currentTable] ?? []);
                                $buffer = [];
                            }
                        }
                    }
                }

                if ($currentTable && ! empty($buffer)) {
                    $this->bulkInsertSafe($currentTable, $buffer, $generatedColumns[$currentTable] ?? []);
                }

                fclose($handle);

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
                    try {
                        if (Schema::hasColumn($table, 'id')) {
                            $seqExists = DB::select("
                                SELECT pg_get_serial_sequence(:table, 'id') as seq
                            ", ['table' => $table])[0]->seq ?? null;

                            if ($seqExists) {
                                $quotedTable = $this->quoteIdentifier($table);
                                DB::statement("SELECT setval(:seq, COALESCE((SELECT MAX(id) FROM {$quotedTable}), 1))", [
                                    'seq' => $seqExists,
                                ]);
                            }
                        }
                    } catch (\Exception $e) {
                        // Skip if sequence alignment fails (e.g. table has no sequence)
                    }
                }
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

            // Get tables list (excluding migrations and sessions)
            $tables = collect(DB::select("SELECT table_name FROM information_schema.tables WHERE table_schema = 'public' AND table_type = 'BASE TABLE'"))
                ->pluck('table_name')
                ->reject(fn ($name) => in_array($name, ['migrations', 'sessions']))
                ->values()
                ->toArray();

            fwrite($handle, "{\n");
            $firstTable = true;

            foreach ($tables as $table) {
                if (! $firstTable) {
                    fwrite($handle, ",\n");
                }
                $firstTable = false;

                fwrite($handle, '  '.json_encode($table).": [\n");
                $firstRow = true;

                // Stream rows using cursor to keep memory usage low and avoid requiring orderBy
                DB::table($table)->cursor()->each(function ($row) use ($handle, &$firstRow) {
                    if (! $firstRow) {
                        fwrite($handle, ",\n");
                    }
                    $firstRow = false;
                    fwrite($handle, '    '.json_encode($row, JSON_UNESCAPED_UNICODE));
                });

                fwrite($handle, "\n  ]");
            }

            fwrite($handle, "\n}\n");
            fclose($handle);

            // Compress to Zip
            $backupsDir = $this->getBackupsDir();
            $zipName = ($dataOnly ? 'backup_data_' : 'backup_full_').date('Ymd_His').'.zip';
            $zipPath = $backupsDir.'/'.$zipName;

            $zip = new \ZipArchive;
            if ($zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
                throw new \Exception(__('Could not create backup zip file.'));
            }

            // Add database json
            $zip->addFile($jsonPath, 'db_backup.json');

            $fileChecksums = [];
            // Add storage files recursively if not dataOnly
            if (! $dataOnly) {
                $storageAppPath = storage_path('app');
                $excludePath = $this->getBackupsDir();
                $fileChecksums = $this->addDirectoryToZip($zip, $storageAppPath, 'storage_app', $excludePath);
            }

            $manifest = [
                'format_version' => 1,
                'app_version' => (string) config('version.current', 'v0.0.0'),
                'type' => $dataOnly ? 'data' : 'full',
                'created_at' => now()->toIso8601String(),
                'checksum_algo' => 'sha256',
                'db_backup_sha256' => hash_file('sha256', $jsonPath),
                'files' => $fileChecksums,
            ];
            $zip->addFromString('manifest.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            $zip->close();

            return $zipName;
        } finally {
            $this->removeDirectoryRecursive($tempDir);
        }
    }

    /**
     * @return array<string, string> relative zip path => sha256
     */
    private function addDirectoryToZip(\ZipArchive $zip, string $sourcePath, string $zipPathPrefix, string $excludePath): array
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

            $zip->addFile($filePath, $zipPath);
            $hash = hash_file('sha256', $filePath);
            if ($hash !== false) {
                $checksums[$zipPath] = $hash;
            }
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

    private function validateBackupManifest(string $tempDir, string $jsonPath): void
    {
        $manifestPath = $tempDir.'/manifest.json';
        if (! is_file($manifestPath)) {
            throw new \Exception(__('Backup archive is missing manifest.json.'));
        }

        $manifest = json_decode((string) file_get_contents($manifestPath), true);
        if (! is_array($manifest)) {
            throw new \Exception(__('Backup manifest.json is invalid.'));
        }

        if ((int) ($manifest['format_version'] ?? 0) !== 1) {
            throw new \Exception(__('Unsupported backup format version.'));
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
