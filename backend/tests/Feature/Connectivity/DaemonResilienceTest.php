<?php

namespace Tests\Feature\Connectivity;

use App\Console\Commands\ModbusPollCommand;
use App\Console\Commands\MqttListenCommand;
use App\Models\MachineConnection;
use App\Models\MqttConnection;
use App\Services\Connectivity\ReconnectBackoff;
use App\Support\TimezoneRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Mockery;
use PDOException;
use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\MqttClient;
use ReflectionMethod;
use ReflectionProperty;
use Tests\TestCase;

class DaemonResilienceTest extends TestCase
{
    use RefreshDatabase;

    private function settings(int $id = 1): MqttConnection
    {
        return new MqttConnection([
            'machine_connection_id' => $id, 'use_tls' => true, 'ca_cert' => bin2hex(random_bytes(10)),
            'clean_session' => true, 'keep_alive_seconds' => 30, 'connect_timeout' => 5,
        ]);
    }

    public function test_mutual_tls_uses_private_files_only_for_the_handshake_even_on_failure(): void
    {
        $command = app(MqttListenCommand::class);
        $connect = new ReflectionMethod($command, 'connect');
        $cfg = $this->settings();
        $cfg->client_cert = bin2hex(random_bytes(12));
        $key = bin2hex(random_bytes(20));
        $cfg->client_key_encrypted = Crypt::encryptString($key);

        foreach ([false, true] as $fail) {
            $paths = [];
            $client = Mockery::mock(MqttClient::class);
            $client->shouldReceive('connect')->once()->andReturnUsing(
                function (ConnectionSettings $settings, bool $clean) use ($cfg, $key, $fail, &$paths) {
                    $this->assertTrue($clean);
                    $this->assertTrue($settings->shouldUseTls());
                    $paths = [
                        $settings->getTlsCertificateAuthorityFile(),
                        $settings->getTlsClientCertificateFile(),
                        $settings->getTlsClientCertificateKeyFile(),
                    ];
                    $this->assertSame([$cfg->ca_cert, $cfg->client_cert, $key], array_map('file_get_contents', $paths));
                    foreach ($paths as $path) {
                        $this->assertSame(0600, fileperms($path) & 0777);
                    }
                    if ($fail) {
                        throw new \RuntimeException('handshake failed');
                    }
                }
            );
            try {
                $connect->invoke($command, $client, $cfg);
                $this->assertFalse($fail);
            } catch (\RuntimeException $e) {
                $this->assertTrue($fail);
                $this->assertSame('handshake failed', $e->getMessage());
            }
            foreach ($paths as $path) {
                $this->assertFileDoesNotExist($path);
            }
        }
    }

    public function test_partial_identity_fails_before_connect_and_cleans_up_the_ca(): void
    {
        $cfg = $this->settings();
        $cfg->client_cert = bin2hex(random_bytes(12));
        $client = Mockery::mock(MqttClient::class);
        $client->shouldNotReceive('connect');
        $before = glob(sys_get_temp_dir().'/mqtt_ca_*');
        try {
            (new ReflectionMethod(MqttListenCommand::class, 'connect'))->invoke(app(MqttListenCommand::class), $client, $cfg);
            $this->fail('Incomplete identity accepted.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('证书和私钥', $e->getMessage());
        }
        $this->assertSame($before, glob(sys_get_temp_dir().'/mqtt_ca_*'));
    }

    public function test_mounted_identity_is_scoped_to_one_connection_and_rotation_changes_the_signature(): void
    {
        $root = sys_get_temp_dir().'/mqtt-test-'.bin2hex(random_bytes(8));
        $storage = storage_path();
        $this->app->useStoragePath($root);
        $dir = storage_path('app/private/mqtt/7');
        try {
            mkdir($dir, 0700, true);
            file_put_contents($dir.'/client.crt', bin2hex(random_bytes(12)));
            file_put_contents($dir.'/client.key', bin2hex(random_bytes(20)));
            $command = app(MqttListenCommand::class);
            $cfg = $this->settings(7);
            $cfg->ca_cert = null;
            $connection = (new MachineConnection)->setRelation('mqttConnection', $cfg)->setRelation('activeTopics', collect());
            $signature = new ReflectionMethod($command, 'signature');
            $before = $signature->invoke($command, $connection);
            $build = new ReflectionMethod($command, 'buildSettings');
            $settings = $build->invoke($command, $cfg);
            $this->assertSame($dir.'/client.crt', $settings->getTlsClientCertificateFile());
            $this->assertSame($dir.'/client.key', $settings->getTlsClientCertificateKeyFile());
            file_put_contents($dir.'/client.key', bin2hex(random_bytes(20)));
            $this->assertNotSame($before, $signature->invoke($command, $connection));
            $cfg->machine_connection_id = 8;
            $this->assertNull($build->invoke($command, $cfg)->getTlsClientCertificateKeyFile());
        } finally {
            $this->app->useStoragePath($storage);
            File::deleteDirectory($root);
        }
    }

    public function test_database_failure_backs_off_both_daemons_then_mqtt_refreshes_the_plant_timezone(): void
    {
        $mqtt = app(MqttListenCommand::class);
        $modbus = app(ModbusPollCommand::class);
        $mqttBackoff = new ReconnectBackoff;
        $modbusBackoff = new ReconnectBackoff;
        (new ReflectionProperty($mqtt, 'backoff'))->setValue($mqtt, $mqttBackoff);
        (new ReflectionProperty($modbus, 'backoff'))->setValue($modbus, $modbusBackoff);
        $tick = new ReflectionMethod($mqtt, 'tick');
        $originalConnection = DB::getDefaultConnection();
        $zone = date_default_timezone_get();
        config(['database.connections.empty_daemon' => ['driver' => 'sqlite', 'database' => ':memory:']]);
        try {
            // Separate empty database so disconnecting cannot destroy RefreshDatabase's transaction.
            DB::setDefaultConnection('empty_daemon');
            $this->assertSame(0.0, $tick->invoke($mqtt, null, true, 0.0, microtime(true)));
            $this->assertFalse($mqttBackoff->ready('database', microtime(true)));
            $this->artisan('modbus:poll', ['--once' => true])->expectsOutputToContain('数据库访问失败')->assertFailed();
            (new ReflectionMethod($modbus, 'databaseFailure'))->invoke($modbus, new PDOException);
            $this->assertFalse($modbusBackoff->ready('database', microtime(true)));
            $this->assertTrue($modbusBackoff->ready('database', microtime(true) + 6));
        } finally {
            DB::setDefaultConnection($originalConnection);
            DB::purge('empty_daemon');
        }

        try {
            TimezoneRegistry::save('UTC');
            DB::table('system_settings')->where('key', TimezoneRegistry::SETTING_KEY)
                ->update(['value' => json_encode('Asia/Shanghai')]);
            $now = microtime(true) + 6;
            $this->assertSame($now, $tick->invoke($mqtt, null, true, 0.0, $now));
            $this->assertTrue($mqttBackoff->ready('database', microtime(true)));
            $this->assertSame('Asia/Shanghai', date_default_timezone_get());
        } finally {
            TimezoneRegistry::flush();
            config(['app.timezone' => $zone]);
            date_default_timezone_set($zone);
        }
    }
}
