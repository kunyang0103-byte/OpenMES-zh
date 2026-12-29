<?php

namespace Tests\Feature\Api;

use App\Models\ExecutionBadPartCase;
use App\Models\SerialUnit;
use App\Services\Execution\Execution;
use App\Services\Execution\UnitQualityService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\StationExecutionFixture;
use Tests\TestCase;

class MesBadPartUpstreamHoldTest extends TestCase
{
    use StationExecutionFixture;

    private const PARTS = '/api/mes/v1/quality/bad-parts';

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_quality_opens_rework_before_removing_a_completed_assembly_once(bool $claimable): void
    {
        [$unit, $binding, $input] = $this->completedAssembly($claimable);
        $quality = $this->fixture['users']['quality'];
        $this->assertFalse(Execution::can($quality, Execution::OPERATE));
        if ($claimable) {
            $input['defect_reason'] = str_repeat('水泵壳体裂纹', 90);
        }
        $request = $input + ['operation' => (string) Str::uuid()];
        $case = $this->useFixtureRole('quality')->postJson(self::PARTS, $request)->assertCreated()
            ->assertJsonPath('data.removed_component_id', $binding->id)->assertJsonPath('data.step_no', 1)
            ->assertJsonPath('data.defect_reason', $input['defect_reason'])
            ->assertJsonPath('data.status', 'registered')->json('data');
        $card = Execution::card($unit);
        $this->assertSame(SerialUnit::STATUS_BLOCKED, $unit->refresh()->status);
        $this->assertSame(2, Execution::stepCycle($card, 1));
        $this->assertSame(2, $case['cycle']);
        $this->assertDatabaseHas('execution_reworks', [
            'id' => $case['rework_id'], 'card_id' => $card->id, 'target_step' => 1, 'test_step' => 2,
            'opened_by' => $quality->id, 'status' => 'open', 'claimed_by' => null,
        ]);
        $this->assertSame(2, Execution::holds($card)->sole()->step_no);
        $this->assertNotNull($binding->refresh()->unbound_at);
        $this->assertSame(mb_substr($input['defect_reason'], 0, 500), $binding->unbind_reason);
        $this->assertFalse($binding->restores_lot_quota);
        $this->assertSame($quality->id, $binding->unbound_by_id);
        $this->assertDatabaseHas('execution_component_recoveries', ['binding_id' => $binding->id, 'removed_by' => $quality->id, 'decision' => null]);
        $history = $unit->history()->reorder('id')->get();
        $events = $history->pluck('parameters.event');
        $this->assertSame(['serial_rework_open', 'component_unbound', 'bad_part_registered'], $events->take(-3)->values()->all());
        $this->assertSame($this->station->id, $history->firstWhere('parameters.event', 'component_unbound')->workstation_id);

        $this->postJson(self::PARTS, $request)->assertCreated()->assertJsonPath('data.id', $case['id']);
        $this->postJson(self::PARTS, $input)->assertUnprocessable()->assertJsonPath('errors.execution.0', '该拆回件已登记坏件单。');
        $this->assertDatabaseCount('execution_reworks', 1);
        $this->assertDatabaseCount('execution_bad_part_cases', 1);
        $this->assertDatabaseCount('execution_component_recoveries', 1);
        app(UnitQualityService::class)->claimRework($unit, $this->operator, $this->station->id, $unit->serial_no);
        $this->assertSame($this->operator->id, Execution::openRework($card)->claimed_by);
    }

    public function test_completed_step_requires_hold_matching_target_retest_station_and_quality_authority(): void
    {
        [$unit, $binding, $input] = $this->completedAssembly();
        $this->useFixtureRole('operator')->postJson(self::PARTS, $input)->assertForbidden();
        $this->asForeignUser(Execution::QUALITY)->postJson(self::PARTS, $input)->assertNotFound();
        $this->useFixtureRole('quality');
        foreach ([
            ['raise_hold' => false], ['retest_step_no' => null], ['retest_step_no' => 1], ['retest_step_no' => 99],
            ['step_no' => 2], ['station_id' => $this->fixture['stations'][1]->id],
        ] as $invalid) {
            $this->postJson(self::PARTS, $invalid + $input)->assertUnprocessable()->assertJsonValidationErrors('execution');
        }
        $this->station->update(['is_active' => false]);
        $this->postJson(self::PARTS, $input)->assertUnprocessable()->assertJsonPath('errors.execution.0', '工位未启用或不属于本工单产线。');
        $this->assertUnchanged($unit, $binding->id);
    }

    public function test_existing_rework_cannot_be_retargeted_or_claimed_by_registration(): void
    {
        [$unit, $binding, $input] = $this->completedAssembly();
        $this->useFixtureRole('quality');
        app(UnitQualityService::class)->openRework($unit, 2, 2, '复查测试工序', $this->fixture['users']['quality']);
        $card = Execution::card($unit);
        $original = Execution::openRework($card);
        $this->postJson(self::PARTS, $input)->assertUnprocessable()->assertJsonPath('errors.execution.0', '已开启返工单的返工或复检工序不一致。');
        $this->assertSame($original->id, Execution::openRework($card)->id);
        $this->assertNull(Execution::openRework($card)->claimed_by);
        $this->assertNull($binding->refresh()->unbound_at);
        $this->assertDatabaseCount('execution_bad_part_cases', 0);
    }

    public function test_case_write_failure_rolls_back_hold_cycle_removal_and_recovery_together(): void
    {
        [$unit, $binding, $input] = $this->completedAssembly(true);
        $historyCount = $unit->history()->count();
        ExecutionBadPartCase::creating(function (ExecutionBadPartCase $case) use ($unit, $binding) {
            $this->assertSame(Execution::openRework(Execution::card($unit))->id, $case->rework_id);
            $this->assertNotNull($binding->fresh()->unbound_at);
            $this->assertDatabaseHas('execution_component_recoveries', ['binding_id' => $binding->id]);
            throw ValidationException::withMessages(['execution' => '模拟坏件单写入失败。']);
        });
        $this->useFixtureRole('quality')->postJson(self::PARTS, $input)->assertUnprocessable()
            ->assertJsonPath('errors.execution.0', '模拟坏件单写入失败。');
        $this->assertSame($historyCount, $unit->history()->count());
        $this->assertUnchanged($unit, $binding->id);
    }

    private function completedAssembly(bool $claimable = false): array
    {
        $design = $this->assemblyDesign(nextSteps: [['station' => 1, 'actions' => [
            ['test', 'device_test', []], ['tested', 'finish_step', []],
        ]]], claimable: $claimable);
        [$unit, $lot] = $this->signedAssembly($design);
        $this->useFixtureRole('operator')->postJson("/api/mes/v1/orders/units/$unit->id/label-confirm",
            ['station_id' => $this->station->id, 'scan' => $unit->serial_no])->assertOk();
        $assembly = ['unit_id' => $unit->id, 'station_id' => $this->station->id, 'step' => 1];
        $this->postJson('/api/mes/v1/orders/execution/bind', $assembly + ['lot' => $lot->lot_number, 'quantity' => 1])->assertOk();
        $this->postJson('/api/mes/v1/orders/execution/finish', $assembly + ['checks' => []])->assertOk();
        $binding = $unit->components()->installed()->sole();
        $card = Execution::card($unit);
        $this->assertSame(2, Execution::nextStep($card, Execution::plan($card->release_id))['number']);

        return [$unit, $binding, [
            'serial_unit_id' => $unit->id, 'component_id' => $binding->id, 'defect_reason' => '水泵壳体裂纹',
            'raise_hold' => true, 'retest_step_no' => 2,
        ]];
    }

    private function assertUnchanged(SerialUnit $unit, int $bindingId): void
    {
        $card = Execution::card($unit);
        $this->assertSame(1, Execution::stepCycle($card, 1));
        $this->assertSame(SerialUnit::STATUS_IN_PRODUCTION, $unit->refresh()->status);
        $this->assertTrue(DB::table('execution_passes')->where(['card_id' => $card->id, 'step_no' => 1])
            ->whereNotNull('finished_at')->whereNull('invalidated_at')->exists());
        $this->assertSame($bindingId, $unit->components()->installed()->sole()->id);
        $this->assertNull(Execution::openRework($card));
        $this->assertFalse(Execution::holds($card)->exists());
        $this->assertDatabaseCount('execution_component_recoveries', 0);
        $this->assertDatabaseCount('execution_bad_part_cases', 0);
    }
}
