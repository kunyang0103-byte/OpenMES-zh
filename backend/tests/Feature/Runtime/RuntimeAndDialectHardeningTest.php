<?php

namespace Tests\Feature\Runtime;

use App\Http\Controllers\Api\V1\PackagingApiController;
use App\Http\Controllers\InstallController;
use App\Http\Middleware\RequestIdMiddleware;
use App\Models\Line;
use App\Models\Material;
use App\Models\MaterialType;
use App\Models\ProcessTemplate;
use App\Models\ProductType;
use App\Models\SerialUnit;
use App\Models\TemplateStep;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\WorkOrderEan;
use App\Services\Material\MaterialService;
use App\Services\WorkOrder\BatchService;
use App\Services\WorkOrder\WorkOrderService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Monolog\Formatter\JsonFormatter;
use PDOException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use Tests\TestCase;

class RuntimeAndDialectHardeningTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
    }

    public function test_no_env_calls_exist_outside_config_in_php_code(): void
    {
        $offenders = [];

        foreach ([app_path(), base_path('routes'), resource_path('views')] as $dir) {
            if (! is_dir($dir)) {
                continue;
            }

            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir));
            foreach ($iterator as $file) {
                if (! $file->isFile() || $file->getExtension() !== 'php') {
                    continue;
                }

                $source = file_get_contents($file->getPathname());
                $tokens = token_get_all($source);
                $count = count($tokens);

                for ($i = 0; $i < $count; $i++) {
                    $token = $tokens[$i];
                    if (! is_array($token) || $token[0] !== T_STRING || strtolower($token[1]) !== 'env') {
                        continue;
                    }

                    // Skip object/static property or method access ($obj->env(), Foo::env(), namespace\env()).
                    $prev = null;
                    for ($p = $i - 1; $p >= 0; $p--) {
                        if (is_array($tokens[$p]) && in_array($tokens[$p][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                            continue;
                        }
                        $prev = $tokens[$p];
                        break;
                    }
                    if (is_array($prev) && in_array($prev[0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_NS_SEPARATOR, T_FUNCTION, T_CONST], true)) {
                        continue;
                    }

                    // Check next non-whitespace token is '('.
                    $next = null;
                    for ($n = $i + 1; $n < $count; $n++) {
                        if (is_array($tokens[$n]) && in_array($tokens[$n][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                            continue;
                        }
                        $next = $tokens[$n];
                        break;
                    }
                    if ($next === '(') {
                        $relativePath = ltrim(str_replace(base_path(), '', $file->getPathname()), '/\\');
                        // Track outside W1-08 ownership (`SystemController.php` is reported separately).
                        if ($relativePath !== 'app/Http/Controllers/Api/V1/SystemController.php') {
                            $offenders[] = $relativePath.':'.$token[2];
                        }
                    }
                }
            }
        }

        $this->assertSame([], $offenders, 'Unexpected env() calls outside config/: '.implode(', ', $offenders));
    }

    public function test_config_app_and_logging_defaults_support_chinese_and_json_logging(): void
    {
        $available = config('app.available_locales');
        $this->assertIsArray($available);
        $this->assertSame('zh-CN', array_key_first($available));
        $this->assertArrayHasKey('en', $available);

        $this->assertNotNull(config('app.octane_live_reload'));
        $this->assertTrue(array_key_exists('installer_preset', config('app')));
        $this->assertSame(JsonFormatter::class, config('logging.channels.json.formatter'));
        $this->assertSame(JsonFormatter::class, config('logging.channels.stderr_json.formatter'));
    }

    public function test_install_controller_reads_installer_preset_from_config(): void
    {
        $controller = new class extends InstallController
        {
            public function exposedPreset(): ?string
            {
                return $this->installerPreset();
            }
        };

        config(['app.installer_preset' => 'sqlite']);
        $this->assertSame('sqlite', $controller->exposedPreset());

        config(['app.installer_preset' => 'pgsql']);
        $this->assertSame('pgsql', $controller->exposedPreset());

        config(['app.installer_preset' => 'mysql']);
        $this->assertSame('mysql', $controller->exposedPreset());

        config(['app.installer_preset' => 'invalid-driver']);
        $this->assertNull($controller->exposedPreset());

        config(['app.installer_preset' => null]);
        $this->assertNull($controller->exposedPreset());
    }

    public function test_request_id_middleware_mints_propagates_and_sanitizes_headers(): void
    {
        $minted = $this->getJson('/api/health');
        $minted->assertOk();
        $generatedId = $minted->headers->get(RequestIdMiddleware::HEADER);
        $this->assertNotEmpty($generatedId);
        $this->assertTrue(Str::isUuid($generatedId));
        $this->assertSame($generatedId, Context::get('request_id'));

        $propagated = $this->withHeaders([
            RequestIdMiddleware::HEADER => 'trace-req_01.ok',
        ])->getJson('/api/health');
        $propagated->assertOk();
        $this->assertSame('trace-req_01.ok', $propagated->headers->get(RequestIdMiddleware::HEADER));
        $this->assertSame('trace-req_01.ok', Context::get('request_id'));

        $sanitized = $this->withHeaders([
            RequestIdMiddleware::HEADER => "bad\nid<script>alert(1)</script>",
        ])->getJson('/api/health');
        $sanitized->assertOk();
        $cleanId = $sanitized->headers->get(RequestIdMiddleware::HEADER);
        $this->assertNotSame("bad\nid<script>alert(1)</script>", $cleanId);
        $this->assertTrue(Str::isUuid($cleanId));
    }

    public function test_stateless_api_routes_sync_locale_and_view_composer_tracks_request_locale(): void
    {
        DB::table('system_settings')->updateOrInsert(
            ['key' => 'language'],
            ['value' => json_encode('zh-CN'), 'updated_at' => now()]
        );

        $apiResponse = $this->getJson('/api/health');
        $apiResponse->assertOk();
        $this->assertSame('zh-CN', App::getLocale());
        $this->assertSame('zh-CN', config('app.locale'));

        App::setLocale('zh-CN');
        $zhView = view('offline');
        $this->assertNotEmpty($zhView->render());
        $this->assertSame('zh-CN', $zhView->getData()['currentLocale'] ?? null);
        $this->assertSame('简体中文', $zhView->getData()['currentLocaleName'] ?? null);

        App::setLocale('en');
        $enView = view('offline');
        $this->assertNotEmpty($enView->render());
        $this->assertSame('en', $enView->getData()['currentLocale'] ?? null);
        $this->assertSame('English', $enView->getData()['currentLocaleName'] ?? null);
    }

    public function test_cross_db_search_macros_handle_case_wildcards_and_unicode_json(): void
    {
        $type = MaterialType::create(['code' => 'SEAL', 'name' => '密封件']);
        Material::create([
            'code' => 'MAT-A1',
            'name' => '100% Cotton Filter',
            'external_code' => 'EXT-Alpha',
            'material_type_id' => $type->id,
            'unit_of_measure' => 'pcs',
        ]);
        Material::create([
            'code' => 'MAT-B2',
            'name' => '1000 Cotton Filter',
            'external_code' => 'EXT-Beta',
            'material_type_id' => $type->id,
            'unit_of_measure' => 'pcs',
        ]);
        Material::create([
            'code' => 'MAT-C3',
            'name' => 'Seal_Ring!Special',
            'external_code' => 'EXT-Gamma',
            'material_type_id' => $type->id,
            'unit_of_measure' => 'pcs',
        ]);

        $percentMatches = DB::table('materials')
            ->whereContains('name', '100%')
            ->pluck('code')
            ->all();
        $this->assertSame(['MAT-A1'], $percentMatches);

        $caseAndSpecial = DB::table('materials')
            ->whereContains('name', '_ring!s')
            ->orWhereContains('external_code', 'alpha')
            ->orderBy('code')
            ->pluck('code')
            ->all();
        $this->assertSame(['MAT-A1', 'MAT-C3'], $caseAndSpecial);

        $line = Line::factory()->create();
        $product = ProductType::factory()->create();
        $template = ProcessTemplate::factory()->create(['product_type_id' => $product->id]);
        TemplateStep::factory()->create(['process_template_id' => $template->id, 'step_number' => 1]);

        $wo1 = WorkOrder::factory()->create([
            'order_no' => 'WO-EXTRA-1',
            'line_id' => $line->id,
            'product_type_id' => $product->id,
            'extra_data' => ['note' => '耐高温密封圈', 'supplier' => 'Jereh-Test'],
        ]);
        WorkOrder::factory()->create([
            'order_no' => 'WO-EXTRA-2',
            'line_id' => $line->id,
            'product_type_id' => $product->id,
            'extra_data' => ['note' => '普通垫片', 'supplier' => 'Other'],
        ]);

        $unicodeMatches = WorkOrder::query()
            ->whereJsonTextContains('extra_data', '耐高温')
            ->pluck('order_no')
            ->all();
        $this->assertSame([$wo1->order_no], $unicodeMatches);

        $asciiMatches = WorkOrder::query()
            ->whereJsonTextContains('extra_data', 'jereh-test')
            ->pluck('order_no')
            ->all();
        $this->assertSame([$wo1->order_no], $asciiMatches);
    }

    public function test_material_service_workstation_and_packaging_search_work_without_pgsql_ilike(): void
    {
        $type = MaterialType::create(['code' => 'RAW', 'name' => '原料']);
        Material::create([
            'code' => 'M-100',
            'name' => '100% Pure Copper',
            'external_code' => 'EX-COPPER',
            'material_type_id' => $type->id,
            'unit_of_measure' => 'kg',
        ]);
        Material::create([
            'code' => 'M-200',
            'name' => '1000 Alloy',
            'external_code' => 'EX-ALLOY',
            'material_type_id' => $type->id,
            'unit_of_measure' => 'kg',
        ]);

        $serviceResults = app(MaterialService::class)->list(['search' => '100%'])->pluck('code')->all();
        $this->assertSame(['M-100'], $serviceResults);

        $line = Line::factory()->create();
        $product = ProductType::factory()->create(['name' => 'High Pressure Pump']);
        $template = ProcessTemplate::factory()->create(['product_type_id' => $product->id]);
        TemplateStep::factory()->create(['process_template_id' => $template->id, 'step_number' => 1]);

        $matchingWo = WorkOrder::factory()->create([
            'order_no' => 'WO-100%-ALPHA',
            'line_id' => $line->id,
            'product_type_id' => $product->id,
            'status' => WorkOrder::STATUS_IN_PROGRESS,
            'extra_data' => ['spec' => '耐高温高压'],
        ]);
        $otherWo = WorkOrder::factory()->create([
            'order_no' => 'WO-1000-BETA',
            'line_id' => $line->id,
            'product_type_id' => $product->id,
            'status' => WorkOrder::STATUS_IN_PROGRESS,
            'extra_data' => ['spec' => '常温'],
        ]);

        $operator = User::factory()->create();
        $operator->assignRole('Operator');
        $operator->lines()->attach($line->id);

        $workstationResp = $this->actingAs($operator)
            ->withSession(['selected_line_id' => $line->id])
            ->get('/operator/workstation?search=耐高温');
        $workstationResp->assertOk();
        $wsOrders = $workstationResp->getOriginalContent()->getData()['page']['props']['workOrders'] ?? [];
        $this->assertCount(1, $wsOrders);
        $this->assertSame($matchingWo->id, $wsOrders[0]['id']);

        $supervisor = User::factory()->create();
        $supervisor->assignRole('Supervisor');

        $eanResp = $this->actingAs($supervisor)->get('/packaging/eans?search=100%');
        $eanResp->assertOk();
        $eanOrders = $eanResp->getOriginalContent()->getData()['page']['props']['workOrders']['data'] ?? [];
        $this->assertCount(1, $eanOrders);
        $this->assertSame($matchingWo->id, $eanOrders[0]['id']);

        WorkOrderEan::create(['work_order_id' => $matchingWo->id, 'ean' => '6901%1234567']);
        WorkOrderEan::create(['work_order_id' => $otherWo->id, 'ean' => '690101234567']);

        $apiController = new PackagingApiController;
        $apiResp = $apiController->listEans(Request::create('/api/v1/packaging/eans', 'GET', ['q' => '6901%']));
        $payload = $apiResp->getData(true);
        $this->assertSame(1, $payload['meta']['total']);
        $this->assertSame('6901%1234567', $payload['data'][0]['ean']);
    }

    public function test_batch_step_controllers_return_422_and_flash_error_for_domain_exceptions(): void
    {
        $line = Line::factory()->create();
        $product = ProductType::factory()->create();
        $template = ProcessTemplate::factory()->create(['product_type_id' => $product->id]);
        TemplateStep::factory()->create(['process_template_id' => $template->id, 'step_number' => 1]);
        $wo = WorkOrder::factory()->create([
            'line_id' => $line->id,
            'product_type_id' => $product->id,
            'status' => WorkOrder::STATUS_ACCEPTED,
        ]);
        $batch = app(WorkOrderService::class)->createBatch($wo, 5);
        $step = $batch->steps()->firstOrFail();

        $operator = User::factory()->create();
        $operator->assignRole('Operator');
        $operator->lines()->attach($line->id);
        $token = $operator->createToken('test')->plainTextToken;

        $this->mock(BatchService::class, function ($mock) {
            $mock->shouldReceive('startStep')
                ->andThrow(new \DomainException('工步尚不可开始'));
        });

        $apiDomain = $this->withToken($token)->postJson("/api/v1/batch-steps/{$step->id}/start");
        $apiDomain->assertStatus(422)
            ->assertJsonFragment(['message' => '工步尚不可开始']);

        $webDomain = $this->actingAs($operator, 'web')
            ->withSession(['selected_line_id' => $line->id])
            ->post("/operator/batch-step/{$step->id}/start");
        $webDomain->assertRedirect()->assertSessionHas('error', '工步尚不可开始');
    }

    public function test_batch_step_controllers_do_not_swallow_unexpected_throwables_or_pdo_errors(): void
    {
        $line = Line::factory()->create();
        $product = ProductType::factory()->create();
        $template = ProcessTemplate::factory()->create(['product_type_id' => $product->id]);
        TemplateStep::factory()->create(['process_template_id' => $template->id, 'step_number' => 1]);
        $wo = WorkOrder::factory()->create([
            'line_id' => $line->id,
            'product_type_id' => $product->id,
            'status' => WorkOrder::STATUS_ACCEPTED,
        ]);
        $batch = app(WorkOrderService::class)->createBatch($wo, 5);
        $step = $batch->steps()->firstOrFail();

        $operator = User::factory()->create();
        $operator->assignRole('Operator');
        $operator->lines()->attach($line->id);
        $token = $operator->createToken('test')->plainTextToken;

        $this->mock(BatchService::class, function ($mock) {
            $mock->shouldReceive('startStep')
                ->andThrow(new RuntimeException('Unexpected storage corruption'));
        });

        $apiUnexpected = $this->withToken($token)->postJson("/api/v1/batch-steps/{$step->id}/start");
        $apiUnexpected->assertStatus(500);

        $webUnexpected = $this->actingAs($operator, 'web')
            ->withSession(['selected_line_id' => $line->id])
            ->post("/operator/batch-step/{$step->id}/start");
        $webUnexpected->assertStatus(500);

        // PDOException in WorkOrderService::createBatch on web batch creation must not be swallowed.
        $this->mock(WorkOrderService::class, function ($mock) {
            $mock->shouldReceive('createBatch')
                ->andThrow(new PDOException('SQLSTATE[HY000]: connection dropped'));
        });

        $webPdo = $this->actingAs($operator, 'web')
            ->withSession(['selected_line_id' => $line->id])
            ->post('/operator/batch', [
                'work_order_id' => $wo->id,
                'target_qty' => 1,
            ]);
        $webPdo->assertStatus(500);
    }

    public function test_prune_expired_photo_tokens_command_schedules_and_rate_limiters(): void
    {
        $user = User::factory()->create();
        $line = Line::factory()->create();
        $pt = ProductType::factory()->create();
        $tpl = ProcessTemplate::factory()->create(['product_type_id' => $pt->id]);
        TemplateStep::factory()->create(['process_template_id' => $tpl->id, 'step_number' => 1]);
        $revId = DB::table('product_revisions')->insertGetId([
            'product_type_id' => $pt->id,
            'revision_code' => 'A',
            'process_template_id' => $tpl->id,
            'lifecycle_status' => 'released',
            'released_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $wo = WorkOrder::factory()->create(['line_id' => $line->id, 'product_type_id' => $pt->id]);
        $releaseId = DB::table('execution_releases')->insertGetId([
            'work_order_id' => $wo->id,
            'product_revision_id' => $revId,
            'version' => 1,
            'plan' => '{}',
            'created_at' => now(),
        ]);
        $batch = app(WorkOrderService::class)->createBatch($wo, 1);
        $unit = SerialUnit::create([
            'serial_no' => 'SN-PRUNE-001',
            'work_order_id' => $wo->id,
            'batch_id' => $batch->id,
            'status' => 'in_production',
        ]);
        $cardId = DB::table('execution_cards')->insertGetId([
            'work_order_id' => $wo->id,
            'release_id' => $releaseId,
            'serial_unit_id' => $unit->id,
            'batch_id' => $batch->id,
            'ordinal' => 1,
            'cycle' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $insertToken = function (string $suffix, $expiresAt, $revokedAt = null) use ($cardId, $unit, $user): string {
            $hash = hash('sha256', 'tok-'.$suffix);
            DB::table('execution_photo_upload_tokens')->insert([
                'card_id' => $cardId,
                'serial_unit_id' => $unit->id,
                'step_no' => 1,
                'cycle' => 1,
                'action_id' => 'act-'.$suffix,
                'token_hash' => $hash,
                'item_id' => 1,
                'created_by' => $user->id,
                'expires_at' => $expiresAt,
                'revoked_at' => $revokedAt,
                'created_at' => now()->subDays(3),
                'updated_at' => now()->subDays(3),
            ]);

            return $hash;
        };

        $oldExpired = $insertToken('old-expired', now()->subHours(48));
        $recentExpired = $insertToken('recent-expired', now()->subHours(2));
        $revoked = $insertToken('revoked', now()->addHours(12), now()->subHours(30));
        $active = $insertToken('active', now()->addHours(24), null);

        $this->artisan('mes:prune-photo-tokens', ['--hours' => -1])->assertExitCode(2);

        // Retain recent 24h window: only the 48h-old expired & 30h-old revoked tokens should be deleted.
        $this->artisan('mes:prune-photo-tokens', ['--hours' => 24])->assertExitCode(0);
        $this->assertDatabaseMissing('execution_photo_upload_tokens', ['token_hash' => $oldExpired]);
        $this->assertDatabaseMissing('execution_photo_upload_tokens', ['token_hash' => $revoked]);
        $this->assertDatabaseHas('execution_photo_upload_tokens', ['token_hash' => $recentExpired]);
        $this->assertDatabaseHas('execution_photo_upload_tokens', ['token_hash' => $active]);

        // Zero retention: recent expired token is also pruned, active remains.
        $this->artisan('mes:prune-photo-tokens')->assertExitCode(0);
        $this->assertDatabaseMissing('execution_photo_upload_tokens', ['token_hash' => $recentExpired]);
        $this->assertDatabaseHas('execution_photo_upload_tokens', ['token_hash' => $active]);

        // Verify scheduled commands.
        $scheduledCommands = collect(app(Schedule::class)->events())
            ->map(fn ($event) => (string) ($event->command ?? ''))
            ->implode("\n");
        $this->assertStringContainsString('mes:prune-photo-tokens', $scheduledCommands);
        $this->assertStringContainsString('mes:reconcile-inventory', $scheduledCommands);
        $this->assertStringContainsString('webhooks:sweep-pending', $scheduledCommands);

        // Verify rate limiters on sensitive upload/mobile-token endpoints.
        $routes = Route::getRoutes();
        foreach ([
            'mes-execution.evidence-upload',
            'mes-execution.mobile-token',
            'mes-execution.test-upload',
            'mes-inline.evidence-upload',
            'mes-inline.mobile-token',
            'mes-inline.inline-upload',
            'admin.import.upload',
            'supervisor.import.upload',
            'admin.modules.upload',
            'settings.backups.upload',
        ] as $routeName) {
            $route = $routes->getByName($routeName);
            $this->assertNotNull($route, "Missing route {$routeName}");
            $middleware = implode('|', $route->gatherMiddleware());
            $this->assertStringContainsString('throttle:', $middleware, "Missing throttle on {$routeName}");
        }
    }

    public function test_frontend_satellites_ui_tokens_and_docker_hardening_invariants(): void
    {
        $repoRoot = dirname(base_path());

        foreach ([
            resource_path('js/Pages/admin/AuditLogs.jsx'),
            resource_path('js/Pages/admin/logs/Activity.jsx'),
            resource_path('js/Pages/admin/logs/System.jsx'),
            resource_path('js/Pages/admin/reports/Index.jsx'),
            resource_path('js/Pages/admin/cost-reports/Index.jsx'),
            resource_path('js/Pages/packaging/eans/Index.jsx'),
        ] as $jsxPath) {
            $content = file_get_contents($jsxPath);
            $this->assertNotFalse($content);
            $this->assertStringNotContainsString('dangerouslySetInnerHTML', $content, $jsxPath);
        }

        $desktopMain = file_get_contents($repoRoot.'/desktop/src/main.ts');
        $this->assertNotFalse($desktopMain);
        $this->assertStringNotContainsString('.innerHTML', $desktopMain);
        $this->assertStringContainsString('createElement', $desktopMain);
        $this->assertStringContainsString('textContent', $desktopMain);

        $desktopRs = file_get_contents($repoRoot.'/desktop/src-tauri/src/lib.rs');
        $this->assertNotFalse($desktopRs);
        $this->assertStringNotContainsString('hostname', $desktopRs);
        $this->assertStringContainsString('aarch64', $desktopRs);
        $this->assertStringContainsString('spawn_blocking', $desktopRs);
        $this->assertStringContainsString('UdpSocket', $desktopRs);
        $this->assertStringContainsString('pick_sha256', $desktopRs);
        $this->assertStringContainsString('https://', $desktopRs);

        $tokensTs = file_get_contents($repoRoot.'/packages/ui/src/tokens/index.ts');
        $this->assertNotFalse($tokensTs);
        $this->assertStringContainsString('page:', $tokensTs);
        $this->assertStringContainsString('inkHover:', $tokensTs);
        $this->assertStringContainsString('selected:', $tokensTs);

        $mobileEn = json_decode(file_get_contents($repoRoot.'/mobile/lang/en.json'), true, 512, JSON_THROW_ON_ERROR);
        $mobileZh = json_decode(file_get_contents($repoRoot.'/mobile/lang/zh-CN.json'), true, 512, JSON_THROW_ON_ERROR);
        $missingKeys = array_diff(array_keys($mobileEn), array_keys($mobileZh));
        $this->assertSame([], array_values($missingKeys));

        $mobileI18n = file_get_contents($repoRoot.'/mobile/lib/i18n.ts');
        $this->assertNotFalse($mobileI18n);
        $this->assertStringContainsString("'zh-CN'", $mobileI18n);

        $mobileInspections = file_get_contents($repoRoot.'/mobile/api/inspections.ts');
        $this->assertNotFalse($mobileInspections);
        $completePos = strpos($mobileInspections, 'export const completeInspection');
        $this->assertNotFalse($completePos);
        $completeSlice = substr($mobileInspections, $completePos, 260);
        $this->assertMatchesRegularExpression('/\bapi\s*\.post\b/', $completeSlice);
        $this->assertDoesNotMatchRegularExpression('/\bapi\s*\.patch\b/', $completeSlice);

        $mobileCustomFields = file_get_contents($repoRoot.'/mobile/api/customFields.ts');
        $this->assertNotFalse($mobileCustomFields);
        $this->assertStringContainsString('/api/v1/custom-fields', $mobileCustomFields);

        $mobileClient = file_get_contents($repoRoot.'/mobile/api/client.ts');
        $this->assertNotFalse($mobileClient);
        $this->assertStringContainsString('timeout: 15000', $mobileClient);

        $mobileAuthStore = file_get_contents($repoRoot.'/mobile/stores/authStore.ts');
        $this->assertNotFalse($mobileAuthStore);
        $this->assertStringContainsString('openmes.auth.token', $mobileAuthStore);
        $this->assertStringContainsString('openmes.auth.profile', $mobileAuthStore);

        $dockerCompose = file_get_contents($repoRoot.'/docker-compose.yml');
        $this->assertNotFalse($dockerCompose);
        $this->assertStringContainsString('/api/ready', $dockerCompose);
        $this->assertStringContainsString('LOG_STACK:-daily', $dockerCompose);
        $this->assertStringContainsString('LOG_LEVEL:-info', $dockerCompose);
        $this->assertSame(1, substr_count($dockerCompose, 'backend_cache:/var/www/html/bootstrap/cache'));
    }
}
