<?php

namespace Tests\Feature\Api;

use App\Models\Line;
use App\Models\SerialUnit;
use App\Models\Tenant;
use App\Models\UnitStepHistory;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\Workstation;
use App\Services\Execution\Execution;
use App\Services\Traceability\ShippedUnitTrace;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Support\ProcessInspectionFixture;
use Tests\Support\SerialExecutionFixture;
use Tests\TestCase;

class MesTestLogImportBffTest extends TestCase
{
    use RefreshDatabase;

    private function bench(?int $tenant = null): array
    {
        $actor = User::factory()->create(['tenant_id' => $tenant])->assignRole(Role::findOrCreate('Supervisor', 'web'))
            ->givePermissionTo(Permission::findOrCreate(Execution::DEVICE, 'web'));
        $line = Line::factory()->create(['tenant_id' => $tenant]);
        $station = Workstation::factory()->create(['line_id' => $line->id]);
        $order = WorkOrder::factory()->create(['tenant_id' => $tenant, 'line_id' => $line->id]);
        $url = "/api/mes/v1/orders/{$order->id}/testing/import-jsonl";

        return [$actor, $url, $station, $order];
    }

    public function test_mixed_formats_are_sorted_and_numeric_run_ids_are_idempotent(): void
    {
        [$actor, $url, $station, $order] = $this->bench(Tenant::factory()->create()->id);
        $rows = [
            ['serial_no' => 'SN-1', 'run_id' => 20, 'ended_at' => '2026-01-01T12:01:00Z', 'verdict' => 'pass'],
            ['serial_no' => 'SN-1', 'run_id' => 10, 'ended_at' => '2026-01-01T12:00:00Z', 'verdict' => 'fail'],
            ['t' => 'cycle', 'sn' => 'SN-2', 'id' => 30, 'start' => '2026-01-01T12:02:00Z'],
            ['t' => 's', 'n' => 1, 'r' => 'P'], ['t' => 'v', 'r' => 'P'],
            ['t' => 'cycle', 'sn' => 'SN-2', 'id' => 40, 'start' => '2026-01-01T12:03:00Z'],
            ['t' => 'v', 'r' => 'P'],
            ['evt' => 'run_start', 'unit_sn' => 'SN-3', 'run_id' => 50, 'ts' => '2026-01-01T12:04:00Z'],
            ['evt' => 'run_end', 'verdict' => 'PASS'],
            ['evt' => 'run_start', 'unit_sn' => 'SN-3', 'run_id' => 60, 'ts' => '2026-01-01T12:05:00Z'],
            ['evt' => 'run_end', 'verdict' => 'FAIL'],
        ];
        $body = ['station_id' => $station->id, 'jsonl' => implode("\r\n", array_map('json_encode', $rows))];
        $this->actingAs($actor)->postJson($url, $body)->assertOk()->assertJsonPath('data.total', 6)->assertJsonPath('data.imported', 6)
            ->assertJsonPath('data.results.0.run_id', '10')->assertJsonPath('data.results.0.line', 2)->assertJsonPath('data.results.5.line', 10);
        $this->assertSame(SerialUnit::STATUS_IN_PRODUCTION, SerialUnit::where('serial_no', 'SN-1')->sole()->status);
        $this->assertSame(SerialUnit::STATUS_BLOCKED, SerialUnit::where('serial_no', 'SN-3')->sole()->status);
        $this->assertSame(3, SerialUnit::where('work_order_id', $order->id)->count());
        $this->postJson($url, $body)->assertOk()->assertJsonPath('data.duplicates', 6)->assertJsonPath('data.imported', 0);
        $this->assertSame(6, UnitStepHistory::where('parameters->event', 'test')->where('workstation_id', $station->id)
            ->where('operator_id', $actor->id)->count());
    }

    public function test_undated_runs_follow_dated_runs_and_equal_times_keep_input_order(): void
    {
        [$actor, $url, $station] = $this->bench();
        $rows = [
            ['serial_no' => 'SN-A', 'run_id' => 'R4'],
            ['serial_no' => 'SN-A', 'run_id' => 'R2', 'ended_at' => '2026-01-01T12:00:00Z'],
            ['serial_no' => 'SN-A', 'run_id' => 'R3'],
            ['serial_no' => 'SN-A', 'run_id' => 'R1', 'ended_at' => '2026-01-01T12:00:00Z'],
        ];
        $results = $this->actingAs($actor)->postJson($url, [
            'station_id' => $station->id, 'jsonl' => implode("\n", array_map('json_encode', $rows)),
        ])->assertOk()->assertJsonPath('data.imported', 4)->json('data.results');
        $this->assertSame(['R2', 'R1', 'R4', 'R3'], array_column($results, 'run_id'));
    }

    public function test_file_upload_standalone_and_unit_mismatch_rolls_back_only_the_wrong_run(): void
    {
        [$actor, $url, $station, $order] = $this->bench();
        $unit = SerialUnit::factory()->create(['serial_no' => 'BENCH-A', 'work_order_id' => $order->id]);
        $file = UploadedFile::fake()->createWithContent('bench.ndjson', '{"serial_no":"BENCH-A","run_id":"001"}'."\n".'{"serial_no":"BENCH-B","run_id":"002"}');
        $this->actingAs($actor)->post($url, ['file' => $file, 'station_id' => $station->id, 'unit_id' => $unit->id], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('data.imported', 1)->assertJsonPath('data.failed', 1);
        $this->assertDatabaseMissing('serial_units', ['serial_no' => 'BENCH-B']);
        $this->assertSame('001', $unit->history()->sole()->parameters['run_id']);
    }

    public function test_bad_line_depth_shapes_and_run_limit_are_rejected_before_any_import(): void
    {
        [$actor, $url, $station] = $this->bench();
        $base = ['station_id' => $station->id];
        $valid = '{"serial_no":"CHECK"}';
        $this->actingAs($actor)->postJson($url, $base)->assertUnprocessable();
        foreach (['{', '[]', '{}', 'null', '42', str_repeat('{"a":', 65).'0'.str_repeat('}', 65)] as $invalid) {
            $response = $this->postJson($url, $base + ['jsonl' => $valid."\n\n".$invalid])->assertUnprocessable();
            $this->assertStringContainsString('第 3 行', $response->json('errors.jsonl.0'));
        }
        $this->postJson($url, $base + ['jsonl' => str_repeat($valid."\n", 201)])->assertUnprocessable();
        $this->postJson($url, $base + ['jsonl' => '{"run_id":"missing"}'])->assertUnprocessable();
        $this->assertDatabaseMissing('serial_units', ['serial_no' => 'CHECK']);
    }

    public function test_order_line_unit_and_account_boundaries(): void
    {
        [$actor, $url, $station] = $this->bench();
        [$other, $foreignUrl, $foreignStation, $foreignOrder] = $this->bench(Tenant::factory()->create()->id);
        $unit = SerialUnit::factory()->create(['work_order_id' => $foreignOrder->id, 'tenant_id' => $other->tenant_id]);
        [, , $wrongLine] = $this->bench();
        $body = ['station_id' => $station->id, 'jsonl' => '{"serial_no":"A"}'];
        $this->postJson($url, $body)->assertUnauthorized();
        $this->actingAs($actor)->postJson($foreignUrl, $body)->assertNotFound();
        foreach ([$wrongLine, $foreignStation] as $wrong) {
            $this->postJson($url, ['station_id' => $wrong->id] + $body)->assertNotFound();
        }
        $this->postJson($url, $body + ['unit_id' => $unit->id])->assertNotFound();
        $this->actingAs(User::factory()->create())->postJson($url, $body)->assertForbidden();
        foreach (['workstation', 'forced', 'after'] as $account) {
            $user = User::factory()->create(['account_type' => $account === 'workstation' ? 'workstation' : 'user',
                'force_password_change' => $account === 'forced'])->givePermissionTo(Execution::DEVICE);
            if ($account === 'after') {
                $user->assignRole(Role::findOrCreate(ShippedUnitTrace::ROLE, 'web'));
            }
            $this->actingAs($user)->postJson($url, $body)->assertForbidden();
        }
    }

    public function test_configured_step_archives_each_original_independently_for_task_matching(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $fixture = SerialExecutionFixture::install(ProcessInspectionFixture::PASSWORD);
        ProcessInspectionFixture::qualify($fixture);
        $operator = $fixture['users']['operator']->givePermissionTo(Execution::DEVICE);
        $design = ProcessInspectionFixture::design($fixture, [
            ['station' => 0, 'actions' => [['label', 'unit_label_confirm', []], ['install', 'material_bind', []], ['built', 'finish_step', []]]],
            ['station' => 1, 'actions' => [['test', 'device_test', []], ['tested', 'finish_step', []]]],
        ]);
        $design['steps'][1]['actions'][0]['test_report'] = ['mode' => 'device', 'min_reports' => 1, 'measurements' => []];
        ProcessInspectionFixture::publish($fixture, $design);
        [$order] = ProcessInspectionFixture::order($fixture, 'JSONL-REPORTS');
        $id = $this->actingAs($operator)->postJson("/api/mes/v1/orders/{$order->id}/units/launch", [
            'station_id' => $fixture['stations'][0]->id, 'sn' => 'ARCHIVE-1', 'request_key' => (string) Str::uuid(),
        ])->assertCreated()->json('data.id');
        $one = '{"serial_no":"ARCHIVE-1","run_id":"R1","verdict":"pass"}';
        $two = '{"t":"cycle","sn":"ARCHIVE-1","id":"R2"}'."\r\n\r\n".'{"t":"v","r":"F"}';
        $this->postJson("/api/mes/v1/orders/{$order->id}/testing/import-jsonl", [
            'station_id' => $fixture['stations'][1]->id, 'unit_id' => $id, 'step' => 2, 'jsonl' => $one."\n".$two,
        ])->assertOk()->assertJsonPath('data.imported', 2)->assertJsonPath('data.results.0.report_status', 'pending');
        foreach ([$one, $two] as $raw) {
            $this->assertDatabaseHas('execution_test_reports', ['sha256' => hash('sha256', $raw), 'original_base64' => base64_encode($raw)]);
        }
        $task = (string) Str::uuid();
        DB::table('execution_test_tasks')->insert([
            'id' => $task, 'card_id' => Execution::card(SerialUnit::findOrFail($id))->id, 'step_no' => 2,
            'workstation_id' => $fixture['stations'][1]->id, 'cycle' => 1, 'tester_id' => $operator->id, 'opened_at' => now(),
        ]);
        // An early task-only report must stay pending until production reaches this step.
        $this->postJson("/api/mes/v1/orders/{$order->id}/testing/import-jsonl", [
            'station_id' => $fixture['stations'][1]->id,
            'jsonl' => json_encode(['task_id' => $task, 'run_id' => 'R3', 'verdict' => 'pass']),
        ])->assertOk()->assertJsonPath('data.results.0.report_status', 'pending');
        $this->assertDatabaseHas('execution_test_reports', ['task_hint' => $task, 'run_key' => 'R3', 'status' => 'pending']);
        $this->assertDatabaseCount('execution_tests', 0);
    }
}
