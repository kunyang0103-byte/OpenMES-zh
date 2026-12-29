<?php

namespace App\Services\Auth;

use App\Http\Controllers\Web\OnboardingController;
use App\Models\User;
use App\Models\WorkOrder;
use App\Services\Execution\Execution;
use App\Services\Execution\PreassemblyInventory;
use App\Services\Traceability\ShippedUnitTrace;
use App\Support\InspectionPermissions;
use App\Support\UnitSerialisation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class MesLoginDestination
{
    public function resolve(Request $request, User $actor): ?string
    {
        $target = $request->session()->pull('url.intended');
        $afterSales = $actor->hasRole(ShippedUnitTrace::ROLE);
        if (! $afterSales && config('execution.default_ui') !== 'mes' && $actor->hasRole('Admin') && OnboardingController::shouldShowWizard()) {
            return route('onboarding.index', absolute: false);
        }
        $parts = $this->localParts($request, $target);
        if (! $parts) {
            return null;
        }
        $path = $parts['path'];
        parse_str($parts['query'] ?? '', $query);
        $destination = $path.(isset($parts['query']) ? '?'.$parts['query'] : '').(isset($parts['fragment']) ? '#'.$parts['fragment'] : '');
        if ($afterSales || $path === '/mes/trace' || str_starts_with($path, '/after-sales') || str_starts_with($path, '/api/mes/v1/after-sales/')) {
            return $this->allowsTrace($actor, $path, $query, $afterSales) ? $destination : null;
        }
        if ($path === '/mes' || str_starts_with($path, '/mes/')) {
            return $this->allowsWorkspace($actor, $path) ? $destination : null;
        }

        return $this->allowsLegacyPage($actor, $request, $path, $query) ? $destination : null;
    }

    private function localParts(Request $request, mixed $target): ?array
    {
        if (! is_string($target) || strlen($target) > 4096 || preg_match('/[\x00-\x20\x7f\\\\]/', $target)) {
            return null;
        }
        $parts = parse_url($target);
        if ($parts === false || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }
        $scheme = $request->getScheme();
        if ((isset($parts['host']) || isset($parts['scheme'])) && (
            strtolower($parts['scheme'] ?? '') !== $scheme || strcasecmp($parts['host'] ?? '', $request->getHost()) !== 0
            || ($parts['port'] ?? ($scheme === 'https' ? 443 : 80)) !== (int) $request->getPort()
        )) {
            return null;
        }
        $path = $parts['path'] ?? '';
        $decoded = rawurldecode($path);
        if (! str_starts_with($path, '/') || str_starts_with($decoded, '//')
            || preg_match('~[\x00-\x20\x7f\\\\%]|(?:^|/)\.{1,2}(?:/|$)~', $decoded)) {
            return null;
        }
        $parts['path'] = rtrim($path, '/') ?: '/';

        return $parts;
    }

    private function allowsTrace(User $actor, string $path, array $query, bool $afterSales): bool
    {
        $canTrace = Execution::can($actor, ShippedUnitTrace::PERMISSION);
        if ($path === '/mes/trace') {
            return match ($query['view'] ?? null) {
                'after-sales' => $canTrace,
                'internal' => ! $afterSales && $actor->can('view work orders'),
                null => $canTrace || (! $afterSales && $actor->can('view work orders')),
                default => false,
            };
        }
        if (! $canTrace) {
            return false;
        }
        if ($path === '/after-sales') {
            return true;
        }
        if (! preg_match('~^/(api/mes/v1/)?after-sales/(unit|packing-list|(?:evidence|inspection-evidence)/[1-9][0-9]{0,15})$~D', $path, $parts)
            || (! $parts[1] && ($parts[2] === 'unit' || str_starts_with($parts[2], 'inspection-evidence/')))) {
            return false;
        }
        $serial = $query['serial'] ?? null;
        if (! is_string($serial) || ! mb_check_encoding($serial, 'UTF-8') || mb_strlen($serial) > UnitSerialisation::IDENTIFIER_MAX_LENGTH) {
            return false;
        }
        $trace = app(ShippedUnitTrace::class);
        $unit = $trace->find($serial, $actor);
        if (! $unit) {
            return false;
        }
        [$kind, $id] = array_pad(explode('/', $parts[2], 2), 2, null);

        return match ($kind) {
            'unit' => true,
            'evidence' => $trace->testEvidence($unit, (int) $id) !== null,
            'inspection-evidence' => $trace->inspectionEvidence($unit, (int) $id) !== null,
            'packing-list' => $unit->pallet()->withTrashed()->where('tenant_id', $actor->tenant_id)->exists()
                || ($parts[1] && $unit->carton()->where('tenant_id', $actor->tenant_id)->exists()),
        };
    }

    private function allowsWorkspace(User $actor, string $path): bool
    {
        if ($actor->isWorkstationAccount()) {
            return $path === '/mes/terminal';
        }
        if ($path === '/mes/settings') {
            // After-sales accounts have already been restricted to trace destinations.
            return true;
        }
        if ($path === '/mes/ad-directory') {
            return $actor->hasRole('Admin');
        }
        if (preg_match('~^/mes/orders/([1-9][0-9]{0,15})$~D', $path, $parts)) {
            return $this->allowsOrder($actor, (int) $parts[1]);
        }
        $permissions = match (true) {
            $path === '/mes' => ['manage system settings', Execution::SUPERVISE],
            $path === '/mes/engineering/products' => [Execution::ENGINEER, Execution::QUALITY, 'tab:production', 'tab:product_engineering'],
            $path === '/mes/engineering/lines' => [Execution::ENGINEER, Execution::QUALITY, 'tab:production', 'tab:structure'],
            $path === '/mes/engineering/materials' => [Execution::ENGINEER, Execution::QUALITY, 'tab:materials'],
            preg_match('~^/mes/engineering/routes(?:/[1-9][0-9]{0,15})?$~D', $path) === 1 => [Execution::ENGINEER, Execution::QUALITY, ...Execution::ROUTE_EDIT_GRANTS],
            $path === '/mes/maintenance' => [Execution::ENGINEER, Execution::SUPERVISE, Execution::QUALITY, 'manage system settings'],
            $path === '/mes/planning' => ['create work orders', 'edit work orders'],
            // WorkOrderControlRequest also allows the change queue without list access.
            $path === '/mes/orders' => ['view work orders', 'create work orders', 'edit work orders', 'approve work order changes', Execution::SUPERVISE],
            $path === '/mes/quality' => [Execution::QUALITY, Execution::FINAL, Execution::SUPERVISE, InspectionPermissions::PERFORM, InspectionPermissions::DISPOSITION],
            $path === '/mes/ipqc' => [Execution::QUALITY],
            $path === '/mes/shipping' => [Execution::SHIP],
            $path === '/mes/warehouse/issues' => [
                'tab:warehouse', 'warehouse.issue', InspectionPermissions::RECEIVE, 'create work orders', 'edit work orders',
                Execution::OPERATE, Execution::MATERIAL_SIGN, Execution::ENGINEER, Execution::QUALITY,
            ],
            $path === '/mes/warehouse/receiving' => [InspectionPermissions::RECEIVE, InspectionPermissions::CLOSE_RECEIVING, InspectionPermissions::DISPOSITION, Execution::QUALITY],
            $path === '/mes/warehouse/inventory' => ['tab:warehouse', 'warehouse.inventory', InspectionPermissions::RECEIVE, InspectionPermissions::DISPOSITION, Execution::SHIP],
            $path === '/mes/lineside' => [
                Execution::OPERATE, Execution::MATERIAL_SIGN, Execution::SUPERVISE, 'view work orders',
                'create work orders', 'edit work orders', 'manage system settings',
            ],
            $path === '/mes/connectivity' => ['manage system settings', 'tab:connectivity', 'tab:machine_counters', Execution::SUPERVISE],
            $path === '/mes/terminal' => [Execution::OPERATE, Execution::MATERIAL_SIGN, Execution::DEVICE, Execution::SUPERVISE],
            $path === '/mes/wallboard' => [Execution::SUPERVISE],
            $path === '/mes/preassembly' => [Execution::OPERATE, Execution::QUALITY],
            default => [],
        };

        return $actor->hasAnyPermission($permissions)
            || (in_array($path, ['/mes', '/mes/maintenance', '/mes/connectivity', '/mes/quality', '/mes/orders'], true) && $actor->hasAnyRole(['Admin', 'Supervisor']))
            || ($path === '/mes/terminal' && $actor->hasRole('Operator'))
            || ($path === '/mes/wallboard' && $actor->hasRole('Supervisor'))
            || ($path === '/mes/warehouse/inventory' && $actor->hasRole('Warehouse Manager'))
            || ($path === '/mes/preassembly' && PreassemblyInventory::canPlan($actor));
    }

    private function allowsLegacyPage(User $actor, Request $request, string $path, array $query): bool
    {
        try {
            $route = Route::getRoutes()->match(Request::create($request->getSchemeAndHttpHost().$path, 'GET', $query));
        } catch (NotFoundHttpException|MethodNotAllowedHttpException) {
            return false;
        }

        return match ($route->getName()) {
            'settings.index', 'settings.profile' => ! $actor->isWorkstationAccount(),
            'settings.api-tokens', 'settings.system', 'onboarding.index', 'admin.dashboard' => $actor->hasRole('Admin'),
            'supervisor.dashboard' => $actor->hasAnyRole(['Admin', 'Supervisor']),
            'supervisor.issues.index' => $actor->hasAnyRole(['Admin', 'Supervisor']) && $actor->can('view issues'),
            'operator.work-order.detail', 'operator.work-order.traveler', 'operator.work-order.traveler-reference' => $actor->hasAnyRole(['Admin', 'Supervisor', 'Operator']) && $this->allowsOrder($actor, (int) $route->parameter('workOrder')),
            'operator.select-line', 'operator.queue' => $actor->hasAnyRole(['Admin', 'Supervisor', 'Operator']) && $actor->can('view work orders'),
            default => false,
        };
    }

    private function allowsOrder(User $actor, int $id): bool
    {
        $order = WorkOrder::where('tenant_id', $actor->tenant_id)->forUser($actor)->find($id);

        return $order !== null && $actor->can('view', $order);
    }
}
