<?php

namespace Tests\Feature\Runtime;

use App\Console\Commands\ModbusPollCommand;
use App\Services\OctaneReloader;
use Dotenv\Dotenv;
use ReflectionMethod;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class RuntimeLaunchTest extends TestCase
{
    public function test_docker_dotenv_sync_round_trips_literal_values_and_is_idempotent(): void
    {
        $entrypoint = file_get_contents(base_path('docker-entrypoint.sh'));
        $start = strpos($entrypoint, '# ── Sync Docker Compose');
        $end = strpos($entrypoint, '# ── Clear stale bootstrap');
        $this->assertNotFalse($start);
        $this->assertNotFalse($end);
        $script = "set -e\n".substr($entrypoint, $start, $end - $start);
        $dir = sys_get_temp_dir().'/entrypoint-'.bin2hex(random_bytes(8));
        mkdir($dir, 0700);
        try {
            file_put_contents($dir.'/.env', "# keep\nAPP_KEY=\nDB_PASSWORD=\nUNCHANGED=ok\n");
            $literal = bin2hex(random_bytes(12)).'&|\\ # "\' $'.'{UNCHANGED}'."\n\t".'\\';
            $env = [
                'APP_KEY' => $literal,
                'DB_PASSWORD' => $literal,
                'REVERB_APP_SECRET' => $literal,
                'SESSION_PATH' => '/production/',
            ];
            $process = new Process(['sh', '-c', $script], $dir, $env);
            $process->mustRun();
            $contents = file_get_contents($dir.'/.env');
            $decoded = Dotenv::parse($contents);
            foreach ($env as $name => $value) {
                $this->assertSame($value, $decoded[$name]);
            }
            $this->assertSame('ok', $decoded['UNCHANGED']);
            $this->assertStringContainsString('# keep', $contents);
            $this->assertSame('', $process->getOutput());
            $process->mustRun();
            $this->assertSame($contents, file_get_contents($dir.'/.env'));
        } finally {
            @unlink($dir.'/.env');
            rmdir($dir);
        }
    }

    public function test_factory_defaults_and_gateway_data_volume_are_present_in_compose_and_examples(): void
    {
        $root = dirname(base_path());
        $compose = file_get_contents($root.'/docker-compose.yml');
        foreach ([
            'APP_TIMEZONE' => 'Asia/Shanghai', 'APP_LOCALE' => 'zh-CN', 'LOG_CHANNEL' => 'daily',
            'OPENMES_TELEMETRY' => 'false', 'SESSION_PATH' => '/',
        ] as $name => $default) {
            $this->assertStringContainsString($name.': $'.'{'.$name.':-'.$default.'}', $compose);
            foreach ([$root.'/.env.example', base_path('.env.example')] as $file) {
                $this->assertStringContainsString($name.'='.$default."\n", file_get_contents($file));
            }
        }
        $this->assertMatchesRegularExpression('/opcua-gateway:\s+build:.*?volumes:\s+- opcua_data:\/data\s/s', $compose);
        $this->assertStringContainsString("\n  opcua_data:\n", $compose);
    }

    public function test_child_commands_reuse_the_loaded_ini_before_the_artisan_script(): void
    {
        $ini = php_ini_loaded_file();
        $php = [PHP_BINARY, ...($ini ? ['-c', $ini] : [])];
        $poll = new ReflectionMethod(ModbusPollCommand::class, 'workerCommand');
        $this->assertSame(
            [...$php, base_path('artisan'), 'modbus:poll', '--connection=17'],
            $poll->invoke(app(ModbusPollCommand::class), 17)
        );
        $reload = new ReflectionMethod(OctaneReloader::class, 'reloadCommand');
        $this->assertSame([...$php, 'artisan', 'octane:reload'], $reload->invoke(new OctaneReloader));
    }

    public function test_only_an_octane_worker_attempts_the_reload(): void
    {
        $reloader = new class extends OctaneReloader
        {
            public int $calls = 0;

            protected function attempt(): ?string
            {
                $this->calls++;

                return null;
            }
        };
        $original = $_SERVER['LARAVEL_OCTANE'] ?? null;
        try {
            $_SERVER['LARAVEL_OCTANE'] = '0';
            $reloader->reload();
            $this->assertSame(0, $reloader->calls);
            $_SERVER['LARAVEL_OCTANE'] = '1';
            $reloader->reload();
            $this->assertSame(1, $reloader->calls);
        } finally {
            if ($original === null) {
                unset($_SERVER['LARAVEL_OCTANE']);
            } else {
                $_SERVER['LARAVEL_OCTANE'] = $original;
            }
        }
    }
}
