<?php

namespace Tests\Feature\Web\Operator;

use App\Models\Line;
use App\Models\Shift;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WorkOrder;
use App\Services\Execution\Execution;
use App\Services\Execution\ShiftSupport;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ShiftSupportTest extends TestCase
{
    use RefreshDatabase;

    private Line $line;

    private User $manager;

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->line = Line::factory()->create(['is_active' => true]);
        $this->manager = User::factory()->operator()->create()->givePermissionTo(Execution::SUPERVISE);
        $this->manager->lines()->attach($this->line);
        $this->member = User::factory()->operator()->create()->givePermissionTo(Execution::OPERATE);
        $this->travelTo(Carbon::parse('2026-12-04 01:00:00'));
        Shift::create(['line_id' => $this->line->id, 'name' => 'Night', 'start_time' => '22:00',
            'end_time' => '06:00', 'days_of_week' => [4], 'is_active' => true]);
    }

    private function grant(User $actor, ?int $lineId = null, ?int $memberId = null)
    {
        return $this->actingAs($actor)->post('/operator/shift-support', ['line_id' => $lineId ?? $this->line->id,
            'user_id' => $memberId ?? $this->member->id, 'reason' => 'late-shift capacity']);
    }

    public function test_support_is_scoped_to_a_line_and_expires_at_the_overnight_shift_boundary(): void
    {
        $this->grant($this->manager)->assertSessionHasNoErrors();
        $this->grant($this->manager)->assertSessionHasNoErrors();
        $this->assertDatabaseCount('execution_shift_support', 1);
        $this->assertDatabaseMissing('line_user', ['line_id' => $this->line->id, 'user_id' => $this->member->id]);
        $this->assertDatabaseMissing('execution_qualifications', ['user_id' => $this->member->id]);
        $grant = DB::table('execution_shift_support')->sole();
        $support = app(ShiftSupport::class);
        $this->assertTrue($support->expiresAt($grant)->equalTo(Carbon::parse('2026-12-04 06:00:00')));
        $this->actingAs($this->member)->get('/operator/select-line')->assertOk()
            ->assertInertia(fn ($page) => $page->where('lines.0.id', $this->line->id)->has('lines.0.support_expires_at'));
        $this->post('/operator/select-line', ['line_id' => $this->line->id])
            ->assertRedirect(route('operator.execution.index', ['line' => $this->line->id, 'workstation' => 'all']));
        $this->get('/operator/execution?line='.$this->line->id)->assertOk()
            ->assertInertia(fn ($page) => $page->where('line.id', $this->line->id)->has('operatorShiftSupportExpiry')
                ->where('operatorTabs.0.key', 'support-production'));

        $legacy = WorkOrder::factory()->create(['line_id' => $this->line->id]);
        $this->assertFalse($support->constrainOrders(WorkOrder::query(), $this->member)->whereKey($legacy->id)->exists());
        $this->travelTo(Carbon::parse('2026-12-04 06:00:00'));
        $this->assertFalse($support->allows($this->member, $this->line->id));
        $this->get('/operator/execution?line='.$this->line->id)->assertSessionMissing('selected_shift_support_line_id')
            ->assertSessionHas('warning');
        $this->post('/operator/select-line', ['line_id' => $this->line->id])->assertSessionHas('error');
    }

    public function test_grant_and_revoke_require_a_supervisor_for_the_target_line_and_company_member(): void
    {
        $otherLine = Line::factory()->create(['is_active' => true]);
        $foreign = User::factory()->operator()->create(['tenant_id' => Tenant::create(['name' => 'Other company'])->id])
            ->givePermissionTo(Execution::OPERATE);
        $this->grant($this->member)->assertForbidden();
        $this->grant($this->manager, $otherLine->id)->assertNotFound();
        $this->grant($this->manager, memberId: $foreign->id)->assertNotFound();
        $this->assertDatabaseCount('execution_shift_support', 0);

        $this->grant($this->manager)->assertSessionHasNoErrors();
        $id = DB::table('execution_shift_support')->value('id');
        $this->actingAs($this->member)->delete('/operator/shift-support/'.$id)->assertForbidden();
        $this->actingAs($this->manager)->delete('/operator/shift-support/'.$id)->assertSessionHasNoErrors();
        $this->assertFalse(app(ShiftSupport::class)->allows($this->member, $this->line->id));
        $this->assertDatabaseHas('execution_shift_support', ['id' => $id, 'revoked_by' => $this->manager->id]);
    }
}
