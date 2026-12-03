<?php

namespace App\Http\Controllers\Web\Operator;

use App\Enums\ChangeRequestStatus;
use App\Http\Controllers\Controller;
use App\Models\ProductRevision;
use App\Services\Execution\EngineeringChangeService;
use App\Services\Execution\Execution;
use App\Services\WorkOrder\ChangeRequestService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class EngineeringChangeController extends Controller
{
    public function __invoke(Request $request, string $operation, EngineeringChangeService $engineering, ChangeRequestService $requests): RedirectResponse
    {
        $fields = match ($operation) {
            'propose' => ['revision_id' => 'required|integer|min:1', 'reason' => 'required|string|max:1500'],
            'apply' => ['confirm_units' => 'accepted', 'impact_token' => 'required|string|size:64', 'migrate_cards' => 'sometimes|array',
                'migrate_cards.*' => 'integer|min:1|distinct'],
            'reject' => ['reason' => 'required|string|max:1500'],
            'resolve' => ['card_id' => 'required|integer|min:1', 'resolution' => 'required|in:retain,retest', 'notes' => 'required|string|max:1500',
                'target_step' => [Rule::requiredIf($request->input('resolution') === 'retest'), 'integer', 'min:1'],
                'test_step' => [Rule::requiredIf($request->input('resolution') === 'retest'), 'integer', 'min:1']],
            'approve', 'quality', 'cancel' => [],
            default => abort(404),
        };
        $data = $request->validate(['order_id' => 'required|integer|min:1',
            ...($operation === 'propose' ? [] : ['change_id' => 'required|integer|min:1']), ...$fields]);
        $actor = $request->user();

        try {
            $order = DB::transaction(function () use ($operation, $data, $actor, $engineering, $requests) {
                $order = Execution::order($data['order_id'], $actor);
                if ($operation === 'propose') {
                    $engineering->propose($order, ProductRevision::where('product_type_id', $order->product_type_id)->findOrFail($data['revision_id']), $data['reason'], $actor);

                    return $order;
                }
                $change = $order->changeRequests()->lockForUpdate()->findOrFail($data['change_id']);
                abort_unless(EngineeringChangeService::isSerialChange($change), 404);
                match ($operation) {
                    'approve' => $change->status === ChangeRequestStatus::Approved ? null : $requests->approve($change, $actor),
                    'quality' => $engineering->qualitySign($change, $actor),
                    'reject' => $requests->reject($change, $actor, $data['reason']),
                    'cancel' => $change->status === ChangeRequestStatus::Cancelled ? null : $requests->cancel($change, $actor),
                    'apply' => $change->status === ChangeRequestStatus::Applied ? null : $requests->apply($change, $actor, $data),
                    'resolve' => $engineering->resolve($change, $data, $actor),
                };

                return $order;
            });
        } catch (\DomainException $error) {
            throw ValidationException::withMessages(['engineering_change' => $error->getMessage()]);
        }

        return redirect()->route('operator.execution.index', ['area' => 'setup', 'order' => $order->order_no,
            ...($operation === 'propose' ? [] : ['engineering_change' => $data['change_id']])])->with('success', '工程变更记录已保存。');
    }
}
