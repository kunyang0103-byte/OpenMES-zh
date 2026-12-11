<?php

namespace Tests\Feature\WorkOrder;

use App\Enums\ChangeRequestStatus;
use App\Enums\ChangeRequestType;
use App\Enums\Contracts\TransitionContract;
use App\Enums\EngineeringDocumentLifecycle;
use App\Enums\PalletStatus;
use App\Enums\WorkOrderStatus;
use App\Enums\WorkOrderStopType;
use App\Models\Batch;
use App\Models\BatchStep;
use App\Models\EngineeringDocument;
use App\Models\ExecutionMaterialVoucher;
use App\Models\Issue;
use App\Models\Line;
use App\Models\Material;
use App\Models\MaterialAllocation;
use App\Models\MaterialType;
use App\Models\Pallet;
use App\Models\ProductRevision;
use App\Models\ProductType;
use App\Models\QualityControlTask;
use App\Models\QualityControlTrigger;
use App\Models\SerialUnit;
use App\Models\StockDocument;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WorkOrder;
use App\Models\WorkOrderChangeRequest;
use App\Models\WorkOrderStop;
use App\Services\Engineering\EngineeringDocumentService;
use App\Services\IssueService;
use App\Services\Lot\BatchReleaseService;
use App\Services\Material\MaterialAllocationService;
use App\Services\WorkOrder\BatchService;
use App\Services\WorkOrder\ChangeRequestService;
use App\Services\WorkOrder\MachineProductionService;
use App\Services\WorkOrder\WorkOrderService;
use App\Services\WorkOrder\WorkOrderStopService;
use App\Support\ProductionFlow;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class WorkOrderStateMachineInvariantTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $supervisor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\RolesAndPermissionsSeeder::class);

        $this->admin = User::factory()->create();
        $this->admin->assignRole('Admin');

        $this->supervisor = User::factory()->create();
        $this->supervisor->assignRole('Supervisor');
    }

    public function test_work_order_status_enum_enforces_exact_transition_matrix(): void
    {
        $this->assertInstanceOf(TransitionContract::class, WorkOrderStatus::Pending);

        $allowed = [
            WorkOrderStatus::Pending->value => [WorkOrderStatus::Accepted, WorkOrderStatus::Rejected, WorkOrderStatus::Cancelled],
            WorkOrderStatus::Accepted->value => [WorkOrderStatus::InProgress, WorkOrderStatus::ChangeHold, WorkOrderStatus::Rejected, WorkOrderStatus::Cancelled],
            WorkOrderStatus::InProgress->value => [WorkOrderStatus::Paused, WorkOrderStatus::Blocked, WorkOrderStatus::ChangeHold, WorkOrderStatus::Done, WorkOrderStatus::Cancelled],
            WorkOrderStatus::Paused->value => [WorkOrderStatus::InProgress, WorkOrderStatus::ChangeHold, WorkOrderStatus::Cancelled],
            WorkOrderStatus::Blocked->value => [WorkOrderStatus::InProgress, WorkOrderStatus::Paused, WorkOrderStatus::ChangeHold, WorkOrderStatus::Cancelled],
            WorkOrderStatus::ChangeHold->value => [WorkOrderStatus::InProgress, WorkOrderStatus::Accepted, WorkOrderStatus::Paused, WorkOrderStatus::Cancelled],
            WorkOrderStatus::Done->value => [WorkOrderStatus::InProgress],
            WorkOrderStatus::Rejected->value => [],
            WorkOrderStatus::Cancelled->value => [],
        ];

        foreach (WorkOrderStatus::cases() as $from) {
            $expected = $allowed[$from->value];
            foreach (WorkOrderStatus::cases() as $to) {
                $this->assertSame(
                    in_array($to, $expected, true),
                    $from->canTransitionTo($to),
                    "Unexpected transition result for {$from->value} -> {$to->value}",
                );
            }
        }

        $this->assertTrue(WorkOrderStatus::Done->isTerminal());
        $this->assertFalse(WorkOrderStatus::Done->isIrreversibleTerminal());
        $this->assertTrue(WorkOrderStatus::Rejected->isIrreversibleTerminal());
        $this->assertTrue(WorkOrderStatus::Cancelled->isIrreversibleTerminal());
    }

    public function test_rejected_and_cancelled_are_irreversible_both_on_model_and_via_api(): void
    {
        $rejected = WorkOrder::factory()->create(['status' => WorkOrder::STATUS_REJECTED]);
        $cancelled = WorkOrder::factory()->create(['status' => WorkOrder::STATUS_CANCELLED]);

        foreach ([$rejected, $cancelled] as $terminal) {
            $res = WorkOrderService::applyTransition($terminal, 'reopen');
            $this->assertFalse($res['ok']);

            $this->actingAs($this->supervisor, 'sanctum')
                ->postJson("/api/v1/work-orders/{$terminal->id}/reopen")
                ->assertStatus(422);

            try {
                $terminal->update(['status' => WorkOrder::STATUS_IN_PROGRESS]);
                $this->fail('Expected DomainException when mutating an irreversible terminal work order.');
            } catch (\DomainException) {
                $this->assertTrue(true);
            }
        }

        $this->assertSame(WorkOrder::STATUS_REJECTED, $rejected->fresh()->status);
        $this->assertSame(WorkOrder::STATUS_CANCELLED, $cancelled->fresh()->status);
    }

    public function test_done_reopen_succeeds_without_shipped_goods_and_fails_when_dispatched(): void
    {
        $cleanDone = WorkOrder::factory()->create([
            'status' => WorkOrder::STATUS_DONE,
            'completed_at' => now()->subHour(),
        ]);

        $this->actingAs($this->supervisor, 'sanctum')
            ->postJson("/api/v1/work-orders/{$cleanDone->id}/reopen")
            ->assertStatus(200);

        $this->assertSame(WorkOrder::STATUS_IN_PROGRESS, $cleanDone->fresh()->status);
        $this->assertNull($cleanDone->fresh()->completed_at);

        // 1) Closed (not shipped) pallet still allows reopen; once shipped, reopen is blocked
        $palletOrder = WorkOrder::factory()->create([
            'status' => WorkOrder::STATUS_DONE,
            'completed_at' => now(),
        ]);
        $pallet = Pallet::factory()->closed()->create([
            'work_order_id' => $palletOrder->id,
            'quality_status' => Pallet::QUALITY_PASS,
        ]);
        DB::table('pallets')->where('id', $pallet->id)->update([
            'status' => PalletStatus::Shipped->value,
            'shipped_at' => now(),
        ]);

        $this->assertFalse(WorkOrderService::applyTransition($palletOrder, 'reopen')['ok']);
        $this->actingAs($this->supervisor, 'sanctum')
            ->postJson("/api/v1/work-orders/{$palletOrder->id}/reopen")
            ->assertStatus(422);
        $this->assertSame(WorkOrder::STATUS_DONE, $palletOrder->fresh()->status);

        // 2) Shipped serial unit blocks reopen
        $serialOrder = WorkOrder::factory()->create(['status' => WorkOrder::STATUS_DONE]);
        SerialUnit::factory()->create([
            'work_order_id' => $serialOrder->id,
            'status' => SerialUnit::STATUS_SHIPPED,
            'shipped_at' => now(),
        ]);
        $this->assertFalse(WorkOrderService::applyTransition($serialOrder, 'reopen')['ok']);

        // 3) Posted product issue document blocks reopen
        $issueOrder = WorkOrder::factory()->create(['status' => WorkOrder::STATUS_DONE]);
        StockDocument::factory()->posted()->create([
            'type' => StockDocument::TYPE_PRODUCT_ISSUE,
            'warehouse_id' => Warehouse::factory()->finishedGoods(),
            'work_order_id' => $issueOrder->id,
        ]);
        $this->assertFalse(WorkOrderService::applyTransition($issueOrder, 'reopen')['ok']);
    }

    public function test_cancelling_work_order_returns_reserved_materials_and_closes_open_stops(): void
    {
        $materialType = MaterialType::create(['code' => 'RAW-SM', 'name' => 'Raw']);
        $material = Material::create([
            'code' => 'MAT-CANCEL-01',
            'name' => 'Cancel Return Material',
            'material_type_id' => $materialType->id,
            'unit_of_measure' => 'kg',
            'stock_quantity' => 500,
        ]);

        $wo = WorkOrder::factory()->create([
            'status' => WorkOrder::STATUS_IN_PROGRESS,
            'planned_qty' => 20,
            'process_snapshot' => [
                'bom' => [[
                    'material_id' => $material->id,
                    'material_code' => $material->code,
                    'material_name' => $material->name,
                    'unit_of_measure' => 'kg',
                    'quantity_per_unit' => 2.0,
                    'scrap_percentage' => 0,
                ]],
            ],
        ]);
        $batch = Batch::factory()->create([
            'work_order_id' => $wo->id,
            'target_qty' => 20,
            'status' => Batch::STATUS_IN_PROGRESS,
        ]);

        app(MaterialAllocationService::class)->allocateForBatch($batch, $this->admin);
        $this->assertEqualsWithDelta(460.0, (float) $material->fresh()->stock_quantity, 0.0001);

        $stop = WorkOrderStop::factory()->create([
            'work_order_id' => $wo->id,
            'stopped_by_id' => $this->supervisor->id,
        ]);

        $res = WorkOrderService::applyTransition($wo, 'cancel', actor: $this->supervisor);
        $this->assertTrue($res['ok']);
        $this->assertSame(WorkOrder::STATUS_CANCELLED, $wo->fresh()->status);
        $this->assertSame(Batch::STATUS_CANCELLED, $batch->fresh()->status);
        $this->assertEqualsWithDelta(500.0, (float) $material->fresh()->stock_quantity, 0.0001);
        $this->assertSame(
            MaterialAllocation::STATUS_RETURNED,
            MaterialAllocation::firstWhere('batch_id', $batch->id)->status,
        );
        $this->assertNotNull($stop->fresh()->resumed_at);
        $this->assertSame(WorkOrder::STATUS_CANCELLED, $stop->fresh()->resulting_status);

        // Standard controller/service cancel still refuses CHANGE_HOLD unless allowChangeHold is true.
        $held = WorkOrder::factory()->create(['status' => WorkOrder::STATUS_CHANGE_HOLD]);
        $this->assertFalse(WorkOrderService::applyTransition($held, 'cancel')['ok']);
        $this->assertTrue(WorkOrderService::applyTransition($held, 'cancel', allowChangeHold: true)['ok']);
        $this->assertSame(WorkOrder::STATUS_CANCELLED, $held->fresh()->status);
    }

    public function test_update_work_order_status_never_reverts_terminal_or_held_orders_to_pending(): void
    {
        $service = app(WorkOrderService::class);
        $protected = [
            WorkOrder::STATUS_CANCELLED,
            WorkOrder::STATUS_REJECTED,
            WorkOrder::STATUS_PAUSED,
            WorkOrder::STATUS_CHANGE_HOLD,
        ];

        foreach ($protected as $status) {
            $wo = WorkOrder::factory()->create(['status' => $status]);
            Batch::factory()->create([
                'work_order_id' => $wo->id,
                'status' => Batch::STATUS_PENDING,
            ]);

            $service->updateWorkOrderStatus($wo);
            $this->assertSame($status, $wo->fresh()->status);
        }
    }

    public function test_change_request_cancellation_handles_change_hold_and_execution_release_orders(): void
    {
        $changeService = app(ChangeRequestService::class);

        // 1) Whole-batch order on CHANGE_HOLD with an open stop cancels cleanly.
        $heldOrder = WorkOrder::factory()->create(['status' => WorkOrder::STATUS_CHANGE_HOLD]);
        $stop = WorkOrderStop::factory()->requiringChange()->create([
            'work_order_id' => $heldOrder->id,
            'stopped_by_id' => $this->supervisor->id,
        ]);
        $cr1 = WorkOrderChangeRequest::factory()->submitted()->create([
            'work_order_id' => $heldOrder->id,
            'type' => ChangeRequestType::Cancellation,
            'proposed' => [],
            'requested_by_id' => $this->supervisor->id,
        ]);

        $changeService->approve($cr1, $this->admin);
        $applied = $changeService->apply($cr1, $this->admin);

        $this->assertSame(ChangeRequestStatus::Applied, $applied->status);
        $this->assertSame(WorkOrder::STATUS_CANCELLED, $heldOrder->fresh()->status);
        $this->assertNotNull($stop->fresh()->resumed_at);
        $this->assertSame(WorkOrder::STATUS_CANCELLED, $stop->fresh()->resulting_status);

        // 2) Execution release order with 0 launched cards cancels cleanly & cancels unissued release vouchers.
        $productType = ProductType::factory()->create();
        $revision = ProductRevision::factory()->create(['product_type_id' => $productType->id]);

        $zeroLaunchedOrder = WorkOrder::factory()->create([
            'product_type_id' => $productType->id,
            'status' => WorkOrder::STATUS_CHANGE_HOLD,
            'planned_qty' => 4,
        ]);
        $releaseZeroId = DB::table('execution_releases')->insertGetId([
            'work_order_id' => $zeroLaunchedOrder->id,
            'product_revision_id' => $revision->id,
            'version' => 1,
            'plan' => json_encode(['qty' => 4]),
            'released_by' => $this->admin->id,
            'created_at' => now(),
        ]);
        DB::table('work_orders')->where('id', $zeroLaunchedOrder->id)->update(['execution_release_id' => $releaseZeroId]);
        $zeroBatch = Batch::factory()->create([
            'work_order_id' => $zeroLaunchedOrder->id,
            'target_qty' => 4,
            'status' => Batch::STATUS_PENDING,
        ]);
        $voucher = ExecutionMaterialVoucher::create([
            'tenant_id' => $zeroLaunchedOrder->tenant_id,
            'voucher_no' => 'MV-ZERO-001',
            'voucher_type' => ExecutionMaterialVoucher::AUTO_ON_RELEASE,
            'work_order_id' => $zeroLaunchedOrder->id,
            'execution_release_id' => $releaseZeroId,
            'status' => ExecutionMaterialVoucher::REQUESTED,
            'requested_by' => $this->admin->id,
            'requested_at' => now(),
        ]);

        $crZero = WorkOrderChangeRequest::factory()->submitted()->create([
            'work_order_id' => $zeroLaunchedOrder->id,
            'type' => ChangeRequestType::Cancellation,
            'proposed' => [],
            'requested_by_id' => $this->supervisor->id,
        ]);
        $changeService->approve($crZero, $this->admin);
        $changeService->apply($crZero, $this->admin);

        $this->assertSame(WorkOrder::STATUS_CANCELLED, $zeroLaunchedOrder->fresh()->status);
        $this->assertSame(0.0, (float) $zeroLaunchedOrder->fresh()->planned_qty);
        $this->assertSame(Batch::STATUS_CANCELLED, $zeroBatch->fresh()->status);
        $this->assertSame(ExecutionMaterialVoucher::CANCELLED, $voucher->fresh()->status);

        // 3) Execution release order with 1 started card shrinks planned_qty cleanly to launched count.
        $partialOrder = WorkOrder::factory()->create([
            'product_type_id' => $productType->id,
            'status' => WorkOrder::STATUS_CHANGE_HOLD,
            'planned_qty' => 3,
        ]);
        $releasePartialId = DB::table('execution_releases')->insertGetId([
            'work_order_id' => $partialOrder->id,
            'product_revision_id' => $revision->id,
            'version' => 1,
            'plan' => json_encode(['qty' => 3]),
            'released_by' => $this->admin->id,
            'created_at' => now(),
        ]);
        DB::table('work_orders')->where('id', $partialOrder->id)->update(['execution_release_id' => $releasePartialId]);
        $partialBatch = Batch::factory()->create([
            'work_order_id' => $partialOrder->id,
            'target_qty' => 3,
            'status' => Batch::STATUS_IN_PROGRESS,
        ]);
        $serialUnit = SerialUnit::factory()->create(['work_order_id' => $partialOrder->id]);
        DB::table('execution_cards')->insert([
            'work_order_id' => $partialOrder->id,
            'release_id' => $releasePartialId,
            'serial_unit_id' => $serialUnit->id,
            'batch_id' => $partialBatch->id,
            'ordinal' => 1,
            'cycle' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $partialStop = WorkOrderStop::factory()->requiringChange()->create([
            'work_order_id' => $partialOrder->id,
            'stopped_by_id' => $this->supervisor->id,
        ]);

        $crPartial = WorkOrderChangeRequest::factory()->submitted()->create([
            'work_order_id' => $partialOrder->id,
            'type' => ChangeRequestType::Cancellation,
            'proposed' => [],
            'requested_by_id' => $this->supervisor->id,
        ]);
        $changeService->approve($crPartial, $this->admin);
        $changeService->apply($crPartial, $this->admin);

        $this->assertSame(1.0, (float) $partialOrder->fresh()->planned_qty);
        $this->assertSame(1, (int) $partialBatch->fresh()->target_qty);
        $this->assertSame(WorkOrder::STATUS_IN_PROGRESS, $partialOrder->fresh()->status);
        $this->assertNotNull($partialStop->fresh()->resumed_at);
    }

    public function test_machine_production_service_refuses_paused_change_hold_and_blocked_orders(): void
    {
        $service = app(MachineProductionService::class);
        $line = Line::factory()->create();

        foreach ([WorkOrder::STATUS_PAUSED, WorkOrder::STATUS_CHANGE_HOLD, WorkOrder::STATUS_BLOCKED] as $status) {
            $wo = WorkOrder::factory()->create([
                'line_id' => $line->id,
                'status' => $status,
                'planned_qty' => 50,
                'produced_qty' => 5,
                'counting_source' => WorkOrder::COUNTING_MACHINE,
            ]);

            $this->assertFalse($service->recordGoodCount($wo, 2));
            $this->assertFalse($service->recordAbsoluteCount($wo, 10));
            $this->assertEqualsWithDelta(5.0, (float) $wo->fresh()->produced_qty, 0.0001);
            $this->assertSame($status, $wo->fresh()->status);
        }
    }

    public function test_batch_service_enforces_stop_and_qc_gates_in_whole_batch_mode(): void
    {
        ProductionFlow::set(ProductionFlow::WHOLE_BATCH);
        $batchService = app(BatchService::class);

        $heldOrder = WorkOrder::factory()->create(['status' => WorkOrder::STATUS_PAUSED]);
        $heldBatch = Batch::factory()->create([
            'work_order_id' => $heldOrder->id,
            'status' => Batch::STATUS_IN_PROGRESS,
        ]);
        $pendingStep = BatchStep::factory()->create([
            'batch_id' => $heldBatch->id,
            'status' => BatchStep::STATUS_PENDING,
        ]);
        $inProgressStep = BatchStep::factory()->create([
            'batch_id' => $heldBatch->id,
            'status' => BatchStep::STATUS_IN_PROGRESS,
        ]);

        foreach ([
            fn () => $batchService->startStep($pendingStep, $this->admin),
            fn () => $batchService->completeStep($inProgressStep, $this->admin),
            fn () => $batchService->skipStep($pendingStep, $this->admin, 'skip'),
            fn () => $batchService->chooseVariant($pendingStep, $this->admin),
        ] as $operation) {
            try {
                $operation();
                $this->fail('Expected DomainException when work order is PAUSED in whole_batch mode.');
            } catch (\DomainException) {
                $this->assertTrue(true);
            }
        }

        // Now IN_PROGRESS order, but with a blocking open QC task on the batch
        $qcOrder = WorkOrder::factory()->create(['status' => WorkOrder::STATUS_IN_PROGRESS]);
        $qcBatch = Batch::factory()->create([
            'work_order_id' => $qcOrder->id,
            'status' => Batch::STATUS_IN_PROGRESS,
        ]);
        $qcPendingStep = BatchStep::factory()->create([
            'batch_id' => $qcBatch->id,
            'status' => BatchStep::STATUS_PENDING,
        ]);
        $trigger = QualityControlTrigger::factory()->create(['is_blocking' => true]);
        QualityControlTask::factory()->create([
            'quality_control_trigger_id' => $trigger->id,
            'work_order_id' => $qcOrder->id,
            'batch_id' => $qcBatch->id,
            'status' => QualityControlTask::STATUS_DUE,
        ]);

        try {
            $batchService->startStep($qcPendingStep, $this->admin);
            $this->fail('Expected DomainException when blocking QC task is open in whole_batch mode.');
        } catch (\DomainException) {
            $this->assertTrue(true);
        }
    }

    public function test_paused_stop_upgrades_atomically_to_change_hold_and_db_enforces_single_open_stop(): void
    {
        $stopService = app(WorkOrderStopService::class);
        $wo = WorkOrder::factory()->create(['status' => WorkOrder::STATUS_IN_PROGRESS]);

        $pausedStop = $stopService->stop($wo, [
            'reason' => '设备调试停线',
            'type' => WorkOrderStopType::Operational->value,
        ], $this->supervisor);

        $this->assertSame(WorkOrder::STATUS_PAUSED, $wo->fresh()->status);

        $changeStop = $stopService->stop($wo->fresh(), [
            'reason' => '发现工艺变更需求',
            'type' => WorkOrderStopType::EngineeringChange->value,
            'requires_change' => true,
        ], $this->supervisor);

        $this->assertSame(WorkOrder::STATUS_CHANGE_HOLD, $wo->fresh()->status);
        $this->assertNotNull($pausedStop->fresh()->resumed_at);
        $this->assertSame(WorkOrder::STATUS_CHANGE_HOLD, $pausedStop->fresh()->resulting_status);
        $this->assertNull($changeStop->fresh()->resumed_at);
        $this->assertSame(1, WorkOrderStop::where('work_order_id', $wo->id)->whereNull('resumed_at')->count());

        $this->expectException(QueryException::class);
        WorkOrderStop::create([
            'work_order_id' => $wo->id,
            'type' => WorkOrderStopType::Operational,
            'reason' => '尝试写入第二个未闭环停线',
            'requires_change' => false,
            'stopped_by_id' => $this->supervisor->id,
            'stopped_at' => now(),
            'resumed_at' => null,
        ]);
    }

    public function test_lock_before_check_guards_engineering_doc_release_batch_release_cancel_and_issue_close(): void
    {
        // 1) EngineeringDocumentService blocks Obsolete -> Released
        $docService = app(EngineeringDocumentService::class);
        $doc = EngineeringDocument::factory()->create([
            'lifecycle_status' => EngineeringDocumentLifecycle::Draft,
        ]);
        $docService->obsolete($doc);
        $this->assertSame(EngineeringDocumentLifecycle::Obsolete, $doc->fresh()->lifecycle_status);

        try {
            $docService->release($doc, $this->admin);
            $this->fail('Expected ValidationException when releasing an obsolete engineering document.');
        } catch (ValidationException) {
            $this->assertSame(EngineeringDocumentLifecycle::Obsolete, $doc->fresh()->lifecycle_status);
        }

        // 2) BatchReleaseService re-reads locked DB state before releasing
        $releaseService = app(BatchReleaseService::class);
        $wo = WorkOrder::factory()->create(['status' => WorkOrder::STATUS_DONE]);
        $batch = Batch::factory()->create([
            'work_order_id' => $wo->id,
            'status' => Batch::STATUS_DONE,
            'released_at' => null,
        ]);
        $staleBatch = Batch::findOrFail($batch->id);
        DB::table('batches')->where('id', $batch->id)->update(['released_at' => now()]);

        try {
            $releaseService->release($staleBatch, $this->admin, Batch::RELEASE_FOR_PRODUCTION);
            $this->fail('Expected RuntimeException when stale batch model was already released in DB.');
        } catch (\RuntimeException) {
            $this->assertTrue(true);
        }

        // 3) BatchController::cancel() re-reads locked DB state before cancelling even given a stale model
        $staleCancelBatch = Batch::factory()->create([
            'work_order_id' => $wo->id,
            'status' => Batch::STATUS_PENDING,
        ]);
        $staleControllerCopy = Batch::findOrFail($staleCancelBatch->id);
        DB::table('batches')->where('id', $staleCancelBatch->id)->update(['status' => Batch::STATUS_DONE]);

        $this->actingAs($this->admin);
        $controllerResponse = app(\App\Http\Controllers\Api\V1\BatchController::class)->cancel($staleControllerCopy);
        $this->assertSame(422, $controllerResponse->getStatusCode());
        $this->assertSame(Batch::STATUS_DONE, $staleCancelBatch->fresh()->status);

        $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/batches/{$staleControllerCopy->id}/cancel")
            ->assertStatus(422);

        // 4) IssueService::closeIssue() re-reads locked DB state before closing
        $issue = Issue::factory()->create([
            'work_order_id' => $wo->id,
            'status' => Issue::STATUS_RESOLVED,
            'resolved_at' => now(),
        ]);
        $staleIssue = Issue::findOrFail($issue->id);
        DB::table('issues')->where('id', $issue->id)->update(['status' => Issue::STATUS_OPEN]);

        try {
            app(IssueService::class)->closeIssue($staleIssue);
            $this->fail('Expected InvalidArgumentException when stale issue model is no longer RESOLVED in DB.');
        } catch (\InvalidArgumentException) {
            $this->assertSame(Issue::STATUS_OPEN, $issue->fresh()->status);
        }
    }
}
