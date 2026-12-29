<?php

namespace Tests\Feature\Api;

use App\Models\EngineeringDocument;
use App\Models\Line;
use App\Models\Material;
use App\Models\ProcessTemplate;
use App\Models\ProductRevision;
use App\Models\ProductType;
use App\Models\StationTerminal;
use App\Models\Subassembly;
use App\Models\TemplateStep;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\Workstation;
use App\Services\Execution\Execution;
use App\Services\Execution\StationBadgeAccess;
use App\Services\Traceability\ShippedUnitTrace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;
use ZipArchive;

class MesEngineeringDocumentsBffTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/mes/v1/engineering/documents';

    private const INLINE = '/station-terminal/inline/engineering-documents/orders/';

    protected function setUp(): void
    {
        parent::setUp();
        config(['engineering.disk' => 'local']);
        Storage::fake('local');
    }

    private function actor(string $role = 'Admin', ?int $tenant = null, array $attributes = []): User
    {
        return User::factory()->create(['tenant_id' => $tenant, ...$attributes])->assignRole(Role::findOrCreate($role, 'web'));
    }

    private function upload(int $material, string $revision = 'A'): array
    {
        return [
            'entity_type' => 'material', 'entity_id' => $material, 'revision' => $revision,
            'file' => UploadedFile::fake()->createWithContent('model.html', '<script>window.model = 1;</script>'),
        ];
    }

    private function archive(array $files): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'viewer');
        try {
            $zip = new ZipArchive;
            $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
            foreach ($files as $name => $contents) {
                $zip->addFromString($name, $contents);
            }
            $zip->close();

            return UploadedFile::fake()->createWithContent('model.zip', file_get_contents($path));
        } finally {
            unlink($path);
        }
    }

    public function test_engineer_uploads_and_signs_single_html_using_the_request_origin(): void
    {
        $engineer = $this->actor('工艺工程师')->givePermissionTo(Permission::findOrCreate(Execution::ENGINEER, 'web'));
        $material = Material::factory()->create();
        $id = $this->actingAs($engineer)->postJson(self::API, $this->upload($material->id))
            ->assertCreated()->assertJsonMissingPath('data.storage_path')->assertJsonPath('data.entry_point', 'index.html')
            ->assertJsonPath('data.lifecycle_status', 'draft')->json('data.id');
        $this->postJson(self::API, $this->upload($material->id))->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->getJson(self::API.'?entity_type=material&entity_id='.$material->id)
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonMissingPath('data.0.storage_path');
        $download = $this->getJson(self::API."/{$id}/download")->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringStartsWith('attachment', $download->headers->get('Content-Disposition'));
        $this->assertTrue($download->headers->hasCacheControlDirective('no-store'));

        $origin = 'http://192.0.2.10:8091';
        $response = $this->getJson($origin.self::API."/{$id}/viewer-url")->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
        $url = $response->json('data.url');
        $this->assertStringStartsWith($origin.'/', $url);
        $viewer = $this->get($url)->assertOk()->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertHeader('X-Content-Type-Options', 'nosniff')->assertSee('window.model', false);
        $csp = $viewer->headers->get('Content-Security-Policy');
        foreach (['sandbox allow-scripts', "script-src {$origin} 'unsafe-inline'", "frame-ancestors {$origin}",
            "connect-src 'none'", "object-src 'none'", "form-action 'none'", "base-uri 'none'"] as $directive) {
            $this->assertStringContainsString($directive, $csp);
        }
        $this->assertStringNotContainsString('allow-same-origin', $csp);
        $this->travel((int) config('engineering.viewer_url_ttl') + 1)->seconds();
        $this->get($url)->assertForbidden();
    }

    public function test_proxy_viewer_and_nested_assets_keep_the_mount_and_require_valid_signatures(): void
    {
        $origin = 'https://mes.example.test';
        $meta = $this->upload(Material::factory()->create()->id);
        $id = $this->actingAs($this->actor())->postJson(self::API, [
            ...$meta,
            'file' => $this->archive([
                'pages/model.html' => '<script src="../assets/model.js"></script>',
                'assets/model.js' => 'window.model = 2;',
            ]),
            'entry_point' => 'pages/model.html',
        ])->assertCreated()->json('data.id');

        foreach (['/app/mes' => true, '/app-test/mes' => false] as $mount => $forwarded) {
            config(['session.path' => $mount]);
            $headers = $forwarded ? ['X-Forwarded-Prefix' => $mount] : [];
            $toUpstream = static fn (string $url) => str_replace($origin.$mount.'/', $origin.'/', $url);
            $url = $this->getJson($origin.self::API."/{$id}/viewer-url", $headers)->assertOk()->json('data.url');
            $this->assertStringStartsWith($origin.$mount."/engineering/viewer/{$id}/pages/model.html?", $url);
            $html = $this->get($toUpstream($url), $headers)->assertOk()->getContent();
            $this->assertSame(1, preg_match('/src="([^"]+)"/', $html, $matches));
            $script = html_entity_decode($matches[1]);
            $this->assertStringStartsWith($origin.$mount."/engineering/viewer/{$id}/assets/model.js?", $script);
            $this->get($toUpstream($script), $headers)->assertOk()->assertSee('window.model', false);
            $this->get($toUpstream($script).'&extra=1', $headers)->assertForbidden();
            if ($forwarded) {
                $this->get($toUpstream($url), ['X-Forwarded-Prefix' => '/app-test/mes'])->assertForbidden();
            }
        }
    }

    public function test_archive_paths_entry_points_and_size_limits(): void
    {
        $this->actingAs($this->actor());
        $meta = $this->upload(Material::factory()->create()->id);
        $files = ['././viewer.htm' => '<html>模型</html>', './parts/model.glb' => 'glTF', 'part.svg' => '<svg/>'];
        foreach (['../outside.js', './D:/viewer.js', 'C:\\viewer.js', '/viewer.js'] as $bad) {
            $this->postJson(self::API, [...$meta, 'file' => $this->archive([...$files, $bad => ''])])
                ->assertUnprocessable()->assertJsonValidationErrors('file');
        }
        foreach (['part.svg', 'viewer.js', 'missing.html'] as $bad) {
            $this->postJson(self::API, [...$meta, 'file' => $this->archive($files), 'entry_point' => $bad])->assertUnprocessable();
        }
        $this->assertDatabaseCount('engineering_documents', 0);
        $id = $this->postJson(self::API, [...$meta, 'file' => $this->archive($files), 'entry_point' => './viewer.htm'])
            ->assertCreated()->assertJsonPath('data.entry_point', 'viewer.htm')->json('data.id');
        Storage::disk('local')->assertExists("engineering/interactive/{$id}/parts/model.glb");

        config(['engineering.max_extracted_file_bytes' => 8, 'engineering.max_upload_bytes' => 1024]);
        $meta['revision'] = 'B';
        $this->postJson(self::API, $meta)->assertUnprocessable()->assertJsonValidationErrors('file');
        foreach (['view.exe', 'model.step'] as $name) {
            $this->postJson(self::API, [...$meta, 'file' => UploadedFile::fake()->create($name, $name === 'view.exe' ? 1 : 2)])
                ->assertUnprocessable()->assertJsonValidationErrors('file');
        }
        $this->postJson(self::API, [...$meta, 'revision' => str_repeat('x', 41), 'effective_from' => '2026-10-02', 'effective_to' => '2026-10-01'])
            ->assertUnprocessable()->assertJsonValidationErrors(['revision', 'effective_to']);
    }

    public function test_pdf_download_and_release_history_are_protected_even_after_obsolescence(): void
    {
        $this->actingAs($this->actor('Supervisor'));
        $meta = $this->upload(Material::factory()->create()->id);
        $file = UploadedFile::fake()->createWithContent('drawing.pdf', "%PDF-1.4\n%%EOF\n");
        $id = $this->postJson(self::API, [...$meta, 'file' => $file])->assertCreated()->assertJsonPath('data.package_type', 'pdf')->json('data.id');
        $base = self::API.'/'.$id;
        $this->getJson($base.'/viewer-url')->assertUnprocessable()->assertJsonValidationErrors('document');
        $download = $this->getJson($base.'/download')->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('inline', $download->headers->get('Content-Disposition'));
        $this->postJson($base.'/obsolete')->assertUnprocessable();
        $this->postJson($base.'/release')->assertOk()->assertJsonPath('data.lifecycle_status', 'released');
        $this->postJson($base.'/release')->assertUnprocessable();
        $this->deleteJson($base)->assertUnprocessable();
        $this->postJson($base.'/obsolete')->assertOk()->assertJsonPath('data.lifecycle_status', 'obsolete');
        $this->postJson($base.'/obsolete')->assertUnprocessable();
        $this->postJson($base.'/release')->assertUnprocessable();
        $this->deleteJson($base)->assertUnprocessable();

        foreach (['plain text', '<svg xmlns="http://www.w3.org/2000/svg"/>'] as $invalid) {
            Storage::disk('local')->put(EngineeringDocument::findOrFail($id)->storage_path, $invalid);
            $unsafe = $this->getJson($base.'/download')->assertOk()->assertHeader('Content-Type', 'application/octet-stream');
            $this->assertStringStartsWith('attachment', $unsafe->headers->get('Content-Disposition'));
        }
        $draft = $this->postJson(self::API, $meta)->assertCreated()->json('data.id');
        $this->deleteJson(self::API.'/'.$draft)->assertOk();
        $this->assertSoftDeleted('engineering_documents', ['id' => $draft]);
    }

    public function test_all_owner_types_are_scoped_and_only_single_factory_allows_unassigned_subassemblies(): void
    {
        $tenant = Tenant::factory()->create()->id;
        $global = $this->actor();
        $local = $this->actor(tenant: $tenant);
        $owners = [];
        foreach ([null, $tenant] as $scope) {
            $product = ProductType::factory()->create(['tenant_id' => $scope]);
            $template = ProcessTemplate::factory()->create(['tenant_id' => $scope, 'product_type_id' => $product->id]);
            $owners[] = [
                'product_type' => $product->id,
                'product_revision' => ProductRevision::factory()->create(['product_type_id' => $product->id])->id,
                'subassembly' => Subassembly::create(['code' => 'S'.$product->id, 'name' => '组件', 'product_type_id' => $product->id])->id,
                'process_template' => $template->id,
                'template_step' => TemplateStep::factory()->create(['process_template_id' => $template->id])->id,
                'material' => Material::factory()->create(['tenant_id' => $scope])->id,
            ];
        }
        $orphan = Subassembly::create(['code' => 'UNBOUND', 'name' => '未分配']);
        $mixed = ProcessTemplate::factory()->create(['tenant_id' => $tenant, 'product_type_id' => $owners[0]['product_type'], 'version' => 2, 'is_active' => false]);
        $step = TemplateStep::factory()->create(['process_template_id' => $mixed->id]);

        foreach ([$global, $local] as $index => $actor) {
            $this->actingAs($actor);
            foreach ($owners[$index] as $type => $id) {
                $base = self::API.'?entity_type='.$type.'&entity_id=';
                $this->getJson($base.$id)->assertOk();
                $this->getJson($base.$owners[1 - $index][$type])->assertNotFound();
            }
            $this->getJson(self::API.'?entity_type=subassembly&entity_id='.$orphan->id)->assertStatus($index ? 404 : 200);
            $this->getJson(self::API.'?entity_type=process_template&entity_id='.$mixed->id)->assertNotFound();
            $this->getJson(self::API.'?entity_type=template_step&entity_id='.$step->id)->assertNotFound();
            $this->postJson(self::API, $this->upload($owners[1 - $index]['material']))->assertNotFound();
        }
    }

    public function test_personal_and_badge_reads_check_both_snapshot_membership_and_ownership(): void
    {
        $tenant = Tenant::factory()->create()->id;
        $admin = $this->actor(tenant: $tenant);
        $material = Material::factory()->create(['tenant_id' => $tenant]);
        $foreign = EngineeringDocument::factory()->released()->create();
        $line = Line::factory()->create(['tenant_id' => $tenant]);
        $station = Workstation::factory()->create(['line_id' => $line->id]);
        $otherLine = Line::factory()->create(['tenant_id' => $tenant]);
        $this->actingAs($admin);
        $id = $this->postJson(self::API, $this->upload($material->id))->assertCreated()->json('data.id');
        $this->postJson(self::API."/{$id}/release")->assertOk();
        $new = $this->postJson(self::API, $this->upload($material->id, 'B'))->assertCreated()->json('data.id');
        $snapshot = ['engineering_documents' => [
            ['document_id' => $id, 'original_filename' => '冻结图纸.html', 'revision' => 'A', 'package_type' => 'interactive_html', 'storage_path' => 'private'],
            ['document_id' => $foreign->id, 'original_filename' => '其他租户.html'],
        ]];
        $order = WorkOrder::factory()->create(['tenant_id' => $tenant, 'line_id' => $line->id, 'process_snapshot' => $snapshot]);
        $other = WorkOrder::factory()->create(['tenant_id' => $tenant, 'line_id' => $otherLine->id, 'process_snapshot' => $snapshot]);
        $this->postJson(self::API."/{$id}/obsolete")->assertOk();
        $material->delete();

        $personal = "/api/mes/v1/orders/{$order->id}/engineering-documents";
        $this->getJson($personal)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.original_filename', '冻结图纸.html')
            ->assertJsonMissingPath('data.0.storage_path');
        $this->getJson($personal."/{$id}/viewer-url")->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->getJson($personal."/{$id}/download")->assertOk();
        $this->getJson($personal."/{$new}/viewer-url")->assertNotFound();
        $this->getJson($personal."/{$foreign->id}/download")->assertNotFound();
        $this->getJson(self::API."/{$foreign->id}/download")->assertNotFound();
        $this->postJson(self::API."/{$foreign->id}/obsolete")->assertNotFound();
        $assigned = $this->actor('访客', $tenant);
        $assigned->lines()->attach($line->id);
        $this->actingAs($assigned)->getJson($personal)->assertForbidden();
        $this->getJson($personal."/{$id}/viewer-url")->assertForbidden();
        $this->getJson($personal."/{$id}/download")->assertForbidden();

        $operator = $this->actor('Operator', $tenant)->givePermissionTo(Permission::findOrCreate(Execution::OPERATE, 'web'));
        $this->actingAs($operator)->getJson($personal)->assertNotFound();
        $operator->lines()->attach([$line->id, $otherLine->id]);
        $this->getJson($personal)->assertOk()->assertJsonPath('data.0.document_id', $id);
        app(StationBadgeAccess::class)->assign($admin, $operator->id, '70000964');
        $token = bin2hex(random_bytes(32));
        StationTerminal::create([
            'workstation_id' => $station->id, 'tenant_id' => $tenant,
            'token_hash' => hash('sha256', $token), 'bound_at' => now(),
        ]);
        $this->actingAsGuest('web')->withCredentials()->withCookie(StationBadgeAccess::COOKIE, $token);
        $inline = self::INLINE.$order->id;
        $this->getJson($inline)->assertUnauthorized();
        $session = $this->postJson('/station-terminal/badge', ['code' => '70000964', 'revision' => 0, 'intent' => 'enter'])
            ->assertOk()->json('worker.session_id');
        $headers = ['X-Station-Session' => $session];
        $this->getJson($inline)->assertStatus(409);
        $this->getJson($inline, ['X-Station-Session' => 'expired'])->assertConflict();
        $this->getJson($inline, $headers)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.document_id', $id);
        $this->getJson($inline."/{$id}/viewer-url", $headers)->assertOk();
        $this->getJson($inline."/{$id}/download", $headers)->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->getJson($inline."/{$new}/download", $headers)->assertNotFound();
        $this->getJson($inline."/{$foreign->id}/viewer-url", $headers)->assertNotFound();
        $this->getJson(self::INLINE.$other->id, $headers)->assertNotFound();
    }

    public function test_access_rejects_dedicated_accounts_and_distinguishes_read_from_management(): void
    {
        $material = Material::factory()->create();
        $path = self::API.'?entity_type=material&entity_id='.$material->id;
        $this->getJson($path)->assertUnauthorized();
        foreach ([
            $this->actor(ShippedUnitTrace::ROLE)->assignRole(Role::findOrCreate('Admin', 'web')),
            $this->actor(attributes: ['account_type' => 'workstation']),
            $this->actor(attributes: ['force_password_change' => true]),
        ] as $actor) {
            $this->actingAs($actor)->getJson($path)->assertForbidden();
            $this->postJson(self::API)->assertForbidden();
            $this->getJson('/api/mes/v1/orders/1/engineering-documents')->assertForbidden();
        }
        foreach ([Execution::QUALITY, 'view engineering documents', 'view work orders'] as $permission) {
            $reader = $this->actor('查阅员')->givePermissionTo(Permission::findOrCreate($permission, 'web'));
            $this->actingAs($reader)->getJson($path)->assertOk();
            $this->postJson(self::API)->assertForbidden();
        }
        $manager = $this->actor('文控员')->givePermissionTo(Permission::findOrCreate('manage engineering documents', 'web'));
        $this->actingAs($manager)->postJson(self::API, $this->upload($material->id))->assertCreated();
    }
}
