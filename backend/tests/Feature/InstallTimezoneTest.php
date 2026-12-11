<?php

namespace Tests\Feature;

use App\Support\TimezoneRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Choosing the plant timezone in the installer.
 *
 * The setting is stored in the database rather than in APP_TIMEZONE because
 * docker-compose sets that variable on every service and a real environment
 * variable overrides the .env file — so on a Docker install the env route cannot
 * be changed from the wizard at all. These tests pin both halves: the wizard
 * collects it, and the stored value is what the application then runs on.
 */
class InstallTimezoneTest extends TestCase
{
    use RefreshDatabase;

    private string $tempRoot = '';

    private string $originalBasePath = '';

    private string $originalStoragePath = '';

    private string $originalEnvironmentPath = '';

    protected function setUp(): void
    {
        parent::setUp();

        TimezoneRegistry::flush();

        $this->originalBasePath = base_path();
        $this->originalStoragePath = storage_path();
        $this->originalEnvironmentPath = app()->environmentPath();

        $this->tempRoot = sys_get_temp_dir().'/openmes-install-tz-'.bin2hex(random_bytes(8));
        $tempBase = $this->tempRoot.'/base';
        $tempStorage = $this->tempRoot.'/storage';

        mkdir($tempBase.'/bootstrap/cache', 0755, true);
        mkdir($tempStorage.'/framework/views', 0755, true);

        foreach (['app', 'config', 'database', 'lang', 'public', 'resources', 'routes', 'vendor', '.env.example'] as $entry) {
            $source = $this->originalBasePath.DIRECTORY_SEPARATOR.$entry;
            if (file_exists($source)) {
                symlink($source, $tempBase.DIRECTORY_SEPARATOR.$entry);
            }
        }

        foreach (['app.php', 'providers.php'] as $bootstrapFile) {
            $source = $this->originalBasePath.'/bootstrap/'.$bootstrapFile;
            if (file_exists($source)) {
                symlink($source, $tempBase.'/bootstrap/'.$bootstrapFile);
            }
        }

        $envTestingSource = $this->originalBasePath.'/.env.testing';
        $envExampleSource = $this->originalBasePath.'/.env.example';
        if (file_exists($envTestingSource)) {
            copy($envTestingSource, $tempBase.'/.env.testing');
        } elseif (file_exists($envExampleSource)) {
            copy($envExampleSource, $tempBase.'/.env.testing');
        }

        $envSource = $this->originalBasePath.'/.env';
        if (file_exists($envSource)) {
            copy($envSource, $tempBase.'/.env');
        } elseif (file_exists($envExampleSource)) {
            copy($envExampleSource, $tempBase.'/.env');
        }

        app()->setBasePath($tempBase);
        app()->useStoragePath($tempStorage);
        app()->useEnvironmentPath($tempBase);
        config(['view.compiled' => $tempStorage.'/framework/views']);
    }

    protected function tearDown(): void
    {
        if ($this->originalBasePath !== '') {
            app()->setBasePath($this->originalBasePath);
        }
        if ($this->originalStoragePath !== '') {
            app()->useStoragePath($this->originalStoragePath);
        }
        if ($this->originalEnvironmentPath !== '') {
            app()->useEnvironmentPath($this->originalEnvironmentPath);
        }
        if ($this->tempRoot !== '' && is_dir($this->tempRoot)) {
            $this->deleteTempTree($this->tempRoot);
        }

        TimezoneRegistry::flush();

        parent::tearDown();
    }

    private function deleteTempTree(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            @unlink($path);

            return;
        }

        if (! is_dir($path)) {
            return;
        }

        $items = scandir($path);
        if ($items !== false) {
            foreach ($items as $item) {
                if ($item === '.' || $item === '..') {
                    continue;
                }
                $this->deleteTempTree($path.DIRECTORY_SEPARATOR.$item);
            }
        }

        @rmdir($path);
    }

    public function test_the_wizard_offers_a_timezone_field(): void
    {
        $this->get(route('install.environment'))
            ->assertOk()
            ->assertSee('name="app_timezone"', false)
            ->assertSee('Europe/Warsaw');
    }

    public function test_the_current_timezone_is_preselected(): void
    {
        config(['app.timezone' => 'Europe/Warsaw']);

        $this->get(route('install.environment'))
            ->assertOk()
            ->assertSee('value="Europe/Warsaw" selected', false);
    }

    public function test_a_valid_timezone_is_accepted_and_carried_to_the_database_step(): void
    {
        $this->assertStringStartsWith($this->tempRoot, app()->environmentFilePath());
        $this->assertStringStartsWith($this->tempRoot, base_path('.env'));

        $this->post(route('install.environment.setup'), [
            'app_name' => 'Plant A',
            'app_url' => 'https://mes.plant.local',
            'app_timezone' => 'Europe/Warsaw',
        ])->assertRedirect(route('install.database'));

        $this->assertSame('Europe/Warsaw', session('install_timezone'));
        $this->assertStringContainsString('APP_TIMEZONE="Europe/Warsaw"', (string) file_get_contents(base_path('.env')));
    }

    public function test_an_unknown_timezone_is_refused(): void
    {
        $this->post(route('install.environment.setup'), [
            'app_name' => 'Plant A',
            'app_url' => 'https://mes.plant.local',
            'app_timezone' => 'Mars/Olympus_Mons',
        ])->assertSessionHasErrors('app_timezone');

        $this->assertNull(session('install_timezone'));
    }

    public function test_the_timezone_is_required(): void
    {
        $this->post(route('install.environment.setup'), [
            'app_name' => 'Plant A',
            'app_url' => 'https://mes.plant.local',
        ])->assertSessionHasErrors('app_timezone');
    }

    // ── The stored setting, which is what the app actually runs on ───────────

    public function test_a_saved_timezone_is_applied_over_the_env_value(): void
    {
        // What a Docker install looks like: compose pinned the container to UTC.
        config(['app.timezone' => 'UTC']);

        TimezoneRegistry::save('Asia/Tokyo');
        TimezoneRegistry::apply();

        $this->assertSame('Asia/Tokyo', config('app.timezone'));
        $this->assertSame('Asia/Tokyo', date_default_timezone_get());

        date_default_timezone_set('UTC');
    }

    public function test_without_a_stored_setting_the_env_value_stands(): void
    {
        config(['app.timezone' => 'Europe/Warsaw']);

        TimezoneRegistry::apply();

        $this->assertNull(TimezoneRegistry::stored());
        $this->assertSame('Europe/Warsaw', config('app.timezone'));
    }

    public function test_an_unknown_stored_identifier_is_ignored_rather_than_fatal(): void
    {
        // date_default_timezone_set() on an unknown zone is a fatal error, so a
        // hand-edited row must not be able to take the application down.
        DB::table('system_settings')->updateOrInsert(
            ['key' => TimezoneRegistry::SETTING_KEY],
            ['value' => json_encode('Mars/Olympus_Mons'), 'updated_at' => now()],
        );
        TimezoneRegistry::flush();

        config(['app.timezone' => 'UTC']);
        TimezoneRegistry::apply();

        $this->assertNull(TimezoneRegistry::stored());
        $this->assertSame('UTC', config('app.timezone'));
    }

    public function test_saving_an_unknown_identifier_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        TimezoneRegistry::save('Mars/Olympus_Mons');
    }

    public function test_the_frontend_receives_the_configured_zone(): void
    {
        TimezoneRegistry::save('Asia/Tokyo');
        TimezoneRegistry::apply();

        // HandleInertiaRequests shares config('app.timezone') as the `timezone`
        // prop, which is what the React date formatters use.
        $this->assertSame('Asia/Tokyo', config('app.timezone'));

        date_default_timezone_set('UTC');
    }
}
