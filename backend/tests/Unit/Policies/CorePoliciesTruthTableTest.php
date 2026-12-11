<?php

namespace Tests\Unit\Policies;

use App\Models\Attachment;
use App\Models\Batch;
use App\Models\Issue;
use App\Models\Line;
use App\Models\Shipment;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\WorkOrderChangeRequest;
use App\Services\Execution\Execution;
use App\Support\InspectionPermissions;
use App\Support\TabRegistry;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CorePoliciesTruthTableTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        Role::findOrCreate('Warehouse Manager', 'web');
    }

    /**
     * @return array{0: ?Tenant, 1: ?Tenant}
     */
    private function resolveTenants(string $tenantScope): array
    {
        return match ($tenantScope) {
            'standalone' => [null, null],
            'same_tenant' => ($t = Tenant::factory()->create()) ? [$t, $t] : [null, null],
            'cross_tenant' => [Tenant::factory()->create(), Tenant::factory()->create()],
            'tenant_vs_standalone' => [Tenant::factory()->create(), null],
            'standalone_vs_tenant' => [null, Tenant::factory()->create()],
        };
    }

    /**
     * @param  list<string>  $permissions
     */
    private function makeActor(
        ?string $role,
        ?Tenant $tenant,
        array $permissions = [],
        bool $workstationAccount = false,
    ): User {
        $user = User::factory()->create([
            'tenant_id' => $tenant?->id,
            'account_type' => $workstationAccount ? 'workstation' : 'user',
        ]);

        if ($role !== null) {
            $user->assignRole($role);
        }

        if ($permissions !== []) {
            $user->givePermissionTo($permissions);
        }

        return $user;
    }

    /**
     * @return array<string, array{
     *   role: ?string,
     *   tenantScope: string,
     *   assignedToLine: bool,
     *   permissions: list<string>,
     *   expected: array<string, bool>
     * }>
     */
    public static function workOrderTruthTable(): array
    {
        return [
            'admin same tenant' => [
                'role' => 'Admin',
                'tenantScope' => 'same_tenant',
                'assignedToLine' => false,
                'permissions' => [],
                'expected' => [
                    'viewAny' => true,
                    'view' => true,
                    'create' => true,
                    'update' => true,
                    'delete' => true,
                    'restore' => true,
                    'forceDelete' => true,
                ],
            ],
            'admin standalone' => [
                'role' => 'Admin',
                'tenantScope' => 'standalone',
                'assignedToLine' => false,
                'permissions' => [],
                'expected' => [
                    'viewAny' => true,
                    'view' => true,
                    'create' => true,
                    'update' => true,
                    'delete' => true,
                    'restore' => true,
                    'forceDelete' => true,
                ],
            ],
            'supervisor same tenant' => [
                'role' => 'Supervisor',
                'tenantScope' => 'same_tenant',
                'assignedToLine' => false,
                'permissions' => [],
                'expected' => [
                    'viewAny' => true,
                    'view' => true,
                    'create' => true,
                    'update' => true,
                    'delete' => false,
                    'restore' => false,
                    'forceDelete' => false,
                ],
            ],
            'operator assigned line same tenant' => [
                'role' => 'Operator',
                'tenantScope' => 'same_tenant',
                'assignedToLine' => true,
                'permissions' => [],
                'expected' => [
                    'viewAny' => true,
                    'view' => true,
                    'create' => false,
                    'update' => false,
                    'delete' => false,
                    'restore' => false,
                    'forceDelete' => false,
                ],
            ],
            'operator unassigned line same tenant' => [
                'role' => 'Operator',
                'tenantScope' => 'same_tenant',
                'assignedToLine' => false,
                'permissions' => [],
                'expected' => [
                    'viewAny' => true,
                    'view' => false,
                    'create' => false,
                    'update' => false,
                    'delete' => false,
                    'restore' => false,
                    'forceDelete' => false,
                ],
            ],
            'operator with edit permission assigned line' => [
                'role' => 'Operator',
                'tenantScope' => 'same_tenant',
                'assignedToLine' => true,
                'permissions' => ['edit work orders'],
                'expected' => [
                    'viewAny' => true,
                    'view' => true,
                    'create' => false,
                    'update' => true,
                    'delete' => false,
                    'restore' => false,
                    'forceDelete' => false,
                ],
            ],
            'operator with edit permission unassigned line' => [
                'role' => 'Operator',
                'tenantScope' => 'same_tenant',
                'assignedToLine' => false,
                'permissions' => ['edit work orders'],
                'expected' => [
                    'viewAny' => true,
                    'view' => false,
                    'create' => false,
                    'update' => false,
                    'delete' => false,
                    'restore' => false,
                    'forceDelete' => false,
                ],
            ],
            'warehouse manager same tenant' => [
                'role' => 'Warehouse Manager',
                'tenantScope' => 'same_tenant',
                'assignedToLine' => true,
                'permissions' => [],
                'expected' => [
                    'viewAny' => false,
                    'view' => false,
                    'create' => false,
                    'update' => false,
                    'delete' => false,
                    'restore' => false,
                    'forceDelete' => false,
                ],
            ],
            'unroled user standalone' => [
                'role' => null,
                'tenantScope' => 'standalone',
                'assignedToLine' => true,
                'permissions' => [],
                'expected' => [
                    'viewAny' => false,
                    'view' => false,
                    'create' => false,
                    'update' => false,
                    'delete' => false,
                    'restore' => false,
                    'forceDelete' => false,
                ],
            ],
        ];
    }

    /**
     * @param  list<string>  $permissions
     * @param  array<string, bool>  $expected
     */
    #[DataProvider('workOrderTruthTable')]
    public function test_work_order_policy_truth_table(
        ?string $role,
        string $tenantScope,
        bool $assignedToLine,
        array $permissions,
        array $expected,
    ): void {
        [$actorTenant, $resourceTenant] = $this->resolveTenants($tenantScope);
        $line = Line::factory()->create(['tenant_id' => $resourceTenant?->id]);
        $workOrder = WorkOrder::factory()->create([
            'tenant_id' => $resourceTenant?->id,
            'line_id' => $line->id,
        ]);

        $actor = $this->makeActor($role, $actorTenant, $permissions);
        if ($assignedToLine) {
            $actor->lines()->attach($line->id);
        }

        $gate = Gate::forUser($actor);

        $this->assertSame($expected['viewAny'], $gate->allows('viewAny', WorkOrder::class));
        $this->assertSame($expected['create'], $gate->allows('create', WorkOrder::class));

        foreach (['view', 'update', 'delete', 'restore', 'forceDelete'] as $ability) {
            $this->assertSame($expected[$ability], $gate->allows($ability, $workOrder), "Failed ability {$ability}");
        }
    }

    /**
     * @return array<string, array{
     *   role: ?string,
     *   tenantScope: string,
     *   assignedToLine: bool,
     *   isRequester: bool,
     *   permissions: list<string>,
     *   expected: array<string, bool>
     * }>
     */
    public static function workOrderChangeRequestTruthTable(): array
    {
        return [
            'admin non-requester' => [
                'role' => 'Admin',
                'tenantScope' => 'same_tenant',
                'assignedToLine' => false,
                'isRequester' => false,
                'permissions' => [],
                'expected' => [
                    'viewAny' => true,
                    'view' => true,
                    'create' => true,
                    'update' => true,
                    'submit' => true,
                    'approve' => true,
                    'reject' => true,
                    'apply' => true,
                    'cancel' => true,
                ],
            ],
            'supervisor non-requester' => [
                'role' => 'Supervisor',
                'tenantScope' => 'same_tenant',
                'assignedToLine' => false,
                'isRequester' => false,
                'permissions' => [],
                'expected' => [
                    'viewAny' => true,
                    'view' => true,
                    'create' => true,
                    'update' => true,
                    'submit' => true,
                    'approve' => true,
                    'reject' => true,
                    'apply' => true,
                    'cancel' => true,
                ],
            ],
            'operator assigned line requester without edit permission' => [
                'role' => 'Operator',
                'tenantScope' => 'same_tenant',
                'assignedToLine' => true,
                'isRequester' => true,
                'permissions' => [],
                'expected' => [
                    'viewAny' => true,
                    'view' => true,
                    'create' => false,
                    'update' => false,
                    'submit' => false,
                    'approve' => false,
                    'reject' => false,
                    'apply' => false,
                    'cancel' => false,
                ],
            ],
            'operator unassigned line requester' => [
                'role' => 'Operator',
                'tenantScope' => 'same_tenant',
                'assignedToLine' => false,
                'isRequester' => true,
                'permissions' => [],
                'expected' => [
                    'viewAny' => true,
                    'view' => false,
                    'create' => false,
                    'update' => false,
                    'submit' => false,
                    'approve' => false,
                    'reject' => false,
                    'apply' => false,
                    'cancel' => false,
                ],
            ],
            'operator assigned line with edit permission as requester' => [
                'role' => 'Operator',
                'tenantScope' => 'same_tenant',
                'assignedToLine' => true,
                'isRequester' => true,
                'permissions' => ['edit work orders'],
                'expected' => [
                    'viewAny' => true,
                    'view' => true,
                    'create' => true,
                    'update' => true,
                    'submit' => true,
                    'approve' => false,
                    'reject' => false,
                    'apply' => false,
                    'cancel' => true,
                ],
            ],
            'operator assigned line with edit permission not requester' => [
                'role' => 'Operator',
                'tenantScope' => 'same_tenant',
                'assignedToLine' => true,
                'isRequester' => false,
                'permissions' => ['edit work orders'],
                'expected' => [
                    'viewAny' => true,
                    'view' => true,
                    'create' => true,
                    'update' => false,
                    'submit' => false,
                    'approve' => false,
                    'reject' => false,
                    'apply' => false,
                    'cancel' => false,
                ],
            ],
            'reviewer with approve permission only' => [
                'role' => null,
                'tenantScope' => 'standalone',
                'assignedToLine' => false,
                'isRequester' => false,
                'permissions' => ['approve work order changes'],
                'expected' => [
                    'viewAny' => false,
                    'view' => false,
                    'create' => false,
                    'update' => false,
                    'submit' => false,
                    'approve' => true,
                    'reject' => true,
                    'apply' => true,
                    'cancel' => false,
                ],
            ],
        ];
    }

    /**
     * @param  list<string>  $permissions
     * @param  array<string, bool>  $expected
     */
    #[DataProvider('workOrderChangeRequestTruthTable')]
    public function test_work_order_change_request_policy_truth_table(
        ?string $role,
        string $tenantScope,
        bool $assignedToLine,
        bool $isRequester,
        array $permissions,
        array $expected,
    ): void {
        [$actorTenant, $resourceTenant] = $this->resolveTenants($tenantScope);
        $line = Line::factory()->create(['tenant_id' => $resourceTenant?->id]);
        $workOrder = WorkOrder::factory()->create([
            'tenant_id' => $resourceTenant?->id,
            'line_id' => $line->id,
        ]);

        $actor = $this->makeActor($role, $actorTenant, $permissions);
        if ($assignedToLine) {
            $actor->lines()->attach($line->id);
        }

        $otherUser = User::factory()->create(['tenant_id' => $resourceTenant?->id]);
        $changeRequest = WorkOrderChangeRequest::factory()->create([
            'tenant_id' => $resourceTenant?->id,
            'work_order_id' => $workOrder->id,
            'requested_by_id' => $isRequester ? $actor->id : $otherUser->id,
        ]);

        $gate = Gate::forUser($actor);

        $this->assertSame($expected['viewAny'], $gate->allows('viewAny', WorkOrderChangeRequest::class));
        $this->assertSame($expected['create'], $gate->allows('create', WorkOrderChangeRequest::class));

        foreach (['view', 'update', 'submit', 'approve', 'reject', 'apply', 'cancel'] as $ability) {
            $this->assertSame($expected[$ability], $gate->allows($ability, $changeRequest), "Failed ability {$ability}");
        }
    }

    /**
     * @return array<string, array{
     *   role: ?string,
     *   tenantScope: string,
     *   permissions: list<string>,
     *   workstationAccount: bool,
     *   expected: array<string, bool>
     * }>
     */
    public static function shipmentTruthTable(): array
    {
        return [
            'admin same tenant' => [
                'role' => 'Admin',
                'tenantScope' => 'same_tenant',
                'permissions' => [],
                'workstationAccount' => false,
                'expected' => [
                    'viewAny' => true,
                    'view' => true,
                    'viewIssueDocuments' => true,
                    'create' => true,
                    'update' => true,
                    'delete' => true,
                    'cancel' => true,
                    'load' => true,
                    'confirm' => true,
                    'confirmShort' => true,
                ],
            ],
            'admin cross tenant blocks issue documents' => [
                'role' => 'Admin',
                'tenantScope' => 'cross_tenant',
                'permissions' => [],
                'workstationAccount' => false,
                'expected' => [
                    'viewAny' => true,
                    'view' => true,
                    'viewIssueDocuments' => false,
                    'create' => true,
                    'update' => true,
                    'delete' => true,
                    'cancel' => true,
                    'load' => true,
                    'confirm' => true,
                    'confirmShort' => true,
                ],
            ],
            'admin standalone' => [
                'role' => 'Admin',
                'tenantScope' => 'standalone',
                'permissions' => [],
                'workstationAccount' => false,
                'expected' => [
                    'viewAny' => true,
                    'view' => true,
                    'viewIssueDocuments' => true,
                    'create' => true,
                    'update' => true,
                    'delete' => true,
                    'cancel' => true,
                    'load' => true,
                    'confirm' => true,
                    'confirmShort' => true,
                ],
            ],
            'supervisor same tenant without ship permission' => [
                'role' => 'Supervisor',
                'tenantScope' => 'same_tenant',
                'permissions' => [],
                'workstationAccount' => false,
                'expected' => [
                    'viewAny' => true,
                    'view' => true,
                    'viewIssueDocuments' => false,
                    'create' => true,
                    'update' => true,
                    'delete' => true,
                    'cancel' => true,
                    'load' => true,
                    'confirm' => true,
                    'confirmShort' => true,
                ],
            ],
            'operator same tenant plain dock' => [
                'role' => 'Operator',
                'tenantScope' => 'same_tenant',
                'permissions' => [],
                'workstationAccount' => false,
                'expected' => [
                    'viewAny' => true,
                    'view' => true,
                    'viewIssueDocuments' => false,
                    'create' => false,
                    'update' => false,
                    'delete' => false,
                    'cancel' => false,
                    'load' => true,
                    'confirm' => true,
                    'confirmShort' => false,
                ],
            ],
            'operator same tenant with execution.ship' => [
                'role' => 'Operator',
                'tenantScope' => 'same_tenant',
                'permissions' => [Execution::SHIP],
                'workstationAccount' => false,
                'expected' => [
                    'viewAny' => true,
                    'view' => true,
                    'viewIssueDocuments' => true,
                    'create' => false,
                    'update' => false,
                    'delete' => false,
                    'cancel' => false,
                    'load' => true,
                    'confirm' => true,
                    'confirmShort' => false,
                ],
            ],
            'operator cross tenant with execution.ship' => [
                'role' => 'Operator',
                'tenantScope' => 'cross_tenant',
                'permissions' => [Execution::SHIP],
                'workstationAccount' => false,
                'expected' => [
                    'viewAny' => true,
                    'view' => true,
                    'viewIssueDocuments' => false,
                    'create' => false,
                    'update' => false,
                    'delete' => false,
                    'cancel' => false,
                    'load' => true,
                    'confirm' => true,
                    'confirmShort' => false,
                ],
            ],
            'workstation account with execution.ship blocked from issue documents' => [
                'role' => 'Operator',
                'tenantScope' => 'same_tenant',
                'permissions' => [Execution::SHIP],
                'workstationAccount' => true,
                'expected' => [
                    'viewAny' => true,
                    'view' => true,
                    'viewIssueDocuments' => false,
                    'create' => false,
                    'update' => false,
                    'delete' => false,
                    'cancel' => false,
                    'load' => true,
                    'confirm' => true,
                    'confirmShort' => false,
                ],
            ],
            'operator same tenant with receive inspection permission' => [
                'role' => 'Operator',
                'tenantScope' => 'same_tenant',
                'permissions' => [InspectionPermissions::RECEIVE],
                'workstationAccount' => false,
                'expected' => [
                    'viewAny' => true,
                    'view' => true,
                    'viewIssueDocuments' => true,
                    'create' => false,
                    'update' => false,
                    'delete' => false,
                    'cancel' => false,
                    'load' => true,
                    'confirm' => true,
                    'confirmShort' => false,
                ],
            ],
            'warehouse manager same tenant' => [
                'role' => 'Warehouse Manager',
                'tenantScope' => 'same_tenant',
                'permissions' => [],
                'workstationAccount' => false,
                'expected' => [
                    'viewAny' => false,
                    'view' => false,
                    'viewIssueDocuments' => true,
                    'create' => false,
                    'update' => false,
                    'delete' => false,
                    'cancel' => false,
                    'load' => false,
                    'confirm' => false,
                    'confirmShort' => false,
                ],
            ],
            'warehouse manager cross tenant' => [
                'role' => 'Warehouse Manager',
                'tenantScope' => 'cross_tenant',
                'permissions' => [],
                'workstationAccount' => false,
                'expected' => [
                    'viewAny' => false,
                    'view' => false,
                    'viewIssueDocuments' => false,
                    'create' => false,
                    'update' => false,
                    'delete' => false,
                    'cancel' => false,
                    'load' => false,
                    'confirm' => false,
                    'confirmShort' => false,
                ],
            ],
            'unroled user same tenant' => [
                'role' => null,
                'tenantScope' => 'same_tenant',
                'permissions' => [],
                'workstationAccount' => false,
                'expected' => [
                    'viewAny' => false,
                    'view' => false,
                    'viewIssueDocuments' => false,
                    'create' => false,
                    'update' => false,
                    'delete' => false,
                    'cancel' => false,
                    'load' => false,
                    'confirm' => false,
                    'confirmShort' => false,
                ],
            ],
        ];
    }

    /**
     * @param  list<string>  $permissions
     * @param  array<string, bool>  $expected
     */
    #[DataProvider('shipmentTruthTable')]
    public function test_shipment_policy_truth_table(
        ?string $role,
        string $tenantScope,
        array $permissions,
        bool $workstationAccount,
        array $expected,
    ): void {
        [$actorTenant, $resourceTenant] = $this->resolveTenants($tenantScope);
        $actor = $this->makeActor($role, $actorTenant, $permissions, $workstationAccount);
        $shipment = Shipment::factory()->create(['tenant_id' => $resourceTenant?->id]);

        $gate = Gate::forUser($actor);

        $this->assertSame($expected['viewAny'], $gate->allows('viewAny', Shipment::class));
        $this->assertSame($expected['create'], $gate->allows('create', Shipment::class));

        foreach (['view', 'viewIssueDocuments', 'update', 'delete', 'cancel', 'load', 'confirm', 'confirmShort'] as $ability) {
            $this->assertSame($expected[$ability], $gate->allows($ability, $shipment), "Failed ability {$ability}");
        }
    }

    /**
     * @return array<string, array{
     *   role: ?string,
     *   tenantScope: string,
     *   targetIsSelf: bool,
     *   expected: array<string, bool>
     * }>
     */
    public static function userTruthTable(): array
    {
        return [
            'admin targeting self cannot delete self' => [
                'role' => 'Admin',
                'tenantScope' => 'same_tenant',
                'targetIsSelf' => true,
                'expected' => [
                    'viewAny' => true,
                    'view' => true,
                    'create' => true,
                    'update' => true,
                    'delete' => false,
                    'resetPassword' => true,
                    'manageLines' => true,
                ],
            ],
            'admin targeting another user same tenant' => [
                'role' => 'Admin',
                'tenantScope' => 'same_tenant',
                'targetIsSelf' => false,
                'expected' => [
                    'viewAny' => true,
                    'view' => true,
                    'create' => true,
                    'update' => true,
                    'delete' => true,
                    'resetPassword' => true,
                    'manageLines' => true,
                ],
            ],
            'admin standalone targeting another user' => [
                'role' => 'Admin',
                'tenantScope' => 'standalone',
                'targetIsSelf' => false,
                'expected' => [
                    'viewAny' => true,
                    'view' => true,
                    'create' => true,
                    'update' => true,
                    'delete' => true,
                    'resetPassword' => true,
                    'manageLines' => true,
                ],
            ],
            'supervisor targeting self' => [
                'role' => 'Supervisor',
                'tenantScope' => 'same_tenant',
                'targetIsSelf' => true,
                'expected' => [
                    'viewAny' => false,
                    'view' => true,
                    'create' => false,
                    'update' => false,
                    'delete' => false,
                    'resetPassword' => false,
                    'manageLines' => false,
                ],
            ],
            'supervisor targeting another user' => [
                'role' => 'Supervisor',
                'tenantScope' => 'same_tenant',
                'targetIsSelf' => false,
                'expected' => [
                    'viewAny' => false,
                    'view' => false,
                    'create' => false,
                    'update' => false,
                    'delete' => false,
                    'resetPassword' => false,
                    'manageLines' => false,
                ],
            ],
            'operator targeting self' => [
                'role' => 'Operator',
                'tenantScope' => 'same_tenant',
                'targetIsSelf' => true,
                'expected' => [
                    'viewAny' => false,
                    'view' => true,
                    'create' => false,
                    'update' => false,
                    'delete' => false,
                    'resetPassword' => false,
                    'manageLines' => false,
                ],
            ],
            'operator targeting another user' => [
                'role' => 'Operator',
                'tenantScope' => 'same_tenant',
                'targetIsSelf' => false,
                'expected' => [
                    'viewAny' => false,
                    'view' => false,
                    'create' => false,
                    'update' => false,
                    'delete' => false,
                    'resetPassword' => false,
                    'manageLines' => false,
                ],
            ],
            'unroled targeting self' => [
                'role' => null,
                'tenantScope' => 'standalone',
                'targetIsSelf' => true,
                'expected' => [
                    'viewAny' => false,
                    'view' => true,
                    'create' => false,
                    'update' => false,
                    'delete' => false,
                    'resetPassword' => false,
                    'manageLines' => false,
                ],
            ],
            'unroled targeting another user' => [
                'role' => null,
                'tenantScope' => 'standalone',
                'targetIsSelf' => false,
                'expected' => [
                    'viewAny' => false,
                    'view' => false,
                    'create' => false,
                    'update' => false,
                    'delete' => false,
                    'resetPassword' => false,
                    'manageLines' => false,
                ],
            ],
        ];
    }

    /**
     * @param  array<string, bool>  $expected
     */
    #[DataProvider('userTruthTable')]
    public function test_user_policy_truth_table(
        ?string $role,
        string $tenantScope,
        bool $targetIsSelf,
        array $expected,
    ): void {
        [$actorTenant, $targetTenant] = $this->resolveTenants($tenantScope);
        $actor = $this->makeActor($role, $actorTenant);
        $target = $targetIsSelf
            ? $actor
            : User::factory()->create(['tenant_id' => $targetTenant?->id]);

        $gate = Gate::forUser($actor);

        $this->assertSame($expected['viewAny'], $gate->allows('viewAny', User::class));
        $this->assertSame($expected['create'], $gate->allows('create', User::class));

        foreach (['view', 'update', 'delete', 'resetPassword', 'manageLines'] as $ability) {
            $this->assertSame($expected[$ability], $gate->allows($ability, $target), "Failed ability {$ability}");
        }
    }

    /**
     * @return array<string, array{
     *   role: ?string,
     *   tenantScope: string,
     *   assignedToLine: bool,
     *   permissions: list<string>,
     *   workstationAccount: bool,
     *   expected: array<string, bool>
     * }>
     */
    public static function lineTruthTable(): array
    {
        return [
            'admin standard user' => [
                'role' => 'Admin',
                'tenantScope' => 'same_tenant',
                'assignedToLine' => false,
                'permissions' => [],
                'workstationAccount' => false,
                'expected' => [
                    'configureEngineering' => true,
                    'administerProduction' => true,
                    'viewAny' => true,
                    'view' => true,
                    'create' => true,
                    'update' => true,
                    'delete' => true,
                    'manageAssignments' => true,
                ],
            ],
            'admin workstation account blocked from engineering execution' => [
                'role' => 'Admin',
                'tenantScope' => 'same_tenant',
                'assignedToLine' => false,
                'permissions' => [],
                'workstationAccount' => true,
                'expected' => [
                    'configureEngineering' => false,
                    'administerProduction' => true,
                    'viewAny' => true,
                    'view' => true,
                    'create' => true,
                    'update' => true,
                    'delete' => true,
                    'manageAssignments' => true,
                ],
            ],
            'supervisor default' => [
                'role' => 'Supervisor',
                'tenantScope' => 'same_tenant',
                'assignedToLine' => false,
                'permissions' => [],
                'workstationAccount' => false,
                'expected' => [
                    'configureEngineering' => false,
                    'administerProduction' => false,
                    'viewAny' => true,
                    'view' => true,
                    'create' => false,
                    'update' => false,
                    'delete' => false,
                    'manageAssignments' => false,
                ],
            ],
            'supervisor with production tab and engineer execution' => [
                'role' => 'Supervisor',
                'tenantScope' => 'same_tenant',
                'assignedToLine' => false,
                'permissions' => [TabRegistry::permission('production'), Execution::ENGINEER],
                'workstationAccount' => false,
                'expected' => [
                    'configureEngineering' => true,
                    'administerProduction' => true,
                    'viewAny' => true,
                    'view' => true,
                    'create' => false,
                    'update' => false,
                    'delete' => false,
                    'manageAssignments' => false,
                ],
            ],
            'operator assigned to line' => [
                'role' => 'Operator',
                'tenantScope' => 'same_tenant',
                'assignedToLine' => true,
                'permissions' => [],
                'workstationAccount' => false,
                'expected' => [
                    'configureEngineering' => false,
                    'administerProduction' => false,
                    'viewAny' => true,
                    'view' => true,
                    'create' => false,
                    'update' => false,
                    'delete' => false,
                    'manageAssignments' => false,
                ],
            ],
            'operator not assigned to line' => [
                'role' => 'Operator',
                'tenantScope' => 'same_tenant',
                'assignedToLine' => false,
                'permissions' => [],
                'workstationAccount' => false,
                'expected' => [
                    'configureEngineering' => false,
                    'administerProduction' => false,
                    'viewAny' => true,
                    'view' => false,
                    'create' => false,
                    'update' => false,
                    'delete' => false,
                    'manageAssignments' => false,
                ],
            ],
            'unroled assigned to line' => [
                'role' => null,
                'tenantScope' => 'standalone',
                'assignedToLine' => true,
                'permissions' => [],
                'workstationAccount' => false,
                'expected' => [
                    'configureEngineering' => false,
                    'administerProduction' => false,
                    'viewAny' => true,
                    'view' => true,
                    'create' => false,
                    'update' => false,
                    'delete' => false,
                    'manageAssignments' => false,
                ],
            ],
            'unroled not assigned to line' => [
                'role' => null,
                'tenantScope' => 'standalone',
                'assignedToLine' => false,
                'permissions' => [],
                'workstationAccount' => false,
                'expected' => [
                    'configureEngineering' => false,
                    'administerProduction' => false,
                    'viewAny' => true,
                    'view' => false,
                    'create' => false,
                    'update' => false,
                    'delete' => false,
                    'manageAssignments' => false,
                ],
            ],
        ];
    }

    /**
     * @param  list<string>  $permissions
     * @param  array<string, bool>  $expected
     */
    #[DataProvider('lineTruthTable')]
    public function test_line_policy_truth_table(
        ?string $role,
        string $tenantScope,
        bool $assignedToLine,
        array $permissions,
        bool $workstationAccount,
        array $expected,
    ): void {
        [$actorTenant, $resourceTenant] = $this->resolveTenants($tenantScope);
        $line = Line::factory()->create(['tenant_id' => $resourceTenant?->id]);
        $actor = $this->makeActor($role, $actorTenant, $permissions, $workstationAccount);
        if ($assignedToLine) {
            $actor->lines()->attach($line->id);
        }

        $gate = Gate::forUser($actor);

        foreach (['configureEngineering', 'administerProduction', 'viewAny', 'create'] as $classAbility) {
            $this->assertSame($expected[$classAbility], $gate->allows($classAbility, Line::class), "Failed ability {$classAbility}");
        }

        foreach (['view', 'update', 'delete', 'manageAssignments'] as $instanceAbility) {
            $this->assertSame($expected[$instanceAbility], $gate->allows($instanceAbility, $line), "Failed ability {$instanceAbility}");
        }
    }

    /**
     * @return array<string, array{
     *   role: ?string,
     *   tenantScope: string,
     *   entityType: string,
     *   assignedToLine: bool,
     *   isUploader: bool,
     *   expected: array<string, bool>
     * }>
     */
    public static function attachmentTruthTable(): array
    {
        return [
            'admin same tenant' => [
                'role' => 'Admin',
                'tenantScope' => 'same_tenant',
                'entityType' => 'work_order',
                'assignedToLine' => false,
                'isUploader' => false,
                'expected' => ['viewAny' => true, 'create' => true, 'view' => true, 'delete' => true],
            ],
            'admin cross tenant denied' => [
                'role' => 'Admin',
                'tenantScope' => 'cross_tenant',
                'entityType' => 'work_order',
                'assignedToLine' => false,
                'isUploader' => true,
                'expected' => ['viewAny' => true, 'create' => true, 'view' => false, 'delete' => false],
            ],
            'admin tenant vs standalone denied' => [
                'role' => 'Admin',
                'tenantScope' => 'tenant_vs_standalone',
                'entityType' => 'work_order',
                'assignedToLine' => false,
                'isUploader' => false,
                'expected' => ['viewAny' => true, 'create' => true, 'view' => false, 'delete' => false],
            ],
            'supervisor same tenant' => [
                'role' => 'Supervisor',
                'tenantScope' => 'same_tenant',
                'entityType' => 'product_type',
                'assignedToLine' => false,
                'isUploader' => false,
                'expected' => ['viewAny' => true, 'create' => true, 'view' => true, 'delete' => true],
            ],
            'supervisor cross tenant denied' => [
                'role' => 'Supervisor',
                'tenantScope' => 'cross_tenant',
                'entityType' => 'work_order',
                'assignedToLine' => false,
                'isUploader' => false,
                'expected' => ['viewAny' => true, 'create' => true, 'view' => false, 'delete' => false],
            ],
            'operator uploader same tenant' => [
                'role' => 'Operator',
                'tenantScope' => 'same_tenant',
                'entityType' => 'product_type',
                'assignedToLine' => false,
                'isUploader' => true,
                'expected' => ['viewAny' => true, 'create' => true, 'view' => true, 'delete' => true],
            ],
            'operator uploader cross tenant denied' => [
                'role' => 'Operator',
                'tenantScope' => 'cross_tenant',
                'entityType' => 'work_order',
                'assignedToLine' => true,
                'isUploader' => true,
                'expected' => ['viewAny' => true, 'create' => true, 'view' => false, 'delete' => false],
            ],
            'operator assigned line work_order non-uploader' => [
                'role' => 'Operator',
                'tenantScope' => 'same_tenant',
                'entityType' => 'work_order',
                'assignedToLine' => true,
                'isUploader' => false,
                'expected' => ['viewAny' => true, 'create' => true, 'view' => true, 'delete' => false],
            ],
            'operator unassigned line work_order non-uploader' => [
                'role' => 'Operator',
                'tenantScope' => 'same_tenant',
                'entityType' => 'work_order',
                'assignedToLine' => false,
                'isUploader' => false,
                'expected' => ['viewAny' => true, 'create' => true, 'view' => false, 'delete' => false],
            ],
            'operator assigned line batch non-uploader' => [
                'role' => 'Operator',
                'tenantScope' => 'same_tenant',
                'entityType' => 'batch',
                'assignedToLine' => true,
                'isUploader' => false,
                'expected' => ['viewAny' => true, 'create' => true, 'view' => true, 'delete' => false],
            ],
            'operator unassigned line batch non-uploader' => [
                'role' => 'Operator',
                'tenantScope' => 'same_tenant',
                'entityType' => 'batch',
                'assignedToLine' => false,
                'isUploader' => false,
                'expected' => ['viewAny' => true, 'create' => true, 'view' => false, 'delete' => false],
            ],
            'operator assigned line issue non-uploader' => [
                'role' => 'Operator',
                'tenantScope' => 'same_tenant',
                'entityType' => 'issue',
                'assignedToLine' => true,
                'isUploader' => false,
                'expected' => ['viewAny' => true, 'create' => true, 'view' => true, 'delete' => false],
            ],
            'operator unassigned line issue non-uploader' => [
                'role' => 'Operator',
                'tenantScope' => 'same_tenant',
                'entityType' => 'issue',
                'assignedToLine' => false,
                'isUploader' => false,
                'expected' => ['viewAny' => true, 'create' => true, 'view' => false, 'delete' => false],
            ],
            'operator assigned line standalone issue' => [
                'role' => 'Operator',
                'tenantScope' => 'standalone',
                'entityType' => 'issue',
                'assignedToLine' => true,
                'isUploader' => false,
                'expected' => ['viewAny' => true, 'create' => true, 'view' => true, 'delete' => false],
            ],
            'operator unmapped entity non-uploader denied' => [
                'role' => 'Operator',
                'tenantScope' => 'same_tenant',
                'entityType' => 'product_type',
                'assignedToLine' => true,
                'isUploader' => false,
                'expected' => ['viewAny' => true, 'create' => true, 'view' => false, 'delete' => false],
            ],
            'operator missing work_order non-uploader denied' => [
                'role' => 'Operator',
                'tenantScope' => 'same_tenant',
                'entityType' => 'missing_work_order',
                'assignedToLine' => true,
                'isUploader' => false,
                'expected' => ['viewAny' => true, 'create' => true, 'view' => false, 'delete' => false],
            ],
            'warehouse manager uploader denied' => [
                'role' => 'Warehouse Manager',
                'tenantScope' => 'same_tenant',
                'entityType' => 'work_order',
                'assignedToLine' => true,
                'isUploader' => true,
                'expected' => ['viewAny' => false, 'create' => false, 'view' => false, 'delete' => false],
            ],
            'unroled uploader denied' => [
                'role' => null,
                'tenantScope' => 'standalone',
                'entityType' => 'work_order',
                'assignedToLine' => true,
                'isUploader' => true,
                'expected' => ['viewAny' => false, 'create' => false, 'view' => false, 'delete' => false],
            ],
        ];
    }

    /**
     * @param  array<string, bool>  $expected
     */
    #[DataProvider('attachmentTruthTable')]
    public function test_attachment_policy_truth_table(
        ?string $role,
        string $tenantScope,
        string $entityType,
        bool $assignedToLine,
        bool $isUploader,
        array $expected,
    ): void {
        [$actorTenant, $resourceTenant] = $this->resolveTenants($tenantScope);
        $line = Line::factory()->create(['tenant_id' => $resourceTenant?->id]);
        $workOrder = WorkOrder::factory()->create([
            'tenant_id' => $resourceTenant?->id,
            'line_id' => $line->id,
        ]);

        $actor = $this->makeActor($role, $actorTenant);
        if ($assignedToLine) {
            $actor->lines()->attach($line->id);
        }

        $otherUser = User::factory()->create(['tenant_id' => $resourceTenant?->id]);

        [$resolvedEntityType, $resolvedEntityId] = match ($entityType) {
            'work_order' => ['work_order', $workOrder->id],
            'batch' => ['batch', Batch::factory()->create(['work_order_id' => $workOrder->id])->id],
            'issue' => ['issue', Issue::factory()->create(['work_order_id' => $workOrder->id])->id],
            'missing_work_order' => ['work_order', 999999],
            default => [$entityType, 1],
        };

        $attachment = Attachment::create([
            'tenant_id' => $resourceTenant?->id,
            'entity_type' => $resolvedEntityType,
            'entity_id' => $resolvedEntityId,
            'original_name' => 'spec.pdf',
            'storage_path' => 'attachments/spec.pdf',
            'mime_type' => 'application/pdf',
            'file_size' => 1024,
            'uploaded_by_id' => $isUploader ? $actor->id : $otherUser->id,
        ]);

        $gate = Gate::forUser($actor);

        $this->assertSame($expected['viewAny'], $gate->allows('viewAny', Attachment::class));
        $this->assertSame($expected['create'], $gate->allows('create', Attachment::class));
        $this->assertSame($expected['view'], $gate->allows('view', $attachment));
        $this->assertSame($expected['delete'], $gate->allows('delete', $attachment));
    }
}
