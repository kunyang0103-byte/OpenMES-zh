<?php

namespace Tests\Feature\Traceability;

use App\Events\CollectionChanged;
use App\Exceptions\InsufficientStockException;
use App\Models\Batch;
use App\Models\BatchStep;
use App\Models\Inspection;
use App\Models\Line;
use App\Models\Material;
use App\Models\MaterialAllocation;
use App\Models\MaterialLot;
use App\Models\Pallet;
use App\Models\ProductRevision;
use App\Models\ProductType;
use App\Models\PurchaseReceipt;
use App\Models\SerialUnit;
use App\Models\SerialUnitComponent;
use App\Models\StockDocument;
use App\Models\TemplateStep;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WorkOrder;
use App\Models\Workstation;
use App\Services\Erp\MaterialLotImportService;
use App\Services\Material\LotPickingService;
use App\Services\Quality\MaterialHoldService;
use App\Services\Quality\MaterialLotStopService;
use App\Services\Traceability\BindingException;
use App\Services\Traceability\SerialTraceService;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class LotLifecycleAndDagInvariantTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private User $admin;

    private Material $material;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(\Database\Seeders\RolesAndPermissionsSeeder::class);
        $this->tenant = Tenant::factory()->create();
        $this->admin = User::factory()->admin()->create([
            'tenant_id' => $this->tenant->id,
        ]);
        $this->actingAs($this->admin);
        $this->material = Material::factory()->create([
            'tenant_id' => $this->tenant->id,
        ]);
    }

    public function test_assert_usable_for_production_gates_status_expiry_and_stops(): void
    {
        $valid = MaterialLot::factory()->create([
            'tenant_id' => $this->tenant->id,
            'material_id' => $this->material->id,
            'status' => MaterialLot::STATUS_RELEASED,
            'quantity_available' => 10,
            'expiry_date' => now()->addMonths(3)->toDateString(),
        ]);
        $valid->assertUsableForProduction();

        foreach ([
            MaterialLot::STATUS_RECEIVED,
            MaterialLot::STATUS_QUARANTINE,
            MaterialLot::STATUS_CONSUMED,
            MaterialLot::STATUS_REJECTED,
            MaterialLot::STATUS_EXPIRED,
        ] as $status) {
            $lot = MaterialLot::factory()->create([
                'tenant_id' => $this->tenant->id,
                'material_id' => $this->material->id,
                'status' => $status,
                'quantity_available' => $status === MaterialLot::STATUS_CONSUMED ? 0 : 10,
                'expiry_date' => now()->addMonths(3)->toDateString(),
            ]);

            $threw = false;
            try {
                $lot->assertUsableForProduction();
            } catch (DomainException) {
                $threw = true;
            }
            $this->assertTrue($threw, "Status {$status} should be rejected by assertUsableForProduction()");
        }

        // Consumed lot is allowed when allowConsumed=true (controlled issued-lot workflow),
        // unless expired or stopped.
        $consumedValid = MaterialLot::factory()->create([
            'tenant_id' => $this->tenant->id,
            'material_id' => $this->material->id,
            'status' => MaterialLot::STATUS_CONSUMED,
            'quantity_available' => 0,
            'expiry_date' => now()->addMonths(2)->toDateString(),
        ]);
        $consumedValid->assertUsableForProduction(allowConsumed: true);

        $consumedExpired = MaterialLot::factory()->create([
            'tenant_id' => $this->tenant->id,
            'material_id' => $this->material->id,
            'status' => MaterialLot::STATUS_CONSUMED,
            'quantity_available' => 0,
            'expiry_date' => now()->subDay()->toDateString(),
        ]);
        $this->expectDomainException(fn () => $consumedExpired->assertUsableForProduction(allowConsumed: true));

        $releasedExpired = MaterialLot::factory()->create([
            'tenant_id' => $this->tenant->id,
            'material_id' => $this->material->id,
            'status' => MaterialLot::STATUS_RELEASED,
            'quantity_available' => 10,
            'expiry_date' => now()->subDay()->toDateString(),
        ]);
        $this->expectDomainException(fn () => $releasedExpired->assertUsableForProduction());

        $stoppedLot = MaterialLot::factory()->create([
            'tenant_id' => $this->tenant->id,
            'material_id' => $this->material->id,
            'status' => MaterialLot::STATUS_RELEASED,
            'quantity_available' => 10,
            'expiry_date' => now()->addMonths(2)->toDateString(),
        ]);
        app(MaterialLotStopService::class)->stop($stoppedLot, 'Suspect dimension', $this->admin);
        // Simulate corrupted/stale status without resolving stop to ensure stop gate alone blocks.
        MaterialLot::withoutEvents(fn () => $stoppedLot->forceFill(['status' => MaterialLot::STATUS_RELEASED])->saveQuietly());
        $this->expectDomainException(fn () => $stoppedLot->fresh()->assertUsableForProduction());
    }

    public function test_material_lot_booted_forbids_illegal_status_transitions(): void
    {
        $rejected = MaterialLot::factory()->create([
            'tenant_id' => $this->tenant->id,
            'material_id' => $this->material->id,
            'status' => MaterialLot::STATUS_REJECTED,
        ]);
        $this->expectGuardException(fn () => $rejected->update(['status' => MaterialLot::STATUS_RELEASED]));
        $this->expectGuardException(fn () => $rejected->fresh()->update(['status' => MaterialLot::STATUS_QUARANTINE]));

        $expired = MaterialLot::factory()->create([
            'tenant_id' => $this->tenant->id,
            'material_id' => $this->material->id,
            'status' => MaterialLot::STATUS_EXPIRED,
            'expiry_date' => now()->subDays(5)->toDateString(),
        ]);
        $this->expectGuardException(fn () => $expired->update(['status' => MaterialLot::STATUS_RELEASED]));
        $this->expectGuardException(fn () => $expired->fresh()->update(['status' => MaterialLot::STATUS_CONSUMED]));
        // Moving expired to quarantine is allowed for segregation.
        $expired->fresh()->update(['status' => MaterialLot::STATUS_QUARANTINE]);
        $this->assertSame(MaterialLot::STATUS_QUARANTINE, $expired->fresh()->status);

        $pastDateReleased = MaterialLot::factory()->create([
            'tenant_id' => $this->tenant->id,
            'material_id' => $this->material->id,
            'status' => MaterialLot::STATUS_QUARANTINE,
            'expiry_date' => now()->subDay()->toDateString(),
        ]);
        $this->expectGuardException(fn () => $pastDateReleased->update(['status' => MaterialLot::STATUS_RELEASED]));

        $stopped = MaterialLot::factory()->create([
            'tenant_id' => $this->tenant->id,
            'material_id' => $this->material->id,
            'status' => MaterialLot::STATUS_RELEASED,
        ]);
        app(MaterialLotStopService::class)->stop($stopped, 'Containment', $this->admin);
        $this->expectGuardException(fn () => $stopped->fresh()->update(['status' => MaterialLot::STATUS_RELEASED]));
        $this->expectGuardException(fn () => $stopped->fresh()->update(['status' => MaterialLot::STATUS_CONSUMED]));
    }

    public function test_erp_import_skips_status_overwrite_for_protected_lots_and_warns(): void
    {
        Log::spy();

        $quarantined = MaterialLot::factory()->create([
            'tenant_id' => $this->tenant->id,
            'material_id' => $this->material->id,
            'lot_number' => 'ERP-QUAR-1',
            'status' => MaterialLot::STATUS_QUARANTINE,
            'quantity_available' => 25,
        ]);
        $rejected = MaterialLot::factory()->create([
            'tenant_id' => $this->tenant->id,
            'material_id' => $this->material->id,
            'lot_number' => 'ERP-REJ-1',
            'status' => MaterialLot::STATUS_REJECTED,
            'quantity_available' => 15,
        ]);
        $expired = MaterialLot::factory()->create([
            'tenant_id' => $this->tenant->id,
            'material_id' => $this->material->id,
            'lot_number' => 'ERP-EXP-1',
            'status' => MaterialLot::STATUS_EXPIRED,
            'expiry_date' => now()->subDays(2)->toDateString(),
            'quantity_available' => 10,
        ]);
        $stopped = MaterialLot::factory()->create([
            'tenant_id' => $this->tenant->id,
            'material_id' => $this->material->id,
            'lot_number' => 'ERP-STOP-1',
            'status' => MaterialLot::STATUS_RELEASED,
            'quantity_available' => 12,
        ]);
        app(MaterialLotStopService::class)->stop($stopped, 'Quality stop', $this->admin);

        $importer = app(MaterialLotImportService::class);
        $report = $importer->import([
            [
                'material_code' => $this->material->code,
                'lot_number' => 'ERP-QUAR-1',
                'quantity_received' => 25,
                'status' => 'released',
            ],
            [
                'material_code' => $this->material->code,
                'lot_number' => 'ERP-REJ-1',
                'quantity_received' => 15,
                'status' => 'released',
            ],
            [
                'material_code' => $this->material->code,
                'lot_number' => 'ERP-EXP-1',
                'quantity_received' => 10,
                'status' => 'released',
            ],
            [
                'material_code' => $this->material->code,
                'lot_number' => 'ERP-STOP-1',
                'quantity_received' => 12,
                'status' => 'released',
            ],
        ], 'update_or_create');

        $this->assertSame([], $report['errors']);
        $this->assertGreaterThanOrEqual(4, count($report['warnings']));
        $this->assertSame(MaterialLot::STATUS_QUARANTINE, $quarantined->fresh()->status);
        $this->assertSame(MaterialLot::STATUS_REJECTED, $rejected->fresh()->status);
        $this->assertSame(MaterialLot::STATUS_EXPIRED, $expired->fresh()->status);
        $this->assertSame(MaterialLot::STATUS_QUARANTINE, $stopped->fresh()->status);

        Log::shouldHaveReceived('warning')->atLeast()->times(4);
    }

    public function test_admin_lot_controller_blocks_direct_quantity_override_and_illegal_status_jumps(): void
    {
        $released = MaterialLot::factory()->create([
            'tenant_id' => $this->tenant->id,
            'material_id' => $this->material->id,
            'status' => MaterialLot::STATUS_RELEASED,
            'quantity_received' => 50,
            'quantity_available' => 50,
            'expiry_date' => now()->addMonths(4)->toDateString(),
        ]);

        // Submitting quantity_available in update keeps existing value while saving allowed fields.
        $this->put(route('admin.material-lots.update', $released), [
            'material_id' => $released->material_id,
            'lot_number' => $released->lot_number,
            'quantity_received' => 50,
            'quantity_available' => 9999,
            'unit_of_measure' => $released->unit_of_measure,
            'received_at' => $released->received_at->toDateString(),
            'status' => MaterialLot::STATUS_RELEASED,
            'supplier_lot_no' => 'AUDITED-SUP-99',
        ])->assertRedirect(route('admin.material-lots.index'));

        $released->refresh();
        $this->assertSame(50.0, (float) $released->quantity_available);
        $this->assertSame('AUDITED-SUP-99', $released->supplier_lot_no);

        // Quarantined, rejected, expired, and received lots cannot jump directly to released via admin edit.
        foreach ([
            MaterialLot::STATUS_QUARANTINE,
            MaterialLot::STATUS_REJECTED,
            MaterialLot::STATUS_EXPIRED,
            MaterialLot::STATUS_RECEIVED,
        ] as $blockedFrom) {
            $lot = MaterialLot::factory()->create([
                'tenant_id' => $this->tenant->id,
                'material_id' => $this->material->id,
                'status' => $blockedFrom,
                'quantity_received' => 20,
                'quantity_available' => 20,
            ]);

            $this->from(route('admin.material-lots.edit', $lot))
                ->put(route('admin.material-lots.update', $lot), [
                    'material_id' => $lot->material_id,
                    'lot_number' => $lot->lot_number,
                    'quantity_received' => 20,
                    'unit_of_measure' => $lot->unit_of_measure,
                    'received_at' => $lot->received_at->toDateString(),
                    'status' => MaterialLot::STATUS_RELEASED,
                ])
                ->assertSessionHasErrors('status');

            $this->assertSame($blockedFrom, $lot->fresh()->status);
        }

        // Actively stopped lot cannot change status via admin update either.
        $stopped = MaterialLot::factory()->create([
            'tenant_id' => $this->tenant->id,
            'material_id' => $this->material->id,
            'status' => MaterialLot::STATUS_RELEASED,
            'quantity_received' => 15,
            'quantity_available' => 15,
        ]);
        app(MaterialLotStopService::class)->stop($stopped, 'Stop lock', $this->admin);

        $this->from(route('admin.material-lots.edit', $stopped))
            ->put(route('admin.material-lots.update', $stopped), [
                'material_id' => $stopped->material_id,
                'lot_number' => $stopped->lot_number,
                'quantity_received' => 15,
                'unit_of_measure' => $stopped->unit_of_measure,
                'received_at' => $stopped->received_at->toDateString(),
                'status' => MaterialLot::STATUS_RELEASED,
            ])
            ->assertSessionHasErrors('status');
    }

    public function test_lot_stop_and_release_sync_lot_family_statuses_and_respect_overlapping_stops_and_holds(): void
    {
        $stopService = app(MaterialLotStopService::class);
        $wo = WorkOrder::factory()->create(['tenant_id' => $this->tenant->id]);
        $parentA = SerialUnit::factory()->create([
            'tenant_id' => $this->tenant->id,
            'work_order_id' => $wo->id,
            'serial_no' => 'FAM-SCRAP-1',
            'status' => SerialUnit::STATUS_SCRAPPED,
        ]);
        $parentB = SerialUnit::factory()->create([
            'tenant_id' => $this->tenant->id,
            'work_order_id' => $wo->id,
            'serial_no' => 'FAM-SCRAP-2',
            'status' => SerialUnit::STATUS_SCRAPPED,
        ]);

        $root = MaterialLot::factory()->create([
            'tenant_id' => $this->tenant->id,
            'material_id' => $this->material->id,
            'lot_number' => 'FAM-ROOT',
            'status' => MaterialLot::STATUS_RELEASED,
            'quantity_received' => 30,
            'quantity_available' => 20,
        ]);
        $recoveredConsumed = MaterialLot::factory()->create([
            'tenant_id' => $this->tenant->id,
            'material_id' => $this->material->id,
            'lot_number' => 'FAM-CHILD-A',
            'status' => MaterialLot::STATUS_CONSUMED,
            'quantity_received' => 10,
            'quantity_available' => 0,
        ]);
        $recoveredSibling = MaterialLot::factory()->create([
            'tenant_id' => $this->tenant->id,
            'material_id' => $this->material->id,
            'lot_number' => 'FAM-CHILD-B',
            'status' => MaterialLot::STATUS_RELEASED,
            'quantity_received' => 10,
            'quantity_available' => 10,
        ]);
        $unrelated = MaterialLot::factory()->create([
            'tenant_id' => $this->tenant->id,
            'material_id' => $this->material->id,
            'lot_number' => 'UNRELATED',
            'status' => MaterialLot::STATUS_RELEASED,
            'quantity_received' => 10,
            'quantity_available' => 10,
        ]);

        $binding1 = SerialUnitComponent::create([
            'tenant_id' => $this->tenant->id,
            'serial_unit_id' => $parentA->id,
            'identifier' => $root->lot_number,
            'material_lot_id' => $root->id,
            'material_id' => $this->material->id,
            'quantity' => 1,
            'bound_by_id' => $this->admin->id,
            'bound_at' => now(),
            'unbound_at' => now(),
            'unbound_by_id' => $this->admin->id,
        ]);
        DB::table('execution_component_recoveries')->insert([
            'binding_id' => $binding1->id,
            'approved_by' => $this->admin->id,
            'approval_reason' => 'Approved recovery',
            'approved_at' => now(),
            'removed_by' => $this->admin->id,
            'removed_at' => now(),
            'decided_by' => $this->admin->id,
            'decided_at' => now(),
            'decision' => 'released',
            'recovered_lot_id' => $recoveredConsumed->id,
        ]);

        $binding2 = SerialUnitComponent::create([
            'tenant_id' => $this->tenant->id,
            'serial_unit_id' => $parentB->id,
            'identifier' => $recoveredConsumed->lot_number,
            'material_lot_id' => $recoveredConsumed->id,
            'material_id' => $this->material->id,
            'quantity' => 1,
            'bound_by_id' => $this->admin->id,
            'bound_at' => now(),
            'unbound_at' => now(),
            'unbound_by_id' => $this->admin->id,
        ]);
        DB::table('execution_component_recoveries')->insert([
            'binding_id' => $binding2->id,
            'approved_by' => $this->admin->id,
            'approval_reason' => 'Approved second-hop recovery',
            'approved_at' => now(),
            'removed_by' => $this->admin->id,
            'removed_at' => now(),
            'decided_by' => $this->admin->id,
            'decided_at' => now(),
            'decision' => 'released',
            'recovered_lot_id' => $recoveredSibling->id,
        ]);

        // Stopping root stops entire lotFamily (multi-hop) and snapshots previous_status.
        $stop1Id = $stopService->stop($root, 'Containment #1', $this->admin);

        $this->assertSame(MaterialLot::STATUS_QUARANTINE, $root->fresh()->status);
        $this->assertSame(MaterialLot::STATUS_QUARANTINE, $recoveredConsumed->fresh()->status);
        $this->assertSame(MaterialLot::STATUS_QUARANTINE, $recoveredSibling->fresh()->status);
        $this->assertSame(MaterialLot::STATUS_RELEASED, $unrelated->fresh()->status);

        $stopLots = DB::table('execution_lot_stop_lots')
            ->where('stop_id', $stop1Id)
            ->pluck('previous_status', 'material_lot_id')
            ->all();
        $this->assertSame(MaterialLot::STATUS_RELEASED, $stopLots[$root->id]);
        $this->assertSame(MaterialLot::STATUS_CONSUMED, $stopLots[$recoveredConsumed->id]);
        $this->assertSame(MaterialLot::STATUS_RELEASED, $stopLots[$recoveredSibling->id]);

        // Second overlapping stop on recoveredConsumed.
        $stop2Id = $stopService->stop($recoveredConsumed->fresh(), 'Containment #2', $this->admin);
        $stop1 = DB::table('execution_lot_stops')->where('id', $stop1Id)->first();
        $stop2 = DB::table('execution_lot_stops')->where('id', $stop2Id)->first();

        // Also place a manual quality hold on recoveredSibling while stopped.
        app(MaterialHoldService::class)->hold($recoveredSibling->fresh(), 'Manual hold', $this->admin);

        // Releasing stop #1 leaves recoveredConsumed & recoveredSibling quarantined (still stopped by stop #2),
        // while releasing root which was only covered by stop #1.
        $stopService->release($root->fresh(), $stop1, 'Clear #1', $this->admin);
        $this->assertSame(MaterialLot::STATUS_RELEASED, $root->fresh()->status);
        $this->assertSame(MaterialLot::STATUS_QUARANTINE, $recoveredConsumed->fresh()->status);
        $this->assertSame(MaterialLot::STATUS_QUARANTINE, $recoveredSibling->fresh()->status);

        // Releasing stop #2 restores recoveredConsumed -> consumed,
        // and keeps recoveredSibling quarantined because of its manual hold.
        $stopService->release($recoveredConsumed->fresh(), $stop2, 'Clear #2', $this->admin);
        $this->assertSame(MaterialLot::STATUS_CONSUMED, $recoveredConsumed->fresh()->status);
        $this->assertSame(MaterialLot::STATUS_QUARANTINE, $recoveredSibling->fresh()->status);
    }

    public function test_material_hold_release_enforces_expiry_stop_sorted_hold_and_inspection_gates(): void
    {
        $holdService = app(MaterialHoldService::class);

        // 1. Expired lot cannot be released.
        $expired = MaterialLot::factory()->create([
            'tenant_id' => $this->tenant->id,
            'material_id' => $this->material->id,
            'status' => MaterialLot::STATUS_QUARANTINE,
            'expiry_date' => now()->subDay()->toDateString(),
            'held_at' => now(),
            'held_by_id' => $this->admin->id,
            'hold_reason' => 'Old stock',
        ]);
        $this->expectDomainException(fn () => $holdService->release($expired, $this->admin));

        // 2. Actively stopped lot cannot bypass stop workflow via MaterialHoldService::release.
        $stopped = MaterialLot::factory()->create([
            'tenant_id' => $this->tenant->id,
            'material_id' => $this->material->id,
            'status' => MaterialLot::STATUS_RELEASED,
        ]);
        app(MaterialLotStopService::class)->stop($stopped, 'Lot stop active', $this->admin);
        $holdService->hold($stopped->fresh(), 'Also manual', $this->admin);
        $this->expectDomainException(fn () => $holdService->release($stopped->fresh(), $this->admin));

        // 3. Pending inspection blocks release.
        $pendingInsp = Inspection::create([
            'tenant_id' => $this->tenant->id,
            'material_id' => $this->material->id,
            'lot_number' => 'HLD-PEND-1',
            'quantity_received' => 10,
            'inspector_id' => $this->admin->id,
            'started_at' => now(),
            'status' => Inspection::STATUS_PENDING,
        ]);
        $pendingLot = MaterialLot::factory()->create([
            'tenant_id' => $this->tenant->id,
            'material_id' => $this->material->id,
            'inspection_id' => $pendingInsp->id,
            'lot_number' => 'HLD-PEND-1',
            'status' => MaterialLot::STATUS_QUARANTINE,
            'held_at' => now(),
            'held_by_id' => $this->admin->id,
        ]);
        $this->expectDomainException(fn () => $holdService->release($pendingLot->fresh(), $this->admin));

        // 4. Failed inspection blocks release.
        $failedInsp = Inspection::create([
            'tenant_id' => $this->tenant->id,
            'material_id' => $this->material->id,
            'lot_number' => 'HLD-FAIL-1',
            'quantity_received' => 10,
            'inspector_id' => $this->admin->id,
            'started_at' => now(),
            'completed_at' => now(),
            'status' => Inspection::STATUS_FAIL,
        ]);
        $failedLot = MaterialLot::factory()->create([
            'tenant_id' => $this->tenant->id,
            'material_id' => $this->material->id,
            'inspection_id' => $failedInsp->id,
            'lot_number' => 'HLD-FAIL-1',
            'status' => MaterialLot::STATUS_QUARANTINE,
            'held_at' => now(),
            'held_by_id' => $this->admin->id,
        ]);
        $this->expectDomainException(fn () => $holdService->release($failedLot->fresh(), $this->admin));

        // 5. Conditional inspection without acceptance disposition blocks release.
        $conditionalInsp = Inspection::create([
            'tenant_id' => $this->tenant->id,
            'material_id' => $this->material->id,
            'lot_number' => 'HLD-COND-1',
            'quantity_received' => 10,
            'inspector_id' => $this->admin->id,
            'started_at' => now(),
            'completed_at' => now(),
            'status' => Inspection::STATUS_CONDITIONAL,
            'disposition' => Inspection::DISPOSITION_PENDING,
        ]);
        $conditionalLot = MaterialLot::factory()->create([
            'tenant_id' => $this->tenant->id,
            'material_id' => $this->material->id,
            'inspection_id' => $conditionalInsp->id,
            'lot_number' => 'HLD-COND-1',
            'status' => MaterialLot::STATUS_QUARANTINE,
            'held_at' => now(),
            'held_by_id' => $this->admin->id,
        ]);
        $this->expectDomainException(fn () => $holdService->release($conditionalLot->fresh(), $this->admin));

        // 6. Sorted-hold lot referenced in receiving_resolutions blocks release.
        $sortInsp = Inspection::create([
            'tenant_id' => $this->tenant->id,
            'material_id' => $this->material->id,
            'lot_number' => 'HLD-SORT-1',
            'quantity_received' => 20,
            'inspector_id' => $this->admin->id,
            'started_at' => now(),
            'completed_at' => now(),
            'status' => Inspection::STATUS_PASS,
        ]);
        $receipt = PurchaseReceipt::create([
            'tenant_id' => $this->tenant->id,
            'inspection_id' => $sortInsp->id,
            'supplier_code' => 'SUP-1',
            'delivery_no' => 'DLV-SORT-1',
            'delivery_line_no' => '1',
            'received_qty' => 20,
            'received_by_id' => $this->admin->id,
        ]);
        $sortedHoldLot = MaterialLot::factory()->create([
            'tenant_id' => $this->tenant->id,
            'material_id' => $this->material->id,
            'inspection_id' => $sortInsp->id,
            'lot_number' => 'HLD-SORT-1-H',
            'status' => MaterialLot::STATUS_QUARANTINE,
            'held_at' => now(),
            'held_by_id' => $this->admin->id,
        ]);
        DB::table('receiving_resolutions')->insert([
            'purchase_receipt_id' => $receipt->id,
            'accepted_qty' => 15,
            'held_qty' => 5,
            'deviation' => false,
            'reason' => 'Sorted bad portion',
            'quality_by' => $this->admin->id,
            'held_lot_id' => $sortedHoldLot->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->expectDomainException(fn () => $holdService->release($sortedHoldLot->fresh(), $this->admin));

        // 7. Linked PurchaseReceipt with unresolved intake_hold blocks release.
        $intakeInsp = Inspection::create([
            'tenant_id' => $this->tenant->id,
            'material_id' => $this->material->id,
            'lot_number' => 'HLD-INT-1',
            'quantity_received' => 10,
            'inspector_id' => $this->admin->id,
            'started_at' => now(),
            'completed_at' => now(),
            'status' => Inspection::STATUS_PASS,
            'disposition' => Inspection::DISPOSITION_ACCEPT,
            'disposition_decided_at' => now(),
        ]);
        PurchaseReceipt::create([
            'tenant_id' => $this->tenant->id,
            'inspection_id' => $intakeInsp->id,
            'supplier_code' => 'SUP-1',
            'delivery_no' => 'DLV-INT-1',
            'delivery_line_no' => '1',
            'received_qty' => 10,
            'received_by_id' => $this->admin->id,
            'intake_hold' => 'Missing COA document',
        ]);
        $intakeHoldLot = MaterialLot::factory()->create([
            'tenant_id' => $this->tenant->id,
            'material_id' => $this->material->id,
            'inspection_id' => $intakeInsp->id,
            'lot_number' => 'HLD-INT-1',
            'status' => MaterialLot::STATUS_QUARANTINE,
            'held_at' => now(),
            'held_by_id' => $this->admin->id,
        ]);
        $this->expectDomainException(fn () => $holdService->release($intakeHoldLot->fresh(), $this->admin));

        // 8. Non-expired lot with completed PASS inspection & no holds/stops releases cleanly.
        $passInsp = Inspection::create([
            'tenant_id' => $this->tenant->id,
            'material_id' => $this->material->id,
            'lot_number' => 'HLD-PASS-1',
            'quantity_received' => 10,
            'inspector_id' => $this->admin->id,
            'started_at' => now(),
            'completed_at' => now(),
            'status' => Inspection::STATUS_PASS,
            'disposition' => Inspection::DISPOSITION_ACCEPT,
            'disposition_decided_at' => now(),
        ]);
        $passLot = MaterialLot::factory()->create([
            'tenant_id' => $this->tenant->id,
            'material_id' => $this->material->id,
            'inspection_id' => $passInsp->id,
            'lot_number' => 'HLD-PASS-1',
            'status' => MaterialLot::STATUS_QUARANTINE,
            'expiry_date' => now()->addMonths(6)->toDateString(),
            'held_at' => now(),
            'held_by_id' => $this->admin->id,
            'hold_reason' => 'Routine check',
        ]);
        $released = $holdService->release($passLot->fresh(), $this->admin);
        $this->assertSame(MaterialLot::STATUS_RELEASED, $released->status);
        $this->assertNotNull($released->released_at);
    }

    public function test_lot_picking_excludes_and_rejects_expired_stopped_and_unreleased_lots(): void
    {
        $picking = app(LotPickingService::class);

        $expired = MaterialLot::factory()->create([
            'tenant_id' => $this->tenant->id,
            'material_id' => $this->material->id,
            'lot_number' => 'PICK-EXP',
            'status' => MaterialLot::STATUS_RELEASED,
            'quantity_available' => 50,
            'expiry_date' => now()->subDays(3)->toDateString(),
        ]);
        $quarantined = MaterialLot::factory()->create([
            'tenant_id' => $this->tenant->id,
            'material_id' => $this->material->id,
            'lot_number' => 'PICK-QUAR',
            'status' => MaterialLot::STATUS_QUARANTINE,
            'quantity_available' => 50,
            'expiry_date' => now()->addMonths(2)->toDateString(),
        ]);
        $valid = MaterialLot::factory()->create([
            'tenant_id' => $this->tenant->id,
            'material_id' => $this->material->id,
            'lot_number' => 'PICK-VALID',
            'status' => MaterialLot::STATUS_RELEASED,
            'quantity_available' => 20,
            'expiry_date' => now()->addMonths(3)->toDateString(),
        ]);

        $proposals = $picking->proposePicks($this->material, 10);
        $this->assertCount(1, $proposals['candidates']);
        $this->assertSame($valid->id, $proposals['candidates'][0]['id']);
        $this->assertCount(1, $proposals['proposed']);
        $this->assertSame($valid->id, $proposals['proposed'][0]['material_lot_id']);
        $this->assertSame(10.0, $proposals['proposed'][0]['picked_qty']);

        $wo = WorkOrder::factory()->create(['tenant_id' => $this->tenant->id]);
        $allocation = MaterialAllocation::factory()->create([
            'tenant_id' => $this->tenant->id,
            'work_order_id' => $wo->id,
            'material_id' => $this->material->id,
            'allocated_qty' => 10,
        ]);

        $this->expectDomainException(fn () => $picking->pickManualForAllocation($allocation, $this->material, 10, [
            ['material_lot_id' => $expired->id, 'picked_qty' => 10],
        ]));
        $this->expectDomainException(fn () => $picking->pickManualForAllocation($allocation, $this->material, 10, [
            ['material_lot_id' => $quarantined->id, 'picked_qty' => 10],
        ]));

        // Stopping valid lot excludes it from proposals and rejects both manual and auto picks.
        app(MaterialLotStopService::class)->stop($valid, 'Line hold', $this->admin);
        $this->assertCount(0, $picking->proposePicks($this->material, 5)['candidates']);
        $this->expectDomainException(fn () => $picking->pickManualForAllocation($allocation, $this->material, 5, [
            ['material_lot_id' => $valid->id, 'picked_qty' => 5],
        ]));
        $insufficientThrew = false;
        try {
            $picking->pickForAllocation($allocation, $this->material, 5);
        } catch (InsufficientStockException) {
            $insufficientThrew = true;
        }
        $this->assertTrue($insufficientThrew, 'Automatic pick should throw InsufficientStockException when remaining lot is stopped.');
    }

    public function test_serial_trace_bind_component_enforces_lot_usability_in_uncontrolled_and_controlled_paths(): void
    {
        $trace = app(SerialTraceService::class);
        $wo = WorkOrder::factory()->create(['tenant_id' => $this->tenant->id]);
        $unit = SerialUnit::factory()->create([
            'tenant_id' => $this->tenant->id,
            'work_order_id' => $wo->id,
            'serial_no' => 'PARENT-UNCTRL-1',
            'status' => SerialUnit::STATUS_IN_PRODUCTION,
        ]);

        // Uncontrolled path rejects received, quarantine, consumed, expired, and stopped lots.
        foreach ([
            'LOT-RCV' => ['status' => MaterialLot::STATUS_RECEIVED, 'qty' => 10, 'exp' => now()->addMonth()],
            'LOT-QR' => ['status' => MaterialLot::STATUS_QUARANTINE, 'qty' => 10, 'exp' => now()->addMonth()],
            'LOT-EXP' => ['status' => MaterialLot::STATUS_RELEASED, 'qty' => 10, 'exp' => now()->subDay()],
        ] as $lotNo => $spec) {
            MaterialLot::factory()->create([
                'tenant_id' => $this->tenant->id,
                'material_id' => $this->material->id,
                'lot_number' => $lotNo,
                'status' => $spec['status'],
                'quantity_available' => $spec['qty'],
                'expiry_date' => $spec['exp']->toDateString(),
            ]);

            $threw = false;
            try {
                $trace->bindComponent($unit, $lotNo, $this->admin);
            } catch (BindingException) {
                $threw = true;
            }
            $this->assertTrue($threw, "Uncontrolled bindComponent should reject {$lotNo}");
        }

        // Uncontrolled path allows valid released and consumed (allocated/issued) lots.
        $releasedLot = MaterialLot::factory()->create([
            'tenant_id' => $this->tenant->id,
            'material_id' => $this->material->id,
            'lot_number' => 'LOT-REL-OK',
            'status' => MaterialLot::STATUS_RELEASED,
            'quantity_available' => 10,
            'expiry_date' => now()->addMonths(3)->toDateString(),
        ]);
        $bound = $trace->bindComponent($unit, $releasedLot->lot_number, $this->admin);
        $this->assertSame($releasedLot->id, $bound->material_lot_id);

        $consumedLot = MaterialLot::factory()->create([
            'tenant_id' => $this->tenant->id,
            'material_id' => $this->material->id,
            'lot_number' => 'LOT-CONS',
            'status' => MaterialLot::STATUS_CONSUMED,
            'quantity_available' => 0,
            'expiry_date' => now()->addMonth()->toDateString(),
        ]);
        $boundConsumed = $trace->bindComponent($unit, $consumedLot->lot_number, $this->admin);
        $this->assertSame($consumedLot->id, $boundConsumed->material_lot_id);

        // Controlled path: setup minimal controlled release + card + signed transfer.
        $line = Line::factory()->create(['tenant_id' => $this->tenant->id]);
        $workstation = Workstation::factory()->create([
            'tenant_id' => $this->tenant->id,
            'line_id' => $line->id,
        ]);
        $this->admin->update(['workstation_id' => $workstation->id]);
        DB::table('execution_qualifications')->insert([
            'user_id' => $this->admin->id,
            'workstation_id' => $workstation->id,
            'assigned_by' => $this->admin->id,
            'approved_by' => $this->admin->id,
            'valid_until' => now()->addMonths(6)->toDateString(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $productType = ProductType::factory()->create(['tenant_id' => $this->tenant->id]);
        $revision = ProductRevision::factory()->create([
            'product_type_id' => $productType->id,
            'revision_code' => 'A',
        ]);
        $controlledWo = WorkOrder::factory()->create([
            'tenant_id' => $this->tenant->id,
            'product_type_id' => $productType->id,
            'line_id' => $line->id,
        ]);
        $releaseId = DB::table('execution_releases')->insertGetId([
            'work_order_id' => $controlledWo->id,
            'product_revision_id' => $revision->id,
            'version' => 1,
            'plan' => json_encode([
                'revision' => 'A',
                'steps' => [
                    [
                        'number' => 1,
                        'name' => 'Component Assembly',
                        'kind' => TemplateStep::KIND_PRODUCTION,
                        'station' => $workstation->id,
                        'critical' => false,
                        'requires' => [['material_id' => $this->material->id, 'bom_qty' => 1]],
                    ],
                ],
                'bom' => [['id' => $this->material->id, 'code' => $this->material->code, 'step' => 1, 'revision' => null, 'qty' => 2, 'unit' => 'pcs']],
                'fqc' => [],
            ]),
            'released_by' => $this->admin->id,
            'created_at' => now(),
        ]);
        $controlledWo->forceFill(['execution_release_id' => $releaseId])->saveQuietly();

        $batch = Batch::factory()->create([
            'work_order_id' => $controlledWo->id,
        ]);
        BatchStep::factory()->create([
            'batch_id' => $batch->id,
            'step_number' => 1,
            'workstation_id' => $workstation->id,
            'kind' => TemplateStep::KIND_PRODUCTION,
            'status' => BatchStep::STATUS_IN_PROGRESS,
        ]);
        $ctrlUnit = SerialUnit::factory()->create([
            'tenant_id' => $this->tenant->id,
            'work_order_id' => $controlledWo->id,
            'batch_id' => $batch->id,
            'serial_no' => 'CTRL-UNIT-1',
            'status' => SerialUnit::STATUS_IN_PRODUCTION,
        ]);
        DB::table('execution_cards')->insert([
            'work_order_id' => $controlledWo->id,
            'release_id' => $releaseId,
            'serial_unit_id' => $ctrlUnit->id,
            'batch_id' => $batch->id,
            'ordinal' => 1,
            'cycle' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Controlled path rejects expired consumed lot AND stopped lot.
        $ctrlExpired = MaterialLot::factory()->create([
            'tenant_id' => $this->tenant->id,
            'material_id' => $this->material->id,
            'lot_number' => 'CTRL-LOT-EXP',
            'status' => MaterialLot::STATUS_CONSUMED,
            'quantity_available' => 0,
            'expiry_date' => now()->subDay()->toDateString(),
        ]);
        $threwExpired = false;
        try {
            $trace->bindComponent($ctrlUnit, $ctrlExpired->lot_number, $this->admin, [
                'workstation_id' => $workstation->id,
                'quantity' => 1,
            ]);
        } catch (BindingException) {
            $threwExpired = true;
        }
        $this->assertTrue($threwExpired);

        // Controlled path allows a valid CONSUMED (warehouse-issued) lot with signed transfer,
        // while rejecting another CONSUMED lot that has an active quality stop.
        $ctrlConsumedValid = MaterialLot::factory()->create([
            'tenant_id' => $this->tenant->id,
            'material_id' => $this->material->id,
            'lot_number' => 'CTRL-LOT-CONS-OK',
            'status' => MaterialLot::STATUS_CONSUMED,
            'quantity_available' => 0,
            'expiry_date' => now()->addMonths(4)->toDateString(),
        ]);
        $wh = Warehouse::factory()->rawMaterial()->create(['tenant_id' => $this->tenant->id]);
        $stockDoc = StockDocument::create([
            'tenant_id' => $this->tenant->id,
            'document_no' => 'DOC-TR-1',
            'type' => 'issue',
            'status' => StockDocument::STATUS_POSTED,
            'warehouse_id' => $wh->id,
            'work_order_id' => $controlledWo->id,
            'created_by_id' => $this->admin->id,
        ]);
        DB::table('execution_transfers')->insert([
            'work_order_id' => $controlledWo->id,
            'release_id' => $releaseId,
            'material_lot_id' => $ctrlConsumedValid->id,
            'stock_document_id' => $stockDoc->id,
            'quantity' => 5,
            'returned_qty' => 0,
            'reference' => 'TR-CTRL-1',
            'issued_by' => $this->admin->id,
            'signed_by' => $this->admin->id,
            'signed_at' => now(),
            'created_at' => now(),
        ]);

        $ctrlBound = $trace->bindComponent($ctrlUnit, $ctrlConsumedValid->lot_number, $this->admin, [
            'workstation_id' => $workstation->id,
            'quantity' => 1,
        ], shiftSupport: true);
        $this->assertSame($ctrlConsumedValid->id, $ctrlBound->material_lot_id);

        $ctrlConsumedStopped = MaterialLot::factory()->create([
            'tenant_id' => $this->tenant->id,
            'material_id' => $this->material->id,
            'lot_number' => 'CTRL-LOT-CONS-STOP',
            'status' => MaterialLot::STATUS_CONSUMED,
            'quantity_available' => 0,
            'expiry_date' => now()->addMonths(4)->toDateString(),
        ]);
        $stockDoc2 = StockDocument::create([
            'tenant_id' => $this->tenant->id,
            'document_no' => 'DOC-TR-2',
            'type' => 'issue',
            'status' => StockDocument::STATUS_POSTED,
            'warehouse_id' => $wh->id,
            'work_order_id' => $controlledWo->id,
            'created_by_id' => $this->admin->id,
        ]);
        DB::table('execution_transfers')->insert([
            'work_order_id' => $controlledWo->id,
            'release_id' => $releaseId,
            'material_lot_id' => $ctrlConsumedStopped->id,
            'stock_document_id' => $stockDoc2->id,
            'quantity' => 5,
            'returned_qty' => 0,
            'reference' => 'TR-CTRL-2',
            'issued_by' => $this->admin->id,
            'signed_by' => $this->admin->id,
            'signed_at' => now(),
            'created_at' => now(),
        ]);
        app(MaterialLotStopService::class)->stop($ctrlConsumedStopped, 'Post-issue containment', $this->admin);
        $threwStopped = false;
        try {
            $trace->bindComponent($ctrlUnit, $ctrlConsumedStopped->lot_number, $this->admin, [
                'workstation_id' => $workstation->id,
                'quantity' => 1,
            ], shiftSupport: true);
        } catch (BindingException) {
            $threwStopped = true;
        }
        $this->assertTrue($threwStopped);
    }

    public function test_serial_trace_contains_fails_closed_above_depth_50_detects_preassembly_cycles_and_enforces_unique_active_parent(): void
    {
        $trace = app(SerialTraceService::class);
        $wo = WorkOrder::factory()->create(['tenant_id' => $this->tenant->id]);

        // 1. Chain of 52 units: U0 -> U1 -> ... -> U52. Attempting bindComponent(U52, U0) crosses depth 50 and throws fail-closed.
        $units = [];
        for ($i = 0; $i <= 52; $i++) {
            $units[$i] = SerialUnit::factory()->create([
                'tenant_id' => $this->tenant->id,
                'work_order_id' => $wo->id,
                'serial_no' => "CHAIN-{$i}",
                'status' => SerialUnit::STATUS_IN_PRODUCTION,
            ]);
        }
        for ($i = 0; $i < 52; $i++) {
            SerialUnitComponent::create([
                'tenant_id' => $this->tenant->id,
                'serial_unit_id' => $units[$i]->id,
                'identifier' => $units[$i + 1]->serial_no,
                'component_serial_unit_id' => $units[$i + 1]->id,
                'material_id' => $this->material->id,
                'quantity' => 1,
                'bound_by_id' => $this->admin->id,
                'bound_at' => now(),
            ]);
        }

        $depthThrew = false;
        try {
            $trace->bindComponent($units[52], $units[0]->serial_no, $this->admin);
        } catch (BindingException $e) {
            $depthThrew = str_contains($e->getMessage(), '50');
        }
        $this->assertTrue($depthThrew, 'bindComponent should throw BindingException fail-closed past depth 50');

        // 2. Partial unique index uq_active_component_parent blocks duplicate active parent at DB level,
        // and allows rebinding after unbound_at is populated.
        $p1 = SerialUnit::factory()->create(['tenant_id' => $this->tenant->id, 'work_order_id' => $wo->id, 'serial_no' => 'UQ-P1']);
        $p2 = SerialUnit::factory()->create(['tenant_id' => $this->tenant->id, 'work_order_id' => $wo->id, 'serial_no' => 'UQ-P2']);
        $child = SerialUnit::factory()->create(['tenant_id' => $this->tenant->id, 'work_order_id' => $wo->id, 'serial_no' => 'UQ-C1']);

        $firstBinding = SerialUnitComponent::create([
            'tenant_id' => $this->tenant->id,
            'serial_unit_id' => $p1->id,
            'identifier' => $child->serial_no,
            'component_serial_unit_id' => $child->id,
            'quantity' => 1,
            'bound_by_id' => $this->admin->id,
            'bound_at' => now(),
        ]);

        $dbRejected = false;
        try {
            DB::transaction(function () use ($p2, $child): void {
                DB::table('serial_unit_components')->insert([
                    'tenant_id' => $this->tenant->id,
                    'serial_unit_id' => $p2->id,
                    'identifier' => $child->serial_no,
                    'component_serial_unit_id' => $child->id,
                    'quantity' => 1,
                    'bound_by_id' => $this->admin->id,
                    'bound_at' => now(),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            });
        } catch (QueryException) {
            $dbRejected = true;
        }
        $this->assertTrue($dbRejected, 'uq_active_component_parent should block second active parent');

        $firstBinding->update(['unbound_at' => now(), 'unbound_by_id' => $this->admin->id]);
        $secondBinding = SerialUnitComponent::create([
            'tenant_id' => $this->tenant->id,
            'serial_unit_id' => $p2->id,
            'identifier' => $child->serial_no,
            'component_serial_unit_id' => $child->id,
            'quantity' => 1,
            'bound_by_id' => $this->admin->id,
            'bound_at' => now(),
        ]);
        $this->assertNotNull($secondBinding->id);

        // 3. Cross-table cycle detection spanning execution_preassembly_bindings + serial_unit_components.
        $line = Line::factory()->create(['tenant_id' => $this->tenant->id]);
        $workstation = Workstation::factory()->create(['tenant_id' => $this->tenant->id, 'line_id' => $line->id]);
        $wh = Warehouse::factory()->rawMaterial()->create(['tenant_id' => $this->tenant->id]);
        $loc = \App\Models\ReceivingLocation::create(['warehouse_id' => $wh->id, 'code' => 'PA-LOC', 'name' => 'PA', 'is_active' => true]);
        $pt = ProductType::factory()->create(['tenant_id' => $this->tenant->id]);
        $rev = ProductRevision::factory()->create(['product_type_id' => $pt->id, 'revision_code' => 'A']);
        $woPa = WorkOrder::factory()->create(['tenant_id' => $this->tenant->id, 'product_type_id' => $pt->id, 'line_id' => $line->id]);
        $relId = DB::table('execution_releases')->insertGetId([
            'work_order_id' => $woPa->id,
            'product_revision_id' => $rev->id,
            'version' => 1,
            'plan' => json_encode(['revision' => 'A', 'steps' => [], 'bom' => [], 'fqc' => []]),
            'created_at' => now(),
        ]);
        $batchPa = Batch::factory()->create(['work_order_id' => $woPa->id]);

        $unitOuter = SerialUnit::factory()->create(['tenant_id' => $this->tenant->id, 'serial_no' => 'PA-OUTER']);
        $unitMid = SerialUnit::factory()->create(['tenant_id' => $this->tenant->id, 'serial_no' => 'PA-MID']);
        $unitInner = SerialUnit::factory()->create(['tenant_id' => $this->tenant->id, 'serial_no' => 'PA-INNER']);

        // Direct link: unitMid -> unitInner
        SerialUnitComponent::create([
            'tenant_id' => $this->tenant->id,
            'serial_unit_id' => $unitMid->id,
            'identifier' => $unitInner->serial_no,
            'component_serial_unit_id' => $unitInner->id,
            'quantity' => 1,
            'bound_by_id' => $this->admin->id,
            'bound_at' => now(),
        ]);

        // Preassembly link: unitOuter contains unitMid (card(unitOuter) binds part(source_card=unitMid))
        $cardOuterId = DB::table('execution_cards')->insertGetId([
            'work_order_id' => $woPa->id,
            'release_id' => $relId,
            'serial_unit_id' => $unitOuter->id,
            'batch_id' => $batchPa->id,
            'ordinal' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $cardMidId = DB::table('execution_cards')->insertGetId([
            'work_order_id' => $woPa->id,
            'release_id' => $relId,
            'serial_unit_id' => $unitMid->id,
            'batch_id' => $batchPa->id,
            'ordinal' => 2,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $paBatchId = DB::table('execution_preassembly_batches')->insertGetId([
            'tenant_key' => $this->tenant->id,
            'request_id' => (string) \Illuminate\Support\Str::uuid(),
            'request_hash' => hash('sha256', 'pa-cycle'),
            'code' => 'PAB-CYCLE-1',
            'work_order_id' => $woPa->id,
            'release_id' => $relId,
            'product_revision_id' => $rev->id,
            'workstation_id' => $workstation->id,
            'location_id' => $loc->id,
            'planned_qty' => 1,
            'requires_quality' => false,
            'created_by' => $this->admin->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $paPartId = DB::table('execution_preassembly_parts')->insertGetId([
            'preassembly_batch_id' => $paBatchId,
            'source_card_id' => $cardMidId,
            'code' => 'PAP-1',
            'recorded_by' => $this->admin->id,
            'recorded_at' => now(),
        ]);
        $paResId = DB::table('execution_preassembly_reservations')->insertGetId([
            'preassembly_batch_id' => $paBatchId,
            'release_id' => $relId,
            'step_no' => 1,
            'feeder_key' => 'F1',
            'remaining_qty' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('execution_preassembly_bindings')->insert([
            'preassembly_part_id' => $paPartId,
            'reservation_id' => $paResId,
            'card_id' => $cardOuterId,
            'step_no' => 1,
            'feeder_key' => 'F1',
            'bound_by' => $this->admin->id,
            'workstation_id' => $workstation->id,
            'bound_at' => now(),
        ]);

        // Now unitOuter -> (preassembly) unitMid -> (direct) unitInner; binding unitOuter inside unitInner closes a cycle!
        $cycleThrew = false;
        try {
            $trace->bindComponent($unitInner, $unitOuter->serial_no, $this->admin);
        } catch (BindingException) {
            $cycleThrew = true;
        }
        $this->assertTrue($cycleThrew, 'Cross-table preassembly cycle should be blocked by SerialTraceService::bindComponent');
    }

    public function test_scrap_unit_flushes_collection_broadcaster_for_pallet(): void
    {
        $wo = WorkOrder::factory()->create(['tenant_id' => $this->tenant->id]);
        $pallet = Pallet::create([
            'tenant_id' => $this->tenant->id,
            'work_order_id' => $wo->id,
            'pallet_no' => 'PAL-FLUSH-1',
            'qty' => 1,
        ]);
        $unit = SerialUnit::factory()->create([
            'tenant_id' => $this->tenant->id,
            'work_order_id' => $wo->id,
            'pallet_id' => $pallet->id,
            'serial_no' => 'PACKED-SCRAP-1',
            'status' => SerialUnit::STATUS_COMPLETED,
        ]);

        Event::fake([CollectionChanged::class]);

        app(SerialTraceService::class)->scrapUnit($unit, $this->admin, 'Cosmetic defect');

        $this->assertSame(0, (int) $pallet->fresh()->qty);
        Event::assertDispatched(
            CollectionChanged::class,
            fn (CollectionChanged $event) => $event->collection === 'pallets'
        );
    }

    private function expectDomainException(callable $fn): void
    {
        $threw = false;
        try {
            $fn();
        } catch (DomainException) {
            $threw = true;
        }

        $this->assertTrue($threw, 'Expected DomainException was not thrown.');
    }

    private function expectGuardException(callable $fn): void
    {
        $threw = false;
        try {
            $fn();
        } catch (ValidationException|DomainException) {
            $threw = true;
        }

        $this->assertTrue($threw, 'Expected ValidationException or DomainException was not thrown.');
    }
}
