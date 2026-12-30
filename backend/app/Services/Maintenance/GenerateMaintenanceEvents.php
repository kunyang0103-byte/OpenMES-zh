<?php

namespace App\Services\Maintenance;

use App\Models\MaintenanceEvent;
use App\Models\MaintenanceSchedule;
use Illuminate\Support\Facades\DB;

class GenerateMaintenanceEvents
{
    /** Generate at most one occurrence per schedule in this sweep. */
    public function run(?int $scheduleId = null): int
    {
        $active = MaintenanceSchedule::where('is_active', true)
            ->when($scheduleId !== null, fn ($q) => $q->whereKey($scheduleId));
        $horizon = now()->addDays((int) (clone $active)->max('lead_time_days'));
        $created = 0;
        foreach ($active->where('next_due_at', '<=', $horizon)->lazyById(200) as $candidate) {
            if (! $candidate->isDue()) {
                continue;
            }

            $created += DB::transaction(function () use ($candidate): int {
                $schedule = MaintenanceSchedule::lockForUpdate()->find($candidate->id);
                if (! $schedule?->isDue() || ! $schedule->next_due_at->equalTo($candidate->next_due_at)) {
                    return 0;
                }

                // firstOrCreate uses a savepoint inside this transaction and recovers only
                // if the unique violation matches this exact occurrence. Other errors escape.
                $event = MaintenanceEvent::firstOrCreate([
                    'schedule_id' => $schedule->id,
                    'scheduled_at' => $schedule->next_due_at,
                ], [
                    'title' => $schedule->name,
                    'description' => $schedule->description,
                    'event_type' => $schedule->event_type,
                    'status' => MaintenanceEvent::STATUS_PENDING,
                    'tool_id' => $schedule->tool_id,
                    'line_id' => $schedule->line_id,
                    'workstation_id' => $schedule->workstation_id,
                    'assigned_to_id' => $schedule->assigned_to_id,
                    'cost_source_id' => $schedule->cost_source_id,
                ]);
                $schedule->advance();

                return (int) $event->wasRecentlyCreated;
            });
        }

        return $created;
    }
}
