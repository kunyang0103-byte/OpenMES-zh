<?php

namespace Tests\Feature\Api;

use App\Models\Batch;
use App\Models\BatchStep;
use App\Models\ExecutionDefectCode;
use App\Models\ExecutionUnitShortage;
use App\Models\Line;
use App\Models\SerialUnit;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WorkOrder;
use App\Services\Execution\Execution;
use App\Services\Execution\InspectionDefinition;
use App\Services\Execution\IpqcQueueService;
use App\Services\Execution\ProcessInspectionService;
use App\Services\Execution\ProductionDispatchQueue;
use App\Services\Execution\RouteRequirements;
use App\Services\Execution\StationCrafts;
use App\Services\Execution\UnitProductionService;
use App\Services\Execution\UnitQualityService;
use App\Services\Execution\UnitWorklist;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\ProcessInspectionFixture;
use Tests\Support\SerialExecutionFixture;
use Tests\TestCase;

class MesIpqcTabletTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/mes/v1/quality';

    private const QUEUE = self::API.'/ipqc-queue';

    private const LOOKUP = self::API.'/ipqc-lookup';

    private const UNITS = self::API.'/ipqc-units';

    private array $fixture;

    private User $quality;

    private User $operator;

    private int $station;

    private int $craft;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('local');
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->fixture = SerialExecutionFixture::install(ProcessInspectionFixture::PASSWORD);
        $this->station = $this->fixture['stations'][0]->id;
        $this->operator = $this->fixture['users']['operator'];
        $this->quality = $this->onlyPermission('quality', Execution::QUALITY);
        $this->assertFalse($this->quality->can('view work orders'));
        $supervisor = $this->fixture['users']['supervisor'];
        $this->craft = StationCrafts::create($supervisor, '电压检测')->id;
        DB::table('execution_user_crafts')->insert(['user_id' => $this->operator->id, 'craft_id' => $this->craft,
            'assigned_by' => $supervisor->id, 'created_at' => now()]);
        DB::table('execution_user_certifications')->insert(['tenant_key' => $this->operator->tenant_id ?? 0,
            'user_id' => $this->operator->id, 'cert_code' => 'ELEC', 'cert_name' => '电工证', 'valid_until' => today()->addMonth()->toDateString()]);
    }

    public function test_final_only_can_search_then_view_focused_evidence_and_loses_access_when_no_longer_pending(): void
    {
        $unit = $this->unit('FINAL');
        $this->recordSelf($unit);
        $this->loginAsUser($this->quality);
        $this->post($this->base($unit).'/evidence', $this->focus($unit) + [
            'item_id' => 'voltage', 'photo' => UploadedFile::fake()->image('fqc.png'),
        ])->assertCreated();
        $card = Execution::card($unit);
        $this->finishFirstStep($card);
        DB::table('execution_cards')->where('id', $card->id)->update(['completed_at' => now()]);
        $queue = self::API.'/fqc-queue';
        $detail = $queue.'?unit_id='.$unit->id;
        $this->getJson($detail)->assertForbidden();
        $fqc = $this->onlyPermission('fqc', Execution::FINAL);
        $this->loginAsUser($fqc);
        $this->getJson($queue.'?q=WO-FINAL')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.sn', 'SN-FINAL')->assertJsonPath('data.0.order_no', 'WO-FINAL')
            ->assertJsonPath('data.0.total_steps', 1)->assertJsonPath('data.0.completed_steps', 1)
            ->assertJsonMissingPath('data.0.inspections');
        $this->getJson($queue.'?q=other')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson($queue.'?unit_id=-1')->assertUnprocessable();
        $this->getJson($queue.'?q[]=bad')->assertUnprocessable();
        $photo = $this->getJson($detail)->assertOk()->assertJsonPath('data.route.fqc.0', '外观')
            ->assertJsonMissingPath('data.inspections.0.evidences.0.path')->json('data.inspections.0.evidences.0.url');
        $this->get($photo)->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->assertFalse($fqc->can('view work orders'));
        $material = $this->fixture['material'];
        $shortage = ExecutionUnitShortage::create(['tenant_id' => $unit->tenant_id, 'card_id' => $card->id,
            'work_order_id' => $unit->work_order_id, 'serial_unit_id' => $unit->id, 'step_no' => 90,
            'material_id' => $material->id, 'material_code' => $material->code, 'qty_short' => 1, 'kind' => 'missing_material',
            'requested_by' => $this->operator->id, 'requested_at' => now(), 'reason' => '等待补料', 'status' => 'pending']);
        $this->getJson($queue)->assertOk()->assertJsonPath('data.0.open_shortages_count', 0);
        $shortage->update(['status' => 'open', 'authorized_by' => $this->quality->id, 'authorized_at' => now()]);
        $this->getJson($queue)->assertOk()->assertJsonCount(0, 'data');
        $this->getJson($detail)->assertOk()->assertJsonPath('data.fqc_blocked_by_shortage', true)
            ->assertJsonPath('data.shortages.0.requested_by_name', $this->operator->name)->assertJsonPath('data.shortages.0.step_name', '电气检测');
        $this->get($photo)->assertOk()->assertHeader('Content-Type', 'image/png');
        $fqc->lines()->detach();
        $this->getJson($detail)->assertNotFound();
        $this->get($photo)->assertNotFound();
        $fqc->lines()->attach($unit->workOrder->line_id);
        $shortage->update(['status' => 'cancelled', 'cancelled_by' => $this->quality->id, 'cancelled_at' => now()]);
        $this->getJson($detail)->assertOk()->assertJsonPath('data.fqc_blocked_by_shortage', false)
            ->assertJsonPath('data.shortages.0.cancelled_by_name', $this->quality->name);
        $sign = ['unit_id' => $unit->id, 'checks' => ['外观']];
        $challenge = $this->postJson(self::API.'/fqc/signature', $sign)->assertOk()->json('data.challenge');
        $this->withCredentials()->withCookie(config('session.cookie'), $this->app['session']->getId());
        $this->postJson(self::API.'/fqc', $sign + [
            'quality_challenge' => $challenge, 'quality_method' => 'password', 'quality_credential' => ProcessInspectionFixture::PASSWORD,
        ])->assertOk()->assertJsonPath('data.receipt.verified', true);
        $this->getJson($detail)->assertNotFound();
        $this->get($photo)->assertNotFound();
    }

    public function test_queue_filters_summary_pagination_and_line_and_tenant_isolation(): void
    {
        $ready = $this->unit('READY');
        $ng = $this->unit('FAILED');
        $held = $this->unit('HELD');
        $this->unit('WAIT');
        $multi = $this->unit('MULTI', ['stations' => [$this->station, $this->fixture['stations'][1]->id]]);
        $this->recordSelf($ready);
        $this->recordSelf($ng, '190');
        $this->recordSelf($held, '240');
        app(ProcessInspectionService::class)->triggerNgHold($held, 90, 1, $this->station, $this->quality);
        $this->assertDatabaseHas('execution_holds', ['reason' => __('Process inspection failed.')]);
        $other = $this->unit('OTHER');
        $foreign = $this->unit('FOREIGN');
        $this->recordSelf($other);
        $this->recordSelf($foreign);
        $line = Line::factory()->create();
        DB::table('work_orders')->where('id', $other->work_order_id)->update(['line_id' => $line->id]);
        $tenant = Tenant::factory()->create();
        DB::table('work_orders')->where('id', $foreign->work_order_id)->update(['tenant_id' => $tenant->id]);
        DB::table('serial_units')->where('id', $foreign->id)->update(['tenant_id' => $tenant->id]);

        $this->actingAs($this->quality, 'web')->getJson(self::API.'/summary')->assertOk()->assertJsonPath('data.pending_ipqc', 2);
        $this->getJson(self::QUEUE)->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.unit_id', $ng->id)->assertJsonPath('data.0.queue_state', 'ipqc_ng')
            ->assertJsonPath('data.0.ng_count', 1)->assertJsonPath('data.0.missing_photos', 1)
            ->assertJsonPath('data.1.unit_id', $ready->id)->assertJsonPath('data.1.operator_name', $this->operator->name)
            ->assertJsonPath('data.1.actionable_ipqc', 1)->assertJsonPath('data.1.pending_ipqc', 1)
            ->assertJsonPath('data.1.station_code', $this->fixture['stations'][0]->code)
            ->assertJsonCount(1, 'lines')->assertJsonPath('lines.0.id', $this->fixture['line']->id)
            ->assertJson(['counts' => ['actionable' => 2, 'ready_for_ipqc' => 1, 'ipqc_ng' => 1,
                'waiting_self' => 2, 'held' => 1, 'all' => 5]]);
        foreach (['actionable' => 2, 'ready' => 1, 'ng' => 1, 'waiting_self' => 2, 'held' => 1, 'all' => 5] as $status => $count) {
            $this->getJson(self::QUEUE.'?status='.$status)->assertOk()->assertJsonCount($count, 'data')
                ->assertJsonPath('meta.total', $count)->assertJsonPath('counts.all', 5);
        }
        $this->getJson(self::QUEUE.'?status=all&per_page=2&page=3')->assertOk()->assertJsonPath('meta.last_page', 3)
            ->assertJsonPath('data.0.unit_id', $held->id)->assertJsonPath('data.0.queue_state', 'held');
        $this->getJson(self::QUEUE.'?status=waiting_self&q=multi')->assertOk()->assertJsonPath('data.0.unit_id', $multi->id)
            ->assertJsonPath('data.0.station_id', null);
        foreach (['sn-rea', 'psn-rea', 'wo-rea'] as $text) {
            $this->getJson(self::QUEUE.'?line_id='.$this->fixture['line']->id.'&q='.$text)
                ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.unit_id', $ready->id);
        }
        $this->getJson(self::QUEUE.'?status=all&line_id='.$line->id)->assertOk()->assertJsonPath('counts.all', 0);
        foreach ([$other, $foreign] as $hidden) {
            $this->getJson(self::LOOKUP.'?q='.$hidden->psn)->assertNotFound();
            $this->getJson(self::UNITS.'/'.$hidden->id)->assertNotFound();
        }
        $this->loginAsUser($this->onlyPermission('fqc', Execution::FINAL));
        $this->getJson(self::API.'/summary')->assertOk()->assertJsonPath('data.pending_ipqc', 0);
        $this->getJson(self::QUEUE)->assertForbidden();
    }

    public function test_mutual_only_sheet_follows_current_station_claim_and_ignores_released_claims(): void
    {
        $unit = $this->unit('CLAIM', ['stations' => [$this->station, $this->fixture['stations'][1]->id]], verify: false);
        $card = Execution::card($unit);
        DB::table('execution_station_claims')->insert([
            'card_id' => $card->id, 'step_no' => 90, 'cycle' => 1, 'workstation_id' => $this->station,
            'claimed_by' => $this->operator->id, 'claimed_at' => now(),
        ]);
        $this->recordSelf($unit);
        $this->actingAs($this->quality, 'web')->getJson(self::QUEUE)->assertOk()
            ->assertJsonPath('data.0.total_ipqc', 0)->assertJsonPath('data.0.needs_mutual_sign', true)
            ->assertJsonPath('data.0.station_id', $this->station)->assertJsonPath('data.0.queue_state', 'ready_for_ipqc');
        DB::table('execution_station_claims')->where('card_id', $card->id)->update(['released_at' => now()]);
        $this->getJson(self::QUEUE.'?status=all')->assertOk()->assertJsonPath('data.0.station_id', null)
            ->assertJsonPath('data.0.queue_state', 'waiting_self');
        $this->getJson(self::UNITS.'/'.$unit->id)->assertOk()->assertJsonPath('data.active_step.editable', false)
            ->assertJsonPath('data.steps.0.editable', false);
        $this->postJson($this->base($unit).'/sign', $this->focus($unit) + ['role' => 'mutual'])->assertUnprocessable();
    }

    public function test_queue_uses_a_fixed_query_budget_and_respects_prior_actions_and_order_blocks(): void
    {
        $unit = $this->unit('ONE');
        $this->recordSelf($unit);
        $service = app(IpqcQueueService::class);
        $service->queue($this->quality, []);
        $queries = 0;
        DB::listen(function () use (&$queries) {
            $queries++;
        });
        $this->assertSame(1, $service->summaryCount($this->quality));
        $single = $queries;
        foreach (['TWO', 'THREE', 'FOUR'] as $serial) {
            $this->recordSelf($this->unit($serial));
        }
        $queries = 0;
        $this->assertSame(4, $service->summaryCount($this->quality));
        $this->assertSame($single, $queries);

        $blocked = $this->unit('ACTION', prefix: [['kind' => 'check_item', 'id' => 'prior', 'name' => '前序确认', 'parameters' => []]]);
        $this->actingAs($this->quality, 'web')->getJson(self::QUEUE.'?status=all&q=ACTION')->assertOk()
            ->assertJsonPath('data.0.sequence_ready', false)->assertJsonPath('data.0.queue_state', 'waiting_self');
        DB::table('execution_passes')->insert(['card_id' => Execution::card($blocked)->id, 'step_no' => 90, 'cycle' => 1,
            'production_record' => Execution::json(['action_records' => ['prior' => ['value' => true]]])]);
        $this->recordSelf($blocked);
        $this->getJson(self::QUEUE.'?q=ACTION')->assertOk()->assertJsonPath('data.0.sequence_ready', true);
        DB::table('work_orders')->where('id', $blocked->work_order_id)->update(['status' => WorkOrder::STATUS_PAUSED]);
        $this->getJson(self::QUEUE.'?status=all&q=ACTION')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson(self::UNITS.'/'.$blocked->id)->assertOk()->assertJsonPath('data.active_step.queue_state', 'unavailable')
            ->assertJsonPath('data.active_step.editable', false)->assertJsonPath('data.steps.0.editable', false);
    }

    public function test_read_endpoints_validate_filters_and_reject_guests_operators_and_terminal_units(): void
    {
        $unit = $this->unit('ACCESS');
        $paths = [self::QUEUE, self::LOOKUP.'?q='.$unit->serial_no, self::UNITS.'/'.$unit->id];
        foreach ($paths as $path) {
            $this->getJson($path)->assertUnauthorized();
        }
        $this->loginAsUser($this->onlyPermission('operator', Execution::OPERATE));
        foreach ($paths as $path) {
            $this->getJson($path)->assertForbidden();
        }
        $this->loginAsUser($this->quality);
        $this->getJson(self::QUEUE.'?status=bad&line_id=-1&per_page=101')->assertUnprocessable()
            ->assertJsonValidationErrors(['status', 'line_id', 'per_page']);
        $this->getJson(self::LOOKUP.'?q=')->assertUnprocessable();
        $this->getJson(self::LOOKUP.'?q=UNKNOWN')->assertNotFound();
        $this->getJson(self::UNITS.'/'.$unit->id.'?step=0&cycle=0')->assertUnprocessable();
        $this->getJson(self::UNITS.'/'.$unit->id.'?step=91')->assertNotFound();
        $this->getJson(self::UNITS.'/'.$unit->id.'?step=90&cycle=2')->assertConflict();
        $empty = $this->unit('EMPTY', ['actions' => []]);
        $this->getJson(self::UNITS.'/'.$empty->id)->assertUnprocessable();
        foreach (SerialUnit::TERMINAL_STATUSES as $status) {
            DB::table('serial_units')->where('id', $unit->id)->update(['status' => $status]);
            $this->getJson(self::LOOKUP.'?q='.$unit->serial_no)->assertUnprocessable();
            $this->getJson(self::UNITS.'/'.$unit->id)->assertUnprocessable();
            $this->getJson(self::QUEUE.'?status=all')->assertJsonCount(0, 'data');
        }
    }

    public function test_serial_lookup_detail_and_sop_thumbnail_are_scoped_to_the_frozen_release_and_line(): void
    {
        $bytes = UploadedFile::fake()->image('fixture.png', 640, 320)->get();
        $path = 'execution-sop-media/fixture.png';
        Storage::disk('local')->put($path, $bytes);
        $media = DB::table('execution_route_sop_media')->insertGetId([
            'product_revision_id' => $this->fixture['revisions']['A']->id, 'step_id' => 'step_90', 'path' => $path,
            'mime_type' => 'image/png', 'size_bytes' => strlen($bytes), 'sha256' => hash('sha256', $bytes),
            'original_name' => 'fixture.png', 'caption' => '测量位置', 'uploaded_by' => $this->operator->id,
        ]);
        $unit = $this->unit('LOOKUP', ['sop_media_ids' => [$media], 'instruction' => '测量电压', 'safety_notes' => '佩戴手套',
            'ppe' => ['绝缘手套'], 'tools' => ['万用表'], 'consumables' => ['标签']]);
        $this->recordSelf($unit);
        $this->loginAsUser($this->quality);
        foreach ([$unit->serial_no, $unit->psn, 'sn-%20lookup', 'psn-%20look%20up'] as $serial) {
            $this->getJson(self::LOOKUP.'?q=%20'.$serial.'%20')->assertOk()->assertJsonPath('data.unit.id', $unit->id)
                ->assertJsonPath('data.active_step.step_no', 90)->assertJsonPath('data.active_step.queue_state', 'ready_for_ipqc');
        }
        $url = "/api/mes/v1/orders/{$unit->work_order_id}/sop-media/$media?unit_id=$unit->id";
        $this->getJson(self::UNITS.'/'.$unit->id.'?step=90&cycle=1')->assertOk()
            ->assertJsonPath('data.release', Execution::card($unit)->release_id)
            ->assertJsonPath('data.active_step.sop.instruction', '测量电压')
            ->assertJsonPath('data.active_step.sop.tools.0', '万用表')
            ->assertJsonPath('data.active_step.sop.media.0.url', $url)
            ->assertJsonPath('data.active_step.sop.media.0.thumb_url', $url.'&thumb=1')
            ->assertJsonPath('data.active_step.inspection.items.0.recorded_by_name', $this->operator->name)
            ->assertJsonPath('data.active_step.inspection.sheets.0.id', 'electrical')
            ->assertJsonPath('data.active_step.inspection.gate.missing_ipqc_items.0.item_id', 'voltage');
        $this->get($url)->assertOk()->assertStreamedContent($bytes);
        $thumb = $this->get($url.'&thumb=1')->assertOk()->streamedContent();
        $this->assertSame([320, 160], array_slice(getimagesizefromstring($thumb), 0, 2));
        $this->getJson($url.'&thumb=invalid')->assertUnprocessable();
        $this->quality->lines()->detach();
        $this->get($url.'&thumb=1')->assertNotFound();
        $this->getJson(self::LOOKUP.'?q='.$unit->serial_no)->assertNotFound();
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_quality_evidence_mobile_token_and_ng_hold_replay_and_failed_item_boundary(bool $dualRole): void
    {
        if ($dualRole) {
            $this->quality->givePermissionTo(Execution::OPERATE);
        }
        $this->assertSame($dualRole, Execution::can($this->quality, Execution::OPERATE));
        $this->assertDatabaseMissing('execution_user_certifications', ['user_id' => $this->quality->id]);
        $this->assertDatabaseMissing('execution_user_crafts', ['user_id' => $this->quality->id]);
        $unit = $this->unit('HOLD');
        $this->recordSelf($unit);
        $this->loginAsUser($this->quality);
        $base = $this->base($unit);
        $focus = $this->focus($unit);
        $mobile = $focus + ['item_id' => 'voltage'];
        $headers = $this->key();
        $tokenId = $this->postJson("$base/mobile-token", $mobile, $headers)->assertCreated()->json('data.id');
        $this->postJson("$base/mobile-token", $mobile, $headers)->assertCreated()->assertJsonPath('data.id', $tokenId);
        $this->assertDatabaseCount('execution_photo_upload_tokens', 1);
        $this->uploadAndInvalidate($unit);
        $record = $focus + ['inspector_role' => 'ipqc', 'items' => [['item_id' => 'voltage', 'value' => '240']]];
        $headers = $this->key();
        $first = $this->postJson("$base/record", $record, $headers)->assertOk()
            ->assertJsonPath('data.gate.ng_ipqc_items.0.item_id', 'voltage');
        $this->postJson("$base/record", $record, $headers)->assertOk()->assertExactJson($first->json());
        $this->getJson(self::QUEUE.'?status=ng')->assertOk()->assertJsonPath('data.0.completed_ipqc', 1)
            ->assertJsonPath('data.0.ng_ipqc', 1)->assertJsonPath('data.0.actionable_ipqc', 1);
        $headers = $this->key();
        $reason = '复核电压超出上限';
        $hold = $focus + ['reason' => '  '.$reason.'  '];
        $id = $this->postJson("$base/ng-hold", $hold, $headers)->assertOk()->json('data.hold_id');
        $this->postJson("$base/ng-hold", $hold, $headers)->assertOk()->assertJsonPath('data.hold_id', $id);
        $this->postJson("$base/ng-hold", $hold)->assertOk()->assertJsonPath('data.hold_id', $id);
        $this->postJson("$base/ng-hold", ['reason' => '另一原因'] + $hold, $headers)->assertConflict();
        $this->assertDatabaseCount('execution_holds', 1);
        $this->assertDatabaseHas('execution_holds', ['id' => $id, 'reason' => $reason, 'raised_by' => $this->quality->id]);
        $event = $unit->history()->get()->first(fn ($row) => $row->parameters['event'] === 'process_inspection_hold');
        $this->assertSame($reason, $event->parameters['reason']);
        $this->getJson(self::UNITS.'/'.$unit->id)->assertOk()->assertJsonPath('data.active_step.hold.reason', $reason)
            ->assertJsonPath('data.active_step.editable', false)->assertJsonPath('data.steps.0.editable', false)
            ->assertJsonPath('data.active_step.hold.inspection_failures.0.item_id', 'voltage');
        $this->postJson("$base/record", $record)->assertUnprocessable();
        $this->post("$base/evidence", $focus + ['item_id' => 'visual', 'photo' => UploadedFile::fake()->image('other.png')])
            ->assertUnprocessable();
        $this->uploadAndInvalidate($unit);
        $this->assertDatabaseCount(ProcessInspectionService::EVIDENCE, 2);
        $this->assertSame(0, DB::table(ProcessInspectionService::EVIDENCE)->whereNull('invalidated_at')->count());
    }

    #[TestWith([null])]
    #[TestWith([''])]
    public function test_empty_hold_reason_uses_default_and_unqualified_operators_remain_blocked(?string $reason): void
    {
        $unit = $this->unit('DEFAULT');
        $this->recordSelf($unit, '240');
        $base = $this->base($unit);
        $focus = $this->focus($unit);
        $this->loginAsUser($this->onlyPermission('tester', Execution::OPERATE));
        $this->postJson("$base/mobile-token", $focus + ['item_id' => 'voltage'])->assertUnprocessable();
        $this->postJson("$base/ng-hold", $focus)->assertForbidden();
        $this->loginAsUser($this->quality);
        $id = $this->postJson("$base/ng-hold", $focus + ['reason' => $reason])->assertOk()->json('data.hold_id');
        $this->assertDatabaseHas('execution_holds', ['id' => $id, 'reason' => __('Process inspection failed.')]);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_independent_mutual_signature_and_replay_without_craft_or_certifications(bool $reauth): void
    {
        $unit = $this->unit('MUTUAL', reauth: $reauth);
        $this->recordSelf($unit);
        $this->assertDatabaseMissing('execution_user_certifications', ['user_id' => $this->quality->id]);
        $this->assertDatabaseMissing('execution_user_crafts', ['user_id' => $this->quality->id]);
        $pin = (string) random_int(1000, 9999);
        $this->quality->update(['pin' => Hash::make($pin)]);
        $this->loginAsUser($this->quality);
        $base = $this->base($unit);
        $focus = $this->focus($unit);
        $this->postJson("$base/record", $focus + ['inspector_role' => 'ipqc', 'items' => [['item_id' => 'voltage', 'value' => '220']]])
            ->assertOk();
        $this->getJson(self::QUEUE)->assertOk()->assertJsonPath('data.0.needs_mutual_sign', true)
            ->assertJsonPath('data.0.pending_ipqc', 0)->assertJsonPath('data.0.queue_state', 'ready_for_ipqc');
        $sign = $focus + ['role' => 'mutual'];
        if ($reauth) {
            $this->postJson("$base/sign", $sign)->assertUnprocessable();
            $this->postJson("$base/sign", $sign + ['quality_method' => 'pin', 'quality_credential' => '0000'], $this->key())
                ->assertUnauthorized()->assertJsonPath('message', '个人凭据核验未通过。')
                ->assertJsonPath('errors.quality_credential.0', '个人凭据核验未通过。');
            $sign += ['quality_method' => 'pin', 'quality_credential' => $pin];
        }
        $headers = $this->key();
        $first = $this->postJson("$base/sign", $sign, $headers)->assertOk();
        $this->postJson("$base/sign", $sign, $headers)->assertOk()->assertExactJson($first->json());
        $this->assertDatabaseCount(ProcessInspectionService::SIGNATURES, 1);
        $this->assertDatabaseHas(ProcessInspectionService::SIGNATURES, ['signer_id' => $this->quality->id,
            'role_type' => 'mutual', 'method' => $reauth ? 'pin' : 'session']);
        $this->getJson(self::QUEUE.'?status=all')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson(self::UNITS.'/'.$unit->id)->assertOk()
            ->assertJsonPath('data.active_step.queue_state', 'completed')->assertJsonPath('data.active_step.editable', true)
            ->assertJsonPath('data.active_step.inspection.signatures.0.signer_name', $this->quality->name)
            ->assertJsonPath('data.active_step.inspection.ipqc_items.0.recorded_by_name', $this->quality->name);
        DB::table(ProcessInspectionService::SIGNATURES)->update(['payload_digest' => str_repeat('0', 64)]);
        $this->getJson(self::QUEUE)->assertOk()->assertJsonPath('data.0.needs_mutual_sign', true);
        $this->quality->lines()->detach();
        $this->postJson("$base/sign", $sign, $headers)->assertForbidden();
    }

    public function test_self_value_precedes_ipqc_and_self_recorder_cannot_verify_or_mutually_sign(): void
    {
        $unit = $this->unit('SEPARATION');
        $base = $this->base($unit);
        $record = $this->focus($unit) + ['inspector_role' => 'ipqc', 'items' => [['item_id' => 'voltage', 'value' => '220']]];
        $this->actingAs($this->quality, 'web')->postJson("$base/record", $record)->assertUnprocessable();
        $this->postJson("$base/record", ['inspector_role' => 'self'] + $record)->assertForbidden();
        $this->recordSelf($unit);
        $this->operator->givePermissionTo(Execution::QUALITY);
        $this->loginAsUser($this->operator);
        $this->postJson("$base/record", $record)->assertForbidden();
        $this->loginAsUser($this->quality);
        $this->postJson("$base/record", $record)->assertOk();
        $this->loginAsUser($this->operator);
        $this->postJson("$base/sign", $this->focus($unit) + ['role' => 'mutual'])->assertUnprocessable();
        $this->assertDatabaseCount(ProcessInspectionService::SIGNATURES, 0);
    }

    public function test_first_sheet_can_be_signed_before_the_next_sheet_has_any_values(): void
    {
        $first = InspectionDefinition::freeze([
            'title' => '接线确认', 'sign_policy' => 'mutual',
            'items' => [['id' => 'wiring', 'label' => '接线正确', 'required' => true, 'type' => 'boolean']],
        ]);
        $unit = $this->unit('SHEETS', prefix: [
            ['id' => 'first', 'kind' => 'inspection_sheet', 'name' => '接线确认', 'parameters' => $first],
        ]);
        app(ProcessInspectionService::class)->recordItems($unit, 90, 1, 'first',
            [['item_id' => 'wiring', 'value' => true]], $this->station, $this->operator);
        $this->loginAsUser($this->quality);
        $this->getJson(self::QUEUE)->assertOk()->assertJsonPath('data.0.queue_state', 'ready_for_ipqc')
            ->assertJsonPath('data.0.sequence_ready', true)->assertJsonPath('data.0.pending_ipqc', 1)
            ->assertJsonPath('data.0.actionable_ipqc', 0)->assertJsonPath('data.0.missing_items', 1);
        $this->postJson($this->base($unit).'/sign', ['action_id' => 'first', 'role' => 'mutual'] + $this->focus($unit))->assertOk();
        $this->getJson(self::QUEUE.'?status=all')->assertOk()->assertJsonPath('data.0.queue_state', 'waiting_self');
        $this->recordSelf($unit);
        $this->getJson(self::QUEUE)->assertOk()->assertJsonPath('data.0.actionable_ipqc', 1);
    }

    public function test_plain_step_ipqc_rework_requires_repair_new_cycle_pass_and_signed_clear_before_completion(): void
    {
        $unit = $this->unit('SPOT-REWORK', ['actions' => [], 'critical' => false]);
        $spot = self::API.'/ipqc';
        $input = ['unit_id' => $unit->id, 'step' => 90, 'passed' => false, 'notes' => '绝缘破损'];
        $this->postJson($spot, $input)->assertUnauthorized();
        $this->loginAsUser($this->operator);
        $this->postJson($spot, $input)->assertForbidden();
        $this->loginAsUser($this->quality);
        $this->postJson($spot, $input + ['defect_code_id' => 0])->assertUnprocessable()
            ->assertJsonPath('errors.defect_code_id.0', '请选择有效的缺陷代码。');
        $defect = ExecutionDefectCode::create(['tenant_id' => $this->quality->tenant_id, 'code' => 'INS-NG',
            'category' => 'electrical', 'name' => '绝缘破损', 'severity' => 'critical', 'is_active' => false]);
        $input['defect_code_id'] = $defect->id;
        $this->postJson($spot, $input)->assertUnprocessable();
        $this->assertDatabaseCount('execution_ipqc', 0);
        $defect->update(['is_active' => true]);
        $key = $this->key();
        $this->postJson($spot, $input, $key)->assertCreated();
        $this->postJson($spot, $input, $key)->assertCreated();
        $this->assertDatabaseCount('execution_ipqc', 1);
        $holds = self::API.'/holds';
        $this->getJson($holds.'?severity=unknown')->assertUnprocessable();
        $this->getJson($holds.'?active=1&severity=major')->assertOk()->assertJsonCount(0, 'data');
        $id = $this->getJson($holds.'?active=1&severity=severe')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.defect_code.severity', 'critical')->assertJsonPath('data.0.guidance_stage', 'ready_to_clear')
            ->assertJsonPath('data.0.can_standard_clear', true)->assertJsonPath('data.0.can_open_rework', true)->json('data.0.id');
        $work = ['unit_id' => $unit->id, 'step' => 90, 'test_step' => 90, 'reason' => '更换绝缘套'];
        $this->postJson(self::API.'/rework', $work)->assertCreated()->assertJsonPath('data.inspection_hold_id', $id);
        $this->postJson(self::API.'/rework', $work)->assertUnprocessable();
        $pass = ['unit_id' => $unit->id, 'step' => 90, 'passed' => true, 'notes' => '复检通过'];
        $this->postJson($spot, $pass)->assertUnprocessable()->assertJsonPath('errors.execution.0', '返工尚未完成修复，暂不可录入合格复检。');
        $quality = app(UnitQualityService::class);
        $quality->repair($unit, 'claim', '', $this->operator);
        $this->postJson($spot, $pass)->assertUnprocessable();
        $quality->repair($unit, 'repair', '绝缘套已更换', $this->operator);
        $clear = ['unit_id' => $unit->id, 'hold_id' => $id, 'reason' => '复核绝缘完好'];
        $this->postJson($holds.'/clear/signature', $clear)->assertUnprocessable();
        $this->postJson($spot, $pass)->assertCreated()->assertJsonPath('data.cycle', 2);
        $card = Execution::card($unit);
        $plan = Execution::plan($card->release_id);
        $blockers = fn () => app(UnitProductionService::class)->completionBlockers($unit->fresh(), $card, $plan, $plan['steps'][0]);
        $message = '质量人员须先完成本轮 IPQC 复检并解除冻结后方可完工过站。';
        $this->assertContains($message, $blockers());
        $this->assertNull($card->completed_at);
        $this->assertNotSame(WorkOrder::STATUS_DONE, $unit->workOrder->fresh()->status);
        $challenge = $this->postJson($holds.'/clear/signature', $clear)->assertOk()->json('data.challenge');
        $this->withCredentials()->withCookie(config('session.cookie'), $this->app['session']->getId());
        $this->postJson($holds.'/clear', $clear + ['quality_challenge' => $challenge, 'quality_method' => 'password',
            'quality_credential' => ProcessInspectionFixture::PASSWORD])->assertOk()->assertJsonPath('data.rework', null);
        $this->assertNotContains($message, $blockers());
    }

    public function test_failed_plain_ipqc_recheck_supersedes_the_ticket_and_allows_another_upstream_repair(): void
    {
        $unit = $this->unit('SPOT-RETRY', ['actions' => [], 'critical' => false], withRetest: true, deviceRetest: false);
        $production = app(UnitProductionService::class);
        $quality = app(UnitQualityService::class);
        $production->finish($unit, 90, $this->station, [], $this->operator);
        $this->loginAsUser($this->quality);
        $focus = ['unit_id' => $unit->id, 'step' => 100];
        $this->postJson(self::API.'/ipqc', $focus + ['passed' => false, 'notes' => '线束松动'])->assertCreated();
        $card = Execution::card($unit);
        $hold = Execution::holds($card)->sole()->id;
        $repair = function (string $reason) use ($unit, $quality, $production, $hold): int {
            $id = $this->postJson(self::API.'/rework', ['unit_id' => $unit->id, 'step' => 90, 'test_step' => 100, 'reason' => $reason])
                ->assertCreated()->assertJsonPath('data.inspection_hold_id', $hold)->json('data.id');
            $quality->repair($unit, 'claim', '', $this->operator);
            $quality->repair($unit, 'repair', $reason, $this->operator);
            $production->finish($unit, 90, $this->station, [], $this->operator);

            return $id;
        };

        $first = $repair('重新紧固线束');
        $this->postJson(self::API.'/ipqc', $focus + ['passed' => false, 'notes' => '线束仍松动'])
            ->assertCreated()->assertJsonPath('data.cycle', 2);
        $this->assertDatabaseHas('execution_reworks', ['id' => $first, 'status' => 'superseded']);
        $this->assertNull(Execution::openRework($card));
        $second = $repair('更换线束卡扣');
        $this->postJson(self::API.'/ipqc', $focus + ['passed' => true, 'notes' => '线束牢固'])
            ->assertCreated()->assertJsonPath('data.cycle', 3);
        $clear = ['unit_id' => $unit->id, 'hold_id' => $hold, 'reason' => '复检通过'];
        $challenge = $this->postJson(self::API.'/holds/clear/signature', $clear)->assertOk()->json('data.challenge');
        $this->withCredentials()->withCookie(config('session.cookie'), $this->app['session']->getId());
        $this->postJson(self::API.'/holds/clear', $clear + ['quality_challenge' => $challenge, 'quality_method' => 'password',
            'quality_credential' => ProcessInspectionFixture::PASSWORD])->assertOk()->assertJsonPath('data.rework', null);
        $this->assertDatabaseHas('execution_reworks', ['id' => $second, 'status' => 'closed']);
        $this->assertFalse(Execution::holds($card)->exists());
        $production->finish($unit, 100, $this->station, [], $this->operator);
        $this->assertNotNull(Execution::card($unit)->completed_at);
    }

    public function test_route_back_exposes_upstream_reinspection_but_respects_independent_holds(): void
    {
        $unit = $this->unit('ROUTE-BACK', withRetest: true);
        $card = Execution::card($unit);
        $this->finishFirstStep($card);
        $quality = app(UnitQualityService::class);
        $quality->openRework($unit, 90, 100, '返回电气检测', $this->quality);
        $quality->repair($unit, 'claim', '', $this->operator);
        $quality->repair($unit, 'repair', '已更换接线', $this->operator);
        $this->recordSelf($unit, cycle: 2);
        $this->loginAsUser($this->quality);
        $this->getJson(self::QUEUE)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.step_no', 90)
            ->assertJsonPath('data.0.cycle', 2)->assertJsonPath('data.0.reinspection', true)
            ->assertJsonPath('data.0.queue_state', 'ready_for_ipqc');
        $this->getJson(self::UNITS.'/'.$unit->id)->assertOk()->assertJsonPath('data.active_step.editable', true)
            ->assertJsonPath('data.steps.0.editable', true)->assertJsonPath('data.steps.1.editable', false);

        $unit->update(['extra_data' => ['hold' => true]]);
        $this->getJson(self::QUEUE.'?status=all')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson(self::UNITS.'/'.$unit->id.'?step=90')->assertOk()->assertJsonPath('data.active_step.editable', false);
        $unit->update(['extra_data' => []]);
        $this->getJson(self::QUEUE)->assertOk()->assertJsonCount(1, 'data');
        DB::table('execution_holds')->insert([
            'batch_id' => $card->batch_id, 'kind' => 'ipqc', 'step_no' => 100, 'reason' => '独立批次冻结',
            'raised_by' => $this->quality->id, 'created_at' => now(),
        ]);
        $this->getJson(self::QUEUE.'?status=all')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson(self::UNITS.'/'.$unit->id.'?step=90')->assertOk()->assertJsonPath('data.active_step.queue_state', 'unavailable')
            ->assertJsonPath('data.active_step.editable', false);
    }

    public function test_finished_step_keeps_original_cycle_station_and_read_only_results_after_later_rework(): void
    {
        $unit = $this->unit('FINISHED', ['stations' => [$this->station, $this->fixture['stations'][1]->id]], withRetest: true);
        $card = Execution::card($unit);
        DB::table('execution_station_claims')->insert([
            'card_id' => $card->id, 'step_no' => 90, 'cycle' => 1, 'workstation_id' => $this->station,
            'claimed_by' => $this->operator->id, 'claimed_at' => now(),
        ]);
        $this->recordSelf($unit);
        $this->finishFirstStep($card);
        DB::table('execution_station_claims')->where('card_id', $card->id)->update(['finished_at' => now(), 'released_at' => now()]);
        app(UnitQualityService::class)->openRework($unit, 100, 100, '重新测试', $this->quality);
        $this->assertSame(2, Execution::card($unit)->cycle);
        $this->actingAs($this->quality, 'web')->getJson(self::UNITS.'/'.$unit->id.'?step=90&cycle=1')->assertOk()
            ->assertJsonPath('data.active_step.queue_state', 'completed')->assertJsonPath('data.active_step.cycle', 1)
            ->assertJsonPath('data.active_step.station_id', $this->station)->assertJsonPath('data.active_step.editable', false)
            ->assertJsonPath('data.steps.0.editable', false)->assertJsonPath('data.active_step.inspection.items.0.item_id', 'voltage');
    }

    private function finishFirstStep(object $card): void
    {
        DB::table('execution_passes')->insert(['card_id' => $card->id, 'step_no' => 90, 'cycle' => 1,
            'finished_at' => now(), 'finished_by' => $this->operator->id]);
    }

    public function test_reinspection_uses_the_new_cycle_and_keeps_historical_names_and_evidence(): void
    {
        $unit = $this->unit('RETEST', ['failure_routing' => ['mode' => 'direct_recheck', 'target_step' => 90]]);
        $this->recordSelf($unit);
        $this->loginAsUser($this->quality);
        $focus = $this->focus($unit);
        $base = $this->base($unit);
        $this->postJson("$base/record", $focus + ['inspector_role' => 'ipqc', 'items' => [['item_id' => 'voltage', 'value' => '190']]])
            ->assertOk();
        $photo = $this->post("$base/evidence", $focus + ['item_id' => 'voltage', 'photo' => UploadedFile::fake()->image('test.png')])
            ->assertCreated()->json('data.evidence');
        $this->postJson("$base/ng-hold", $focus)->assertOk();
        app(UnitQualityService::class)->openRework($unit, 90, 90, '复测', $this->quality);
        $this->getJson(self::QUEUE.'?status=all')->assertOk()->assertJsonPath('data.0.cycle', 2)
            ->assertJsonPath('data.0.reinspection', true)->assertJsonPath('data.0.queue_state', 'waiting_self')
            ->assertJsonPath('data.0.ng_count', 0)->assertJsonPath('data.0.self_recorded_ipqc', 0);
        $this->recordSelf($unit, cycle: 2);
        $this->getJson(self::UNITS.'/'.$unit->id)->assertOk()->assertJsonPath('data.active_step.queue_state', 'ready_for_ipqc')
            ->assertJsonPath('data.active_step.inspection.previous_cycles.0.items.0.recorded_by_name', $this->operator->name)
            ->assertJsonPath('data.active_step.inspection.previous_cycles.0.ipqc_items.0.recorded_by_name', $this->quality->name)
            ->assertJsonPath('data.active_step.inspection.previous_cycles.0.evidences.0.url', $photo['url']);
        $this->postJson("$base/ng-hold", $focus)->assertConflict();
    }

    private function uploadAndInvalidate(SerialUnit $unit): void
    {
        $url = $this->base($unit).'/evidence';
        $payload = $this->focus($unit) + ['item_id' => 'voltage', 'photo' => UploadedFile::fake()->image('test.png')];
        $headers = $this->key();
        $first = $this->post($url, $payload, $headers)->assertCreated();
        $this->post($url, $payload, $headers)->assertCreated()->assertExactJson($first->json());
        $photo = $first->json('data.evidence');
        $this->assertSame($url.'/'.$photo['id'], $photo['url']);
        $this->getJson(self::UNITS.'/'.$unit->id)->assertOk()
            ->assertJsonPath('data.active_step.inspection.evidences.0.url', $photo['url'])
            ->assertJsonMissingPath('data.active_step.inspection.evidences.0.path');
        $this->loginAsUser($this->onlyPermission('supervisor', Execution::SUPERVISE));
        $this->get($photo['url'])->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->loginAsUser($this->quality);
        $headers = $this->key();
        $data = $this->focus($unit) + ['item_id' => 'voltage', 'reason' => '照片模糊'];
        $first = $this->deleteJson($photo['url'], $data, $headers)->assertOk();
        $this->deleteJson($photo['url'], $data, $headers)->assertOk()->assertExactJson($first->json());
        $this->assertNotNull(DB::table(ProcessInspectionService::EVIDENCE)->find($photo['id'])->invalidated_at);
    }

    #[TestWith(['ipqc'])]
    #[TestWith(['process_inspection'])]
    #[TestWith(['fqc'])]
    public function test_rework_feeder_and_cosigner_are_visible_only_under_their_own_hold(string $kind): void
    {
        $task = ['station' => $this->station, 'responsible' => '作业员'];
        $unit = $this->unit('COSIGN', ['actions' => [], 'critical' => false, 'traveler' => [
            'feeders' => [['key' => 'part', 'label' => '绝缘套预装'] + $task],
            'signers' => [['key' => 'verify', 'label' => '绝缘套会签'] + $task],
        ]]);
        $unit->forceFill(['status' => SerialUnit::STATUS_BLOCKED, 'extra_data' => ['hold' => ['source' => 'test']]])->save();
        $card = Execution::card($unit);
        DB::table('execution_cards')->where('id', $card->id)->update(['cycle' => 2]);
        $hold = ['batch_id' => $card->batch_id, 'step_no' => 90, 'inspection_cycle' => 1,
            'reason' => '绝缘破损', 'raised_by' => $this->quality->id, 'created_at' => now()];
        $id = DB::table('execution_holds')->insertGetId(['card_id' => $card->id, 'kind' => $kind] + $hold);
        $work = DB::table('execution_reworks')->insertGetId(['card_id' => $card->id, 'target_step' => 90, 'test_step' => 90,
            'inspection_hold_id' => $kind === 'fqc' ? null : $id, 'status' => 'claimed', 'reason' => '换件',
            'opened_by' => $this->quality->id, 'claimed_by' => $this->operator->id]);
        $requirements = app(RouteRequirements::class);
        $requirements->record($unit, 90, 'feeder', 'part', $this->station, 'SUB-NEW', null, $this->operator);
        DB::table('execution_reworks')->where('id', $work)->update(['status' => 'awaiting_retest']);
        $tasks = fn () => app(UnitWorklist::class)->forOrder($unit->workOrder, $this->operator)['tasks'];
        $this->assertSame('绝缘套会签', collect($tasks())->firstWhere('reinspection', true)['action']);
        $queue = app(ProductionDispatchQueue::class)->forOrders(collect([$unit->workOrder]), $this->operator);
        $this->assertStringContainsString('返工复检 · 绝缘套会签', $queue['ready'][0]['reason']);

        $other = DB::table('execution_holds')->insertGetId(['kind' => 'ipqc'] + $hold);
        $sign = fn () => $requirements->record($unit, 90, 'signer', 'verify', $this->station, null, null, $this->operator);
        $this->assertSame([], $tasks());
        try {
            $sign();
            $this->fail('独立冻结未阻止会签');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('其他冻结', $e->getMessage());
        }
        DB::table('execution_holds')->where('id', $other)->update(['cleared_at' => now()]);
        $sign();
        $sign();
        $this->assertSame(2, DB::table('execution_route_tasks')->where(['card_id' => $card->id, 'cycle' => 2])->count());
    }

    #[TestWith([false, 1])]
    #[TestWith([false, 2])]
    #[TestWith([true, 2])]
    public function test_batch_clear_uses_each_siblings_current_cycle(bool $concession, int $sampleCycle): void
    {
        $first = $this->unit('MIX-A', ['actions' => [], 'critical' => false, 'failure_routing' => ['allow_concession' => true]]);
        $card = Execution::card($first);
        $keys = ['work_order_id' => $card->work_order_id, 'batch_id' => $card->batch_id];
        $second = SerialUnit::create($keys + ['psn' => 'PSN-MIX-B', 'serial_no' => 'SN-MIX-B', 'status' => SerialUnit::STATUS_IN_PRODUCTION]);
        DB::table('execution_cards')->insert($keys + ['release_id' => $card->release_id, 'serial_unit_id' => $second->id,
            'ordinal' => 2, 'created_at' => now()]);
        $quality = app(UnitQualityService::class);
        $quality->ipqc($first, 90, true, false, '上轮合格', $this->quality);
        DB::table('execution_cards')->where('id', $card->id)->update(['cycle' => 2]);
        $sample = $sampleCycle === 2 ? $first : $second;
        $quality->ipqc($sample, 90, false, true, '整批绝缘异常', $this->quality);
        $hold = DB::table('execution_holds')->whereNull('card_id')->where('batch_id', $card->batch_id)->sole();
        $this->assertSame($sampleCycle, $hold->inspection_cycle);
        $this->loginAsUser($this->quality);
        $url = self::API.'/holds/clear';
        $body = ['unit_id' => $sample->id, 'hold_id' => $hold->id, 'reason' => '整批复核绝缘'];
        $this->postJson($url.'/signature', $body)->assertUnprocessable();
        if ($concession) {
            $body += ['disposition' => 'concession', 'concession_ref' => 'APPROVED-02'];
            $this->postJson($url.'/signature', $body)->assertUnprocessable();
            $this->loginAsUser($this->onlyPermission('supervisor', Execution::QUALITY));
        } else {
            $quality->ipqc($second->fresh(), 90, true, false, '本轮合格', $this->quality);
            $this->postJson($url.'/signature', $body)->assertUnprocessable();
            $quality->ipqc($first->fresh(), 90, true, false, '本轮合格', $this->quality);
            $this->getJson(self::API.'/holds?active=1')->assertOk()->assertJsonPath('data.0.can_standard_clear', true);
        }
        $challenge = $this->postJson($url.'/signature', $body)->assertOk()->json('data.challenge');
        $this->withCredentials()->withCookie(config('session.cookie'), $this->app['session']->getId());
        $this->postJson($url, $body + ['quality_challenge' => $challenge, 'quality_method' => 'password',
            'quality_credential' => ProcessInspectionFixture::PASSWORD])->assertOk();
        $this->assertNotNull(DB::table('execution_holds')->find($hold->id)->cleared_at);
        foreach ([$first, $second] as $unit) {
            $this->assertNotSame(SerialUnit::STATUS_BLOCKED, $unit->fresh()->status);
        }
    }

    public function test_summary_reads_fqc_passes_and_plans_in_batches_and_skips_completed_ipqc_details(): void
    {
        $finish = function (string $name) {
            $card = Execution::card($this->unit($name));
            $this->finishFirstStep($card);
            DB::table('execution_cards')->where('id', $card->id)->update(['completed_at' => now()]);
        };
        $finish('ONE');
        $this->loginAsUser($this->quality);
        $reads = [];
        DB::listen(function ($query) use (&$reads) {
            if (str_starts_with($query->sql, 'select') && preg_match('/from "(execution_passes|execution_releases|execution_inspection_evidences)"/', $query->sql, $match)) {
                $reads[] = $match[1];
            }
        });
        $url = self::API.'/summary';
        $this->getJson($url)->assertOk()->assertJsonPath('data.pending_fqc', 1);
        $one = $reads;
        $this->assertContains('execution_passes', $one);
        $this->assertNotContains('execution_inspection_evidences', $one);
        foreach (range(2, 8) as $number) {
            $finish('MORE-'.$number);
        }
        $reads = [];
        $this->getJson($url)->assertOk()->assertJsonPath('data.pending_fqc', 8)->assertJsonPath('data.pending_ipqc', 0);
        $this->assertSame($one, $reads);
    }

    private function key(): array
    {
        return ['Idempotency-Key' => (string) Str::uuid()];
    }

    private function onlyPermission(string $name, string $permission): User
    {
        $actor = $this->fixture['users'][$name];
        $actor->syncRoles([]);
        $actor->syncPermissions([$permission]);

        return $actor->refresh();
    }

    private function loginAsUser(User $user): void
    {
        $this->app['session']->flush();
        $this->app['auth']->forgetGuards();
        $this->actingAs($user, 'web');
    }

    private function focus(SerialUnit $unit): array
    {
        return ['step' => 90, 'cycle' => 1, 'action_id' => 'electrical',
            'station_id' => $this->station, 'release' => Execution::card($unit)->release_id];
    }

    private function base(SerialUnit $unit): string
    {
        return "/api/mes/v1/orders/units/$unit->id/inspection";
    }

    private function recordSelf(SerialUnit $unit, string $value = '220', int $cycle = 1): void
    {
        app(ProcessInspectionService::class)->recordItems($unit, 90, $cycle, 'electrical',
            [['item_id' => 'voltage', 'value' => $value]], $this->station, $this->operator);
    }

    private function unit(string $serial, array $extra = [], bool $reauth = false, array $prefix = [], bool $verify = true, bool $withRetest = false, bool $deviceRetest = true): SerialUnit
    {
        $sheet = InspectionDefinition::freeze([
            'title' => '电压检查', 'sign_policy' => 'mutual', 'mutual_reauth' => $reauth,
            'items' => [
                ['id' => 'voltage', 'label' => '电压', 'type' => 'numeric', 'min' => '210', 'max' => '230',
                    'required' => true, 'ipqc_verify' => $verify, 'photo_policy' => 'required_on_ng'],
                ['id' => 'visual', 'label' => '外观', 'type' => 'boolean', 'required' => false, 'photo_policy' => 'optional'],
            ],
        ]);
        $step = [
            'id' => 'step_90', 'number' => 90, 'name' => '电气检测', 'station' => $this->station,
            'class' => 'special', 'critical' => true, 'timed' => false, 'test' => false, 'sop' => false,
            'craft_id' => $this->craft, 'required_certifications' => ['电工证'], 'checks' => [], 'ipqc_every' => 0,
            'actions' => [...$prefix, ['id' => 'electrical', 'kind' => 'inspection_sheet', 'name' => '电压检查', 'parameters' => $sheet]],
            ...$extra,
        ];
        $steps = [$step];
        if ($withRetest) {
            $steps[] = ['id' => 'step_100', 'number' => 100, 'name' => '复测', 'test' => $deviceRetest] + $step;
        }
        $revision = $this->fixture['revisions']['A'];
        $order = WorkOrder::factory()->inProgress()->create([
            'order_no' => 'WO-'.$serial, 'line_id' => $this->fixture['line']->id, 'product_type_id' => $revision->product_type_id,
            'product_revision_id' => $revision->id, 'planned_qty' => 1, 'planned_start_at' => null,
            'process_snapshot' => ['steps' => array_map(fn ($operation) => [
                'step_number' => $operation['number'], 'name' => $operation['name'], 'workstation_id' => $this->station,
            ], $steps)],
        ]);
        $release = DB::table('execution_releases')->insertGetId([
            'work_order_id' => $order->id, 'product_revision_id' => $revision->id, 'version' => 1, 'created_at' => now(),
            'plan' => Execution::json(['version' => 1, 'steps' => $steps, 'bom' => [], 'fqc' => ['外观']]),
        ]);
        $order->forceFill(['execution_release_id' => $release, 'status' => WorkOrder::STATUS_IN_PROGRESS])->saveQuietly();
        $batch = Batch::factory()->inProgress()->create(['work_order_id' => $order->id, 'target_qty' => 1]);
        foreach ($steps as $operation) {
            BatchStep::factory()->create(['batch_id' => $batch->id, 'step_number' => $operation['number'], 'workstation_id' => $this->station]);
        }
        $unit = SerialUnit::create(['work_order_id' => $order->id, 'batch_id' => $batch->id, 'psn' => 'PSN-'.$serial,
            'serial_no' => 'SN-'.$serial, 'status' => SerialUnit::STATUS_IN_PRODUCTION]);
        DB::table('execution_cards')->insert([
            'work_order_id' => $order->id, 'release_id' => $release, 'batch_id' => $batch->id,
            'serial_unit_id' => $unit->id, 'ordinal' => 1, 'created_at' => now(),
        ]);

        return $unit;
    }
}
