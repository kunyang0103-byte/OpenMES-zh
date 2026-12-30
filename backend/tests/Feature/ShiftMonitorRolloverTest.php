<?php

namespace Tests\Feature;

use App\Models\Line;
use App\Models\Shift;
use App\Models\User;
use App\Models\Workstation;
use App\Support\TimezoneRegistry;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ShiftMonitorRolloverTest extends TestCase
{
    use RefreshDatabase;

    public static function sections(): array
    {
        return [['Admin', 'admin'], ['Supervisor', 'supervisor']];
    }

    #[DataProvider('sections')]
    public function test_live_checks_resolve_each_shift_at_the_factory_clock(string $role, string $section): void
    {
        Role::findOrCreate($role, 'web');
        $user = User::factory()->create();
        $user->assignRole($role);
        $this->actingAs($user);

        $line = Line::factory()->create();
        $station = Workstation::factory()->create(['line_id' => $line->id]);
        $makeShift = fn (string $code, string $start, string $end) => Shift::create([
            'name' => $code, 'code' => $code, 'line_id' => $line->id, 'is_active' => true,
            'start_time' => $start, 'end_time' => $end, 'days_of_week' => [1, 2, 3, 4, 5, 6, 7],
        ]);
        $day = $makeShift('S1', '06:00:00', '18:00:00');
        $night = $makeShift('S2', '18:00:00', '06:00:00');
        $path = "/{$section}/shift-monitor";
        $query = '?workstation='.$station->id;

        try {
            foreach ([
                ['2026-12-31 17:59:59', $day, '2026-12-31'],
                ['2026-12-31 18:00:00', $night, '2026-12-31'],
                ['2027-01-01 00:00:00', $night, '2026-12-31'],
                ['2027-01-01 06:00:00', $day, '2027-01-01'],
            ] as [$time, $shift, $date]) {
                Carbon::setTestNow(Carbon::parse($time, TimezoneRegistry::current()));
                $this->getJson($path.'/check'.$query)->assertOk()
                    ->assertJsonPath('selected.shiftId', $shift->id)
                    ->assertJsonPath('selected.date', $date)
                    ->assertJsonPath('data.shift.isLive', true);
            }

            $history = $query.'&date=2026-12-31&shift='.$night->id;
            $this->getJson($path.'/check'.$history)->assertOk()
                ->assertJsonPath('selected.shiftId', $night->id)
                ->assertJsonPath('selected.date', '2026-12-31')
                ->assertJsonPath('data.shift.isLive', false);
            $this->getJson($path.'/check'.$query.'&date=invalid')->assertOk()
                ->assertJsonPath('selected.date', '2027-01-01');
            $this->withoutVite();
            $this->get($path.$query)->assertInertia(fn (AssertableInertia $page) => $page->where('followLive', true));
            $this->get($path.$history)->assertInertia(fn (AssertableInertia $page) => $page->where('followLive', false));
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_live_checks_require_an_authenticated_authorized_user(): void
    {
        $this->getJson('/supervisor/shift-monitor/check')->assertUnauthorized();
        Role::findOrCreate('Operator', 'web');
        $operator = User::factory()->create();
        $operator->assignRole('Operator');
        $this->actingAs($operator)->getJson('/supervisor/shift-monitor/check')->assertForbidden();
    }
}
