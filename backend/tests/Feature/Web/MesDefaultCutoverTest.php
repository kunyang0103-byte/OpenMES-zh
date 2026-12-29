<?php

namespace Tests\Feature\Web;

use App\Models\ProcessSegment;
use App\Models\ReceivingLocation;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Execution\Execution;
use App\Services\Execution\InspectionDefinition;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\TestCase;

class MesDefaultCutoverTest extends TestCase
{
    use RefreshDatabase;

    public function test_installed_root_switches_to_mes_and_the_installer_remains_the_first_uninstalled_entry(): void
    {
        $storage = sys_get_temp_dir().'/mes-cutover-'.Str::uuid();
        File::makeDirectory($storage);
        $this->app->useStoragePath($storage);
        try {
            $this->assertSame('mes', config('execution.default_ui'));
            $this->get('/')->assertRedirect('/install');
            File::put(storage_path('installed'), 'installed');
            $this->get('/')->assertRedirect('/mes');
        } finally {
            File::deleteDirectory($storage);
        }
    }

    public function test_html_entries_redirect_and_station_json_endpoints_keep_their_responses(): void
    {
        foreach ([
            '/login' => '/mes/login',
            '/station-terminal' => '/mes/terminal',
            '/dashboard' => '/mes',
            '/admin' => '/mes',
            '/supervisor' => '/mes/wallboard',
            '/operator' => '/mes/terminal',
            '/engineering' => '/mes/engineering/products',
            '/planning' => '/mes/planning',
            '/warehouse' => '/mes/warehouse/issues',
            '/quality' => '/mes/quality',
            '/shipping' => '/mes/shipping',
            '/production' => '/mes/orders',
            '/wallboard' => '/mes/wallboard',
        ] as $path => $destination) {
            $this->get($path, ['Accept' => 'text/html'])->assertRedirect($destination);
        }
        $this->getJson('/station-terminal/session')->assertOk()->assertJsonPath('personal_login', false);
        $this->getJson('/station-terminal/csrf-token')->assertOk()->assertJsonStructure(['csrf_token']);
        $this->getJson('/station-terminal/work')->assertForbidden();
        $this->postJson('/login')->assertUnprocessable()->assertJsonValidationErrors(['username', 'password']);
        $this->withoutVite()->getJson('/login')->assertOk();
        $this->getJson('/station-terminal')->assertOk();
        $this->get('/app/w6-browser-check')->assertNotFound();

        $actor = User::factory()->create(['force_password_change' => false]);
        $this->actingAs($actor)->get('/login')->assertRedirect('/mes/login');
    }

    public function test_shell_and_browser_aliases_keep_one_proxy_mount_and_direct_links_stay_at_root(): void
    {
        $this->withoutVite();
        $origin = 'https://mes.example.test';
        foreach ([
            ['/app/mes', ['X-Forwarded-Prefix' => '/app/mes'], '/app/mes'],
            ['/factory', ['X-Forwarded-Prefix' => '/factory'], '/'],
            ['/app-test/mes', [], '/app-test/mes/'],
            ['', [], '/'],
        ] as [$prefix, $headers, $cookiePath]) {
            config(['session.path' => $cookiePath]);
            $this->get($origin.'/mes/orders', $headers)->assertOk()
                ->assertSee('<meta name="mes-prefix" content="'.$prefix.'">', false)
                ->assertSee('href="'.$origin.$prefix.'/favicon.ico"', false);
            $this->get($origin.'/operator', ['Accept' => 'text/html', ...$headers])
                ->assertHeader('Location', $origin.$prefix.'/mes/terminal');
            $this->getJson($origin.'/station-terminal/session', $headers)->assertOk()->assertJsonPath('personal_login', false);
        }
    }

    public function test_legacy_mode_preserves_the_previous_browser_entries(): void
    {
        config(['execution.default_ui' => 'legacy']);
        $this->withoutVite()->get('/login')->assertOk();
        $this->get('/station-terminal')->assertOk();
        $this->get('/dashboard')->assertNotFound();
    }

    public function test_hydration_seed_is_idempotent_and_tenant_scoped(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $tenant = Tenant::factory()->create();
        $actor = User::factory()->create(['tenant_id' => $tenant->id]);
        $actor->givePermissionTo(Execution::ENGINEER);
        $options = ['--tenant' => $tenant->id];
        $this->artisan('execution:seed-hydration-sample', $options)->assertSuccessful();
        $this->artisan('execution:seed-hydration-sample', $options)->assertSuccessful();

        $segment = ProcessSegment::where('code', 'HYD-INSP-01')->sole();
        $this->assertSame($tenant->id, $segment->tenant_id);
        $this->assertSame('补水单元安装过程检验表', $segment->name);
        $action = DB::table('execution_action_versions')->where('process_segment_id', $segment->id)->sole();
        $definition = json_decode($action->definition, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(InspectionDefinition::KIND, $definition['kind']);
        $sheet = $definition['parameters'];
        $this->assertTrue($sheet['mutual_reauth']);
        $this->assertSame(['self', 'mutual'], InspectionDefinition::roles($sheet));
        foreach (array_slice($sheet['items'], 0, 4) as $torque) {
            $this->assertSame(['18.000000', '22.000000', 'N·m', 1], [$torque['min'], $torque['max'], $torque['unit'], $torque['precision']]);
        }
        $this->assertSame('required', $sheet['items'][4]['photo_policy']);
        $this->assertSame(['正向', '反向'], $sheet['items'][5]['options']);
        $bin = ReceivingLocation::where('code', 'QUAR-01')->sole();
        $this->assertSame($tenant->id, $bin->tenant_id);
        $this->assertSame($tenant->id, $bin->warehouse->tenant_id);
        $this->assertTrue($bin->is_quarantine);
        $bin->update(['is_active' => false]);
        $this->artisan('execution:seed-hydration-sample', $options)
            ->expectsOutput('QUAR-01 must be active and belong to an active warehouse in the selected installation.')->assertFailed();
        $bin->update(['is_active' => true]);
        $bin->warehouse->update(['is_active' => false]);
        $this->artisan('execution:seed-hydration-sample', $options)
            ->expectsOutput('QUAR-01 must be active and belong to an active warehouse in the selected installation.')->assertFailed();
    }
}
