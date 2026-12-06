<?php

namespace Tests\Support;

use App\Models\Material;
use App\Models\MaterialLot;
use App\Models\StockDocument;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WorkOrder;
use App\Services\Execution\ReleaseService;
use App\Services\Warehouse\StockDocumentService;
use App\Support\TenantContext;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;

trait MaterialVoucherFixture
{
    private array $fixture;

    private function prepareVoucherFixture(): void
    {
        $this->withoutVite();
        $this->seed(RolesAndPermissionsSeeder::class);
        $tenant = Tenant::factory()->create();
        app(TenantContext::class)->set($tenant->id);
        $this->fixture = SerialExecutionFixture::install('synthetic-test-password');
        config(['execution.erp_snapshot_url' => 'https://erp.example.test/snapshot']);
        $snapshot = SerialExecutionFixture::snapshot();
        $snapshot['locations'][] = ['warehouse_code' => 'CDU-RAW', 'code' => 'QUAR-01', 'name' => 'Pending disposition', 'is_quarantine' => true];
        $snapshot['locations'][] = ['warehouse_code' => 'CDU-RAW', 'code' => str_repeat('Q', 128), 'name' => 'Long quarantine barcode', 'is_quarantine' => true];
        Http::fake(['erp.example.test/*' => Http::response($snapshot)]);
        $exit = Artisan::call('execution:sync-erp', ['--tenant' => (string) $tenant->id]);
        $this->assertSame(0, $exit, Artisan::output());

        $release = app(ReleaseService::class);
        $revision = $this->fixture['revisions']['A'];
        $revision->processTemplate->steps()->where('step_number', 1)->update(['requires_confirmation' => false]);
        $rules = SerialExecutionFixture::rules();
        $rules[0]['checks'] = ['Verify installation'];
        $release->configure($revision, $rules, ['Visual check'], $this->fixture['users']['engineer']);
        $release->approve($revision, $this->fixture['users']['quality']);
    }

    private function releaseOrder(int $quantity): WorkOrder
    {
        $this->executionAction('pmc', 'create-order', [
            'order_no' => 'VOUCHER-WO',
            'revision_id' => $this->fixture['revisions']['A']->id,
            'line_id' => $this->fixture['line']->id,
            'quantity' => $quantity,
        ]);

        return WorkOrder::where('order_no', 'VOUCHER-WO')->sole();
    }

    private function executionAction(string $role, string $action, array $payload): void
    {
        $this->useFixtureRole($role)->post('/operator/execution/'.$action, $payload)
            ->assertRedirectContains('/operator/execution')->assertSessionHasNoErrors();
    }

    private function useFixtureRole(string $role): self
    {
        $this->app['session']->flush();
        $this->app['auth']->forgetGuards();

        return $this->actingAs($this->fixture['users'][$role], 'web');
    }

    private function stockLot(string $code, ?Material $material = null, string $revision = 'A', int $stockQuantity = 10): MaterialLot
    {
        $material ??= $this->fixture['material'];
        $warehouse = $this->fixture['line']->warehouse_id;
        $lot = MaterialLot::factory()->create([
            'material_id' => $material->id,
            'lot_number' => $code,
            'warehouse_id' => $warehouse,
            'quantity_received' => $stockQuantity,
            'quantity_available' => 0,
            'extra_data' => ['revision' => $revision],
        ]);
        $stock = app(StockDocumentService::class);
        $actor = $this->fixture['users']['receiving'];
        $stock->post($stock->createDraft([
            'tenant_id' => $actor->tenant_id,
            'type' => StockDocument::TYPE_MATERIAL_RECEIPT,
            'warehouse_id' => $warehouse,
            'lines' => [[
                'material_id' => $material->id,
                'material_lot_id' => $lot->id,
                'quantity' => $stockQuantity,
            ]],
        ], $actor), $actor);

        return $lot->fresh();
    }

    private function userInOtherTenant(string $permission): User
    {
        $user = User::factory()->create(['tenant_id' => Tenant::factory()->create()->id]);
        $user->givePermissionTo($permission);

        return $user;
    }
}
