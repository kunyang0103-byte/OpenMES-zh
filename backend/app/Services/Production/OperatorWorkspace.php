<?php

namespace App\Services\Production;

use App\Models\Inspection;
use App\Models\User;
use App\Services\Execution\EngineeringWorkspace;
use App\Services\Execution\Execution;
use App\Services\Execution\RouteDesignService;
use App\Services\Execution\ShiftSupport;
use App\Services\Execution\StationAssignments;
use App\Services\Execution\WorkOrderPlanService;
use App\Services\Traceability\ShippedUnitTrace;
use App\Support\InspectionPermissions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Navigation for personal accounts working on lines with released per-unit BOMs. */
class OperatorWorkspace
{
    public function staffTabs(User $user): array
    {
        if (! $user->hasAnyRole(['Admin', 'Supervisor']) || $user->isWorkstationAccount() || $user->hasRole(ShippedUnitTrace::ROLE)) {
            return [];
        }

        $tabs = [];
        if (WorkOrderPlanService::canPlan($user)) {
            $tabs[] = ['area' => 'setup', 'label' => '生产计划', 'action' => '下达生产工单', 'icon' => 'clipboard-list'];
        } elseif (Execution::can($user, Execution::SUPERVISE)) {
            $tabs[] = ['area' => 'setup', 'label' => '岗位授权', 'icon' => 'clipboard-list'];
        }
        if (Execution::can($user, Execution::QUALITY) || Execution::can($user, Execution::FINAL)) {
            $tabs[] = ['area' => 'quality', 'label' => '质量与返工', 'icon' => 'clipboard-check'];
        }

        return array_map(fn ($tab) => [...$tab, 'url' => route('operator.execution.index', ['area' => $tab['area']], absolute: false)], $tabs);
    }

    public function deskHomeUrl(Request $request, User $user): ?string
    {
        if ($user->hasRole('Admin') || $user->isWorkstationAccount() || $user->hasRole(ShippedUnitTrace::ROLE)) {
            return null;
        }
        if ($user->hasRole('Supervisor')) {
            // A general supervisor inherits order creation for shift coverage. Direct grants identify a desk assignment.
            $granted = $user->getDirectPermissions()->pluck('name');
            $area = match (true) {
                $granted->contains('create work orders') && WorkOrderPlanService::canPlan($user) => 'setup',
                $granted->intersect([Execution::QUALITY, Execution::FINAL])->isNotEmpty() => 'quality',
                default => null,
            };

            return $area ? route('operator.execution.index', ['area' => $area]) : null;
        }
        $profile = $this->profile($request, $user);

        return $profile && $profile['home']['key'] !== 'queue' ? $this->homeUrl($profile) : null;
    }

    public function profile(Request $request, ?User $user, ?int $chosenLine = null): ?array
    {
        if (! $user || $user->isWorkstationAccount() || ! $user->hasRole('Operator') || $user->hasAnyRole(['Admin', 'Supervisor'])) {
            return null;
        }
        $candidate = $chosenLine ?? $request->query('line') ?? ($request->hasSession() ? $request->session()->get('selected_line_id') : null);
        $key = 'execution.workspace.'.$user->id.'.'.(is_numeric($candidate) ? (int) $candidate : 0);
        if ($request->attributes->has($key)) {
            return $request->attributes->get($key);
        }
        $support = app(ShiftSupport::class);
        if ($candidate && is_numeric($candidate) && ! $support->permanent($user, (int) $candidate)
            && $support->allows($user, (int) $candidate)) {
            $production = ['key' => 'support-production', 'label' => '生产工单', 'url' => '/operator/execution?area=production',
                'prefixes' => ['/operator/execution', '/operator/work-order'], 'workspace' => true];
            $lines = ['key' => 'lines', 'label' => '我的产线', 'url' => '/operator/select-line',
                'prefixes' => ['/operator/select-line'], 'workspace' => true];
            $profile = ['tabs' => [$production, $lines], 'home' => $production, 'line' => (int) $candidate];
            $request->attributes->set($key, $profile);

            return $profile;
        }
        $assigned = $user->lines()->where('lines.is_active', true)->pluck('lines.id')->map(fn ($id) => (int) $id);
        $lineId = $assigned->contains((int) $candidate) ? (int) $candidate : null;
        $lines = $lineId ? collect([$lineId]) : $assigned;
        $published = DB::table('execution_route_versions')->selectRaw('max(id)')
            ->where('version', '>', 0)->groupBy('product_revision_id');
        $publishedRoutes = DB::table('execution_route_versions as v')
            ->join('product_revisions as r', 'r.id', '=', 'v.product_revision_id')
            ->join('product_types as p', 'p.id', '=', 'r.product_type_id')
            ->where('p.tenant_id', $user->tenant_id)->where('p.is_active', true)->whereNull('p.deleted_at')
            ->where('r.lifecycle_status', 'released')->whereNull('r.deleted_at')
            ->whereIn('v.id', $published)->get(['v.id', 'v.line_id', 'v.frozen']);
        $steps = DB::table('execution_boms as b')->join('product_revisions as r', 'r.id', '=', 'b.product_revision_id')
            ->join('product_types as p', 'p.id', '=', 'r.product_type_id')
            ->join('template_steps as s', 's.process_template_id', '=', 'r.process_template_id')
            ->join('workstations as w', 'w.id', '=', 's.workstation_id')
            ->where('p.tenant_id', $user->tenant_id)->where('p.is_active', true)->whereNull('p.deleted_at')
            ->where('r.lifecycle_status', 'released')->whereNull('r.deleted_at')->whereNull('s.deleted_at')
            ->whereNotIn('r.id', DB::table('execution_route_versions')->where('version', '>', 0)->select('product_revision_id'))
            ->whereNull('w.deleted_at')->where('w.is_active', true)
            ->when($lines->isNotEmpty(), fn ($q) => $q->whereIn('w.line_id', $lines))
            ->orderBy('s.step_number')->get(['s.process_template_id', 's.workstation_id', 'w.line_id']);
        foreach ($publishedRoutes as $route) {
            $design = RouteDesignService::applicable($route);
            foreach ($lines->isEmpty() ? [$route->line_id] : $lines as $targetLine) {
                foreach ($design['steps'] as $step) {
                    $capability = $step['capability_id'] ?? null;
                    $candidates = $capability
                        ? app(StationAssignments::class)->stations($targetLine, $user->tenant_id, $capability)->modelKeys()
                        : ($targetLine == $route->line_id && isset($step['station']) ? [$step['station']] : []);
                    foreach ($candidates as $station) {
                        $steps->push((object) ['process_template_id' => 'route-'.$route->id.'-'.$targetLine,
                            'workstation_id' => $station, 'line_id' => $targetLine]);
                    }
                }
            }
        }
        if ($steps->isEmpty() && ! Execution::can($user, Execution::ENGINEER) && ! Execution::can($user, Execution::QUALITY)
            && ! WorkOrderPlanService::canPlan($user) && ! Execution::can($user, Execution::SUPERVISE)
            && ! $user->checkPermissionTo('approve work order changes')) {
            $request->attributes->set($key, null);

            return null;
        }

        $has = fn (string $permission) => Execution::can($user, $permission);
        $operate = $has(Execution::OPERATE);
        $device = $has(Execution::DEVICE);
        $fqc = $has(Execution::FINAL);
        $quality = $has(Execution::QUALITY);
        $engineering = $has(Execution::ENGINEER);
        $supervise = $has(Execution::SUPERVISE);
        $ship = $has(Execution::SHIP);
        $receive = $has(InspectionPermissions::RECEIVE);
        $buyer = $has(InspectionPermissions::CLOSE_RECEIVING);
        $disposition = $has(InspectionPermissions::DISPOSITION);
        $inspect = $user->can('viewAny', Inspection::class);
        $plan = WorkOrderPlanService::canPlan($user);
        $changeApprover = $has('approve work order changes');
        $floor = ($operate || $device || $fqc) && $assigned->isNotEmpty();
        if (! $floor && ($operate || $device || $fqc) && ! ($quality || $engineering || $supervise || $ship || $receive || $buyer || $inspect || $plan || $changeApprover)) {
            $tab = ['key' => 'lines', 'label' => '我的产线', 'url' => '/operator/select-line', 'prefixes' => ['/operator/select-line'], 'workspace' => true];
            $profile = ['tabs' => [$tab], 'home' => $tab, 'line' => null];
            $request->attributes->set($key, $profile);

            return $profile;
        }
        if (! ($floor || $quality || $engineering || $supervise || $ship || $receive || $buyer || $inspect || $plan || $changeApprover)) {
            $request->attributes->set($key, null);

            return null;
        }

        $qualified = DB::table('execution_qualifications')->where('user_id', $user->id)
            ->whereDate('valid_until', '>=', today())->whereIn('workstation_id', $steps->pluck('workstation_id'))->pluck('workstation_id');
        $starts = $steps->groupBy('process_template_id')->map(fn ($route) => $route->first()->workstation_id);
        $canSignMaterial = $operate && $qualified->intersect($starts)->isNotEmpty();
        $entries = [];
        $add = function (string $key, string $label, string $url, array $prefixes, ?string $area = null) use (&$entries) {
            $entries[$key] = compact('key', 'label', 'url', 'prefixes', 'area') + ['workspace' => true];
        };
        $area = function (string $key, string $label) use ($add) {
            $add($key, $label, '/operator/execution?area='.$key, $key === 'shipping' ? ['/operator/execution', '/logistics/loading'] : ['/operator/execution'], $key);
        };
        if ($floor) {
            $add('queue', $fqc && ! $operate ? '待放行工单' : '生产工单', '/operator/queue', ['/operator/queue', '/operator/workstation', '/operator/work-order', '/operator/packaging', '/operator/unit-labels']);
        }
        if ($receive || $buyer || $quality || $disposition) {
            $add('receiving', $receive ? '扫码收货' : '采购收货', '/operator/receiving', ['/operator/receiving']);
        }
        if ($inspect) {
            $add('inspections', '来料检验', '/operator/inspections', ['/operator/inspections']);
        }
        if ($receive || $canSignMaterial || $quality || $engineering) {
            $area('materials', $receive ? '工单发料' : ($canSignMaterial ? '领料签收' : '超领审批'));
        }
        if ($quality || $disposition || $buyer || $receive || $engineering) {
            $area('quality', $quality ? '质量与返工' : ($disposition ? '异常处置' : '来料异常'));
        }
        if ($ship) {
            $area('shipping', '销售发运');
        }
        if ($receive) {
            $area('inventory', '成品库存');
        }
        if ($plan || $engineering || $supervise || $quality || $changeApprover) {
            $area('setup', $plan ? '生产计划' : ($engineering ? '工艺设置' : ($supervise ? '岗位授权' : ($quality ? '质量标准' : '工程变更审批'))));
        }
        if ($engineering) {
            $add('standard-actions', '标准动作库', '/operator/standard-actions', ['/operator/standard-actions']);
        }
        if ($engineering && EngineeringWorkspace::canConfigure($user)) {
            $productTypes = route(EngineeringWorkspace::HOME, absolute: false);
            $add('product-types', 'Product Types', $productTypes, [$productTypes]);
        } elseif ($engineering || $quality) {
            $add('product-routes', '产品工艺路线', '/operator/product-routes', ['/operator/product-routes']);
        }
        $area('trace', '追溯查询');

        $priority = match (true) {
            $receive => ['receiving'], $ship => ['shipping'], $floor => ['queue'],
            $plan => ['setup'], $buyer => ['receiving'], $inspect => ['inspections'],
            $quality => ['quality'], default => ['setup', 'trace'],
        };
        $home = collect($priority)->first(fn ($id) => isset($entries[$id])) ?? array_key_first($entries);
        $entries = [$home => $entries[$home]] + $entries;
        $profile = ['tabs' => array_values($entries), 'home' => $entries[$home], 'line' => $lineId ?? ($assigned->count() === 1 ? $assigned->first() : null)];
        $request->attributes->set($key, $profile);

        return $profile;
    }

    public function homeUrl(array $profile, ?int $station = null): string
    {
        $url = $profile['home']['url'];
        $params = array_filter(['line' => $profile['line'], 'workstation' => $station]);

        return url($url).($params ? (str_contains($url,'?') ? '&' : '?').http_build_query($params) : '');
    }
}
