<?php

namespace App\Http\Controllers\Api\Mes\Core;

use App\Http\Controllers\Api\Mes\Concerns\RespondsWithMesJson;
use App\Http\Controllers\Controller;
use App\Models\ExecutionBadPartCase as BadPart;
use App\Models\ExecutionMaterialVoucher as Voucher;
use App\Models\Inspection;
use App\Models\ProductRevision;
use App\Models\Shift;
use App\Models\WorkOrder;
use App\Services\Execution\Execution;
use App\Services\Execution\ProductionShiftReport;
use App\Services\Execution\RouteDesignService;
use App\Support\ShiftWindow;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class HomeController extends Controller
{
    use RespondsWithMesJson;

    public function __invoke(Request $request, ProductionShiftReport $reports, RouteDesignService $routes): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor->hasAnyRole(['Admin', 'Supervisor'])
            || $actor->hasAnyPermission([Execution::SUPERVISE, 'manage system settings']), 403);

        $tenant = $actor->tenant_id;
        $businessDate = ShiftWindow::current(null, Shift::forActiveTenantLines($tenant))->businessDate;
        $anchor = Carbon::parse($businessDate);
        $orders = WorkOrder::where('tenant_id', $tenant)->forUser($actor)->whereIn('status', WorkOrder::ACTIVE_STATUSES);
        $output = $reports->dailyOutput($actor, null, $anchor->copy()->subDay(), $anchor->copy()->addDay()->endOfDay());
        $openReworks = DB::table('execution_reworks as rw')
            ->join('execution_cards as c', 'c.id', '=', 'rw.card_id')
            ->whereIn('c.work_order_id', WorkOrder::where('tenant_id', $tenant)->forUser($actor)->select('id'))
            ->whereNull('rw.closed_at')
            ->count();

        $revisions = ProductRevision::whereHas('productType', fn ($query) => $query->where('tenant_id', $tenant));
        $drafts = DB::table('execution_route_versions')->where('version', 0)
            ->whereIn('product_revision_id', (clone $revisions)->select('id'))->get();
        $products = $revisions->whereKey($drafts->pluck('product_revision_id'))->get()->keyBy('id');
        $pendingApprovals = $drafts->filter(function ($draft) use ($routes, $products, $actor) {
            $revision = $products->get($draft->product_revision_id);
            if (! $revision) {
                return false;
            }
            $inspection = $routes->inspection($revision, $draft, $actor);

            return ($inspection['requires_quality'] ?? false) && ! $inspection['reviewed'];
        })->count();

        return $this->ok([
            'active_work_orders_count' => (clone $orders)->count(),
            'good_output_today' => $output->get($businessDate, 0),
            'pending_material_vouchers_count' => Voucher::where('tenant_id', $tenant)
                ->whereIn('status', [Voucher::REQUESTED, Voucher::PICKING, Voucher::ISSUED, Voucher::PARTIAL_RECEIVED, Voucher::DISCREPANCY])->count(),
            'urgent_bad_part_cases_count' => BadPart::where('tenant_id', $tenant)
                ->whereNotIn('status', [BadPart::CLOSED, BadPart::CANCELLED])
                ->where(fn ($cases) => $cases->where('status', BadPart::REISSUE_REQUESTED)
                    ->orWhereHas('emergencyVoucher', fn ($voucher) => $voucher->where('tenant_id', $tenant)->where('priority', 'urgent')))->count(),
            'open_reworks_count' => $openReworks,
            'open_quality_holds_count' => ProductionShiftReport::holdsForTenant($tenant)->whereNull('h.cleared_at')->count(),
            'pending_iqc_inspections_count' => Inspection::where('tenant_id', $tenant)->where('status', Inspection::STATUS_PENDING)->count(),
            'pending_route_approvals_count' => $pendingApprovals,
            'recent_active_work_orders' => $orders->latest('updated_at')->latest('id')->limit(8)
                ->get(['id', 'order_no', 'status', 'line_id', 'planned_qty', 'produced_qty', 'updated_at']),
        ]);
    }
}
