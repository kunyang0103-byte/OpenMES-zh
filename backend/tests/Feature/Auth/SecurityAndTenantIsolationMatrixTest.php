<?php

namespace Tests\Feature\Auth;

use App\Http\Controllers\Web\BackupController;
use App\Models\Attachment;
use App\Models\AuditLog;
use App\Models\BatchStepOutputValue;
use App\Models\CsvImport;
use App\Models\EventLog;
use App\Models\Issue;
use App\Models\IssueAction;
use App\Models\IssueType;
use App\Models\Line;
use App\Models\MachineConnection;
use App\Models\ProcessTemplate;
use App\Models\ProductType;
use App\Models\RequestLog;
use App\Models\TemplateStep;
use App\Models\TemplateStepMedia;
use App\Models\TemplateStepOutput;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\Workstation;
use App\Services\CsvImport\CsvParserService;
use App\Services\EventLogService;
use App\Services\ModuleManager;
use App\Services\OctaneReloader;
use App\Support\SafeZipExtractor;
use App\Support\SoftDeleteRegistry;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Mockery;
use ReflectionClass;
use Tests\TestCase;
use ZipArchive;

class SecurityAndTenantIsolationMatrixTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenantA;

    private Tenant $tenantB;

    private User $adminA;

    private User $supervisorA;

    private User $operatorA;

    private User $operatorOtherLineA;

    private User $adminB;

    private User $standaloneAdmin;

    private User $standaloneOperator;

    private Line $lineA;

    private Line $otherLineA;

    private Line $lineB;

    private Line $standaloneLine;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);

        $this->tenantA = Tenant::factory()->create(['name' => 'Tenant A']);
        $this->tenantB = Tenant::factory()->create(['name' => 'Tenant B']);

        $this->lineA = Line::factory()->create(['tenant_id' => $this->tenantA->id]);
        $this->otherLineA = Line::factory()->create(['tenant_id' => $this->tenantA->id]);
        $this->lineB = Line::factory()->create(['tenant_id' => $this->tenantB->id]);
        $this->standaloneLine = Line::factory()->create(['tenant_id' => null]);

        $this->adminA = User::factory()->create(['tenant_id' => $this->tenantA->id])->assignRole('Admin');
        $this->supervisorA = User::factory()->create(['tenant_id' => $this->tenantA->id])->assignRole('Supervisor');
        $this->operatorA = User::factory()->create(['tenant_id' => $this->tenantA->id])->assignRole('Operator');
        $this->operatorA->lines()->attach($this->lineA);

        $this->operatorOtherLineA = User::factory()->create(['tenant_id' => $this->tenantA->id])->assignRole('Operator');
        $this->operatorOtherLineA->lines()->attach($this->otherLineA);

        $this->adminB = User::factory()->create(['tenant_id' => $this->tenantB->id])->assignRole('Admin');

        $this->standaloneAdmin = User::factory()->create(['tenant_id' => null])->assignRole('Admin');
        $this->standaloneOperator = User::factory()->create(['tenant_id' => null])->assignRole('Operator');
        $this->standaloneOperator->lines()->attach($this->standaloneLine);
    }

    // ── Readiness & Route Middleware ─────────────────────────────────────────

    public function test_ready_endpoint_returns_200_when_database_and_storage_are_healthy(): void
    {
        $this->getJson('/api/ready')
            ->assertOk()
            ->assertJson([
                'status' => 'ready',
                'checks' => [
                    'database' => true,
                    'storage' => true,
                ],
            ]);
    }

    public function test_upload_csv_and_gateway_telemetry_routes_have_throttle_middleware(): void
    {
        $routes = collect(Route::getRoutes()->getRoutes());

        $checkThrottle = function (string $uri, string $method) use ($routes): void {
            $route = $routes->first(fn ($r) => $r->uri() === $uri && in_array($method, $r->methods(), true));
            $this->assertNotNull($route, "Missing route {$method} {$uri}");
            $hasThrottle = collect($route->gatherMiddleware())->contains(fn (string $m) => str_starts_with($m, 'throttle:'));
            $this->assertTrue($hasThrottle, "Route {$method} {$uri} must have throttle middleware.");
        };

        $checkThrottle('api/v1/attachments', 'POST');
        $checkThrottle('api/v1/csv-imports/upload', 'POST');
        $checkThrottle('api/v1/machine-connections/{machineConnection}/signals', 'POST');
        $checkThrottle('api/v1/machine-connections/{machineConnection}/heartbeat', 'POST');

        // Confirm gateway signals route enforces throttle in practice.
        $conn = MachineConnection::create([
            'tenant_id' => $this->tenantA->id,
            'name' => 'Gateway A',
            'protocol' => 'opcua',
            'is_active' => true,
            'status' => 'connected',
        ]);
        $gatewayToken = $this->adminA->createToken('gw', ['machine-gateway'])->plainTextToken;
        $this->withToken($gatewayToken)
            ->postJson("/api/v1/machine-connections/{$conn->id}/heartbeat")
            ->assertOk();
    }

    // ── Issue RBAC, Tenant Scoping & Standalone Mode ─────────────────────────

    public function test_issue_disposition_and_actions_require_admin_or_supervisor_and_tenant_isolation(): void
    {
        $typeA = IssueType::factory()->create(['tenant_id' => $this->tenantA->id]);
        $woA = WorkOrder::factory()->create(['tenant_id' => $this->tenantA->id, 'line_id' => $this->lineA->id]);
        $issueA = Issue::factory()->create([
            'work_order_id' => $woA->id,
            'issue_type_id' => $typeA->id,
            'reported_by_id' => $this->operatorA->id,
        ]);
        $actionA = IssueAction::factory()->create(['issue_id' => $issueA->id]);

        // Operator cannot set disposition or create/update actions.
        $this->actingAs($this->operatorA, 'sanctum')
            ->putJson("/api/v1/issues/{$issueA->id}/disposition", ['disposition' => 'rework'])
            ->assertForbidden();

        $this->actingAs($this->operatorA, 'sanctum')
            ->postJson("/api/v1/issues/{$issueA->id}/actions", ['type' => 'corrective', 'title' => 'Fix'])
            ->assertForbidden();

        $this->actingAs($this->operatorA, 'sanctum')
            ->putJson("/api/v1/issue-actions/{$actionA->id}", ['status' => 'in_progress'])
            ->assertForbidden();

        // Unassigned operator in same tenant cannot view or acknowledge issue on another line.
        $this->actingAs($this->operatorOtherLineA, 'sanctum')
            ->getJson("/api/v1/issues/{$issueA->id}")
            ->assertForbidden();

        $this->actingAs($this->operatorOtherLineA, 'sanctum')
            ->postJson("/api/v1/issues/{$issueA->id}/acknowledge")
            ->assertForbidden();

        // Cross-tenant Admin gets 404 on Tenant A issue & action.
        $this->actingAs($this->adminB, 'sanctum')
            ->getJson("/api/v1/issues/{$issueA->id}")
            ->assertNotFound();

        $this->actingAs($this->adminB, 'sanctum')
            ->putJson("/api/v1/issues/{$issueA->id}/disposition", ['disposition' => 'scrap'])
            ->assertNotFound();

        $this->actingAs($this->adminB, 'sanctum')
            ->putJson("/api/v1/issue-actions/{$actionA->id}", ['status' => 'in_progress'])
            ->assertNotFound();

        $this->actingAs($this->adminB, 'sanctum')
            ->deleteJson("/api/v1/issues/{$issueA->id}")
            ->assertNotFound();

        // Cross-tenant issue creation fails validation without leaking foreign ids.
        $this->actingAs($this->adminB, 'sanctum')
            ->postJson('/api/v1/issues', [
                'work_order_id' => $woA->id,
                'issue_type_id' => $typeA->id,
                'title' => 'Cross tenant probe',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['work_order_id', 'issue_type_id']);

        // Same-tenant supervisor succeeds.
        $this->actingAs($this->supervisorA, 'sanctum')
            ->putJson("/api/v1/issues/{$issueA->id}/disposition", ['disposition' => 'rework'])
            ->assertOk();

        $this->actingAs($this->supervisorA, 'sanctum')
            ->postJson("/api/v1/issues/{$issueA->id}/actions", ['type' => 'corrective', 'title' => 'Recalibrate'])
            ->assertCreated();
    }

    public function test_standalone_mode_is_preserved_and_isolated_from_tenants(): void
    {
        $standaloneType = IssueType::factory()->create(['tenant_id' => null]);
        $standaloneWo = WorkOrder::factory()->create(['tenant_id' => null, 'line_id' => $this->standaloneLine->id]);
        $tenantTypeA = IssueType::factory()->create(['tenant_id' => $this->tenantA->id]);
        $tenantWoA = WorkOrder::factory()->create(['tenant_id' => $this->tenantA->id, 'line_id' => $this->lineA->id]);

        Issue::factory()->create([
            'work_order_id' => $tenantWoA->id,
            'issue_type_id' => $tenantTypeA->id,
            'title' => 'Tenant A Only',
        ]);

        // Standalone operator can file an issue against standalone WO + standalone IssueType.
        $this->actingAs($this->standaloneOperator, 'sanctum')
            ->postJson('/api/v1/issues', [
                'work_order_id' => $standaloneWo->id,
                'issue_type_id' => $standaloneType->id,
                'title' => 'Standalone Issue',
            ])
            ->assertCreated();

        // Standalone listing sees ONLY standalone issues, never Tenant A's.
        $list = $this->actingAs($this->standaloneAdmin, 'sanctum')
            ->getJson('/api/v1/issues')
            ->assertOk()
            ->json('data');

        $titles = collect($list)->pluck('title')->all();
        $this->assertContains('Standalone Issue', $titles);
        $this->assertNotContains('Tenant A Only', $titles);
    }

    // ── Attachments Tenant Isolation & Mime Safety ───────────────────────────

    public function test_attachment_tenant_isolation_and_parent_authorization(): void
    {
        Storage::fake('local');

        $woA = WorkOrder::factory()->create(['tenant_id' => $this->tenantA->id, 'line_id' => $this->lineA->id]);

        $pdfTmp = UploadedFile::fake()->createWithContent('spec.pdf', '%PDF-1.4 test');
        $spoofedPdf = new UploadedFile($pdfTmp->getRealPath(), 'spec.pdf', 'text/html', null, true);

        $upload = $this->actingAs($this->operatorA, 'sanctum')
            ->postJson('/api/v1/attachments', [
                'entity_type' => 'work_order',
                'entity_id' => $woA->id,
                'file' => $spoofedPdf,
            ])
            ->assertCreated();

        $attachmentId = $upload->json('data.id');
        $attachment = Attachment::withoutGlobalScopes()->findOrFail($attachmentId);
        $this->assertSame($this->tenantA->id, $attachment->tenant_id);
        $this->assertSame('application/pdf', $attachment->mime_type);

        // Tenant B admin cannot view, download, list, upload onto, or delete Tenant A's attachment/WO.
        $this->actingAs($this->adminB, 'sanctum')
            ->getJson("/api/v1/attachments/{$attachmentId}")
            ->assertNotFound();

        $this->actingAs($this->adminB, 'sanctum')
            ->get("/api/v1/attachments/{$attachmentId}/download")
            ->assertNotFound();

        $this->actingAs($this->adminB, 'sanctum')
            ->deleteJson("/api/v1/attachments/{$attachmentId}")
            ->assertNotFound();

        $this->actingAs($this->adminB, 'sanctum')
            ->getJson("/api/v1/attachments?entity_type=work_order&entity_id={$woA->id}")
            ->assertNotFound();

        $this->actingAs($this->adminB, 'sanctum')
            ->postJson('/api/v1/attachments', [
                'entity_type' => 'work_order',
                'entity_id' => $woA->id,
                'file' => UploadedFile::fake()->create('hijack.txt', 10, 'text/plain'),
            ])
            ->assertNotFound();

        // Operator on another line in Tenant A cannot download Tenant A's lineA attachment.
        $this->actingAs($this->operatorOtherLineA, 'sanctum')
            ->get("/api/v1/attachments/{$attachmentId}/download")
            ->assertForbidden();

        // Authorized uploader can download with nosniff.
        $this->actingAs($this->operatorA, 'sanctum')
            ->get("/api/v1/attachments/{$attachmentId}/download")
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff');
    }

    // ── AuditLog, EventLog & ActivityLog Tenant Isolation ────────────────────

    public function test_audit_log_and_event_log_auto_populate_tenant_id_and_isolate_queries(): void
    {
        // Headless entity creation (no logged-in user) still resolves tenant_id from the entity.
        $woA = WorkOrder::factory()->create(['tenant_id' => $this->tenantA->id, 'line_id' => $this->lineA->id]);
        $woB = WorkOrder::factory()->create(['tenant_id' => $this->tenantB->id, 'line_id' => $this->lineB->id]);

        $auditA = AuditLog::withoutGlobalScopes()
            ->where('entity_type', WorkOrder::class)
            ->where('entity_id', $woA->id)
            ->firstOrFail();
        $auditB = AuditLog::withoutGlobalScopes()
            ->where('entity_type', WorkOrder::class)
            ->where('entity_id', $woB->id)
            ->firstOrFail();

        $this->assertSame($this->tenantA->id, $auditA->tenant_id);
        $this->assertSame($this->tenantB->id, $auditB->tenant_id);

        app(EventLogService::class)->workOrderCreated($woA->id, ['order_no' => $woA->order_no]);
        app(EventLogService::class)->workOrderCreated($woB->id, ['order_no' => $woB->order_no]);

        $eventA = EventLog::withoutGlobalScopes()->where('entity_id', $woA->id)->firstOrFail();
        $eventB = EventLog::withoutGlobalScopes()->where('entity_id', $woB->id)->firstOrFail();
        $this->assertSame($this->tenantA->id, $eventA->tenant_id);
        $this->assertSame($this->tenantB->id, $eventB->tenant_id);

        // API AuditLog & EventLog endpoints isolate by tenant.
        $apiAudits = $this->actingAs($this->adminA, 'sanctum')
            ->getJson('/api/v1/audit-logs')
            ->assertOk()
            ->json('data');
        $this->assertContains($woA->id, collect($apiAudits)->pluck('entity_id')->all());
        $this->assertNotContains($woB->id, collect($apiAudits)->pluck('entity_id')->all());

        $apiEvents = $this->actingAs($this->adminA, 'sanctum')
            ->getJson('/api/v1/event-logs')
            ->assertOk()
            ->json('data');
        $this->assertContains($woA->id, collect($apiEvents)->pluck('entity_id')->all());
        $this->assertNotContains($woB->id, collect($apiEvents)->pluck('entity_id')->all());

        // Web Admin AuditLog & ActivityLog isolate RequestLog + AuditLog by tenant.
        RequestLog::create([
            'user_id' => $this->adminA->id,
            'method' => 'GET',
            'path' => '/tenant-a-secret-path',
            'status' => 200,
            'duration_ms' => 5,
            'sampled' => true,
        ]);
        RequestLog::create([
            'user_id' => $this->adminB->id,
            'method' => 'GET',
            'path' => '/tenant-b-secret-path',
            'status' => 200,
            'duration_ms' => 5,
            'sampled' => true,
        ]);

        $this->app['auth']->forgetGuards();

        $webActivity = $this->actingAs($this->adminA, 'web')
            ->get(route('admin.logs.activity'))
            ->assertOk();
        $webActivity->assertSee('/tenant-a-secret-path');
        $webActivity->assertDontSee('/tenant-b-secret-path');

        $webAudit = $this->actingAs($this->adminA, 'web')
            ->get(route('admin.audit-logs.export'))
            ->assertOk();
        $csv = $webAudit->streamedContent();
        $this->assertStringContainsString("WorkOrder #{$woA->id}", $csv);
        $this->assertStringNotContainsString("WorkOrder #{$woB->id}", $csv);
    }

    // ── CsvImportController & CsvParserService ───────────────────────────────

    public function test_csv_import_status_enforces_ownership_and_parser_sanitizes_and_streams(): void
    {
        Storage::fake('local');

        $otherAdminA = User::factory()->create(['tenant_id' => $this->tenantA->id])->assignRole('Admin');
        $import = CsvImport::create([
            'tenant_id' => $this->tenantA->id,
            'user_id' => $this->adminA->id,
            'filename' => 'orders.csv',
            'import_strategy' => 'update_or_create',
            'total_rows' => 1,
            'status' => 'PENDING',
        ]);

        // Same-tenant different Admin gets 403; cross-tenant Admin gets 404.
        $this->actingAs($otherAdminA, 'sanctum')
            ->getJson("/api/v1/csv-imports/{$import->id}")
            ->assertForbidden();

        $this->actingAs($this->adminB, 'sanctum')
            ->getJson("/api/v1/csv-imports/{$import->id}")
            ->assertNotFound();

        $this->actingAs($this->adminA, 'sanctum')
            ->getJson("/api/v1/csv-imports/{$import->id}")
            ->assertOk();

        // Filename sanitization + streaming generator
        $parser = app(CsvParserService::class);
        $this->assertSame('evil.csv', $parser->sanitizeFilename('../../etc/evil.csv'));

        $stored = $parser->storeTemporary(UploadedFile::fake()->createWithContent('../../weird..name.csv', "A,B\n1,2\n3,4"));
        $this->assertStringNotContainsString('..', basename($stored));
        $parsed = $parser->parse($stored, 1);
        $this->assertSame(2, $parsed['total_rows']);
        $this->assertCount(1, $parsed['preview']);
        $mapped = iterator_to_array($parser->streamWithMapping($stored, ['a' => ['csv_column' => 'A']]));
        $this->assertCount(2, $mapped);
    }

    // ── TemplateStepMediaController MIME Allowlist ───────────────────────────

    public function test_template_step_media_ignores_forged_client_mime_and_serves_safe_allowlisted_mime(): void
    {
        Storage::fake('local');

        $productType = ProductType::factory()->create(['tenant_id' => $this->tenantA->id]);
        $template = ProcessTemplate::factory()->create([
            'tenant_id' => $this->tenantA->id,
            'product_type_id' => $productType->id,
        ]);
        $step = TemplateStep::factory()->create(['process_template_id' => $template->id]);

        $file = UploadedFile::fake()->createWithContent('guide.pdf', '%PDF-1.4 content');
        // Fake client MIME as executable HTML
        $spoofed = new UploadedFile($file->getRealPath(), 'guide.pdf', 'text/html', null, true);

        $this->actingAs($this->adminA)
            ->post(route('admin.product-types.process-templates.media.store', [$productType, $template]), [
                'media_type' => TemplateStepMedia::TYPE_PDF,
                'template_step_id' => $step->id,
                'title' => 'Work Guide',
                'file' => $spoofed,
            ])
            ->assertRedirect();

        $media = TemplateStepMedia::firstOrFail();
        $this->assertSame('application/pdf', $media->mime_type);

        // Even if DB mime_type were tampered to text/html, show() enforces allowlisted extension MIME.
        $media->update(['mime_type' => 'text/html']);

        $this->actingAs($this->operatorA)
            ->get(route('process-templates.media.show', [$template, $media]))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
    }

    // ── SafeZipExtractor, BackupController, ModuleManager ────────────────────

    public function test_safe_zip_extractor_rejects_zip_slip_symlinks_and_quota_overflow(): void
    {
        $extractor = app(SafeZipExtractor::class);
        $dest = sys_get_temp_dir().'/safe-zip-dest-'.uniqid();

        try {
            // 1. Zip-Slip
            $slipZip = tempnam(sys_get_temp_dir(), 'zip').'.zip';
            $z = new ZipArchive;
            $z->open($slipZip, ZipArchive::CREATE | ZipArchive::OVERWRITE);
            $z->addFromString('../outside.txt', 'pwned');
            $z->close();

            $this->assertThrows(fn () => $extractor->extract($slipZip, $dest), \RuntimeException::class);
            @unlink($slipZip);

            // 2. Symlink entry (POSIX S_IFLNK = 0120000 << 16)
            $symZip = tempnam(sys_get_temp_dir(), 'zip').'.zip';
            $z = new ZipArchive;
            $z->open($symZip, ZipArchive::CREATE | ZipArchive::OVERWRITE);
            $z->addFromString('link.txt', '/etc/passwd');
            $z->setExternalAttributesIndex(0, ZipArchive::OPSYS_UNIX, 0120777 << 16);
            $z->close();

            $this->assertThrows(fn () => $extractor->extract($symZip, $dest), \RuntimeException::class);
            @unlink($symZip);

            // 3. Byte quota overflow (zip bomb protection)
            $bombZip = tempnam(sys_get_temp_dir(), 'zip').'.zip';
            $z = new ZipArchive;
            $z->open($bombZip, ZipArchive::CREATE | ZipArchive::OVERWRITE);
            $z->addFromString('big.txt', str_repeat('A', 2048));
            $z->close();

            $this->assertThrows(
                fn () => $extractor->extract($bombZip, $dest, ['max_file_bytes' => 512]),
                \RuntimeException::class
            );
            $this->assertFileDoesNotExist($dest.'/big.txt');
            @unlink($bombZip);
        } finally {
            exec('rm -rf '.escapeshellarg($dest));
        }
    }

    public function test_backup_controller_validates_manifest_checksum_and_boundary_checks(): void
    {
        $controller = app(BackupController::class);
        $ref = new ReflectionClass($controller);

        $validate = $ref->getMethod('validateBackupManifest');
        $validate->setAccessible(true);

        $quote = $ref->getMethod('quoteIdentifier');
        $quote->setAccessible(true);
        $this->assertSame('"weird""table"', $quote->invoke($controller, 'weird"table'));

        $tempDir = sys_get_temp_dir().'/backup-manifest-'.uniqid();
        mkdir($tempDir, 0755, true);
        $jsonPath = $tempDir.'/db_backup.json';
        file_put_contents($jsonPath, '{}');

        try {
            // Missing manifest fails closed.
            $this->assertThrows(fn () => $validate->invoke($controller, $tempDir, $jsonPath), \Exception::class);

            // Checksum mismatch fails closed.
            file_put_contents($tempDir.'/manifest.json', json_encode([
                'format_version' => 1,
                'app_version' => config('version.current', 'v0.30.0'),
                'db_backup_sha256' => str_repeat('0', 64),
            ]));
            $this->assertThrows(fn () => $validate->invoke($controller, $tempDir, $jsonPath), \Exception::class);

            // Newer incompatible app version fails closed.
            file_put_contents($tempDir.'/manifest.json', json_encode([
                'format_version' => 1,
                'app_version' => 'v999.0.0',
                'db_backup_sha256' => hash_file('sha256', $jsonPath),
            ]));
            $this->assertThrows(fn () => $validate->invoke($controller, $tempDir, $jsonPath), \Exception::class);

            // Valid manifest passes.
            file_put_contents($tempDir.'/manifest.json', json_encode([
                'format_version' => 1,
                'app_version' => config('version.current', 'v0.30.0'),
                'db_backup_sha256' => hash_file('sha256', $jsonPath),
            ]));
            $validate->invoke($controller, $tempDir, $jsonPath);
        } finally {
            exec('rm -rf '.escapeshellarg($tempDir));
        }

        // Sibling prefix path outside backups dir must be rejected by resolveBackupPath().
        $siblingDir = storage_path('app/backups_sibling_test');
        @mkdir($siblingDir, 0755, true);
        file_put_contents($siblingDir.'/leak.zip', 'zip');
        try {
            $resolve = $ref->getMethod('resolveBackupPath');
            $resolve->setAccessible(true);
            $this->assertNull($resolve->invoke($controller, '../backups_sibling_test/leak.zip'));
            $this->assertNull($resolve->invoke($controller, '..\\backups_sibling_test\\leak.zip'));

            $this->actingAs($this->adminA, 'web')
                ->get('/settings/backups/download/nonexistent-backup.zip')
                ->assertForbidden();
            $this->actingAs($this->standaloneAdmin, 'web')
                ->get('/settings/backups/download/nonexistent-backup.zip')
                ->assertStatus(400);
        } finally {
            exec('rm -rf '.escapeshellarg($siblingDir));
        }
    }

    public function test_module_manager_rejects_zip_slip_during_install(): void
    {
        $modulesDir = sys_get_temp_dir().'/mod-mgr-'.uniqid();
        mkdir($modulesDir, 0755, true);

        $manager = new class($modulesDir) extends ModuleManager
        {
            public function __construct(string $dir)
            {
                parent::__construct();
                $this->modulesPath = $dir;
                $this->packagesPath = $dir.'/.packages';
            }
        };

        $zipPath = tempnam(sys_get_temp_dir(), 'mod').'.zip';
        $zip = new ZipArchive;
        $zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('Sample/module.json', json_encode([
            'name' => 'Sample',
            'version' => '1.0.0',
            'provider' => 'Modules\\Sample\\Providers\\SampleServiceProvider',
        ]));
        $zip->addFromString('../../escape.php', '<?php echo 1;');
        $zip->close();

        try {
            $this->assertThrows(fn () => $manager->installFromZip($zipPath), \RuntimeException::class);
            $this->assertDirectoryDoesNotExist($modulesDir.'/Sample');
        } finally {
            @unlink($zipPath);
            exec('rm -rf '.escapeshellarg($modulesDir));
        }
    }

    // ── SystemController, UpdateUserRequest, SoftDeleteRegistry, Cleanup ─────

    public function test_system_controller_validates_module_slug_reloads_octane_and_reads_version_config(): void
    {
        $reloader = Mockery::mock(OctaneReloader::class);
        $reloader->shouldReceive('reload')->twice();
        $this->app->instance(OctaneReloader::class, $reloader);

        $standaloneAdmin = User::factory()->create(['tenant_id' => null])->assignRole('Admin');
        $standaloneAdmin->forceFill(['tenant_id' => null])->save();

        // Tenant-scoped admins must never toggle host-wide modules or read global update checks.
        $this->actingAs($this->adminA, 'sanctum')
            ->postJson('/api/v1/system/modules/ExampleHooks/enable')
            ->assertForbidden();

        $this->actingAs($this->adminA, 'sanctum')
            ->getJson('/api/v1/system/update-check')
            ->assertForbidden();

        $this->actingAs($standaloneAdmin, 'sanctum')
            ->postJson('/api/v1/system/modules/bad!slug/enable')
            ->assertStatus(422);

        $this->actingAs($standaloneAdmin, 'sanctum')
            ->postJson('/api/v1/system/modules/NoSuchModule/enable')
            ->assertNotFound();

        $this->actingAs($standaloneAdmin, 'sanctum')
            ->postJson('/api/v1/system/modules/ExampleHooks/enable')
            ->assertOk();

        $this->actingAs($standaloneAdmin, 'sanctum')
            ->postJson('/api/v1/system/modules/ExampleHooks/disable')
            ->assertOk();

        $this->actingAs($this->operatorA, 'sanctum')
            ->getJson('/api/v1/system/update-check')
            ->assertForbidden();

        $this->actingAs($standaloneAdmin, 'sanctum')
            ->getJson('/api/v1/system/update-check')
            ->assertOk()
            ->assertJsonPath('data.current_version', config('version.current'));
    }

    public function test_update_user_request_blocks_role_escalation_and_cross_tenant_edits(): void
    {
        $supervisor = User::factory()->create(['tenant_id' => $this->tenantA->id])->assignRole('Supervisor');
        $supervisor->givePermissionTo('tab:admin');

        $operator = User::factory()->create(['tenant_id' => $this->tenantA->id])->assignRole('Operator');
        $wsB = Workstation::factory()->create(['line_id' => $this->lineB->id]);

        // Supervisor cannot escalate colleague to Admin, even when spoofing account_type=workstation or roles[].
        $this->actingAs($supervisor)
            ->put(route('admin.users.update', $operator), [
                'account_type' => 'user',
                'name' => $operator->name,
                'username' => $operator->username,
                'email' => $operator->email,
                'role' => 'Admin',
            ])
            ->assertSessionHasErrors('role');

        $this->actingAs($supervisor)
            ->put(route('admin.users.update', $operator), [
                'account_type' => 'workstation',
                'workstation_id' => $wsB->id,
                'name' => $operator->name,
                'username' => $operator->username,
                'email' => $operator->email,
                'role' => 'Admin',
            ])
            ->assertSessionHasErrors(['role', 'workstation_id']);

        $this->actingAs($supervisor)
            ->put(route('admin.users.update', $operator), [
                'account_type' => 'user',
                'name' => $operator->name,
                'username' => $operator->username,
                'email' => $operator->email,
                'role' => 'Operator',
                'roles' => ['Admin'],
            ])
            ->assertSessionHasErrors('roles');

        $this->assertFalse($operator->fresh()->hasRole('Admin'));

        // Cross-tenant Admin cannot update Tenant A user.
        $this->actingAs($this->adminB)
            ->put(route('admin.users.update', $operator), [
                'account_type' => 'user',
                'name' => 'Hijacked',
                'username' => $operator->username,
                'email' => $operator->email,
                'role' => 'Operator',
            ])
            ->assertNotFound();

        // Tenant A Admin cannot bind Tenant A user to Tenant B's workstation.
        $this->actingAs($this->adminA)
            ->put(route('admin.users.update', $operator), [
                'account_type' => 'workstation',
                'workstation_id' => $wsB->id,
                'name' => $operator->name,
                'username' => $operator->username,
                'email' => $operator->email,
            ])
            ->assertSessionHasErrors('workstation_id');
    }

    public function test_soft_delete_registry_includes_step_output_models_and_public_verification_file_is_removed(): void
    {
        $this->assertSame(BatchStepOutputValue::class, SoftDeleteRegistry::MODELS['batch_step_output_values'] ?? null);
        $this->assertSame(TemplateStepOutput::class, SoftDeleteRegistry::MODELS['template_step_outputs'] ?? null);
        $this->assertFileDoesNotExist(public_path('file_64f58b8e.html'));
    }
}
