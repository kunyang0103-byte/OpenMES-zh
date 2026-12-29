<?php

namespace App\Http\Controllers\Web\Packaging;

use App\Http\Controllers\Controller;
use App\Models\WorkOrder;
use App\Models\WorkOrderEan;
use App\Rules\VisibleToCaller;
use App\Services\Execution\Execution;
use App\Services\Execution\ReleaseService;
use Illuminate\Http\Request;
use Inertia\Inertia;

class PackagingEanController extends Controller
{
    public function index(Request $request)
    {
        $search = (string) $request->query('search', '');

        $controlledProducts = ReleaseService::managedProductIds();
        $workOrders = WorkOrder::with('productType', 'eans')->whereNull('execution_release_id')
            ->where(fn ($q) => $q->whereNull('product_type_id')->orWhereNotIn('product_type_id', $controlledProducts))
            ->when($search !== '', fn ($q) => $q->whereContains('order_no', $search))
            ->orderBy('order_no')
            ->paginate(30)
            ->withQueryString();

        return Inertia::render('packaging/eans/Index', [
            'workOrders' => $workOrders,
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'work_order_id' => ['bail', 'required', 'integer', new VisibleToCaller(fn () => WorkOrder::query())],
            'ean' => 'required|string|max:100|unique:work_order_eans,ean',
        ]);

        $order = WorkOrder::findOrFail($validated['work_order_id']);
        Execution::require(! $order->execution_release_id && ! ReleaseService::managedProduct($order->product_type_id),
            '受控工单按成品 SN 包装，无须配置 EAN 数量码。');
        WorkOrderEan::create($validated);

        return back()->with('success', __('EAN code added.'));
    }

    public function destroy(WorkOrderEan $ean)
    {
        $ean->delete();

        return back()->with('success', __('EAN code removed.'));
    }
}
