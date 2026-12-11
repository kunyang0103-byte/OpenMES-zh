<?php

namespace Tests\Feature\Web\Admin;

use App\Models\Line;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Workstation;
use App\Services\Execution\Execution;
use App\Support\TabRegistry;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class LinePersonnelAssignmentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    public function test_quality_supervisor_and_operator_can_be_assigned_without_changing_permissions_or_certifying_their_workstation(): void
    {
        $admin = User::factory()->admin()->create();
        $line = Line::factory()->create();
        $station = Workstation::factory()->create(['line_id' => $line->id]);
        $secondStation = Workstation::factory()->create(['line_id' => $line->id]);
        $quality = User::factory()->supervisor()->create(['name' => 'Quality']);
        $quality->givePermissionTo([Execution::QUALITY, Execution::FINAL]);
        $operator = User::factory()->operator()->create(['name' => 'Assembly']);
        $rights = $quality->getAllPermissions()->pluck('name')->sort()->values()->all();
        $qualify = ['person_id' => $quality->id, 'station_id' => $station->id, 'expiry' => today()->addDay()->toDateString()];

        try {
            Execution::qualify($operator, $station->id, false);
            $this->fail('An operator outside the line was allowed to take station work.');
        } catch (ValidationException $error) {
            $this->assertSame(['操作人未分配至该工位所属产线或工位未启用。'], $error->errors()['execution']);
        }
        $this->actingAs($admin)->post('/operator/execution/qualify', $qualify)->assertSessionHasErrors('execution');
        $this->get(route('admin.lines.show', $line))->assertOk()->assertInertia(fn ($page) => $page
            ->where('availableOperators.0.id', $operator->id)->where('availableOperators.1.id', $quality->id)
            ->where('canManageLinePersonnel', true)->where('canAuthorizeWorkstations', true));

        foreach ([$quality, $operator] as $person) {
            $this->post(route('admin.lines.assign-operator', $line), ['user_id' => $person->id])
                ->assertRedirect(route('admin.lines.show', $line).'#operators')->assertSessionHas('success');
            $this->assertDatabaseHas('line_user', ['line_id' => $line->id, 'user_id' => $person->id]);
        }
        $this->assertSame(['Supervisor'], $quality->fresh()->getRoleNames()->all());
        $this->assertSame($rights, $quality->fresh()->getAllPermissions()->pluck('name')->sort()->values()->all());
        $this->assertFalse($operator->fresh()->can('create work orders'));
        $this->assertDatabaseCount('execution_qualifications', 0);
        Execution::qualify($operator, $station->id, false);
        Execution::qualify($operator, $secondStation->id, true);
        Execution::qualify($quality, $secondStation->id, true);

        $this->post('/operator/execution/qualify', $qualify)->assertSessionHasNoErrors();
        $permit = DB::table('execution_qualifications')->sole();
        $this->assertNull($permit->approved_by);
        Execution::qualify($quality, $station->id, true);
        $this->post('/operator/execution/certify', ['qualification_id' => $permit->id])->assertSessionHasErrors('execution');
        $this->actingAs($quality)->post('/operator/execution/certify', ['qualification_id' => $permit->id])->assertSessionHasErrors('execution');
        $reviewer = User::factory()->operator()->create()->givePermissionTo(Execution::ENGINEER);
        $this->actingAs($reviewer)->post('/operator/execution/certify', ['qualification_id' => $permit->id])->assertSessionHasNoErrors();
        Execution::qualify($quality, $station->id, true);
        $this->assertDatabaseHas('execution_qualifications', ['id' => $permit->id, 'approved_by' => $reviewer->id]);
    }

    public function test_role_only_supervisors_foreign_personnel_and_read_only_line_visitors_cannot_assign(): void
    {
        $company = Tenant::create(['name' => 'Plant company']);
        $other = Tenant::create(['name' => 'Other company']);
        $admin = User::factory()->admin()->create(['tenant_id' => $company->id]);
        $quality = User::factory()->supervisor()->create(['tenant_id' => $company->id])->givePermissionTo(Execution::FINAL);
        $supervisor = User::factory()->supervisor()->create(['tenant_id' => $company->id])->givePermissionTo(Execution::SUPERVISE);
        $foreign = User::factory()->supervisor()->create(['tenant_id' => $other->id])->givePermissionTo(Execution::FINAL);
        $visitor = User::factory()->operator()->create(['tenant_id' => $company->id])
            ->givePermissionTo(TabRegistry::permission('production'));
        $line = Line::factory()->create(['tenant_id' => $company->id]);
        $otherLine = Line::factory()->create(['tenant_id' => $other->id]);

        $this->actingAs($admin)->get(route('admin.lines.show', $line))->assertOk()->assertInertia(fn ($page) => $page
            ->count('availableOperators', 2)
            ->where('availableOperators', fn ($members) => collect($members)->pluck('id')->sort()->values()->all()
                === collect([$quality->id, $visitor->id])->sort()->values()->all()));
        $this->post(route('admin.lines.assign-operator', $line), ['user_id' => $supervisor->id])->assertSessionHas('error');
        $this->post(route('admin.lines.assign-operator', $line), ['user_id' => $foreign->id])->assertNotFound();
        $this->post(route('admin.lines.assign-operator', $otherLine), ['user_id' => $foreign->id])->assertNotFound();
        $this->actingAs($visitor)->get(route('admin.lines.show', $line))->assertOk()->assertInertia(fn ($page) => $page
            ->count('availableOperators', 0)->where('canManageLinePersonnel', false));
        $this->post(route('admin.lines.assign-operator', $line), ['user_id' => $quality->id])->assertForbidden();
        $this->delete(route('admin.lines.unassign-operator', [$line, $quality]))->assertForbidden();
        $this->assertDatabaseCount('line_user', 0);
    }
}
