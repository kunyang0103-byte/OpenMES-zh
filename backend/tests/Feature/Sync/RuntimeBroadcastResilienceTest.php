<?php

namespace Tests\Feature\Sync;

use App\Events\CollectionChanged;
use App\Events\Machine\ShiftMonitorChanged;
use App\Events\OperatorLineChanged;
use App\Models\BatchStep;
use App\Models\Line;
use App\Models\MachineEvent;
use App\Models\WorkOrder;
use App\Models\Workstation;
use App\Sync\CollectionBroadcaster;
use Illuminate\Database\Events\TransactionCommitting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class RuntimeBroadcastResilienceTest extends TestCase
{
    use RefreshDatabase;

    public function test_reverb_sync_publish_has_bounded_connect_and_request_timeouts(): void
    {
        $options = config('broadcasting.connections.reverb.client_options');
        $this->assertSame(1.5, $options['connect_timeout']);
        $this->assertSame(3.0, $options['timeout']);
    }

    public function test_earlier_after_commit_writer_cannot_give_old_delta_a_higher_sequence(): void
    {
        $line = Line::factory()->create();
        $seen = [];
        Event::listen(CollectionChanged::class, function ($event) use (&$seen) {
            if ($event->collection === 'lines_all') {
                $seen[$event->row['name']] = $event->broadcastWith()['seq'];
            }
        });

        DB::transaction(function () use ($line, &$seen) {
            DB::afterCommit(fn () => $line->fresh()->update(['name' => 'later']));
            $line->update(['name' => 'first']);
            DB::transaction(fn () => $line->update(['name' => 'nested']));
            DB::beginTransaction();
            DB::transaction(fn () => $line->fresh()->update(['name' => 'rolled back']));
            DB::rollBack();
            $line->update(['name' => 'last']);
            $this->assertSame([], $seen);

            // RefreshDatabase wraps the test in an extra transaction, so
            // Laravel does not fire the physical commit event for this level.
            Event::dispatch(new TransactionCommitting(DB::connection()));
        });

        $this->assertSame(['later', 'first', 'nested', 'last'], array_keys($seen));
        $this->assertGreaterThan($seen['first'], $seen['nested']);
        $this->assertGreaterThan($seen['nested'], $seen['last']);
        $this->assertGreaterThan($seen['last'], $seen['later']);
        $this->assertGreaterThanOrEqual($seen['later'], CollectionBroadcaster::currentSequence());
    }

    public function test_sibling_rollback_keeps_outer_and_released_savepoint_notifications_once(): void
    {
        $lines = Line::factory()->count(3)->create();
        $stations = $lines->map(fn ($line) => Workstation::factory()->create(['line_id' => $line->id]));
        $orders = $lines->map(fn ($line) => WorkOrder::factory()->create(['line_id' => $line->id, 'produced_qty' => 0]));
        $nudge = function ($index, $count) use ($orders, $stations) {
            $orders[$index]->fresh()->update(['produced_qty' => $count]);
            MachineEvent::create([
                'workstation_id' => $stations[$index]->id,
                'event_timestamp' => now(),
                'event_type' => MachineEvent::TYPE_COUNTER,
            ]);
        };

        $lineIds = $stationIds = [];
        Event::listen(OperatorLineChanged::class, function ($event) use (&$lineIds) {
            $lineIds[] = $event->lineId;
        });
        Event::listen(ShiftMonitorChanged::class, function ($event) use (&$stationIds) {
            $stationIds[] = $event->workstationId;
        });

        DB::transaction(function () use ($nudge, &$lineIds, &$stationIds) {
            $nudge(0, 1);
            DB::transaction(fn () => $nudge(1, 1));
            DB::beginTransaction();
            DB::transaction(fn () => $nudge(2, 1));
            DB::rollBack();
            $nudge(0, 2);
            $nudge(1, 2);
            $this->assertSame([], $lineIds);
            $this->assertSame([], $stationIds);
        });

        $this->assertEqualsCanonicalizing($lines->take(2)->pluck('id')->all(), $lineIds);
        $this->assertEqualsCanonicalizing($stations->take(2)->pluck('id')->all(), $stationIds);
        DB::transaction(fn () => $nudge(2, 2));
        $this->assertSame($lines[2]->id, end($lineIds));
        $this->assertSame($stations[2]->id, end($stationIds));
    }

    public function test_rolled_back_station_move_does_not_erase_the_original_routing_or_notify_the_abandoned_line(): void
    {
        DB::table('system_settings')->updateOrInsert(['key' => 'workstation_routing_enabled'], ['value' => json_encode(true)]);
        $lines = Line::factory()->count(4)->create();
        $stations = $lines->map(fn ($line) => Workstation::factory()->create(['line_id' => $line->id]));
        $order = WorkOrder::factory()->create(['line_id' => $lines[0]->id, 'process_snapshot' => ['steps' => []]]);
        $step = BatchStep::factory()->create(['workstation_id' => $stations[1]->id]);
        $step->batch->update(['work_order_id' => $order->id]);
        $notified = [];
        Event::listen(OperatorLineChanged::class, function ($event) use (&$notified) {
            $notified[] = $event->lineId;
        });
        DB::transaction(function () use ($step, $stations) {
            $step->fresh()->update(['workstation_id' => $stations[2]->id]);
            DB::beginTransaction();
            $step->fresh()->update(['workstation_id' => $stations[3]->id]);
            DB::rollBack();
        });

        $this->assertEqualsCanonicalizing($lines->take(3)->pluck('id')->all(), $notified);
    }
}
