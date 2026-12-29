<?php

namespace Tests\Feature\Console;

use App\Models\SerialUnit;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WorkOrder;
use App\Services\Traceability\TestLog\TestLogImporter;
use App\Services\Traceability\TestLog\TestRun;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Historical tester logs loaded once at go-live keep their verdicts, but with
 * --record-only a failed run does not block or scrap a unit that may have left
 * the plant long ago.
 */
class ImportTestStationJsonlRecordOnlyTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        User::factory()->create();
        DB::table('system_settings')->updateOrInsert(['key' => 'unit_test_fail_policy'], ['value' => json_encode('block')]);
        DB::table('system_settings')->updateOrInsert(['key' => 'unit_test_max_attempts'], ['value' => '1']);
        $this->dir = sys_get_temp_dir().'/om-jsonl-'.uniqid();
        mkdir($this->dir);
        file_put_contents($this->dir.'/fail.jsonl',
            '{"t":"cycle","sn":"SN-FAIL-1","id":"R-1","start":"2025-03-10T08:15:00.000","station":"S2-01"}'."\n"
            .'{"t":"v","ts":"08:16:30.000","r":"F","fail":[3]}'."\n");
    }

    protected function tearDown(): void
    {
        @unlink($this->dir.'/fail.jsonl');
        @rmdir($this->dir);
        parent::tearDown();
    }

    public function test_cli_and_log_operator_names_respect_tenant_and_deleted_users(): void
    {
        $fallback = User::firstOrFail();
        $foreign = User::factory()->create(['tenant_id' => Tenant::factory()]);
        $deleted = User::factory()->create();
        $deleted->delete();
        app(TenantContext::class)->within(null, function () use ($fallback, $foreign, $deleted) {
            $this->artisan('traceability:import-jsonl', [
                'paths' => [$this->dir], '--record-only' => true, '--operator' => $foreign->username,
            ])->assertSuccessful();
            $this->assertSame($fallback->id, SerialUnit::where('serial_no', 'SN-FAIL-1')->sole()->history()->sole()->operator_id);
            foreach ([$deleted->email, $foreign->name] as $index => $name) {
                $run = new TestRun("SERIAL-$index", null, "RUN-$index", TestRun::PASS, now()->toImmutable(), null, null, null, $name);
                $result = app(TestLogImporter::class)->import($run, ['actor' => $fallback, 'record_only' => true]);
                $this->assertSame($fallback->id, $result['entry']->operator_id);
            }
        });
    }

    public function test_unscoped_cli_binds_to_the_work_order_and_clears_its_context(): void
    {
        $standalone = User::firstOrFail();
        $tenant = Tenant::factory()->create();
        $user = User::factory()->create(['tenant_id' => $tenant->id]);
        $order = WorkOrder::factory()->create(['tenant_id' => $tenant->id, 'process_snapshot' => []]);
        $this->artisan('traceability:import-jsonl', [
            'paths' => [$this->dir], '--record-only' => true, '--operator' => $standalone->username,
            '--work-order' => $order->id,
        ])->assertSuccessful();
        $this->assertFalse(app(TenantContext::class)->isEstablished());
        $unit = SerialUnit::where('serial_no', 'SN-FAIL-1')->sole();
        $this->assertSame($tenant->id, $unit->tenant_id);
        $this->assertSame($user->id, $unit->history()->sole()->operator_id);
    }

    public function test_record_only_keeps_a_failed_verdict_without_blocking_the_unit(): void
    {
        $this->artisan('traceability:import-jsonl', ['paths' => [$this->dir], '--record-only' => true])->assertSuccessful();

        $unit = SerialUnit::where('serial_no', 'SN-FAIL-1')->firstOrFail();
        $this->assertSame(SerialUnit::STATUS_IN_PRODUCTION, $unit->status);
        $this->assertSame('fail', $unit->history()->first()->result);
    }

    public function test_without_the_option_the_fail_policy_applies(): void
    {
        $this->artisan('traceability:import-jsonl', ['paths' => [$this->dir]])->assertSuccessful();

        $this->assertSame(SerialUnit::STATUS_BLOCKED, SerialUnit::where('serial_no', 'SN-FAIL-1')->value('status'));
    }
}
