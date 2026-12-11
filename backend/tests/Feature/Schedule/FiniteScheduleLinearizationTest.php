<?php

namespace Tests\Feature\Schedule;

use App\Enums\ScheduledOperationStatus;
use App\Models\Batch;
use App\Models\BatchStep;
use App\Models\ChangeoverRule;
use App\Models\Issue;
use App\Models\IssueType;
use App\Models\Line;
use App\Models\Material;
use App\Models\MaterialAllocation;
use App\Models\ProductType;
use App\Models\QualityControlTask;
use App\Models\QualityControlTrigger;
use App\Models\ScheduledOperation;
use App\Models\ScheduleSimulation;
use App\Models\User;
use App\Models\Worker;
use App\Models\WorkOrder;
use App\Models\WorkstationType;
use App\Services\Schedule\Finite\FiniteScheduler;
use App\Services\Schedule\Finite\ScheduleSimulationService;
use App\Services\Schedule\SchedulePlannerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Schedule\Finite\SchedulesFixtures;
use Tests\TestCase;

/**
 * Linearization, transactional soundness, fingerprint completeness, and conflict
 * model verification for finite-capacity scheduling.
 */
class FiniteScheduleLinearizationTest extends TestCase
{
    use RefreshDatabase;
    use SchedulesFixtures;

    private User $user;

    private ScheduleSimulationService $simulations;

    private SchedulePlannerService $planner;

    private FiniteScheduler $scheduler;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSchedule();
        $this->user = User::factory()->create();
        $this->actingAs($this->user);
        $this->simulations = app(ScheduleSimulationService::class);
        $this->planner = app(SchedulePlannerService::class);
        $this->scheduler = app(FiniteScheduler::class);
    }

    private function forgetSkillsRelation(): void
    {
        $property = new \ReflectionProperty(\Illuminate\Database\Eloquent\Model::class, 'relationResolvers');
        $resolvers = $property->getValue();
        unset($resolvers[Worker::class]['skills']);
        $property->setValue(null, $resolvers);
    }

    private function recordWorkerSkills(): void
    {
        Schema::create('test_linearization_worker_skill', function ($table) {
            $table->foreignId('worker_id');
            $table->foreignId('skill_id');
        });
        Worker::resolveRelationUsing('skills', fn (Worker $w) => $w->belongsToMany(Line::class, 'test_linearization_worker_skill', 'worker_id', 'skill_id'));
        $this->beforeApplicationDestroyed(fn () => $this->forgetSkillsRelation());
    }

    // ── 1. apply() linearization and locking ────────────────────────────────

    public function test_apply_rechecks_draft_status_under_lock_and_refuses_stale_instance(): void
    {
        $line = $this->line();
        $this->order($line, [['estimated_duration_minutes' => 60]]);
        $draft = $this->simulations->generate($this->request(), $this->user);

        // Hold an in-memory stale model still marked as draft.
        $staleModel = ScheduleSimulation::findOrFail($draft->id);
        $this->assertTrue($staleModel->isDraft());

        $this->simulations->apply($draft, $this->user);
        $this->assertSame(ScheduleSimulation::STATUS_APPLIED, $draft->status);

        $this->expectException(\DomainException::class);
        $this->simulations->apply($staleModel, $this->user);
    }

    public function test_apply_checks_resource_conflicts_inside_lock_without_force_bypass(): void
    {
        $line = $this->line();
        $type = WorkstationType::factory()->create();
        $ws1 = $this->station($line, $type);
        $ws2 = $this->station($line, $type);

        // Two existing planned orders in SCOPE_ALL swap/move onto WS-1 and WS-2 concurrently.
        $first = $this->order($line, [['estimated_duration_minutes' => 120, 'workstation_type_id' => $type->id]], [
            'priority' => 1,
            'planned_start_at' => $this->at('2026-10-12 06:00'),
            'planned_end_at' => $this->at('2026-10-12 08:00'),
        ]);
        $second = $this->order($line, [['estimated_duration_minutes' => 60, 'workstation_type_id' => $type->id]], [
            'priority' => 9,
            'planned_start_at' => $this->at('2026-10-12 08:00'),
            'planned_end_at' => $this->at('2026-10-12 09:00'),
        ]);

        $draft = $this->simulations->generate($this->request(['scope' => 'all']), $this->user);
        $result = $this->simulations->apply($draft, $this->user);

        $this->assertSame(2, $result['applied']);
        $this->assertSame($ws1->id, ScheduledOperation::committed()->where('work_order_id', $second->id)->sole()->workstation_id);
        $this->assertSame($ws2->id, ScheduledOperation::committed()->where('work_order_id', $first->id)->sole()->workstation_id);
    }

    public function test_apply_rejects_resource_conflict_even_when_inputs_fingerprint_is_missing_and_rolls_back(): void
    {
        $line = $this->line();
        $type = WorkstationType::factory()->create();
        $station = $this->station($line, $type);

        $order = $this->order($line, [['estimated_duration_minutes' => 60, 'workstation_type_id' => $type->id]]);
        $draft = $this->simulations->generate($this->request(), $this->user);

        // Strip inputs_fingerprint (simulating a legacy draft) and introduce a conflicting external order.
        $summary = $draft->summary;
        unset($summary['inputs_fingerprint']);
        $draft->update(['summary' => $summary]);

        $blocker = $this->order($line, [['estimated_duration_minutes' => 60]], [
            'planned_start_at' => $this->at('2026-10-12 06:00'),
            'planned_end_at' => $this->at('2026-10-12 07:00'),
        ]);
        ScheduledOperation::create([
            'work_order_id' => $blocker->id,
            'step_number' => 10,
            'workstation_id' => $station->id,
            'line_id' => $line->id,
            'planned_start_at' => $this->at('2026-10-12 06:00'),
            'planned_end_at' => $this->at('2026-10-12 07:00'),
            'status' => ScheduledOperationStatus::Scheduled,
            'required_operators' => 1,
            'resource_source' => ScheduledOperation::SOURCE_AUTO,
        ]);

        try {
            $this->simulations->apply($draft, $this->user);
            $this->fail('Apply should have refused a conflicting placement.');
        } catch (\DomainException) {
            // expected
        }

        $this->assertTrue($draft->fresh()->isDraft());
        $this->assertNull($order->fresh()->planned_start_at);
        $this->assertSame(0, ScheduledOperation::committed()->where('work_order_id', $order->id)->count());
    }

    public function test_apply_rejects_intra_draft_resource_overlap_and_rolls_back(): void
    {
        $line = $this->line();
        $type = WorkstationType::factory()->create();
        $ws1 = $this->station($line, $type);
        $this->station($line, $type);

        $a = $this->order($line, [['estimated_duration_minutes' => 60, 'workstation_type_id' => $type->id]], ['priority' => 9]);
        $b = $this->order($line, [['estimated_duration_minutes' => 60, 'workstation_type_id' => $type->id]], ['priority' => 1]);
        $draft = $this->simulations->generate($this->request(), $this->user);

        // Corrupt the second draft operation onto WS-1 at the same time.
        $draft->operations()->where('work_order_id', $b->id)->update(['workstation_id' => $ws1->id]);

        try {
            $this->simulations->apply($draft, $this->user);
            $this->fail('Apply should have rejected overlapping draft operations.');
        } catch (\DomainException) {
            // expected
        }

        $this->assertTrue($draft->fresh()->isDraft());
        $this->assertNull($a->fresh()->planned_start_at);
        $this->assertNull($b->fresh()->planned_start_at);
        $this->assertSame(0, ScheduledOperation::committed()->count());
    }

    // ── 2. Fingerprint blind spots (QualityHolds, Material, ExtraPlacements) ─

    public function test_same_second_quality_hold_change_invalidates_inputs_fingerprint_and_draft(): void
    {
        $line = $this->line();
        $order = $this->order($line, [['estimated_duration_minutes' => 60]]);
        $draft = $this->simulations->generate($this->request(), $this->user);
        $beforeFp = $this->scheduler->inputsFingerprint([$order->id], $this->monday, $this->monday->copy()->addDays(14));

        // Same frozen second: create an open blocking QC task.
        $trigger = QualityControlTrigger::factory()->create(['name' => 'In-process gate', 'is_blocking' => true]);
        $task = QualityControlTask::factory()->create([
            'quality_control_trigger_id' => $trigger->id,
            'work_order_id' => $order->id,
            'line_id' => $line->id,
        ]);

        $afterFp = $this->scheduler->inputsFingerprint([$order->id], $this->monday, $this->monday->copy()->addDays(14));
        $this->assertNotSame($beforeFp, $afterFp);
        $this->assertSame('inputs', $this->simulations->staleReason($draft)['code']);

        try {
            $this->simulations->apply($draft, $this->user);
            $this->fail('Stale draft with new quality hold should not apply.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('changed after this schedule was generated', $e->getMessage());
        }

        // Also works for blocking issues and for resolving an existing hold.
        $task->update(['status' => QualityControlTask::STATUS_DONE, 'completed_at' => now()]);
        $issue = Issue::factory()->create([
            'work_order_id' => $order->id,
            'issue_type_id' => IssueType::factory()->create(['is_blocking' => true])->id,
            'title' => 'Crack',
            'blocks_work_order' => true,
        ]);
        $draft2 = $this->simulations->generate($this->request(), $this->user);
        $issue->update(['status' => Issue::STATUS_RESOLVED]);

        $this->assertSame('inputs', $this->simulations->staleReason($draft2)['code']);

        // When respectQuality=false, quality hold edits do not invalidate the draft.
        $draftIgnoreQuality = $this->simulations->generate($this->request(['respectQuality' => false]), $this->user);
        $issue->update(['status' => Issue::STATUS_OPEN]);
        $this->assertNull($this->simulations->staleReason($draftIgnoreQuality));
    }

    public function test_same_second_material_availability_change_invalidates_inputs_fingerprint_and_draft(): void
    {
        $line = $this->line();
        $material = Material::factory()->create(['stock_quantity' => 25]);
        $order = $this->order($line, [['estimated_duration_minutes' => 60]]);
        $order->update(['process_snapshot' => array_merge($order->process_snapshot, ['bom' => [[
            'material_id' => $material->id,
            'material_code' => $material->code,
            'quantity_per_unit' => 1,
            'scrap_percentage' => 0,
        ]]])]);

        $draft = $this->simulations->generate($this->request(), $this->user);
        $beforeFp = $this->scheduler->inputsFingerprint([$order->id], $this->monday, $this->monday->copy()->addDays(14));

        // Same frozen second: stock drops below requirement.
        $material->update(['stock_quantity' => 5]);

        $afterFp = $this->scheduler->inputsFingerprint([$order->id], $this->monday, $this->monday->copy()->addDays(14));
        $this->assertNotSame($beforeFp, $afterFp);
        $this->assertSame('inputs', $this->simulations->staleReason($draft)['code']);

        try {
            $this->simulations->apply($draft, $this->user);
            $this->fail('Stale draft after stock drop should not apply.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('changed after this schedule was generated', $e->getMessage());
        }

        // Allocations changing on a batch also invalidate the live material availability summary.
        $material->update(['stock_quantity' => 25]);
        $draft2 = $this->simulations->generate($this->request(), $this->user);
        $batch = Batch::create(['work_order_id' => $order->id, 'batch_number' => 1, 'target_qty' => 10, 'status' => Batch::STATUS_IN_PROGRESS]);
        MaterialAllocation::create([
            'batch_id' => $batch->id,
            'material_id' => $material->id,
            'work_order_id' => $order->id,
            'allocated_qty' => 10,
            'expected_qty' => 10,
            'status' => MaterialAllocation::STATUS_ALLOCATED,
            'allocated_by' => $this->user->id,
            'allocated_at' => now(),
        ]);
        $this->assertSame('inputs', $this->simulations->staleReason($draft2)['code']);

        // When respectMaterial=false, stock changes do not invalidate the draft.
        $draftIgnoreMaterial = $this->simulations->generate($this->request(['respectMaterial' => false]), $this->user);
        $material->update(['stock_quantity' => 0]);
        $this->assertNull($this->simulations->staleReason($draftIgnoreMaterial));
    }

    public function test_same_second_extra_placement_change_invalidates_inputs_fingerprint_and_draft(): void
    {
        $lineA = $this->line();
        $lineB = $this->line();
        $order = $this->order($lineA, [['estimated_duration_minutes' => 60]]);
        $other = $this->order($lineB, [['estimated_duration_minutes' => 60]], [
            'planned_start_at' => $this->at('2026-10-15 06:00'),
            'planned_end_at' => $this->at('2026-10-15 07:00'),
        ]);

        $draft = $this->simulations->generate($this->request(), $this->user);
        $beforeFp = $this->scheduler->inputsFingerprint([$order->id], $this->monday, $this->monday->copy()->addDays(14));

        // Same frozen second: add an extra coarse placement for $other onto $lineA.
        $placement = $other->extraPlacements()->create([
            'line_id' => $lineA->id,
            'due_date' => '2026-10-12',
            'shift_number' => 1,
        ]);

        $afterFp = $this->scheduler->inputsFingerprint([$order->id], $this->monday, $this->monday->copy()->addDays(14));
        $this->assertNotSame($beforeFp, $afterFp);
        $this->assertSame('inputs', $this->simulations->staleReason($draft)['code']);

        try {
            $this->simulations->apply($draft, $this->user);
            $this->fail('Stale draft after extra placement change should not apply.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('changed after this schedule was generated', $e->getMessage());
        }

        // Updating/removing an existing extra placement also invalidates.
        $draft2 = $this->simulations->generate($this->request(), $this->user);
        $placement->delete();
        $this->assertSame('inputs', $this->simulations->staleReason($draft2)['code']);
    }

    // ── 3. overrideWorkstation() crew/skill/placement validation ────────────

    public function test_override_workstation_validates_crew_and_shared_operator_pool(): void
    {
        $lineA = $this->line(['name' => 'Line A']);
        $lineB = $this->line(['name' => 'Line B']);
        $lineC = $this->line(['name' => 'Line C']);
        $type = WorkstationType::factory()->create();
        $wsA = $this->station($lineA, $type);
        $wsB = $this->station($lineB, $type);
        $wsC = $this->station($lineC, $type);

        // Line A: 2 workers.
        Worker::factory()->count(2)->create(['workstation_id' => $wsA->id]);

        // Line B: 1 private worker + 1 shared worker also assigned to Line C.
        $sharedWorker = Worker::factory()->create(['workstation_id' => $wsB->id, 'name' => 'Shared']);
        User::factory()->create(['worker_id' => $sharedWorker->id])->lines()->attach($lineC->id);
        Worker::factory()->create(['workstation_id' => $wsB->id, 'name' => 'PlainB']);

        // Line C books Shared from 06:00 to 07:00.
        $this->order($lineC, [[
            'estimated_duration_minutes' => 60,
            'workstation_id' => $wsC->id,
            'required_operators' => 1,
        ]], ['priority' => 10]);

        $twoPerson = $this->order($lineA, [[
            'estimated_duration_minutes' => 60,
            'workstation_type_id' => $type->id,
            'required_operators' => 2,
        ]], ['priority' => 5]);

        $draft = $this->simulations->generate($this->request(), $this->user);
        $opTwoPerson = $draft->operations()->where('work_order_id', $twoPerson->id)->sole();
        $this->assertSame($wsA->id, $opTwoPerson->workstation_id);
        $this->assertEquals($this->at('2026-10-12 06:00'), $opTwoPerson->planned_start_at);

        try {
            $this->simulations->overrideWorkstation($opTwoPerson, $wsB, $this->user);
            $this->fail('Override should have failed when shared operator is booked on Line C.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('workstation_id', $e->errors());
        }
    }

    public function test_override_workstation_validates_skill_matching_via_shared_pool(): void
    {
        $this->recordWorkerSkills();

        $lineA = $this->line(['name' => 'Line A']);
        $lineB = $this->line(['name' => 'Line B']);
        $type = WorkstationType::factory()->create();
        $wsA = $this->station($lineA, $type);
        $wsB1 = $this->station($lineB, $type);
        $wsB2 = $this->station($lineB, $type);

        $skillWelding = $this->line(['name' => 'Welding']);
        $skillGrinding = $this->line(['name' => 'Grinding']);

        $wA = Worker::factory()->create(['workstation_id' => $wsA->id, 'name' => 'WelderA']);
        $wA->skills()->attach([$skillWelding->id]);

        // On Line B, DualWorker holds BOTH Grinding and Welding; BackupB holds neither yet.
        $dualWorker = Worker::factory()->create(['workstation_id' => $wsB1->id, 'name' => 'DualB']);
        $dualWorker->skills()->attach([$skillWelding->id, $skillGrinding->id]);
        $backupB = Worker::factory()->create(['workstation_id' => $wsB2->id, 'name' => 'BackupB']);

        $this->order($lineB, [[
            'estimated_duration_minutes' => 60,
            'workstation_id' => $wsB1->id,
            'required_operators' => 1,
            'required_skill_ids' => [$skillGrinding->id],
        ]], ['priority' => 10]);

        $welding = $this->order($lineA, [[
            'estimated_duration_minutes' => 60,
            'workstation_type_id' => $type->id,
            'required_operators' => 1,
            'required_skill_ids' => [$skillWelding->id],
        ]], ['priority' => 5]);

        $draft = $this->simulations->generate($this->request(), $this->user);
        $opWelding = $draft->operations()->where('work_order_id', $welding->id)->sole();
        $this->assertSame($wsA->id, $opWelding->workstation_id);
        $this->assertEquals($this->at('2026-10-12 06:00'), $opWelding->planned_start_at);

        // On Line B during 06:00-07:00, DualB is the ONLY holder of Grinding and Welding.
        try {
            $this->simulations->overrideWorkstation($opWelding, $wsB2, $this->user);
            $this->fail('Override should have failed because the only qualified operator is booked on a concurrent skilled step.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('workstation_id', $e->errors());
        }

        // Once BackupB acquires Welding, DualB covers Grinding and BackupB covers Welding.
        $backupB->skills()->attach([$skillWelding->id]);
        $moved = $this->simulations->overrideWorkstation($opWelding, $wsB2, $this->user);
        $this->assertSame($wsB2->id, $moved->workstation_id);
        $this->assertSame($lineB->id, $moved->line_id);
    }

    public function test_override_workstation_respects_extra_placements_and_workforce_switch(): void
    {
        $lineA = $this->line();
        $lineB = $this->line();
        $type = WorkstationType::factory()->create();
        $wsA = $this->station($lineA, $type);
        $wsB = $this->station($lineB, $type);

        // Give Line B 0 operators (1 logistics worker doesn't count, 1 user with 0 workers on Line B? Use 1 active worker -> 1 cap).
        Worker::factory()->create(['workstation_id' => $wsB->id]);

        $order = $this->order($lineA, [[
            'estimated_duration_minutes' => 60,
            'workstation_type_id' => $type->id,
            'required_operators' => 2,
        ]]);
        $draftIgnore = $this->simulations->generate($this->request(['respectWorkforce' => false]), $this->user);
        $opIgnore = $draftIgnore->operations()->where('work_order_id', $order->id)->sole();
        $this->assertSame($wsA->id, $opIgnore->workstation_id);

        // When draft ignored workforce, overriding to Line B succeeds despite only 1 operator on Line B.
        $this->simulations->overrideWorkstation($opIgnore, $wsB, $this->user);
        $this->assertSame($wsB->id, $opIgnore->fresh()->workstation_id);

        // Now add an extra placement on Line B for Monday Shift 1 -> blocks overriding onto wsB even with respectWorkforce=false.
        $other = $this->order($lineA, [['estimated_duration_minutes' => 60]], [
            'planned_start_at' => $this->at('2026-10-14 06:00'),
            'planned_end_at' => $this->at('2026-10-14 07:00'),
        ]);
        $other->extraPlacements()->create([
            'line_id' => $lineB->id,
            'due_date' => '2026-10-12',
            'shift_number' => 1,
        ]);

        $draft2 = $this->simulations->generate($this->request(['workOrderIds' => [$order->id]]), $this->user);
        $op2 = $draft2->operations()->where('work_order_id', $order->id)->sole();
        $this->assertSame($wsA->id, $op2->workstation_id);

        $this->expectException(ValidationException::class);
        $this->simulations->overrideWorkstation($op2, $wsB, $this->user);
    }

    // ── 4. Cross-line committed ops & extra placements in conflict & booking ─

    public function test_minute_conflict_exists_accounts_for_cross_line_committed_ops_and_extra_placements(): void
    {
        $lineA = $this->line();
        $lineB = $this->line();
        $lineC = $this->line();
        $wsB = $this->station($lineB);

        // Order 1 has primary line A (06:00-10:00), step 10 on line A (06:00-07:00) and cross-line step 20 on line B (08:00-10:00).
        $order1 = $this->order($lineA, [['estimated_duration_minutes' => 60], ['estimated_duration_minutes' => 120]], [
            'planned_start_at' => $this->at('2026-10-12 06:00'),
            'planned_end_at' => $this->at('2026-10-12 10:00'),
        ]);
        ScheduledOperation::create([
            'work_order_id' => $order1->id,
            'step_number' => 10,
            'line_id' => $lineA->id,
            'planned_start_at' => $this->at('2026-10-12 06:00'),
            'planned_end_at' => $this->at('2026-10-12 07:00'),
            'status' => ScheduledOperationStatus::Scheduled,
            'required_operators' => 1,
            'resource_source' => ScheduledOperation::SOURCE_LINE,
        ]);
        ScheduledOperation::create([
            'work_order_id' => $order1->id,
            'step_number' => 20,
            'line_id' => $lineB->id,
            'workstation_id' => $wsB->id,
            'planned_start_at' => $this->at('2026-10-12 08:00'),
            'planned_end_at' => $this->at('2026-10-12 10:00'),
            'status' => ScheduledOperationStatus::Scheduled,
            'required_operators' => 1,
            'resource_source' => ScheduledOperation::SOURCE_FIXED,
        ]);

        // Order 1 also has an extra coarse placement on Line C for Tuesday Shift 1 (2026-10-13 06:00-14:00).
        $order1->extraPlacements()->create([
            'line_id' => $lineC->id,
            'due_date' => '2026-10-13',
            'shift_number' => 1,
        ]);

        $candidate = $this->order($lineB, [['estimated_duration_minutes' => 60]]);

        // Cross-line committed op on Line B at 08:30-09:30 conflicts, while Line A at 08:30-09:30 is free.
        $this->assertTrue($this->planner->minuteConflictExists($candidate, [$lineB->id], '2026-10-12 08:30:00', '2026-10-12 09:30:00'));
        $this->assertFalse($this->planner->minuteConflictExists($candidate, [$lineA->id], '2026-10-12 08:30:00', '2026-10-12 09:30:00'));

        // Extra placement on Line C at Tuesday 09:00-11:00 conflicts, while Tuesday 15:00-17:00 (outside Day shift) does not.
        $this->assertTrue($this->planner->minuteConflictExists($candidate, [$lineC->id], '2026-10-13 09:00:00', '2026-10-13 11:00:00'));
        $this->assertFalse($this->planner->minuteConflictExists($candidate, [$lineC->id], '2026-10-13 15:00:00', '2026-10-13 17:00:00'));
    }

    public function test_book_commitments_accounts_for_cross_line_committed_ops_and_extra_placements(): void
    {
        $lineA = $this->line();
        $lineB = $this->line();
        $lineC = $this->line();
        $wsB = $this->station($lineB);

        // External order: primary on Line A, cross-line committed op on wsB (Mon 06:00-08:00),
        // and extra placement on Line C (Mon Shift 1: 06:00-14:00).
        $external = $this->order($lineA, [['estimated_duration_minutes' => 120]], [
            'planned_start_at' => $this->at('2026-10-12 06:00'),
            'planned_end_at' => $this->at('2026-10-12 08:00'),
        ]);
        ScheduledOperation::create([
            'work_order_id' => $external->id,
            'step_number' => 10,
            'line_id' => $lineB->id,
            'workstation_id' => $wsB->id,
            'planned_start_at' => $this->at('2026-10-12 06:00'),
            'planned_end_at' => $this->at('2026-10-12 08:00'),
            'status' => ScheduledOperationStatus::Scheduled,
            'required_operators' => 1,
            'resource_source' => ScheduledOperation::SOURCE_FIXED,
        ]);
        $external->extraPlacements()->create([
            'line_id' => $lineC->id,
            'due_date' => '2026-10-12',
            'shift_number' => 1,
        ]);

        $onB = $this->order($lineB, [['estimated_duration_minutes' => 60, 'workstation_id' => $wsB->id]]);
        $onC = $this->order($lineC, [['estimated_duration_minutes' => 60]]);

        $result = $this->schedule();

        // Wait for cross-line op on wsB (until 08:00) and extra placement on Line C (until Tuesday 06:00).
        $this->assertEquals($this->at('2026-10-12 08:00'), $this->opsFor($result, $onB)[0]['planned_start_at']);
        $this->assertEquals($this->at('2026-10-13 06:00'), $this->opsFor($result, $onC)[0]['planned_start_at']);
    }

    // ── 5. pinRunning() shift-calendar elapsed & conflictEnd across candidates

    public function test_pin_running_computes_shift_calendar_elapsed_minutes_over_weekend(): void
    {
        $line = $this->line();
        // Shift is Mon-Fri 06:00-14:00. Started Friday 2026-10-09 13:00 (60 working mins before weekend).
        $order = $this->order($line, [['estimated_duration_minutes' => 120]], ['status' => WorkOrder::STATUS_IN_PROGRESS]);
        $batch = Batch::create(['work_order_id' => $order->id, 'batch_number' => 1, 'target_qty' => 10, 'status' => Batch::STATUS_IN_PROGRESS]);
        BatchStep::create([
            'batch_id' => $batch->id,
            'step_number' => 10,
            'name' => 'Step 1',
            'status' => BatchStep::STATUS_IN_PROGRESS,
            'started_at' => $this->at('2026-10-09 13:00'),
        ]);

        $op = $this->opsFor($this->schedule(), $order)[0];

        // 120 - 60 = 60 min remaining (not 0 from raw wall-clock 3900 mins!).
        $this->assertSame(60, $op['duration_minutes']);
        $this->assertEquals($this->at('2026-10-12 06:00'), $op['planned_start_at']);
        $this->assertEquals($this->at('2026-10-12 07:00'), $op['planned_end_at']);
    }

    public function test_pin_running_checks_conflict_end_across_candidates(): void
    {
        $line = $this->line();
        $type = WorkstationType::factory()->create();
        $ws1 = $this->station($line, $type);
        $ws2 = $this->station($line, $type);

        // External committed op occupies ws1 ($candidates[0]) from 06:00 to 08:00.
        $blocker = $this->order($line, [['estimated_duration_minutes' => 120]], [
            'planned_start_at' => $this->at('2026-10-12 06:00'),
            'planned_end_at' => $this->at('2026-10-12 08:00'),
        ]);
        ScheduledOperation::create([
            'work_order_id' => $blocker->id,
            'step_number' => 10,
            'line_id' => $line->id,
            'workstation_id' => $ws1->id,
            'planned_start_at' => $this->at('2026-10-12 06:00'),
            'planned_end_at' => $this->at('2026-10-12 08:00'),
            'status' => ScheduledOperationStatus::Scheduled,
            'required_operators' => 1,
            'resource_source' => ScheduledOperation::SOURCE_FIXED,
        ]);

        $running = $this->order($line, [['estimated_duration_minutes' => 60, 'workstation_type_id' => $type->id]], [
            'status' => WorkOrder::STATUS_IN_PROGRESS,
        ]);
        $batch = Batch::create(['work_order_id' => $running->id, 'batch_number' => 1, 'target_qty' => 10, 'status' => Batch::STATUS_IN_PROGRESS]);
        BatchStep::create([
            'batch_id' => $batch->id,
            'step_number' => 10,
            'name' => 'Step 1',
            'status' => BatchStep::STATUS_IN_PROGRESS,
            'workstation_type_id' => $type->id,
            'started_at' => $this->at('2026-10-12 06:00'),
        ]);

        $op = $this->opsFor($this->schedule(), $running)[0];

        // Must pick free ws2 at 06:00-07:00 rather than double-booking ws1.
        $this->assertSame($ws2->id, $op['workstation_id']);
        $this->assertEquals($this->at('2026-10-12 06:00'), $op['planned_start_at']);
        $this->assertEquals($this->at('2026-10-12 07:00'), $op['planned_end_at']);

        // When ws2 is also occupied until 07:30, advance past conflictEnd instead of overlapping.
        $blocker2 = $this->order($line, [['estimated_duration_minutes' => 90]], [
            'planned_start_at' => $this->at('2026-10-12 06:00'),
            'planned_end_at' => $this->at('2026-10-12 07:30'),
        ]);
        ScheduledOperation::create([
            'work_order_id' => $blocker2->id,
            'step_number' => 10,
            'line_id' => $line->id,
            'workstation_id' => $ws2->id,
            'planned_start_at' => $this->at('2026-10-12 06:00'),
            'planned_end_at' => $this->at('2026-10-12 07:30'),
            'status' => ScheduledOperationStatus::Scheduled,
            'required_operators' => 1,
            'resource_source' => ScheduledOperation::SOURCE_FIXED,
        ]);

        $op2 = $this->opsFor($this->schedule(), $running)[0];
        $this->assertSame($ws2->id, $op2['workstation_id']);
        $this->assertEquals($this->at('2026-10-12 07:30'), $op2['planned_start_at']);
        $this->assertEquals($this->at('2026-10-12 08:30'), $op2['planned_end_at']);
    }

    // ── 6. findSlot() changeover check for externally committed successor ───

    public function test_find_slot_checks_changeover_against_externally_committed_successor(): void
    {
        $line = $this->line();
        $type = WorkstationType::factory()->create();
        $station = $this->station($line, $type);
        $catA = ProductType::factory()->create(['category' => 'A']);
        $catB = ProductType::factory()->create(['category' => 'B']);

        ChangeoverRule::factory()->create(['from_value' => 'A', 'to_value' => 'B', 'setup_minutes' => 30]);

        // Externally committed job of category B sitting 08:00-09:00 on $station with 10 min setup reserved.
        $committedB = $this->order($line, [['setup_time_minutes' => 10, 'run_time_per_unit_minutes' => 5, 'workstation_id' => $station->id]], [
            'product_type_id' => $catB->id,
            'planned_start_at' => $this->at('2026-10-12 08:00'),
            'planned_end_at' => $this->at('2026-10-12 09:00'),
        ]);
        $committedOp = ScheduledOperation::create([
            'work_order_id' => $committedB->id,
            'step_number' => 10,
            'line_id' => $line->id,
            'workstation_id' => $station->id,
            'workstation_type_id' => $type->id,
            'setup_minutes' => 10,
            'planned_start_at' => $this->at('2026-10-12 08:00'),
            'planned_end_at' => $this->at('2026-10-12 09:00'),
            'status' => ScheduledOperationStatus::Scheduled,
            'required_operators' => 1,
            'resource_source' => ScheduledOperation::SOURCE_FIXED,
        ]);

        // New job A (30 min) would fit in the 06:00-08:00 gap, EXCEPT inserting A before B
        // lengthens B's changeover from 10 to 30 min -> must be placed after B (at 09:00).
        $jobA = $this->order($line, [['estimated_duration_minutes' => 30, 'workstation_id' => $station->id]], [
            'product_type_id' => $catA->id,
        ]);

        $opA = $this->opsFor($this->schedule(), $jobA)[0];
        $this->assertEquals($this->at('2026-10-12 09:00'), $opA['planned_start_at']);

        // When committed B already reserved >= 30 min setup, the 06:00 gap IS usable.
        $committedOp->update(['setup_minutes' => 30]);
        $opAAllowed = $this->opsFor($this->schedule(), $jobA)[0];
        $this->assertEquals($this->at('2026-10-12 06:00'), $opAAllowed['planned_start_at']);
    }
}
