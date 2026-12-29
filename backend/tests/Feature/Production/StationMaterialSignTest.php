<?php

namespace Tests\Feature\Production;

use App\Models\Batch;
use App\Models\ExecutionMaterialVoucher as Voucher;
use App\Models\Line;
use App\Models\MaterialLot;
use App\Models\SerialUnit;
use App\Models\StationBadge;
use App\Models\StockDocument;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WorkOrder;
use App\Models\Workstation;
use App\Services\Execution\Execution;
use App\Services\Execution\MaterialVoucherService;
use App\Services\Execution\ProductionTimeService;
use App\Services\Execution\ReleaseService;
use App\Services\Execution\StationBadgeAccess;
use App\Services\Execution\UnitQualitySignature;
use App\Services\Quality\MaterialLotStopService;
use App\Services\Warehouse\StockDocumentService;
use App\Support\InspectionPermissions;
use App\Support\TenantContext;
use App\Support\TimezoneRegistry;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Support\SerialExecutionFixture;
use Tests\TestCase;

class StationMaterialSignTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private User $admin;

    private array $fixture;

    private Line $line;

    private Workstation $station;

    private StationBadgeAccess $badges;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(now()->setDate(2026, 12, 10)->setTime(10, 0));
        $this->seed(RolesAndPermissionsSeeder::class);

        $this->tenant = Tenant::factory()->create();
        app(TenantContext::class)->set($this->tenant->id);
        $this->admin = User::factory()->admin()->create(['tenant_id' => $this->tenant->id]);
        $this->fixture = SerialExecutionFixture::install('synthetic-test-password');
        $this->line = $this->fixture['line'];
        $this->station = $this->fixture['stations'][0];
        $this->badges = app(StationBadgeAccess::class);

        $release = app(ReleaseService::class);
        $revision = $this->fixture['revisions']['A'];
        $revision->processTemplate->steps()->where('step_number', 1)->update(['requires_confirmation' => false]);
        $release->configure($revision, SerialExecutionFixture::rules(), ['外观检查'], $this->fixture['users']['engineer']);
        $release->approve($revision, $this->fixture['users']['quality']);
    }

    public function test_material_signer_badge_capabilities_and_counter_sign_isolation(): void
    {
        $signer = $this->makeUser('clerk', [Execution::MATERIAL_SIGN], $this->line);
        $plainOperator = $this->makeUser('assembler', [Execution::OPERATE], $this->line);

        $roster = $this->actingAs($this->admin)->getJson('/api/mes/v1/settings/user-badges')
            ->assertOk()->json('data');
        $clerkRow = collect($roster)->firstWhere('user_id', $signer->id);
        $this->assertNotNull($clerkRow);
        $this->assertTrue($clerkRow['eligible']);
        $this->assertFalse($clerkRow['can_operate_station']);
        $this->assertFalse($clerkRow['can_material_sign']);
        $this->assertFalse($clerkRow['can_countersign']);

        $this->postJson("/api/mes/v1/settings/badges/{$signer->id}", ['badge_code' => 'CLERK-001'])
            ->assertOk()
            ->assertJsonPath('data.assignment.can_operate_station', false)
            ->assertJsonPath('data.assignment.can_material_sign', true)
            ->assertJsonPath('data.assignment.can_countersign', false);

        try {
            app(UnitQualitySignature::class)->verifyBadge($plainOperator, 'CLERK-001');
            $this->fail('A pure material_sign badge passed quality counter-sign verification.');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }

        $this->deleteJson("/api/mes/v1/settings/badges/{$signer->id}")->assertOk();
        $this->assertNull(StationBadge::where('user_id', $signer->id)->value('fingerprint'));
    }

    public function test_dedicated_terminal_material_sign_fullscreen_flow_and_guards(): void
    {
        $signer = $this->makeUser('clerk-full', [Execution::MATERIAL_SIGN], $this->line);
        $this->badges->assign($this->admin, $signer->id, 'SIGN-CARD-1');
        $terminalToken = $this->bind($this->station);

        $orderA = $this->createOrder('WO-SIGN-A', $this->line, 4);
        $orderB = $this->createOrder('WO-SIGN-B', $this->line, 4);

        $otherWarehouse = Warehouse::create([
            'tenant_id' => $this->tenant->id, 'code' => 'OTHER-RAW', 'name' => '二线原料仓', 'kind' => 'raw_material', 'is_active' => true,
        ]);
        $otherLine = Line::factory()->create(['tenant_id' => $this->tenant->id, 'warehouse_id' => $otherWarehouse->id, 'is_active' => true]);
        $signer->lines()->syncWithoutDetaching([$otherLine->id]);
        $otherOrder = $this->createOrder('WO-OTHER-LINE', $otherLine, 2);

        $lot1 = $this->stockLot('RCV-QUICK-01', $this->line->warehouse_id, 10);
        $lotMulti = $this->stockLot('RCV-MULTI-02', $this->line->warehouse_id, 10);
        $lotVerify = $this->stockLot('RCV-VERIFY-03', $this->line->warehouse_id, 10);
        $lotStopped = $this->stockLot('RCV-STOPPED-04', $this->line->warehouse_id, 10);
        $lotSelf = $this->stockLot('RCV-SELF-05', $this->line->warehouse_id, 10);
        $lotOtherLine = $this->stockLot('RCV-OTHERLINE-06', $otherWarehouse->id, 10);

        $vouchers = app(MaterialVoucherService::class);
        $warehouseUser = $this->fixture['users']['receiving'];
        $warehouseUser->lines()->syncWithoutDetaching([$otherLine->id]);
        $voucherA = Voucher::where('work_order_id', $orderA->id)->sole();
        $lineA = $voucherA->lines()->sole();
        $voucherB = Voucher::where('work_order_id', $orderB->id)->sole();
        $lineB = $voucherB->lines()->sole();
        $voucherOther = Voucher::where('work_order_id', $otherOrder->id)->sole();
        $lineOther = $voucherOther->lines()->sole();

        $vouchers->issueLine($voucherA, $lineA, ['lot' => $lot1->lot_number, 'quantity' => 1, 'reference' => 'ISS-A1'], $warehouseUser);
        $vouchers->issueLine($voucherA, $lineA, ['lot' => $lotMulti->lot_number, 'quantity' => 1, 'reference' => 'ISS-A2'], $warehouseUser);
        $vouchers->issueLine($voucherA, $lineA, ['lot' => $lotVerify->lot_number, 'quantity' => 2, 'reference' => 'ISS-A3'], $warehouseUser);
        $vouchers->issueLine($voucherB, $lineB, ['lot' => $lotMulti->lot_number, 'quantity' => 1, 'reference' => 'ISS-B1'], $warehouseUser);
        $vouchers->issueLine($voucherB, $lineB, ['lot' => $lotStopped->lot_number, 'quantity' => 1, 'reference' => 'ISS-B2'], $warehouseUser);
        $vouchers->issueLine($voucherOther, $lineOther, ['lot' => $lotOtherLine->lot_number, 'quantity' => 2, 'reference' => 'ISS-OL1'], $warehouseUser);

        $signer->givePermissionTo(InspectionPermissions::RECEIVE);
        $vouchers->issueLine($voucherB, $lineB, ['lot' => $lotSelf->lot_number, 'quantity' => 1, 'reference' => 'ISS-SELF'], $signer);
        app(MaterialLotStopService::class)->stop($lotStopped, '来料复检冻结', $this->fixture['users']['quality']);

        $this->guest()->usingTerminal($terminalToken);
        $session = $this->getJson('/station-terminal/session')->assertOk()->assertJsonPath('pending_material_sign_count', null);
        $rev0 = (int) $session->json('revision');

        $entered = $this->postJson('/station-terminal/badge', ['code' => 'SIGN-CARD-1', 'revision' => $rev0, 'intent' => 'auto'])
            ->assertOk()
            ->assertJsonPath('worker.user_id', $signer->id)
            ->assertJsonPath('worker.can_operate', false)
            ->assertJsonPath('worker.can_material_sign', true)
            ->assertJsonPath('pending_material_sign_count', 4);
        $sessionId = $entered->json('worker.session_id');
        $headers = ['X-Station-Session' => $sessionId];

        $this->getJson('/station-terminal/work', $headers)->assertOk()->assertJsonPath('job', null);
        $this->postJson('/station-terminal/scan', ['code' => 'ANY', 'operation' => (string) Str::uuid()], $headers)->assertForbidden();
        $this->postJson('/station-terminal/action', [
            'kind' => 'preparation',
            'order_id' => $orderA->id,
            'release' => $orderA->execution_release_id,
            'preparation' => 'prep',
            'operation' => (string) Str::uuid(),
        ], $headers)->assertForbidden();

        // Queue isolates by line (otherLine voucher excluded).
        $queue = $this->getJson('/station-terminal/material-sign/queue', $headers)->assertOk();
        $voucherNos = collect($queue->json('vouchers'))->pluck('voucher_no')->all();
        $this->assertContains($voucherA->voucher_no, $voucherNos);
        $this->assertContains($voucherB->voucher_no, $voucherNos);
        $this->assertNotContains($voucherOther->voucher_no, $voucherNos);

        // Scanning ISS-... voucher in badge auto mode returns not_badge (no rate-limit penalty) and in material-sign filters only.
        $rev1 = (int) $entered->json('revision');
        $this->postJson('/station-terminal/badge', ['code' => $voucherA->voucher_no, 'revision' => $rev1, 'intent' => 'auto'])
            ->assertOk()->assertJsonPath('status', 'not_badge');
        $this->postJson('/station-terminal/material-sign/scan', [
            'code' => strtolower($voucherA->voucher_no),
            'operation' => (string) Str::uuid(),
        ], $headers)->assertOk()
            ->assertJsonPath('status', 'voucher_selected')
            ->assertJsonPath('voucher_id', $voucherA->id);

        // Scanning a voucher filters the queue. Only the explicit batch action signs it.
        $this->assertSame('0.0000', $lineA->fresh()->qty_received);
        $batchPath = '/station-terminal/material-sign/batch-sign';
        $this->postJson($batchPath, [
            'operation' => (string) Str::uuid(), 'voucher_id' => $voucherOther->id,
        ], $headers)->assertNotFound();
        $this->postJson($batchPath, [
            'operation' => (string) Str::uuid(), 'transfer_ids' => [
                $lineA->fresh()->linked_transfer_ids[0], $lineB->fresh()->linked_transfer_ids[1],
            ],
        ], $headers)->assertUnprocessable();
        $this->assertSame('0.0000', $lineA->fresh()->qty_received);

        // Scanning a lot from voucher B while locked to voucher A is rejected cleanly.
        $this->postJson('/station-terminal/material-sign/scan', [
            'code' => $lotStopped->lot_number,
            'voucher_id' => $voucherA->id,
            'operation' => (string) Str::uuid(),
        ], $headers)->assertUnprocessable();

        // Quick scan (case-insensitive) signs immediately.
        $opQuick = (string) Str::uuid();
        $this->postJson('/station-terminal/material-sign/scan', [
            'code' => '  rcv-quick-01 ',
            'mode' => 'quick',
            'voucher_id' => $voucherA->id,
            'operation' => $opQuick,
        ], $headers)->assertOk()
            ->assertJsonPath('status', 'signed')
            ->assertJsonPath('replayed', false)
            ->assertJsonPath('signed.lot_number', $lot1->lot_number)
            ->assertJsonPath('signed.received_qty', 1);
        $this->assertSame('1.0000', $lineA->fresh()->qty_received);

        $zone = config('app.timezone');
        try {
            TimezoneRegistry::save('Asia/Shanghai');
            DB::table('execution_transfers')->whereIn('id', $lineB->fresh()->linked_transfer_ids)->update(['created_at' => '2026-12-09 23:30:00']);
            DB::table('execution_transfers')->whereIn('id', $lineA->fresh()->linked_transfer_ids)
                ->whereNotNull('signed_at')->update(['signed_at' => '2026-12-10 00:30:00']);
            $queue = $this->getJson('/station-terminal/material-sign/queue', $headers)->assertOk()
                ->assertJsonPath('recent_signed.0.signed_at', '2026-12-10T00:30:00+08:00');
            $item = collect($queue->json('vouchers'))->firstWhere('id', $voucherB->id)['items'][0];
            $this->assertSame('2026-12-09T23:30:00+08:00', $item['issued_at']);
        } finally {
            TimezoneRegistry::save($zone);
            TimezoneRegistry::apply();
        }

        // Idempotent replay with same UUID returns saved result without double-signing.
        $this->postJson('/station-terminal/material-sign/scan', [
            'code' => 'RCV-QUICK-01',
            'mode' => 'quick',
            'voucher_id' => $voucherA->id,
            'operation' => $opQuick,
        ], $headers)->assertOk()
            ->assertJsonPath('status', 'signed')
            ->assertJsonPath('replayed', true);

        // Scanning already-signed lot reports already_signed.
        $this->postJson('/station-terminal/material-sign/scan', [
            'code' => 'RCV-QUICK-01',
            'mode' => 'quick',
            'voucher_id' => $voucherA->id,
            'operation' => (string) Str::uuid(),
        ], $headers)->assertOk()->assertJsonPath('status', 'already_signed');

        // Verify mode returns verify_required first, requires reason on shortage, then signs.
        $verifyPrompt = $this->postJson('/station-terminal/material-sign/scan', [
            'code' => $lotVerify->lot_number,
            'mode' => 'verify',
            'voucher_id' => $voucherA->id,
            'operation' => (string) Str::uuid(),
        ], $headers)->assertOk()->assertJsonPath('status', 'verify_required');
        $verifyTransferId = $verifyPrompt->json('transfer.transfer_id');

        $this->postJson('/station-terminal/material-sign/scan', [
            'code' => $lotVerify->lot_number,
            'mode' => 'verify',
            'transfer_id' => $verifyTransferId,
            'quantity' => 1,
            'operation' => (string) Str::uuid(),
        ], $headers)->assertUnprocessable();

        $this->postJson('/station-terminal/material-sign/scan', [
            'code' => $lotVerify->lot_number,
            'mode' => 'verify',
            'transfer_id' => $verifyTransferId,
            'quantity' => 1,
            'discrepancy_reason' => '外箱破损少 1 件',
            'operation' => (string) Str::uuid(),
        ], $headers)->assertOk()
            ->assertJsonPath('status', 'signed')
            ->assertJsonPath('discrepancy', true)
            ->assertJsonPath('signed.received_qty', 1);
        $this->assertSame('1.0000', $lineA->fresh()->qty_discrepancy);

        // Multi-order lot returns choose_transfer when no voucher filter, then resolves with transfer_id.
        $choose = $this->postJson('/station-terminal/material-sign/scan', [
            'code' => $lotMulti->lot_number,
            'mode' => 'quick',
            'operation' => (string) Str::uuid(),
        ], $headers)->assertOk()->assertJsonPath('status', 'choose_transfer');
        $this->assertCount(2, $choose->json('candidates'));
        $chosenId = $choose->json('candidates.1.transfer_id');
        $this->postJson('/station-terminal/material-sign/scan', [
            'code' => $lotMulti->lot_number,
            'mode' => 'quick',
            'transfer_id' => $chosenId,
            'operation' => (string) Str::uuid(),
        ], $headers)->assertOk()->assertJsonPath('status', 'signed')->assertJsonPath('signed.order_no', $orderB->order_no);

        // Same-issuer and stopped-lot are blocked.
        $this->postJson('/station-terminal/material-sign/scan', [
            'code' => $lotSelf->lot_number,
            'operation' => (string) Str::uuid(),
        ], $headers)->assertUnprocessable();
        $this->postJson('/station-terminal/material-sign/scan', [
            'code' => $lotStopped->lot_number,
            'operation' => (string) Str::uuid(),
        ], $headers)->assertUnprocessable();

        $this->postJson($batchPath, [
            'operation' => (string) Str::uuid(), 'voucher_id' => $voucherB->id,
        ], $headers)->assertUnprocessable();

        // Rescanning own badge after debounce window signs off cleanly.
        $this->travel(3)->seconds();
        $this->postJson('/station-terminal/badge', ['code' => 'SIGN-CARD-1', 'revision' => $rev1, 'intent' => 'auto'])
            ->assertOk()->assertJsonPath('status', 'left')->assertJsonPath('worker', null);
    }

    public function test_occupied_operator_station_blocks_handover_and_allows_delegated_modal_signing(): void
    {
        $operator = $this->makeUser('plain-op', [Execution::OPERATE], $this->line);
        $signer = $this->makeUser('line-clerk', [Execution::MATERIAL_SIGN], $this->line);
        $teamLead = $this->makeUser('team-lead', [Execution::OPERATE, Execution::MATERIAL_SIGN], $this->line);

        $this->badges->assign($this->admin, $operator->id, 'OP-BADGE');
        $this->badges->assign($this->admin, $signer->id, 'CLERK-BADGE');
        $this->badges->assign($this->admin, $teamLead->id, 'LEAD-BADGE');

        $tokenA = $this->bind($this->station);
        $secondStation = $this->fixture['stations'][1];
        $tokenB = $this->bind($secondStation);

        $order = $this->createOrder('WO-OCCUPIED', $this->line, 3);
        $lot = $this->stockLot('RCV-MODAL-01', $this->line->warehouse_id, 10);
        $voucher = Voucher::where('work_order_id', $order->id)->sole();
        $line = $voucher->lines()->sole();
        app(MaterialVoucherService::class)->issueLine($voucher, $line, [
            'lot' => $lot->lot_number, 'quantity' => 2, 'reference' => 'ISS-MODAL-1',
        ], $this->fixture['users']['receiving']);
        $extra = $this->stockLot('RCV-MODAL-02', $this->line->warehouse_id, 5);
        app(MaterialVoucherService::class)->issueLine($voucher, $line, [
            'lot' => $extra->lot_number, 'quantity' => 1, 'reference' => 'ISS-MODAL-2',
        ], $this->fixture['users']['receiving']);

        // Start an active time segment for the assembler on station A.
        $this->guest()->usingTerminal($tokenA);
        $revA = (int) $this->getJson('/station-terminal/session')->assertOk()->json('revision');
        $entered = $this->postJson('/station-terminal/badge', ['code' => 'OP-BADGE', 'revision' => $revA, 'intent' => 'auto'])
            ->assertOk()->assertJsonPath('worker.user_id', $operator->id);
        $opSession = $entered->json('worker.session_id');
        $revA1 = (int) $entered->json('revision');
        $run = $this->startActiveTime($order, $operator);

        // Pure material signer swiping main terminal is rejected with 409 and does NOT close operator labor.
        foreach (['auto', 'enter'] as $intent) {
            $this->postJson('/station-terminal/badge', ['code' => 'CLERK-BADGE', 'revision' => $revA1, 'intent' => $intent])
                ->assertStatus(409)
                ->assertJsonPath('code', 'STATION_OCCUPIED_USE_MATERIAL_SIGN')
                ->assertJsonPath('worker.user_id', $operator->id);
        }
        $this->assertDatabaseHas('execution_time_segments', ['run_id' => $run, 'user_id' => $operator->id, 'ended_at' => null]);

        // Plain operator cannot access material-sign queue/scan without delegation.
        $opHeaders = ['X-Station-Session' => $opSession];
        $batch = ['operation' => (string) Str::uuid(), 'voucher_id' => $voucher->id];
        $this->postJson('/station-terminal/material-sign/batch-sign', $batch, $opHeaders)->assertForbidden();
        $this->getJson('/station-terminal/material-sign/queue', $opHeaders)->assertForbidden()
            ->assertJsonPath('code', 'MATERIAL_SIGN_AUTH_REQUIRED');

        // Clerk swipes badge inside modal authorize endpoint -> issues short-lived token without touching active operator.
        $this->postJson('/station-terminal/material-sign/authorize', ['badge_code' => 'OP-BADGE'], $opHeaders)->assertForbidden();
        $auth = $this->postJson('/station-terminal/material-sign/authorize', ['badge_code' => 'CLERK-BADGE'], $opHeaders)
            ->assertOk()
            ->assertJsonPath('signer.user_id', $signer->id);
        $delegationToken = $auth->json('token');
        $this->assertNotEmpty($delegationToken);
        $this->assertSame($opSession, $this->getJson('/station-terminal/session')->json('worker.session_id'));

        // Cross-station token replay is rejected.
        $this->usingTerminal($tokenB);
        $revB = (int) $this->getJson('/station-terminal/session')->assertOk()->json('revision');
        $bEntered = $this->postJson('/station-terminal/badge', ['code' => 'LEAD-BADGE', 'revision' => $revB, 'intent' => 'auto'])->assertOk();
        $bSession = $bEntered->json('worker.session_id');
        $this->getJson('/station-terminal/material-sign/queue', [
            'X-Station-Session' => $bSession,
            'X-Material-Sign-Token' => $delegationToken,
        ])->assertUnauthorized()->assertJsonPath('code', 'MATERIAL_SIGN_AUTH_REQUIRED');

        // Dual-role team lead on station B does NOT need secondary badge token.
        $this->getJson('/station-terminal/material-sign/queue', ['X-Station-Session' => $bSession])
            ->assertOk()->assertJsonPath('signer.user_id', $teamLead->id);

        // Clerk uses delegation token on station A to sign the lot; operator remains active.
        $this->usingTerminal($tokenA);
        $delegatedHeaders = ['X-Station-Session' => $opSession, 'X-Material-Sign-Token' => $delegationToken];
        $this->postJson('/station-terminal/material-sign/scan', [
            'code' => $lot->lot_number,
            'mode' => 'quick',
            'operation' => (string) Str::uuid(),
        ], $delegatedHeaders)->assertOk()
            ->assertJsonPath('status', 'signed')
            ->assertJsonPath('signer.user_id', $signer->id);
        $this->postJson('/station-terminal/material-sign/batch-sign', $batch, $delegatedHeaders)->assertOk()
            ->assertJsonPath('batch_result.signed_count', 1)->assertJsonPath('signer.user_id', $signer->id);
        $this->assertDatabaseHas('execution_transfers', ['material_lot_id' => $extra->id, 'signed_by' => $signer->id]);

        $this->assertDatabaseHas('execution_transfers', [
            'voucher_line_id' => $line->id,
            'signed_by' => $signer->id,
        ]);
        $this->assertDatabaseHas('execution_time_segments', ['run_id' => $run, 'user_id' => $operator->id, 'ended_at' => null]);

        // Revoking permission, line, badge, or expiring token invalidates delegation immediately.
        $signer->revokePermissionTo(Execution::MATERIAL_SIGN);
        $this->postJson('/station-terminal/material-sign/batch-sign', $batch, $delegatedHeaders)->assertUnauthorized();
        $this->getJson('/station-terminal/material-sign/queue', $delegatedHeaders)->assertUnauthorized()
            ->assertJsonPath('code', 'MATERIAL_SIGN_AUTH_REQUIRED');
        $signer->givePermissionTo(Execution::MATERIAL_SIGN);
        $this->getJson('/station-terminal/material-sign/queue', $delegatedHeaders)->assertOk();

        $this->badges->revoke($this->admin, $signer->id);
        $this->getJson('/station-terminal/material-sign/queue', $delegatedHeaders)->assertUnauthorized();

        $this->badges->assign($this->admin, $signer->id, 'CLERK-BADGE-NEW');
        $this->getJson('/station-terminal/material-sign/queue', $delegatedHeaders)->assertUnauthorized();

        // New token expires after TTL.
        $freshToken = $this->postJson('/station-terminal/material-sign/authorize', ['badge_code' => 'CLERK-BADGE-NEW'], $opHeaders)
            ->assertOk()->json('token');
        $this->travel(6)->minutes();
        $this->getJson('/station-terminal/material-sign/queue', [
            'X-Station-Session' => $opSession,
            'X-Material-Sign-Token' => $freshToken,
        ])->assertUnauthorized()->assertJsonPath('code', 'MATERIAL_SIGN_AUTH_REQUIRED');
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

    private function makeUser(string $username, array $permissions, Line $line): User
    {
        $user = User::factory()->create([
            'tenant_id' => $this->tenant->id,
            'username' => $username,
            'name' => $username,
            'force_password_change' => false,
            'account_type' => 'user',
        ])->assignRole('Operator')->givePermissionTo($permissions);
        $user->lines()->syncWithoutDetaching([$line->id]);

        return $user;
    }

    private function bind(Workstation $station): string
    {
        $raw = $this->badges->bind($this->admin, $station->id, null, true);
        Auth::guard('web')->logout();

        return $raw;
    }

    private function createOrder(string $orderNo, Line $line, int $qty): WorkOrder
    {
        $order = WorkOrder::factory()->create([
            'tenant_id' => $this->tenant->id,
            'order_no' => $orderNo,
            'line_id' => $line->id,
            'product_type_id' => $this->fixture['product']->id,
            'product_revision_id' => $this->fixture['revisions']['A']->id,
            'planned_qty' => $qty,
            'status' => WorkOrder::STATUS_ACCEPTED,
        ]);
        $step = ['number' => 1, 'station' => $this->station->id, 'name' => '装泵', 'sop' => false,
            'timed' => false, 'critical' => false, 'test' => false, 'ipqc_every' => 0, 'checks' => []];
        $release = DB::table('execution_releases')->insertGetId([
            'work_order_id' => $order->id,
            'product_revision_id' => $this->fixture['revisions']['A']->id,
            'version' => 1,
            'plan' => Execution::json([
                'steps' => [$step],
                'direct_bom' => [['id' => $this->fixture['material']->id, 'code' => $this->fixture['material']->code, 'revision' => 'A', 'qty' => 1, 'step' => 1]],
                'fqc' => [],
            ]),
            'created_at' => now(),
        ]);
        $order->forceFill(['execution_release_id' => $release])->save();
        app(MaterialVoucherService::class)->ensureReleaseVoucher($order, $this->fixture['users']['pmc']);

        return $order->fresh();
    }

    private function stockLot(string $code, int $warehouseId, int $qty): MaterialLot
    {
        $material = $this->fixture['material'];
        $lot = MaterialLot::factory()->create([
            'tenant_id' => $this->tenant->id,
            'material_id' => $material->id,
            'lot_number' => $code,
            'warehouse_id' => $warehouseId,
            'quantity_received' => $qty,
            'quantity_available' => 0,
            'extra_data' => ['revision' => 'A'],
        ]);
        $stock = app(StockDocumentService::class);
        $actor = $this->fixture['users']['receiving'];
        $stock->post($stock->createDraft([
            'tenant_id' => $this->tenant->id,
            'type' => StockDocument::TYPE_MATERIAL_RECEIPT,
            'warehouse_id' => $warehouseId,
            'lines' => [[
                'material_id' => $material->id,
                'material_lot_id' => $lot->id,
                'quantity' => $qty,
            ]],
        ], $actor), $actor);

        return $lot->fresh();
    }

    private function startActiveTime(WorkOrder $order, User $operator): int
    {
        $batch = Batch::factory()->create(['work_order_id' => $order->id]);
        $unit = SerialUnit::factory()->create([
            'tenant_id' => $this->tenant->id,
            'work_order_id' => $order->id,
            'batch_id' => $batch->id,
            'serial_no' => 'SN-TIME-'.Str::upper(Str::random(6)),
        ]);
        $cardId = DB::table('execution_cards')->insertGetId([
            'work_order_id' => $order->id,
            'batch_id' => $batch->id,
            'serial_unit_id' => $unit->id,
            'release_id' => $order->execution_release_id,
            'ordinal' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $card = DB::table('execution_cards')->where('id', $cardId)->first();
        $passId = DB::table('execution_passes')->insertGetId(['card_id' => $cardId, 'step_no' => 1, 'cycle' => 1]);
        $pass = DB::table('execution_passes')->where('id', $passId)->first();
        app(ProductionTimeService::class)->start($unit, $card, $pass, $this->station->id, $operator, 'scan');

        return (int) DB::table('execution_time_runs')->where('pass_id', $passId)->value('id');
    }
}
