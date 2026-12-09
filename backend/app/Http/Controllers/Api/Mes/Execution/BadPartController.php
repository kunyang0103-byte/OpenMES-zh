<?php

namespace App\Http\Controllers\Api\Mes\Execution;

use App\Http\Requests\Api\Mes\Execution\ExecutionJson;
use App\Http\Requests\Api\Mes\Execution\ExecutionRequest;
use App\Models\ExecutionBadPartCase;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\Workstation;
use App\Services\Execution\BadPartWorkflowService;
use App\Services\Execution\Execution;
use App\Services\Execution\StationAssignments;
use App\Support\InspectionPermissions;
use App\Support\UnitSerialisation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class BadPartController
{
    public function __construct(private BadPartWorkflowService $workflow) {}

    public static function visible(User $actor)
    {
        return ExecutionBadPartCase::where('tenant_id', $actor->tenant_id)->whereIn(
            'work_order_id', WorkOrder::where('tenant_id', $actor->tenant_id)->forUser($actor)->select('id'),
        );
    }

    private function authorizeRead(User $actor): void
    {
        abort_unless(Execution::can($actor, Execution::OPERATE) || Execution::can($actor, Execution::QUALITY)
            || Execution::can($actor, InspectionPermissions::RECEIVE), 403);
    }

    public function index(ExecutionRequest $request): JsonResponse
    {
        $actor = $request->user();
        $this->authorizeRead($actor);
        $data = $request->validated();
        $query = self::visible($actor)->when($data['work_order_id'] ?? null, fn ($q, $id) => $q->where('work_order_id', $id))
            ->when($data['unit_id'] ?? null, fn ($q, $id) => $q->where('serial_unit_id', $id))
            ->when($data['q'] ?? null, fn ($q, $text) => $q->where(fn ($q) => $q->whereLike('case_no', "%$text%")
                ->orWhereLike('defective_identifier', "%$text%")));
        $counts = (clone $query)->pluck('status')->countBy();
        $page = $query->when($data['status'] ?? null, fn ($q, $status) => $q->where('status', $status))
            ->latest('id')->paginate($request->perPage());

        return ExecutionJson::success($page->items(), meta: [
            'page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(),
            'last_page' => $page->lastPage(), 'counts' => (object) $counts->all(),
        ]);
    }

    public function show(Request $request, int $case): JsonResponse
    {
        $actor = $request->user();
        $this->authorizeRead($actor);
        $row = self::visible($actor)->findOrFail($case);

        return ExecutionJson::success($row->load([
            'emergencyVoucher' => fn ($q) => $q->where('tenant_id', $actor->tenant_id),
            'removedComponent' => fn ($q) => $q->where('tenant_id', $actor->tenant_id),
            'replacementBinding' => fn ($q) => $q->where('tenant_id', $actor->tenant_id),
        ]));
    }

    public function register(ExecutionRequest $request, ?Workstation $terminal = null): JsonResponse
    {
        $actor = $request->user();
        $data = $request->validated();

        return DB::transaction(function () use ($actor, $data, $terminal) {
            $unit = OrderTravelerController::unit($actor, $data['unit_id'], lock: true);
            $card = Execution::card($unit);
            OrderTravelerController::checkFocus($card, $data);
            if (isset($data['station_id'])) {
                OrderTravelerController::workstation($actor, $data['station_id']);
            }
            if ($terminal) {
                Execution::authorize($actor, Execution::OPERATE);
                abort_unless((int) $unit->workOrder->line_id === (int) $terminal->line_id, 404);
                abort_if(isset($data['station_id']) && (int) $data['station_id'] !== $terminal->id, 403);
                abort_unless(isset($data['step']), 422, 'Select the affected operation.');
                $step = Execution::unitStep(Execution::plan($card->release_id), (int) $data['step']);
                app(StationAssignments::class)->at($unit, $card, $step, $actor, $terminal->id);
                if (! isset($data['component_id']) && filled($data['defective_identifier'] ?? null)) {
                    $identifier = app(UnitSerialisation::class)->normalize($data['defective_identifier']);
                    $bindings = $unit->components()->where('tenant_id', $actor->tenant_id)->installed()
                        ->whereRelation('batchStep', 'step_number', $step['number'])->where('identifier', $identifier)
                        ->limit(2)->pluck('id');
                    Execution::require($bindings->count() < 2, '该条码对应多个在装件，请选择原装件绑定。');
                    $data['component_id'] = $bindings->first();
                }
            }
            $case = $this->workflow->register([
                ...$data, 'serial_unit_id' => $unit->id, 'step_no' => $data['step'] ?? null,
                'station_id' => $terminal?->id ?? ($data['station_id'] ?? null),
                'defect_reason' => $data['defect_reason'] ?? $data['reason'],
                'defect_category' => $data['defect_category'] ?? $data['defect_code'] ?? null,
            ], $actor);

            return ExecutionJson::success($case, 201);
        });
    }

    public function update(ExecutionRequest $request, int $case): JsonResponse
    {
        $actor = $request->user();
        $data = $request->validated();
        $command = $request->command();
        abort_unless(match ($command) {
            'quarantine-scan' => BadPartWorkflowService::canQuarantine($actor),
            'bad-part-close' => Execution::can($actor, Execution::QUALITY),
            default => Execution::can($actor, Execution::OPERATE),
        }, 403);
        $row = self::visible($actor)->findOrFail($case);
        $allowed = match ($command) {
            'quarantine-scan' => $row->quarantine_scanned_at || $row->status === ExecutionBadPartCase::REGISTERED,
            'emergency-reissue' => $row->emergency_voucher_id || $row->status === ExecutionBadPartCase::QUARANTINED,
            'reinstall' => in_array($row->status, [ExecutionBadPartCase::REISSUED, ExecutionBadPartCase::REINSTALLED, ExecutionBadPartCase::CLOSED], true),
            'bad-part-close' => in_array($row->status, [ExecutionBadPartCase::REINSTALLED, ExecutionBadPartCase::CLOSED], true),
        };
        abort_unless($allowed, 409, 'The bad-part case is at a different stage.');
        if ($command === 'quarantine-scan' && isset($data['code'])) {
            $normalize = app(UnitSerialisation::class);
            abort_unless($row->defective_identifier && $normalize->normalize($data['code']) === $normalize->normalize($row->defective_identifier), 409);
        }
        if ($command === 'emergency-reissue') {
            $voucher = $this->workflow->requestEmergencyReissue($row, $actor, $data['notes'] ?? $data['reason'] ?? null);

            return ExecutionJson::success(['case' => $row->refresh(), 'voucher' => $voucher->load('lines')], 201);
        }
        if (isset($data['replacement_code'])) {
            $data['replacement_identifier'] = $data['replacement_code'];
        }
        if (isset($data['station_id'])) {
            OrderTravelerController::workstation($actor, $data['station_id']);
        }
        $result = match ($command) {
            'quarantine-scan' => $this->workflow->scanToQuarantine($row, $data['bin_code'] ?? $data['bin'], $actor),
            'reinstall' => $this->workflow->recordReinstall($row, $data, $actor),
            'bad-part-close' => $this->workflow->recordRetestAndClose($row, $data, $actor),
        };

        return ExecutionJson::success($result);
    }
}
