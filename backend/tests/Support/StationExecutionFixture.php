<?php

namespace Tests\Support;

use App\Models\ExecutionMaterialVoucher as Voucher;
use App\Models\MaterialLot;
use App\Models\SerialUnit;
use App\Models\StationTerminal;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\Workstation;
use App\Models\WorkstationType;
use App\Services\Execution\MaterialVoucherService;
use App\Services\Execution\StationBadgeAccess;
use App\Services\Execution\UnitProductionService;
use App\Services\Execution\WorkOrderPlanService;
use App\Support\TenantContext;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

trait StationExecutionFixture
{
    use MaterialVoucherFixture, RefreshDatabase;

    protected Workstation $station;

    protected User $admin;

    protected User $operator;

    protected array $headers = [];

    private array $tokens = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(now()->setDate(2026, 12, 10)->setTime(9, 0));
        $this->seed(RolesAndPermissionsSeeder::class);
        $tenant = Tenant::factory()->create();
        app(TenantContext::class)->set($tenant->id);
        $this->fixture = SerialExecutionFixture::install(Str::random(32));
        ProcessInspectionFixture::qualify($this->fixture);
        $this->station = $this->fixture['stations'][0];
        $this->operator = $this->fixture['users']['operator'];
        $this->admin = User::factory()->admin()->create(['tenant_id' => $tenant->id, 'account_type' => 'user']);
    }

    protected function assemblyDesign(array $additionalActions = [], array $nextSteps = [], bool $claimable = false): array
    {
        $design = ProcessInspectionFixture::design($this->fixture, [
            ['station' => 0, 'actions' => [
                ['label', 'unit_label_confirm', []], ['install', 'material_bind', []],
                ...$additionalActions, ['finish', 'finish_step', []],
            ]],
            ...$nextSteps,
        ]);
        // Only a capability-based route creates a physical station claim which can be handed back.
        if ($claimable) {
            $type = WorkstationType::create(['tenant_id' => $this->station->tenant_id,
                'code' => 'PUMP-ASSEMBLY', 'name' => '水泵装配', 'is_active' => true]);
            $this->station->update(['workstation_type_id' => $type->id]);
            $design['steps'][0]['capability_id'] = $type->id;
        }

        return $design;
    }

    protected function createOrder(array $design, int $quantity = 1): WorkOrder
    {
        ProcessInspectionFixture::publish($this->fixture, $design);

        return app(WorkOrderPlanService::class)->create([
            'order_no' => 'WO-ASSEMBLY', 'line_id' => $this->fixture['line']->id, 'quantity' => $quantity,
        ], $this->fixture['revisions']['A'], $this->fixture['users']['pmc'])['order'];
    }

    protected function releaseVoucher(WorkOrder $order): Voucher
    {
        return Voucher::where('work_order_id', $order->id)->where('voucher_type', Voucher::AUTO_ON_RELEASE)->sole();
    }

    protected function supply(Voucher $voucher, string $code, array $serials = []): MaterialLot
    {
        $lot = $this->stockLot($code, stockQuantity: 1);
        $materials = app(MaterialVoucherService::class);
        $input = ['lot' => $lot->lot_number, 'quantity' => 1];
        $line = $materials->issueLine($voucher, $voucher->lines()->sole(), $input + ['serials' => $serials], $this->fixture['users']['receiving']);
        $transfer = DB::table('execution_transfers')->where('voucher_line_id', $line->id)->where('material_lot_id', $lot->id)->sole();
        $materials->receiveLine($voucher, $line, $input + ['transfer_id' => $transfer->id], $this->operator);

        return $lot->refresh();
    }

    protected function launchUnit(WorkOrder $order, string $serial = 'UNIT-ASSEMBLY'): SerialUnit
    {
        return app(UnitProductionService::class)->launch($order, '', $this->operator, $this->station->id, $serial, (string) Str::uuid());
    }

    protected function signedAssembly(?array $design = null): array
    {
        ProcessInspectionFixture::publish($this->fixture, $design ?? $this->assemblyDesign());
        [$order, $lot] = ProcessInspectionFixture::order($this->fixture, 'WO-ASSEMBLY');

        return [$this->launchUnit($order), $lot, $order];
    }

    protected function enterStation(?User $worker = null, ?Workstation $station = null): void
    {
        $worker ??= $this->operator;
        $station ??= $this->station;
        $this->app['session']->flush();
        $this->app['auth']->forgetGuards();
        $this->actingAsGuest('web');
        $badge = 'CARD-'.$worker->id;
        app(StationBadgeAccess::class)->assign($this->admin, $worker->id, $badge);
        $worker->refresh();
        if (! isset($this->tokens[$station->id])) {
            $token = $this->tokens[$station->id] = bin2hex(random_bytes(32));
            StationTerminal::create([
                'workstation_id' => $station->id, 'tenant_id' => $worker->tenant_id,
                'token_hash' => hash('sha256', $token), 'bound_at' => now(),
            ]);
        }
        $this->withCredentials()->withCookie(StationBadgeAccess::COOKIE, $this->tokens[$station->id]);
        $revision = StationTerminal::where('workstation_id', $station->id)->sole()->revision;
        $session = $this->postJson('/station-terminal/badge', ['code' => $badge, 'revision' => $revision, 'intent' => 'enter'])
            ->assertOk()->assertJsonPath('worker.user_id', $worker->id)->json('worker.session_id');
        $this->headers = ['X-Station-Session' => $session];
    }

    protected function asForeignUser(string $permission): self
    {
        $this->app['session']->flush();
        $this->app['auth']->forgetGuards();

        return $this->actingAs($this->userInOtherTenant($permission)->refresh(), 'web');
    }

    protected function secondary(string $role): array
    {
        $signer = $this->fixture['users'][$role];
        $badge = 'SIGN-'.$signer->id;
        $pin = (string) random_int(100000, 999999);
        app(StationBadgeAccess::class)->assign($this->admin, $signer->id, $badge);
        $signer->refresh()->update(['pin' => Hash::make($pin)]);

        return ['badge_code' => $badge, 'quality_method' => 'pin', 'quality_credential' => $pin];
    }

    protected function scan(string $code, array $focus = []): TestResponse
    {
        return $this->postJson('/station-terminal/scan', [
            'code' => $code, 'operation' => (string) Str::uuid(), ...$focus,
        ], $this->headers);
    }

    protected function startUnit(SerialUnit $unit): array
    {
        $this->enterStation();
        $job = $this->scan($unit->serial_no)->assertOk()->assertJsonPath('status', 'started')
            ->assertJsonPath('job.mine', true)->json('job');

        return array_intersect_key($job, array_flip(['unit', 'step', 'cycle', 'release']));
    }

    protected function inline(string $path, array $payload): TestResponse
    {
        return $this->postJson('/station-terminal/inline/'.$path, $payload, $this->headers);
    }
}
