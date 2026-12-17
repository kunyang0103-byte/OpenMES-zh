<?php

namespace Tests\Feature\Api;

use App\Exports\ShiftTimeReportSheet;
use App\Models\Batch;
use App\Models\Line;
use App\Models\ProductRevision;
use App\Models\SerialUnit;
use App\Models\Shift;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\Workstation;
use App\Services\Execution\Execution;
use App\Services\Traceability\ShippedUnitTrace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class MesShiftBffTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/mes/v1/settings/shifts';

    private const DAY = ['name' => '白班', 'code' => 'DAY', 'start_time' => '08:00', 'end_time' => '20:00'];

    private const NIGHT = ['name' => '夜班', 'code' => 'NIGHT', 'start_time' => '20:00', 'end_time' => '08:00'];

    public function test_standalone_crud_filters_and_reuse_of_deleted_code(): void
    {
        $admin = $this->actor('Admin');
        $line = Line::factory()->create(['tenant_id' => null]);
        Line::factory()->inactive()->create(['tenant_id' => null]);
        $this->actingAs($admin);
        $day = $this->postJson(self::API, self::DAY)->assertCreated()->assertJsonPath('ok', true)
            ->assertJsonPath('data.scope', 'global')->assertJsonPath('data.editable', true)
            ->assertJsonPath('data.days_of_week', range(1, 7))->assertJsonPath('data.is_active', true)
            ->assertJsonPath('data.is_overnight', false)->json('data.id');
        $night = $this->postJson(self::API, [...self::NIGHT, 'sort_order' => 2])->assertCreated()
            ->assertJsonPath('data.start_time', '20:00')->assertJsonPath('data.end_time', '08:00')
            ->assertJsonPath('data.is_overnight', true)->json('data.id');
        $local = $this->postJson(self::API, [...self::DAY, 'code' => 'L1', 'line_id' => $line->id, 'sort_order' => 1])
            ->assertCreated()->assertJsonPath('data.line.name', $line->name)->json('data.id');

        $this->getJson(self::API.'?page=2&per_page=1')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $local)->assertJsonPath('meta.total', 3)->assertJsonPath('meta.last_page', 3)
            ->assertJsonPath('meta.page', 2)->assertJsonPath('meta.can_manage', true)->assertJsonPath('meta.can_manage_global', true)
            ->assertJsonCount(1, 'meta.lines')->assertJsonPath('meta.lines.0.id', $line->id);
        $this->getJson(self::API.'?scope=global')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson(self::API.'?line_id='.$line->id)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $local);
        foreach (['night', '夜班'] as $term) {
            $this->getJson(self::API.'?q='.rawurlencode($term))->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $night);
        }

        $path = self::API.'/'.$day;
        $this->patchJson($path, ['name' => '日班', 'days_of_week' => [5, 1, 3]])->assertOk()
            ->assertJsonPath('data.name', '日班')->assertJsonPath('data.days_of_week', [1, 3, 5])->assertJsonPath('data.code', 'DAY');
        $this->putJson($path, ['days_of_week' => null, 'sort_order' => null, 'is_active' => null])->assertOk()
            ->assertJsonPath('data.days_of_week', range(1, 7))->assertJsonPath('data.sort_order', 0)->assertJsonPath('data.is_active', true);
        $this->postJson($path.'/toggle-active')->assertOk()->assertJsonPath('data.is_active', false);
        $this->getJson(self::API.'?is_active=0')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $day);
        $this->getJson(self::API.'?is_active=true')->assertOk()->assertJsonCount(2, 'data');
        $this->postJson($path.'/toggle-active')->assertOk()->assertJsonPath('data.is_active', true);
        $this->deleteJson($path)->assertOk()->assertJsonPath('data.deleted', true);
        $this->assertSoftDeleted('shifts', ['id' => $day, 'deleted_by_id' => $admin->id]);
        $this->deleteJson($path)->assertNotFound();
        $this->postJson($path.'/toggle-active')->assertNotFound();
        $this->assertNotSame($day, $this->postJson(self::API, self::DAY)->assertCreated()->json('data.id'));
    }

    public function test_rejects_invalid_fields_empty_edits_and_duplicate_codes(): void
    {
        $this->actingAs($this->actor('Admin'));
        $this->postJson(self::API, [])->assertUnprocessable()->assertJsonPath('ok', false)
            ->assertJsonValidationErrors(['name', 'code', 'start_time', 'end_time']);
        $this->postJson(self::API, [
            'name' => str_repeat('名', 51), 'code' => '12345678901', 'start_time' => '8:00', 'end_time' => '24:30',
            'days_of_week' => [1, 1, 8], 'sort_order' => 65536, 'is_active' => '是', 'line_id' => 0, 'tenant_id' => 1,
        ])->assertUnprocessable()->assertJsonValidationErrors([
            'name', 'code', 'start_time', 'end_time', 'days_of_week.0', 'days_of_week.2', 'sort_order', 'is_active', 'line_id', 'tenant_id',
        ])->assertJsonPath('errors.tenant_id.0', '不支持此字段。');
        $this->postJson(self::API, [...self::DAY, 'days_of_week' => []])->assertUnprocessable()->assertJsonValidationErrors('days_of_week');
        $this->getJson(self::API.'?per_page=101&is_active=x')->assertUnprocessable()->assertJsonValidationErrors(['per_page', 'is_active']);

        $id = $this->postJson(self::API, self::DAY)->assertCreated()->json('data.id');
        $this->patchJson(self::API.'/'.$id, [])->assertUnprocessable()->assertJsonPath('errors._.0', '请至少提供一个需要更新的字段。');
        $this->patchJson(self::API.'/'.$id, ['_token' => ''])->assertUnprocessable()->assertJsonValidationErrors('_');
        $this->patchJson(self::API.'/'.$id, ['tenant_id' => 1])->assertUnprocessable()->assertJsonValidationErrors(['_', 'tenant_id']);
        $this->patchJson(self::API.'/'.$id, ['sort_order' => 32767])->assertOk()->assertJsonPath('data.sort_order', 32767);
        $this->patchJson(self::API.'/'.$id, ['sort_order' => 32768])->assertUnprocessable()->assertJsonValidationErrors('sort_order');
        $this->postJson(self::API, [...self::NIGHT, 'start_time' => '08:00'])->assertUnprocessable()->assertJsonValidationErrors('end_time');
        $this->patchJson(self::API.'/'.$id, ['end_time' => '08:00'])->assertUnprocessable()->assertJsonValidationErrors('end_time');
        $this->patchJson(self::API.'/'.$id, ['start_time' => '20:00'])->assertUnprocessable()->assertJsonValidationErrors('end_time');
        $this->postJson(self::API, [...self::NIGHT, 'code' => 'DAY'])->assertUnprocessable()
            ->assertJsonPath('errors.code.0', '班次编码已存在，请使用其他编码。');
        $other = $this->postJson(self::API, self::NIGHT)->assertCreated()->json('data.id');
        $this->patchJson(self::API.'/'.$other, ['code' => 'DAY'])->assertUnprocessable()->assertJsonValidationErrors('code');
        $this->assertDatabaseHas('shifts', ['id' => $other, 'code' => 'NIGHT']);
    }

    public function test_overlap_rolls_back_creation_edit_and_reactivation_across_the_week_boundary(): void
    {
        $this->actingAs($this->actor('Admin'));
        $this->postJson(self::API, [...self::NIGHT, 'days_of_week' => [7]])->assertCreated();
        $morning = [...self::DAY, 'start_time' => '07:00', 'end_time' => '09:00'];
        $this->postJson(self::API, [...$morning, 'days_of_week' => [1]])->assertUnprocessable()
            ->assertJsonPath('errors.start_time.0', '该时段与同一范围内已启用的班次时间重叠，请调整起止时间。');
        $this->assertDatabaseCount('shifts', 1);
        $id = $this->postJson(self::API, [...$morning, 'days_of_week' => [7]])->assertCreated()->json('data.id');
        $this->patchJson(self::API.'/'.$id, ['days_of_week' => [1]])->assertUnprocessable()->assertJsonValidationErrors('start_time');
        $this->assertSame([7], Shift::findOrFail($id)->days_of_week);
        $this->postJson(self::API, [...$morning, 'code' => 'SAME', 'days_of_week' => [7]])->assertUnprocessable()
            ->assertJsonValidationErrors('start_time');
        $inactive = $this->postJson(self::API, [...self::DAY, 'code' => 'OFF', 'days_of_week' => [1], 'is_active' => false])
            ->assertCreated()->json('data.id');
        $this->postJson(self::API, [...self::DAY, 'code' => 'WORK', 'days_of_week' => [1, 2, 3, 4, 5]])->assertCreated();
        $this->postJson(self::API.'/'.$inactive.'/toggle-active')->assertUnprocessable()->assertJsonValidationErrors('start_time');
        $this->assertFalse(Shift::findOrFail($inactive)->is_active);
    }

    public function test_moving_an_active_shift_checks_the_destination_and_ignores_deleted_lines(): void
    {
        $line = Line::factory()->create();
        $other = Line::factory()->create();
        $this->actingAs($this->actor('Admin'));
        $this->postJson(self::API, [...self::DAY, 'line_id' => $line->id])->assertCreated();
        $id = $this->postJson(self::API, [...self::DAY, 'code' => 'DAY2', 'line_id' => $other->id])->assertCreated()->json('data.id');
        $this->patchJson(self::API.'/'.$id, ['line_id' => $line->id])->assertUnprocessable()->assertJsonValidationErrors('start_time');
        $this->assertSame($other->id, Shift::findOrFail($id)->line_id);
        $this->patchJson(self::API.'/'.$id, ['line_id' => null])->assertOk()->assertJsonPath('data.scope', 'global');
        $line->delete();
        $this->getJson(self::API)->assertOk()->assertJsonCount(1, 'data')->assertJsonCount(1, 'meta.lines');
        $this->patchJson(self::API.'/'.$id, ['line_id' => $line->id])->assertNotFound();
    }

    public function test_read_and_write_permissions_for_every_action(): void
    {
        $this->getJson(self::API)->assertUnauthorized();
        $this->postJson(self::API, self::DAY)->assertUnauthorized();
        $id = Shift::create(self::DAY)->id;
        $reader = $this->actor('质检员')->givePermissionTo(Permission::findOrCreate(Execution::SUPERVISE, 'web'));
        $manage = Permission::findOrCreate('manage system settings', 'web');
        $workstation = $this->actor('Admin', accountType: 'workstation');
        $afterSales = $this->actor(ShippedUnitTrace::ROLE)->givePermissionTo($manage);
        foreach ([$this->actor('Operator'), $workstation, $afterSales, $this->actor('Supervisor'), $reader] as $actor) {
            $list = $this->actingAs($actor)->getJson(self::API);
            if ($actor === $reader || $actor->hasRole('Supervisor')) {
                $list->assertOk()->assertJsonPath('meta.can_manage', false)->assertJsonPath('data.0.editable', false);
            } else {
                $list->assertForbidden();
            }
            $this->postJson(self::API, self::NIGHT)->assertForbidden();
            $this->patchJson(self::API.'/'.$id, ['name' => '越权'])->assertForbidden();
            $this->postJson(self::API.'/'.$id.'/toggle-active')->assertForbidden();
            $this->deleteJson(self::API.'/'.$id)->assertForbidden();
        }

        $this->actingAs($this->actor('配置员')->givePermissionTo($manage))->getJson(self::API)->assertOk()->assertJsonPath('meta.can_manage', true);
        $this->postJson(self::API, self::NIGHT)->assertCreated();
    }

    public function test_only_owned_lines_are_writable_and_shared_shifts_are_read_only_for_tenants(): void
    {
        $shared = Shift::create(self::DAY);
        $actors = $lines = $shifts = [];
        foreach ([null, Tenant::factory()->create()->id, Tenant::factory()->create()->id] as $i => $tenantId) {
            $actors[$i] = $this->actor('Admin', $tenantId);
            $lines[$i] = Line::factory()->create(['tenant_id' => $tenantId]);
            $shifts[$i] = Shift::create([...self::DAY, 'code' => 'LINE'.$i, 'line_id' => $lines[$i]->id]);
        }

        foreach ($actors as $i => $actor) {
            $this->actingAs($actor)->getJson(self::API)->assertOk()->assertJsonCount(2, 'data')
                ->assertJsonPath('data.0.id', $shared->id)->assertJsonPath('data.0.editable', $i === 0)
                ->assertJsonPath('data.1.id', $shifts[$i]->id)->assertJsonPath('data.1.editable', true)
                ->assertJsonCount(1, 'meta.lines')->assertJsonPath('meta.lines.0.id', $lines[$i]->id);
            $own = self::API.'/'.$shifts[$i]->id;
            foreach (array_diff_key($lines, [$i => true]) as $other => $line) {
                $foreign = self::API.'/'.$shifts[$other]->id;
                $this->getJson(self::API.'?line_id='.$line->id)->assertNotFound();
                $this->postJson(self::API, [...self::NIGHT, 'line_id' => $line->id])->assertNotFound();
                $this->patchJson($own, ['line_id' => $line->id])->assertNotFound();
                $this->patchJson($foreign, ['line_id' => $lines[$i]->id])->assertNotFound();
                $this->postJson($foreign.'/toggle-active')->assertNotFound();
                $this->deleteJson($foreign)->assertNotFound();
            }
            if ($actor->tenant_id !== null) {
                $global = self::API.'/'.$shared->id;
                $this->postJson(self::API, self::NIGHT)->assertUnprocessable()->assertJsonValidationErrors('line_id');
                $this->patchJson($own, ['line_id' => null])->assertUnprocessable()->assertJsonValidationErrors('line_id');
                $this->patchJson($global, ['line_id' => $lines[$i]->id])->assertUnprocessable()->assertJsonValidationErrors('line_id');
                $this->postJson($global.'/toggle-active')->assertUnprocessable()->assertJsonValidationErrors('line_id');
                $this->deleteJson($global)->assertUnprocessable()->assertJsonValidationErrors('line_id');
                $this->postJson(self::API, [...self::NIGHT, 'code' => 'N'.$i, 'line_id' => $lines[$i]->id])->assertCreated();
                $this->patchJson($own, ['name' => '产线白班'])->assertOk();
            }
        }
        $this->assertDatabaseHas('shifts', ['id' => $shared->id, 'deleted_at' => null, 'line_id' => null, 'is_active' => true]);
    }

    public function test_wallboard_distinguishes_unscheduled_shifts_from_inaccessible_lines_and_shifts(): void
    {
        $line = Line::factory()->create(['tenant_id' => null, 'is_active' => true]);
        $other = Line::factory()->create(['tenant_id' => Tenant::factory()->create()->id, 'is_active' => true]);
        $this->actingAs($this->actor('Admin'));
        $this->postJson(self::API, [...self::DAY, 'line_id' => $line->id])->assertCreated();
        $path = '/api/mes/v1/wallboard?date=2026-12-16&line_id=';
        $this->getJson($path.$line->id.'&shift='.rawurlencode('夜班'))
            ->assertOk()->assertJsonCount(0, 'data.lines')->assertJsonPath('data.available_shifts.1', '夜班');
        $this->getJson($path.$line->id.'&shift=DAY')->assertOk()->assertJsonCount(1, 'data.lines');
        $this->getJson($path.$line->id.'&shift_id=9999999')->assertNotFound();
        $this->getJson($path.$other->id.'&shift=DAY')->assertNotFound();
    }

    public function test_shift_exports_share_scoped_data_and_escape_spreadsheet_cells(): void
    {
        $tenant = Tenant::factory()->create()->id;
        $worker = $this->actor('Supervisor', $tenant);
        $worker->update(['name' => '=1+2']);
        [$line, $station, $order, $unit, $day, $pass] = $this->timeFixture($tenant);
        $line->update(['code' => 'L/01', 'name' => '@产线']);
        $serial = '1234567890123456789';
        DB::table('serial_units')->where('id', $unit->id)->update(['serial_no' => $serial]);
        $shift = Shift::create([...self::DAY, 'line_id' => $line->id]);
        $window = ['shift_started_at' => "$day 08:00:00", 'shift_ends_at' => "$day 20:00:00"];
        $run = DB::table('execution_time_runs')->insertGetId([
            ...$window, 'pass_id' => $pass, 'workstation_id' => $station->id, 'coordinator_id' => $worker->id, 'state' => 'active',
        ]);
        $segment = [...$window, 'run_id' => $run, 'business_date' => $day, 'shift_id' => $shift->id, 'shift_name' => $shift->name];
        DB::table('execution_time_segments')->insert([
            ...$segment, 'user_id' => $worker->id, 'started_at' => "$day 09:00:00", 'ended_at' => "$day 10:00:00",
            'source' => 'correction', 'end_reason' => 'correction',
        ]);
        DB::table('execution_time_segments')->insert([...$segment, 'started_at' => "$day 11:00:00", 'source' => 'scan']);

        $path = "/api/mes/v1/reports/shift-time/export?line_id=$line->id";
        $name = "shift-time-L_01-$day";
        $download = $this->actingAs($worker)->get("$path&business_date=$day&shift_id=$shift->id")->assertOk()->assertDownload("$name.xlsx");
        $file = $download->baseResponse->getFile()->getPathname();
        try {
            $book = IOFactory::createReader('Xlsx')->load($file);
            $this->assertSame(['班次汇总', '人员工时汇总', '扫码工时段明细'], $book->getSheetNames());
            foreach ($book->getWorksheetIterator() as $sheet) {
                $this->assertSame('A2', $sheet->getFreezePane());
                $this->assertTrue($sheet->getStyle('A1')->getFont()->getBold());
            }
            $this->assertSame('产线编码', $book->getSheet(0)->getCell('A1')->getValue());
            $this->assertSame("'@产线", $book->getSheet(0)->getCell('B2')->getValue());
            $this->assertEquals(1, $book->getSheet(0)->getCell('J2')->getValue());
            $this->assertEquals(1, $book->getSheet(0)->getCell('L2')->getValue());
            $this->assertSame('累计秒数', $book->getSheet(1)->getCell('E1')->getValue());
            $this->assertSame("'=1+2", $book->getSheet(1)->getCell('D2')->getValue());
            $this->assertEquals(3600, $book->getSheet(1)->getCell('E2')->getValue());
            $this->assertSame('整机 SN/PSN', $book->getSheet(2)->getCell('E1')->getValue());
            $this->assertSame(DataType::TYPE_STRING, $book->getSheet(2)->getCell('E2')->getDataType());
            $this->assertSame($serial, $book->getSheet(2)->getCell('E2')->getValue());
            $this->assertSame(DataType::TYPE_STRING, $book->getSheet(2)->getCell('I2')->getDataType());
            $book->disconnectWorksheets();
        } finally {
            unlink($file);
        }

        $csv = $this->get("$path&date=$day&format=csv&shift=".rawurlencode($shift->name))
            ->assertOk()->assertDownload("$name.csv")->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
        foreach ([$download, $csv] as $response) {
            $this->assertTrue($response->baseResponse->headers->hasCacheControlDirective('private'));
            $this->assertTrue($response->baseResponse->headers->hasCacheControlDirective('no-store'));
        }
        $body = $csv->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $body);
        $rows = array_map(fn ($row) => str_getcsv($row, ',', '"', ''), explode("\n", trim(substr($body, 3))));
        $this->assertCount(3, $rows);
        $person = array_combine($rows[0], $rows[1]);
        $this->assertSame($order->order_no, $person['工单号']);
        $this->assertSame($serial, $person['整机 SN/PSN']);
        $this->assertSame("'=1+2", $person['操作人/设备']);
        $this->assertSame('补正', $person['来源']);
        $this->assertSame('设备时段', $rows[2][8]);
        $this->assertSame('扫码', $rows[2][11]);
        $this->assertSame('缺结束时间', $rows[2][13]);
        $empty = $this->get("$path&date=$day&format=csv&shift=".rawurlencode('夜班'))->assertOk()->streamedContent();
        $this->assertSame(explode("\n", $body)[0]."\n", $empty);
    }

    public function test_all_report_text_columns_escape_formula_prefixes_without_converting_numbers(): void
    {
        $values = ['=1', '+2', '-3', '@SUM', "\t4", "\r5", "\n6", '  =7'];
        $escaped = array_map(fn ($value) => "'".$value, $values);
        $sheet = new ShiftTimeReportSheet('工时', $values, [[...$values, 0, 1.25, null]]);
        $this->assertSame($escaped, $sheet->headings());
        $this->assertSame([[...$escaped, 0, 1.25, null]], $sheet->array());
    }

    public function test_shift_export_validates_filters_and_enforces_line_and_tenant_scope(): void
    {
        $line = Line::factory()->create();
        $other = Line::factory()->create();
        $foreign = Line::factory()->create(['tenant_id' => Tenant::factory()->create()->id]);
        $shift = Shift::create([...self::DAY, 'line_id' => $other->id]);
        $base = '/api/mes/v1/reports/shift-time/export?date=2026-12-16&line_id=';
        $path = $base.$line->id;
        $this->getJson($path)->assertUnauthorized();
        $this->actingAs($this->actor('Operator'))->getJson($path)->assertForbidden();
        $this->actingAs($this->actor('Admin'))->getJson($base.$foreign->id)->assertNotFound();
        $this->getJson("$path&shift_id=$shift->id")->assertNotFound();
        $this->getJson("$path&format=pdf")->assertUnprocessable()->assertJsonValidationErrors('format');
        $this->getJson("$path&shift_id=1&shift=DAY&business_date=2026-12-16")->assertUnprocessable()->assertJsonValidationErrors(['shift', 'date']);
        $this->getJson('/api/mes/v1/reports/shift-time/export')->assertUnprocessable()->assertJsonValidationErrors(['line_id', 'business_date']);
    }

    public function test_rejection_requires_independent_supervisor_and_reason_and_cannot_be_overwritten(): void
    {
        $base = '/api/mes/v1/reports/shift-time';
        $this->postJson($base.'/corrections/1/reject')->assertUnauthorized();
        $tenant = Tenant::factory()->create()->id;
        $permission = Permission::findOrCreate(Execution::SUPERVISE, 'web');
        $requester = $this->actor('Supervisor', $tenant)->givePermissionTo($permission);
        $reviewer = $this->actor('Supervisor', $tenant)->givePermissionTo($permission);
        $worker = $this->actor('Supervisor', $tenant)->givePermissionTo($permission);
        $foreign = $this->actor('Supervisor')->givePermissionTo($permission);
        [$line, $station, $order, $unit, $day, $pass] = $this->timeFixture($tenant);
        $id = $this->actingAs($requester)->postJson($base.'/corrections', [
            'serial_unit_id' => $unit->id, 'pass_id' => $pass, 'kind' => 'person', 'user_id' => $worker->id,
            'started_at' => "$day 09:00:00", 'ended_at' => "$day 10:00:00", 'reason' => '漏记工时',
        ])->assertCreated()->assertJsonPath('data.requested_by_name', $requester->name)->json('data.id');
        $path = "$base/corrections/$id/reject";
        $note = ['note' => '与交接记录不一致'];
        $this->postJson($path, $note)->assertForbidden();
        $this->actingAs($worker)->postJson($path, $note)->assertForbidden();
        $this->actingAs($this->actor('Operator', $tenant))->postJson($path, $note)->assertForbidden();
        $this->actingAs($foreign)->postJson($path, $note)->assertNotFound();
        $this->actingAs($reviewer)->postJson($path, ['note' => '  '])->assertUnprocessable()->assertJsonValidationErrors('note');
        $this->postJson($path, ['note' => str_repeat('字', 1001)])->assertUnprocessable()->assertJsonValidationErrors('note');
        $report = "$base?line_id=$line->id&business_date=$day";
        $this->getJson($report)->assertOk()->assertJsonPath('data.pending_corrections.0.user_name', $worker->name)
            ->assertJsonPath('data.pending_corrections.0.work_order_no', $order->order_no)
            ->assertJsonPath('data.pending_corrections.0.serial_no', $unit->serial_no ?? $unit->psn)
            ->assertJsonPath('data.pending_corrections.0.workstation_code', $station->code);
        $decision = $this->postJson($path, $note)->assertOk()->assertJsonPath('data.state', 'rejected')
            ->assertJsonPath('data.reviewed_by', $reviewer->id)->assertJsonPath('data.review_note', $note['note']);
        $this->postJson($path, ['note' => '重试'])->assertOk()->assertExactJson($decision->json());
        $this->postJson("$base/corrections/$id/approve")->assertConflict()->assertJsonPath('message', '该工时补正已被驳回。');
        $this->assertDatabaseCount('execution_time_segments', 0);
        $this->getJson($report)->assertOk()->assertJsonCount(0, 'data.pending_corrections');
    }

    private function timeFixture(int $tenant): array
    {
        $line = Line::factory()->create(['tenant_id' => $tenant]);
        $station = Workstation::factory()->for($line)->create();
        $order = WorkOrder::factory()->create(['line_id' => $line->id, 'tenant_id' => $tenant]);
        $batch = Batch::factory()->create(['work_order_id' => $order->id]);
        $unit = SerialUnit::factory()->create(['work_order_id' => $order->id, 'batch_id' => $batch->id, 'tenant_id' => $tenant]);
        $day = now()->subDay()->toDateString();
        $release = DB::table('execution_releases')->insertGetId([
            'work_order_id' => $order->id, 'product_revision_id' => ProductRevision::factory()->create()->id, 'version' => 1,
            'plan' => Execution::json(['steps' => [['number' => 1, 'station' => $station->id]]]), 'created_at' => "$day 06:00:00",
        ]);
        DB::table('work_orders')->where('id', $order->id)->update(['execution_release_id' => $release]);
        $card = DB::table('execution_cards')->insertGetId([
            'serial_unit_id' => $unit->id, 'batch_id' => $batch->id, 'work_order_id' => $order->id,
            'release_id' => $release, 'ordinal' => 1, 'created_at' => "$day 08:00:00",
        ]);
        $pass = DB::table('execution_passes')->insertGetId(['card_id' => $card, 'step_no' => 1, 'cycle' => 1]);

        return [$line, $station, $order, $unit, $day, $pass];
    }

    private function actor(string $role, ?int $tenantId = null, string $accountType = 'user'): User
    {
        return User::factory()->create(['tenant_id' => $tenantId, 'account_type' => $accountType])
            ->assignRole(Role::findOrCreate($role, 'web'));
    }
}
