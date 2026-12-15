<?php

namespace Tests\Feature\Production;

use App\Models\Batch;
use App\Models\Line;
use App\Models\SerialUnit;
use App\Models\Shift;
use App\Models\StationBadge;
use App\Models\StationTerminal;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Worker;
use App\Models\WorkOrder;
use App\Models\Workstation;
use App\Services\Execution\Execution;
use App\Services\Execution\ProductionTimeService;
use App\Services\Execution\ShiftSupport;
use App\Services\Execution\StationBadgeAccess;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\Support\SerialExecutionFixture;
use Tests\TestCase;

class StationBadgeTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Line $line;

    private Workstation $station;

    private StationBadgeAccess $access;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(now()->setDate(2026, 12, 3)->setTime(10, 0));
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->admin = User::factory()->admin()->create();
        $this->line = Line::factory()->create(['is_active' => true]);
        $this->station = Workstation::factory()->create(['line_id' => $this->line->id, 'is_active' => true]);
        $this->access = app(StationBadgeAccess::class);

        Route::match(['GET', 'POST'], '/_badge-test-operation', fn (Request $request) => [
            'actor' => $request->user()->id,
            'guard_actor' => Auth::id(),
            'station' => $request->attributes->get('stationTerminal')->workstation->id,
        ])->middleware(['web', 'station.badge']);
    }

    public function test_pairing_sets_a_persistent_http_only_cookie_and_removes_the_admin_session(): void
    {
        $path = '/admin/station-terminals/'.$this->station->id.'/bind';
        $this->postJson($path)->assertUnauthorized();
        $this->actingAs($this->operator($this->line))->postJson($path)->assertForbidden();

        $response = $this->actingAs($this->admin)->post($path)->assertRedirect('/station-terminal');
        $cookie = $response->getCookie(StationBadgeAccess::COOKIE);
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertSame('strict', $cookie->getSameSite());
        $this->assertGreaterThan(time(), $cookie->getExpiresTime());
        $this->assertGuest('web');
        $this->assertSame(hash('sha256', $cookie->getValue()), StationTerminal::sole()->token_hash);
        $this->assertDatabaseHas('audit_logs', ['entity_type' => StationTerminal::class, 'action' => 'terminal_bound', 'user_id' => $this->admin->id]);

        $this->usingTerminal($cookie->getValue())->getJson('/station-terminal/session')->assertOk()
            ->assertJsonPath('station.id', $this->station->id)->assertJsonPath('worker', null);
        $this->getJson('/admin/station-terminals')->assertUnauthorized();

        $other = Workstation::factory()->create(['line_id' => $this->line->id, 'is_active' => true]);
        $this->actingAs($this->admin)->usingTerminal($cookie->getValue())->postJson('/admin/station-terminals/'.$other->id.'/bind')
            ->assertUnprocessable()->assertJsonValidationErrors('execution');
        $this->postJson($path)->assertUnprocessable()->assertJsonValidationErrors('execution');
        $this->post($path, ['replace' => true])->assertRedirect('/station-terminal');
        $this->usingTerminal($cookie->getValue())->getJson('/station-terminal/session')->assertJsonPath('station', null);
    }

    public function test_badges_are_explicit_strings_and_never_create_a_personal_login(): void
    {
        $operator = $this->operator($this->line);
        $this->access->assign($this->admin, $operator->id, '00000123');

        $this->scan('00000123', 0)->assertForbidden();
        $this->usingTerminal($this->bind($this->station));
        $this->scan('123', 0)->assertForbidden();
        $this->postJson('/station-terminal/badge', ['code' => 123, 'revision' => 0, 'intent' => 'enter'])
            ->assertUnprocessable()->assertJsonValidationErrors('code');
        $this->scan('00000123', 0)->assertOk()->assertJsonPath('worker.user_id', $operator->id)
            ->assertJsonPath('worker.id', $operator->worker_id)->assertJsonPath('revision', 1);
        $active = $this->getJson('/station-terminal/session')->assertOk()->json('worker.session_id');

        $this->getJson('/_badge-test-operation')->assertOk()->assertExactJson([
            'actor' => $operator->id, 'guard_actor' => $operator->id, 'station' => $this->station->id,
        ]);
        $this->assertGuest('web');
        $this->assertGuest();
        $this->getJson('/admin/station-terminals')->assertUnauthorized();
        $this->postJson('/operator/execution/fqc')->assertUnauthorized();
        $this->postJson('/operator/execution/fqc/signature')->assertUnauthorized();
        $this->postJson('/_badge-test-operation')->assertConflict();
        $this->postJson('/_badge-test-operation', [], ['X-Station-Session' => 'forged'])->assertConflict();
        $this->postJson('/_badge-test-operation', [], ['X-Station-Session' => $active])->assertOk();
        $this->assertDatabaseHas('request_logs', ['user_id' => $operator->id, 'path' => '/_badge-test-operation', 'method' => 'POST']);
        $this->actingAs($this->admin)->getJson('/station-terminal/session')->assertJsonPath('personal_login', true)->assertJsonPath('worker', null);
        $this->postJson('/_badge-test-operation', [], ['X-Station-Session' => $active])->assertForbidden();
    }

    public function test_badge_replacement_issuance_revocation_and_duplicate_assignment_are_audited(): void
    {
        $first = $this->operator($this->line);
        $second = $this->operator($this->line);
        $path = '/admin/station-terminals/badges/'.$first->id;
        $this->actingAs($this->admin)->postJson($path, ['badge_code' => '00000123'])->assertOk()->assertJsonPath('issued_code', null);
        $this->postJson($path, ['badge_code' => '00000123'])->assertOk();
        $this->postJson('/admin/station-terminals/badges/'.$second->id, ['badge_code' => '00000123'])
            ->assertUnprocessable()->assertJsonValidationErrors('badge_code');

        $adminPage = $this->get('/admin/station-terminals')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/station-terminals/Index')->has('workers', 2));
        $adminPage->assertDontSee('00000123');
        $this->assertDatabaseCount('station_badges', 1);
        $this->assertNotSame('00000123', StationBadge::sole()->fingerprint);

        $token = $this->bind($this->station);
        $this->guest()->usingTerminal($token)->scan('00000123', 0)->assertOk();
        $new = $this->actingAs($this->admin)->postJson($path, ['generate' => true])->assertOk()->json('issued_code');
        $this->assertMatchesRegularExpression('/^MES-[0-9A-F]{32}$/', $new);

        $this->guest()->scan('00000123', 2)->assertForbidden();
        $this->scan($new, 2)->assertOk()->assertJsonPath('worker.user_id', $first->id);
        [, $run] = $this->labor($first, $second);
        $this->travel(65)->minutes();
        $this->actingAs($this->admin)->delete($path)->assertRedirect();
        $this->guest()->getJson('/station-terminal/session')->assertJsonPath('worker', null)->assertJsonPath('revision', 4);
        $this->scan($new, 4)->assertForbidden();
        $this->assertNull(StationBadge::sole()->fingerprint);
        $this->assertDatabaseHas('execution_time_segments', [
            'run_id' => $run, 'user_id' => $first->id, 'end_reason' => 'badge_revoked', 'ended_at' => now()->toDateTimeString(),
        ]);
        $this->assertDatabaseHas('execution_time_segments', ['run_id' => $run, 'user_id' => $second->id, 'ended_at' => null]);
        $this->assertDatabaseHas('execution_time_segments', ['run_id' => $run, 'user_id' => null, 'ended_at' => null]);
        $this->assertSame(['badge_assigned', 'badge_replaced', 'badge_revoked'], DB::table('audit_logs')
            ->where('entity_type', StationBadge::class)->orderBy('id')->pluck('action')->all());
    }

    public function test_legacy_roster_can_issue_a_badge_before_a_worker_exists(): void
    {
        $eligible = User::factory()->create(['name' => 'A Eligible'])->assignRole('Operator')->givePermissionTo(Execution::OPERATE);
        $inactiveWorker = Worker::factory()->create(['is_active' => false]);
        $ineligible = User::factory()->create(['name' => 'B Inactive', 'worker_id' => $inactiveWorker->id])
            ->assignRole('Operator')->givePermissionTo(Execution::OPERATE);
        $this->assertNull($eligible->worker_id);
        $this->actingAs($this->admin)->get('/admin/station-terminals')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('admin/station-terminals/Index')
                ->where('workers.0.id', $eligible->id)->where('workers.0.eligible', true)
                ->where('workers.0.personnel_code', null)
                ->where('workers.1.id', $ineligible->id)->where('workers.1.eligible', false));

        $this->postJson("/admin/station-terminals/badges/$ineligible->id", ['generate' => true])->assertUnprocessable();
        $this->postJson("/admin/station-terminals/badges/$eligible->id", ['generate' => true])->assertOk();
        $this->assertTrue($eligible->fresh()->worker->is_active);
        $this->assertDatabaseHas('station_badges', ['user_id' => $eligible->id]);
        $this->assertDatabaseMissing('station_badges', ['user_id' => $ineligible->id]);
    }

    public function test_cross_tenant_badge_and_unapproved_or_expired_shift_support_cannot_use_the_terminal(): void
    {
        $tenant = Tenant::create(['name' => 'Other tenant']);
        $otherAdmin = User::factory()->admin()->create(['tenant_id' => $tenant->id]);
        $otherLine = Line::factory()->create(['tenant_id' => $tenant->id, 'is_active' => true]);
        $foreign = $this->operator($otherLine);
        $this->access->assign($otherAdmin, $foreign->id, '00000123');

        $borrowed = $this->operator($this->line);
        $borrowed->lines()->detach($this->line);
        $this->access->assign($this->admin, $borrowed->id, '00000456');
        $this->usingTerminal($this->bind($this->station))->scan('00000123', 0)->assertForbidden();
        $this->scan('00000456', 0)->assertForbidden();

        Shift::create(['line_id' => $this->line->id, 'name' => 'Support test', 'code' => 'SUPPORT',
            'start_time' => '08:00', 'end_time' => '10:12', 'is_active' => true]);
        app(ShiftSupport::class)->grant($this->admin, $this->line->id, $borrowed->id, 'Synthetic scheduled assistance');
        $result = $this->scan('00000456', 0)->assertOk()->assertJsonPath('worker.user_id', $borrowed->id);
        $this->assertSame(now()->addMinutes(12)->timestamp, StationTerminal::sole()->expires_at);
        [, $run] = $this->labor($borrowed, $this->operator($this->line));
        $this->getJson('/_badge-test-operation')->assertOk();
        $this->travel(12)->minutes();
        $this->postJson('/_badge-test-operation', [], ['X-Station-Session' => $result->json('worker.session_id')])->assertUnauthorized();
        $this->scan('00000456', 2)->assertForbidden();
        $this->assertDatabaseHas('execution_time_segments', [
            'run_id' => $run, 'user_id' => $borrowed->id, 'end_reason' => 'shift_end', 'ended_at' => now()->toDateTimeString(),
        ]);
    }

    public function test_handover_and_transfer_close_only_departing_person_and_block_replays(): void
    {
        $operator = $this->operator($this->line);
        $partner = $this->operator($this->line);
        $this->access->assign($this->admin, $operator->id, '00000123');
        $this->access->assign($this->admin, $partner->id, '00000456');
        $firstToken = $this->bind($this->station);
        $right = Workstation::factory()->create(['line_id' => $this->line->id, 'is_active' => true]);
        $rightToken = $this->bind($right);

        $joined = $this->usingTerminal($firstToken)->scan('00000123', 0)->assertOk();
        $this->scan('00000123', 1)->assertOk()->assertJsonPath('worker.session_id', $joined->json('worker.session_id'));
        [$pass, $run] = $this->labor($operator, $partner);
        $this->travel(5)->minutes();
        $switched = $this->scan('00000456', 1)->assertOk()->assertJsonPath('worker.user_id', $partner->id);
        $this->postJson('/_badge-test-operation', [], ['X-Station-Session' => $joined->json('worker.session_id')])->assertConflict();
        $this->assertDatabaseHas('execution_time_segments', ['run_id' => $run, 'user_id' => $operator->id, 'end_reason' => 'badge_handover']);
        $this->assertDatabaseHas('execution_time_segments', ['run_id' => $run, 'user_id' => $partner->id, 'ended_at' => null]);

        $this->usingTerminal($rightToken)->scan('00000456', 0)->assertOk()->assertJsonPath('station.id', $right->id);
        $this->usingTerminal($firstToken)->getJson('/station-terminal/session')->assertJsonPath('worker', null);
        $this->postJson('/_badge-test-operation', [], ['X-Station-Session' => $switched->json('worker.session_id')])->assertUnauthorized();
        $this->assertDatabaseHas('execution_time_segments', ['run_id' => $run, 'user_id' => $partner->id, 'end_reason' => 'badge_transfer']);
        $this->assertDatabaseHas('execution_time_segments', ['run_id' => $run, 'user_id' => null, 'ended_at' => null]);
        $this->assertDatabaseHas('execution_time_runs', ['id' => $run, 'state' => 'active']);
        $this->assertDatabaseHas('execution_passes', ['id' => $pass, 'finished_at' => null, 'invalidated_at' => null]);

        $this->usingTerminal($rightToken)->scan('00000123', 1, 'leave')->assertForbidden();
        $this->scan('00000456', 1, 'leave')->assertOk()->assertJsonPath('worker', null);
        $this->scan('00000456', 1, 'leave')->assertConflict();
        $this->scan('00000456', 0)->assertConflict();
        $this->assertDatabaseCount('execution_time_segments', 3);
    }

    public function test_an_idle_terminal_locks_without_starting_any_time(): void
    {
        $operator = $this->operator($this->line);
        $this->access->assign($this->admin, $operator->id, '00000123');
        $this->usingTerminal($this->bind($this->station))->scan('00000123', 0)->assertOk();
        $this->travel(15)->minutes();
        $this->getJson('/station-terminal/session')->assertJsonPath('worker.user_id', $operator->id);
        $this->travel(16)->minutes();
        $this->access->expire();
        $this->getJson('/station-terminal/session')->assertOk()->assertJsonPath('worker', null)->assertJsonPath('revision', 2);
        $this->assertDatabaseCount('execution_time_segments', 0);
    }

    public function test_personal_clock_can_run_past_eight_hours_and_locks_at_the_actual_shift_end(): void
    {
        $this->travelTo(now()->setTime(6, 5));
        $operator = $this->operator($this->line);
        $partner = $this->operator($this->line);
        $this->access->assign($this->admin, $operator->id, '00000123');
        $entered = $this->usingTerminal($this->bind($this->station))->scan('00000123', 0)->assertOk();
        [$pass, $run] = $this->labor($operator, $partner);
        // A separate graph branch can advance the card's global cycle
        // while this operation's existing personal work remains valid.
        DB::table('execution_cards')->where('id', DB::table('execution_passes')->where('id', $pass)->value('card_id'))
            ->update(['cycle' => 2]);
        $cutoff = now()->setTime(18, 0);

        // Keep the operator active throughout the shift. Only the first scheduler
        // check still sees the short deadline saved before the clock started.
        for ($hour = 0; $hour < 10; $hour++) {
            $this->travel(1)->hours();
            $this->access->expire();
            $terminal = StationTerminal::sole();
            $this->assertSame($entered->json('worker.session_id'), $terminal->session_id);
            $this->access->refresh($terminal, $operator);
        }
        $this->getJson('/station-terminal/session')->assertJsonPath('worker.session_id', $entered->json('worker.session_id'))
            ->assertJsonPath('worker.expires_at', $cutoff->toIso8601String());
        $this->assertDatabaseHas('execution_time_segments', ['run_id' => $run, 'user_id' => $operator->id, 'ended_at' => null]);
        $this->travelTo($cutoff->copy()->addMinute());
        $this->access->expire();
        $this->getJson('/station-terminal/session')->assertOk()->assertJsonPath('worker', null)->assertJsonPath('revision', 2);
        $this->assertDatabaseHas('execution_time_segments', [
            'run_id' => $run, 'user_id' => $operator->id, 'ended_at' => $cutoff->toDateTimeString(), 'end_reason' => 'shift_end',
        ]);
        $this->assertDatabaseHas('execution_time_segments', ['run_id' => $run, 'user_id' => $partner->id, 'ended_at' => null]);
    }

    public function test_one_badge_scan_keeps_the_same_worker_through_a_long_operation_and_their_finish_sn_scan(): void
    {
        $operator = $this->operator($this->line);
        $this->access->assign($this->admin, $operator->id, '00000123');
        DB::table('execution_qualifications')->insert([
            'user_id' => $operator->id, 'workstation_id' => $this->station->id,
            'assigned_by' => $this->admin->id, 'approved_by' => $this->admin->id,
            'valid_until' => today()->addDay(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        [$unit, $card] = $this->unit();
        $this->usingTerminal($this->bind($this->station));
        $entered = $this->scan('00000123', 0, 'auto')->assertOk()->assertJsonPath('status', 'entered');
        $headers = ['X-Station-Session' => $entered->json('worker.session_id')];
        $originalStart = now()->toDateTimeString();
        $this->postJson('/station-terminal/scan', ['code' => $unit->serial_no, 'operation' => (string) Str::uuid()], $headers)
            ->assertOk()->assertJsonPath('status', 'started');

        $this->travel(75)->minutes();
        $this->access->expire();
        $this->getJson('/station-terminal/session')->assertJsonPath('worker.session_id', $entered->json('worker.session_id'));
        $this->postJson('/station-terminal/scan', ['code' => $unit->serial_no, 'operation' => (string) Str::uuid()], $headers)
            ->assertOk()->assertJsonPath('status', 'completed');
        $pass = DB::table('execution_passes')->where('card_id', $card->id)->sole();
        $this->assertSame($operator->id, (int) $pass->finished_by);
        $this->assertSame(now()->toDateTimeString(), $pass->finished_at);
        $person = DB::table('execution_time_segments')->where('user_id', $operator->id)->sole();
        $this->assertSame($originalStart, $person->started_at);
        $this->assertSame(now()->toDateTimeString(), $person->ended_at);
        $this->assertSame('finish', $person->end_reason);
        $this->assertSame(now()->addMinutes(30)->timestamp, StationTerminal::sole()->expires_at);
    }

    public function test_unified_scan_distinguishes_unknown_codes_and_collisions_and_debounces_badges(): void
    {
        $operator = $this->operator($this->line);
        $this->access->assign($this->admin, $operator->id, ' 00000123 ');
        $token = $this->bind($this->station);
        $this->usingTerminal($token)->scan('00000123', 0, 'auto')->assertOk()->assertJsonPath('status', 'not_badge');

        $collision = fn (string $code, User $user) => $code === ' 00000123 ' && $user->id === $operator->id;
        [$status, $choice] = $this->access->scan($token, ' 00000123 ', 'auto', 0, $collision);
        $this->assertSame(200, $status);
        $this->assertSame('choose', $choice['status']);
        $this->assertSame('enter', $choice['badge_intent']);
        $this->assertNull($choice['worker']);
        $this->assertSame(0, StationTerminal::sole()->revision);
        $entered = $this->scan(' 00000123 ', 0)->assertOk()->assertJsonPath('status', 'entered');
        $this->scan(' 00000123 ', 0, 'auto')->assertOk()->assertJsonPath('status', 'debounced')
            ->assertJsonPath('worker.session_id', $entered->json('worker.session_id'));

        $this->travel(2)->seconds();
        [, $choice] = $this->access->scan($token, ' 00000123 ', 'auto', 1, $collision);
        $this->assertSame('choose', $choice['status']);
        $this->assertSame('leave', $choice['badge_intent']);
        [, $left] = $this->access->scan($token, ' 00000123 ', 'auto', 1, fn () => false);
        $this->assertSame('left', $left['status']);
        $this->assertNull($left['worker']);
        $this->scan(' 00000123 ', 2, 'auto')->assertOk()->assertJsonPath('status', 'debounced')->assertJsonPath('worker', null);
    }

    public function test_waiting_terminal_badge_guesses_are_throttled(): void
    {
        $this->usingTerminal($this->bind($this->station));
        $this->scan(str_repeat('x', 129), 0)->assertUnprocessable()->assertJsonValidationErrors('code');
        for ($attempt = 0; $attempt < 20; $attempt++) {
            $this->scan('INVALID-'.$attempt, 0, 'auto')->assertOk()->assertJsonPath('status', 'not_badge');
        }

        $this->scan('INVALID-20', 0, 'auto')->assertTooManyRequests()->assertHeader('Retry-After');
    }

    public function test_ingress_limits_requests_before_reading_badges_or_locking_terminals(): void
    {
        $this->usingTerminal($this->bind($this->station));
        for ($attempt = 0; $attempt < 180; $attempt++) {
            $this->postJson('/station-terminal/badge')->assertUnprocessable();
        }

        DB::enableQueryLog();
        try {
            $this->scan('VALID-FORM', 0, 'auto')->assertTooManyRequests()->assertHeader('Retry-After');
            $queries = collect(DB::getQueryLog())->pluck('query');
        } finally {
            DB::disableQueryLog();
        }

        $this->assertFalse($queries->contains(fn (string $sql) => str_contains($sql, 'station_badges') || str_contains($sql, 'station_terminals')));
    }

    public function test_csrf_token_can_be_recovered_without_a_badge_session(): void
    {
        $this->withSession(['_token' => 'current-session-token'])
            ->getJson('/station-terminal/csrf-token')->assertOk()
            ->assertExactJson(['csrf_token' => 'current-session-token'])
            ->assertHeader('Cache-Control', 'no-store, private');

        $this->withSession(['_token' => 'regenerated-session-token'])
            ->getJson('/station-terminal/csrf-token')->assertOk()
            ->assertExactJson(['csrf_token' => 'regenerated-session-token']);
    }

    private function operator(Line $line): User
    {
        $worker = Worker::factory()->create(['tenant_id' => $line->tenant_id]);
        $user = User::factory()->operator()->create(['tenant_id' => $line->tenant_id, 'worker_id' => $worker->id]);
        $user->givePermissionTo(Execution::OPERATE);
        $user->lines()->attach($line);

        return $user;
    }

    private function bind(Workstation $station): string
    {
        $raw = bin2hex(random_bytes(32));
        StationTerminal::create([
            'workstation_id' => $station->id, 'tenant_id' => $station->line->tenant_id,
            'token_hash' => hash('sha256', $raw), 'bound_at' => now(),
        ]);

        return $raw;
    }

    private function guest(): self
    {
        Auth::guard('web')->logout();

        return $this;
    }

    private function usingTerminal(string $raw): self
    {
        return $this->withCredentials()->withCookie(StationBadgeAccess::COOKIE, $raw);
    }

    private function scan(string $code, int $revision, string $intent = 'enter')
    {
        return $this->postJson('/station-terminal/badge', compact('code', 'revision', 'intent'));
    }

    private function labor(User $operator, User $partner): array
    {
        [$unit, $card] = $this->unit();
        $pass = DB::table('execution_passes')->insertGetId(['card_id' => $card->id, 'step_no' => 1, 'cycle' => 1]);
        $record = DB::table('execution_passes')->where('id', $pass)->firstOrFail();
        $time = app(ProductionTimeService::class);
        DB::transaction(function () use ($unit, $card, $record, $time, $operator, $partner) {
            $time->start($unit, $card, $record, $this->station->id, $operator, 'scan');
            $time->start($unit, $card, $record, $this->station->id, $partner, 'scan');
        });

        return [$pass, (int) DB::table('execution_time_runs')->where('pass_id', $pass)->value('id')];
    }

    private function unit(): array
    {
        $fixture = SerialExecutionFixture::install('synthetic-test-password');
        $order = WorkOrder::factory()->create(['line_id' => $this->line->id, 'status' => WorkOrder::STATUS_IN_PROGRESS]);
        $step = ['number' => 1, 'station' => $this->station->id, 'name' => '合成长工序', 'sop' => false,
            'timed' => false, 'critical' => false, 'test' => false, 'ipqc_every' => 0, 'checks' => []];
        $release = DB::table('execution_releases')->insertGetId([
            'work_order_id' => $order->id, 'product_revision_id' => $fixture['revisions']['A']->id,
            'version' => 1, 'plan' => Execution::json(['steps' => [$step], 'bom' => [], 'fqc' => []]),
            'created_at' => now(),
        ]);
        $order->forceFill(['execution_release_id' => $release, 'product_revision_id' => $fixture['revisions']['A']->id])->save();
        $batch = Batch::factory()->create(['work_order_id' => $order->id]);
        $unit = SerialUnit::factory()->create(['work_order_id' => $order->id, 'batch_id' => $batch->id, 'serial_no' => 'SYNTHETIC-LONG-WORK']);
        DB::table('execution_cards')->insert([
            'work_order_id' => $order->id, 'batch_id' => $batch->id, 'serial_unit_id' => $unit->id,
            'release_id' => $release, 'ordinal' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return [$unit, Execution::card($unit)];
    }
}
