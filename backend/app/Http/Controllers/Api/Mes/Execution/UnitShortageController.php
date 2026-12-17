<?php

namespace App\Http\Controllers\Api\Mes\Execution;

use App\Http\Requests\Api\Mes\Execution\ExecutionJson;
use App\Http\Requests\Api\Mes\Execution\ExecutionRequest;
use App\Http\Requests\Api\Mes\Execution\UnitShortageRequest;
use App\Models\ExecutionUnitShortage;
use App\Models\SerialUnit;
use App\Models\User;
use App\Services\Execution\Execution;
use App\Services\Execution\StationAssignments;
use App\Services\Execution\StationBadgeAccess;
use App\Services\Execution\StepMaterials;
use App\Services\Execution\UnitQualitySignature;
use App\Services\Execution\UnitShortageService;
use App\Services\Production\OperatorWorkstationSelection;
use Illuminate\Http\JsonResponse;

class UnitShortageController
{
    public function __construct(private UnitShortageService $shortages) {}

    public function readiness(UnitShortageRequest $request, int $workOrder, StepMaterials $materials): JsonResponse
    {
        $order = Execution::order($workOrder, $request->user(), lock: false);

        return ExecutionJson::success($materials->diagnoseOrderReadiness($order));
    }

    public function index(UnitShortageRequest $request, ?int $serialUnit = null): JsonResponse
    {
        $unit = $this->unit($request, $serialUnit ?? (int) $request->validated('unit_id'));
        $rows = $request->validated('status') === 'all'
            ? ExecutionUnitShortage::where('tenant_id', $unit->tenant_id)->where('serial_unit_id', $unit->id)->orderBy('id')->get()
            : $this->shortages->openForUnit($unit);

        return ExecutionJson::success($rows->map(UnitShortageService::present(...)));
    }

    public function request(UnitShortageRequest $request): JsonResponse
    {
        $data = $request->validated();
        $unit = $this->unit($request, (int) $data['unit_id'], (int) $data['step_no']);
        $row = $this->shortages->request($unit, (int) $data['step_no'], (int) $data['material_id'],
            $data['material_revision'] ?? null, (float) $data['qty_short'], $data['kind'], $data['reason'], $request->user());

        return ExecutionJson::success(UnitShortageService::present($row), 201);
    }

    public function pending(UnitShortageRequest $request): JsonResponse
    {
        $actor = $request->user();
        $page = UnitShortageService::pendingQuery($actor)->paginate((int) $request->validated('per_page', 20));
        $page->setCollection(UnitShortageService::details($page->getCollection(), $actor));

        return ExecutionJson::page($page);
    }

    public function approve(UnitShortageRequest $request, int $shortage): JsonResponse
    {
        [$row] = $this->target($request, $shortage);

        return ExecutionJson::success(UnitShortageService::present($this->shortages->approve($row, $request->user())));
    }

    public function reject(UnitShortageRequest $request, int $shortage): JsonResponse
    {
        [$row] = $this->target($request, $shortage);

        return ExecutionJson::success(UnitShortageService::present($this->shortages->reject($row, $request->validated('reason'), $request->user())));
    }

    public function authorize(UnitShortageRequest $request, ?int $serialUnit = null): JsonResponse
    {
        $data = $request->validated();
        $unit = $this->unit($request, $serialUnit ?? (int) $data['unit_id'], (int) $data['step_no']);
        $authorizer = $this->authorizer($request);
        $shortage = $this->shortages->authorize($unit, (int) $data['step_no'], (int) $data['material_id'],
            $data['material_revision'] ?? null, (float) $data['qty_short'], $data['kind'], $data['reason'], $authorizer);
        $this->recordSecondary($request, $unit, $shortage, $authorizer);

        return ExecutionJson::success(UnitShortageService::present($shortage), 201);
    }

    public function resolve(UnitShortageRequest $request, int $shortage): JsonResponse
    {
        $data = $request->validated();
        [$row] = $this->target($request, $shortage);
        $station = $request->attributes->get('stationTerminal')?->workstation_id
            ?? app(OperatorWorkstationSelection::class)->storedWorkstationId($request);
        abort_if(isset($data['station_id']) && $station !== null && (int) $data['station_id'] !== (int) $station, 403);
        $resolved = $this->shortages->resolve($row, $data['scanned_identifier'], (float) $data['quantity'],
            $station ?? $data['station_id'] ?? null, $request->user(), $data['substitute_approval_id'] ?? null);

        return ExecutionJson::success(UnitShortageService::present($resolved));
    }

    public function cancel(UnitShortageRequest $request, int $shortage): JsonResponse
    {
        [$row, $unit] = $this->target($request, $shortage);
        $authorizer = $this->authorizer($request);
        $cancelled = $this->shortages->cancel($row, $request->validated('reason'), $authorizer);
        $this->recordSecondary($request, $unit, $cancelled, $authorizer);

        return ExecutionJson::success(UnitShortageService::present($cancelled));
    }

    public function authorizeReplay(ExecutionRequest $request, array $saved): void
    {
        $actor = $request->user();
        $terminal = $request->attributes->get('stationTerminal');
        if ($terminal) {
            abort_unless($terminal->tenant_id === $actor->tenant_id && $terminal->active_user_id === $actor->id
                && filled($terminal->session_id) && $terminal->session_id === $request->header('X-Station-Session'), 403);
        }
        abort_unless(in_array($request->command(), $terminal
            ? ['shortage-request', 'shortage-authorize', 'shortage-resolve', 'shortage-cancel']
            : ['shortage-authorize', 'shortage-approve', 'shortage-reject', 'shortage-resolve', 'shortage-cancel'], true), 403);
        // Recheck the command's current permissions and station without signing or applying it again.
        $context = app(UnitShortageRequest::class);
        $id = (int) ($request->route('shortage') ?? $saved['id'] ?? 0);
        $row = ExecutionUnitShortage::where('tenant_id', $actor->tenant_id)->findOrFail($id);
        abort_unless(($saved['id'] ?? null) === $row->id && ($saved['serial_unit_id'] ?? null) === $row->serial_unit_id
            && ($saved['work_order_id'] ?? null) === $row->work_order_id && ($saved['card_id'] ?? null) === $row->card_id
            && ($saved['step_no'] ?? null) === $row->step_no && ($saved['cycle'] ?? null) === $row->cycle
            && (int) ($request->route('serialUnit') ?? $row->serial_unit_id) === $row->serial_unit_id, 404);
        $this->unit($context, $row->serial_unit_id, $row->step_no, replay: $row);
    }

    private function target(UnitShortageRequest $request, int $id): array
    {
        $row = ExecutionUnitShortage::where('tenant_id', $request->user()->tenant_id)->findOrFail($id);

        return [$row, $this->unit($request, $row->serial_unit_id, $row->step_no)];
    }

    private function unit(UnitShortageRequest $request, int $id, ?int $stepNo = null, ?ExecutionUnitShortage $replay = null): SerialUnit
    {
        $data = $request->validated();
        $terminal = $request->attributes->get('stationTerminal');
        abort_if((isset($data['unit_id']) && (int) $data['unit_id'] !== $id)
            || (isset($data['step_no']) && (int) $data['step_no'] !== $stepNo), 404);
        $unit = OrderTravelerController::unit($request->user(), $id, lock: $replay === null && ! $request->isMethodSafe(), shiftSupport: $terminal !== null);
        $card = Execution::card($unit);
        abort_if($replay && ($unit->work_order_id !== $replay->work_order_id || $card->id !== $replay->card_id), 404);
        $station = $terminal?->workstation_id;
        if ($terminal) {
            abort_unless($unit->tenant_id === $terminal->tenant_id && (int) $unit->workOrder->line_id === (int) $terminal->workstation->line_id, 404);
        } elseif ($replay) {
            $station = $request->route()->getActionMethod() === 'resolve'
                ? app(OperatorWorkstationSelection::class)->storedWorkstationId($request) : null;
            $station ??= $data['station_id'] ?? null;
            if ($station !== null) {
                $workstation = OrderTravelerController::workstation($request->user(), (int) $station);
                abort_unless((int) $workstation->line_id === (int) $unit->workOrder->line_id, 404);
            }
        }
        abort_if($station !== null && isset($data['station_id']) && (int) $data['station_id'] !== (int) $station, 403);
        if ($stepNo !== null) {
            abort_if((isset($data['release']) && (int) $data['release'] !== (int) $card->release_id)
                || (isset($data['cycle']) && (int) $data['cycle'] !== Execution::stepCycle($card, $stepNo)),
                409, '工序轮次或工单锁版已变更，请刷新后核对。');
            if ($station !== null) {
                $step = Execution::unitStep(Execution::plan($card->release_id), $stepNo);
                $actual = app(StationAssignments::class)->actual($card, $step);
                // A missing part may itself be preventing the first station claim.
                abort_unless(in_array((int) $station, $actual === null ? StationAssignments::stationIds($step) : [$actual], true), 403);
            }
        }

        return $unit;
    }

    private function authorizer(UnitShortageRequest $request): User
    {
        $actor = $request->user();
        if (UnitShortageService::canAuthorize($actor)) {
            return $actor;
        }
        $terminal = $request->attributes->get('stationTerminal');
        abort_unless($terminal && Execution::can($actor, Execution::OPERATE), 403);
        $data = $request->validated();
        $badges = app(StationBadgeAccess::class);
        if (($data['auth_method'] ?? 'badge') === 'username') {
            $badges->countSecondaryIdentification($terminal);
            $matches = User::where('tenant_id', $terminal->tenant_id)->where('account_type', 'user')
                ->where(fn ($q) => $q->where('username', $data['username'])->orWhere('email', $data['username']))
                ->where(fn ($q) => $q->whereNull('worker_id')->orWhereHas('worker',
                    fn ($worker) => $worker->where('tenant_id', $terminal->tenant_id)->where('is_active', true)))
                ->limit(2)->get();
            $signer = $matches->first();
            abort_unless($matches->count() === 1 && $signer->id !== $actor->id && UnitShortageService::canAuthorize($signer)
                && $badges->hasLineAccess($signer, $terminal), 403, '次签账号不可用或未获本产线欠料放行权限。');

            return app(UnitQualitySignature::class)->verifyInspectionCredential($actor, $signer->id, $data['quality_method'], $data['quality_credential']);
        }
        $candidate = $badges->signingUser($terminal->tenant_id, $data['badge_code'], secondary: true);
        $signer = $badges->secondarySigner($terminal, [
            'method' => 'badge', 'badge_code' => $data['badge_code'],
            'kind' => $candidate && Execution::can($candidate, Execution::QUALITY) ? 'ipqc' : 'supervisor',
        ]);
        abort_unless($signer->id === $candidate?->id && UnitShortageService::canAuthorize($signer), 403);

        return app(UnitQualitySignature::class)->verifyInspectionCredential($actor, $signer->id, $data['quality_method'], $data['quality_credential']);
    }

    private function recordSecondary(UnitShortageRequest $request, SerialUnit $unit, ExecutionUnitShortage $shortage, User $authorizer): void
    {
        if ($authorizer->id !== $request->user()->id) {
            $terminal = $request->attributes->get('stationTerminal');
            Execution::event($unit, $authorizer, 'unit_shortage_secondary_signed', [
                'shortage_id' => $shortage->id, 'status' => $shortage->status, 'terminal_id' => $terminal->id,
                'identity_method' => $request->validated('auth_method', 'badge'),
                'primary_operator_id' => $request->user()->id, 'method' => $request->validated('quality_method'),
            ], $terminal->workstation_id);
        }
    }
}
