<?php

namespace App\Http\Requests\Api\Mes\Execution;

use App\Http\Controllers\Api\Mes\Execution\ShippingController;
use App\Http\Requests\Execution\CrewCheckinRequest;
use App\Http\Requests\Execution\InspectionActionRequest;
use App\Models\ExecutionStationException;
use App\Models\Shipment;
use App\Services\Execution\Execution;
use App\Services\Execution\InspectionDefinition;
use App\Services\Execution\ProcessInspectionService;
use App\Services\Execution\SalesDispatchService;
use App\Services\Execution\SemiFinishedStockService;
use App\Services\Execution\StationBadgeAccess;
use App\Services\Execution\UnitLabelService;
use App\Support\UnitSerialisation;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;

class ExecutionRequest extends FormRequest
{
    // The receipt middleware must enforce the same grants before inspecting idempotency keys.
    public static function allowsQualityCommand(Request $request): bool
    {
        return match ($request->route()?->getName()) {
            'mes-execution.clear-hold', 'mes-execution.clear-hold-prepare' => Execution::can($request->user(), Execution::QUALITY),
            'mes-execution.fqc', 'mes-execution.fqc-prepare' => Execution::can($request->user(), Execution::FINAL),
            'mes-execution.fqc-reject' => Execution::can($request->user(), Execution::FINAL) || Execution::can($request->user(), Execution::QUALITY),
            default => true,
        };
    }

    public function authorize(): bool
    {
        $route = $this->route();
        if (! self::allowsQualityCommand($this)) {
            return false;
        }
        if ($this->command() === 'semi-finished-store') {
            return SemiFinishedStockService::authorized($this->user());
        }
        if (in_array($this->command(), ['claim', 'repair', 'handover', 'rework-claim', 'rework-handover', 'rework-repair'], true)) {
            return Execution::can($this->user(), Execution::OPERATE);
        }
        if (in_array($this->command(), ['bad-part-dispose', 'reassign', 'release-claim'], true)) {
            return Execution::can($this->user(), Execution::SUPERVISE) || Execution::can($this->user(), Execution::QUALITY)
                || ($this->command() === 'release-claim' && Execution::can($this->user(), Execution::OPERATE));
        }
        if ($this->command() === 'bad-part-register') {
            return Execution::can($this->user(), Execution::QUALITY) || Execution::can($this->user(), Execution::OPERATE);
        }
        if ($this->routeIs('mes-inline.bad-part-inline', 'mes-inline.bad-part-options')) {
            return Execution::can($this->user(), Execution::OPERATE);
        }
        if (in_array($this->command(), ['rework', 'preassembly-disposition-prepare', 'preassembly-disposition'], true)) {
            return Execution::can($this->user(), Execution::QUALITY);
        }
        if ($this->command() === 'station-exceptions') {
            return collect(['view work orders', Execution::OPERATE, Execution::QUALITY, Execution::SUPERVISE, Execution::FINAL])
                ->contains(fn ($permission) => Execution::can($this->user(), $permission));
        }
        if (in_array($this->command(), ['batch-launch', 'order-labels'], true)) {
            return UnitLabelService::canBatchManageLabels($this->user());
        }

        return $route->getControllerClass() !== ShippingController::class
            || ! in_array($route->getActionMethod(), ['dispatch', 'create', 'change', 'updateLogistics'], true)
            || Execution::can($this->user(), Execution::SHIP);
    }

    public function command(): string
    {
        return (string) str($this->route()->getName())->afterLast('.');
    }

    protected function passedValidation(): void
    {
        // A cardless registration has no unit from which the command receipt can infer line access.
        if (in_array($this->command(), ['bad-part-register', 'bad-part-inline'], true) && ! $this->validated('unit_id')) {
            $order = Execution::order($this->validated('work_order_id'), $this->user(), lock: false, shiftSupport: true);
            if ($terminal = $this->attributes->get('stationTerminal')) {
                abort_unless((int) $order->line_id === (int) $terminal->workstation->line_id, 404);
            }
        }
    }

    protected function prepareForValidation(): void
    {
        $data = in_array($this->command(), ['shipment-create', 'shipment-logistics'], true)
            ? SalesDispatchService::logisticsFields($this->input()) : [];
        foreach (['focus', 'items', 'values', 'measurements', 'checks', 'container', 'binding'] as $key) {
            if (is_string($value = $this->input($key))) {
                $data[$key] = json_decode($value, true) ?? $value;
            }
        }

        $this->merge($data);
        $focus = $this->input('focus');
        $binding = $this->input('binding');
        $container = $this->input('container');
        $aliases = [
            'request_key' => in_array($this->command(), ['label-reprint', 'batch-launch'], true)
                ? ($this->header('Idempotency-Key') ?? $this->input('operation')) : null,
            'unit_id' => $this->input('serial_unit_id', is_array($focus) ? ($focus['unit'] ?? null) : $this->input('unit')),
            'step' => (is_array($focus) ? ($focus['step'] ?? null) : null) ?? $this->input('number', $this->input('step_no')),
            'cycle' => (is_array($focus) ? ($focus['cycle'] ?? null) : null) ?? $this->input('operation_cycle'),
            'release' => (is_array($focus) ? ($focus['release'] ?? null) : null) ?? $this->input('operation_release'),
            'item_id' => $this->input('field_id'),
            'badge_code' => $this->input('signer_badge'),
            'photo' => $this->file('file'),
            'component_id' => $this->input('component_binding_id', $this->input('removed_component_id',
                is_array($binding) && ($binding['kind'] ?? null) === 'component' ? ($binding['id'] ?? null) : null)),
            'carton_id' => $this->input('carton', is_array($container) && ($container['type'] ?? null) === 'carton' ? ($container['id'] ?? null) : null),
            'pallet_id' => $this->input('pallet', is_array($container) && ($container['type'] ?? null) === 'pallet' ? ($container['id'] ?? null) : null),
        ];
        if ($this->command() === 'reassign') {
            $aliases['target_user_id'] = $this->input('assignee_id', $this->input('user_id'));
        }
        if ($this->command() === 'bad-part-dispose') {
            $aliases['disposition'] = $this->input('quarantine_disposition');
            $aliases['notes'] = $this->input('quarantine_disposition_notes', $this->input('reason'));
            $aliases['reference'] = $this->input('quarantine_disposition_ref');
        }
        if ($this->routeIs('mes-inline.rework-*')) {
            $aliases['scanned_unit'] = $this->input('serial', $this->input('scan'));
            $aliases['reason'] = $this->input('repair_notes', $this->input('notes'));
            $aliases['station_id'] = $this->input('workstation_id');
        }

        foreach ($aliases as $key => $value) {
            if ($value !== null && ! $this->exists($key) && ! $this->hasFile($key)) {
                if ($value instanceof UploadedFile) {
                    $this->files->set($key, $value);
                } else {
                    $this->merge([$key => $value]);
                }
            }
        }

        $values = $this->input('values');
        if (! $this->exists('items') && is_array($values) && ! array_is_list($values)) {
            $this->merge(['items' => array_map(fn ($key, $value) => ['item_id' => $key, 'value' => $value, 'note' => $this->input('note')],
                array_keys($values), array_values($values))]);
        }
    }

    public function rules(): array
    {
        $id = 'integer|min:1|max:9007199254740991';
        $requiredId = 'required|'.$id;
        $optionalId = 'sometimes|nullable|'.$id;
        $text = 'required|string|max:100';
        $identifier = 'string|max:'.UnitSerialisation::IDENTIFIER_MAX_LENGTH;
        $reason = 'required|string|max:1500';
        $decimal = 'required|numeric|decimal:0,4|min:0.0001|max:999999999';
        $serial = ['serial' => 'required_without:unit_id|'.$identifier, 'unit_id' => $optionalId];
        $page = ['page' => 'sometimes|integer|min:1', 'per_page' => 'sometimes|integer|between:1,100', 'q' => 'sometimes|nullable|string|max:120'];
        $transportMode = 'in:'.implode(',', Shipment::TRANSPORT_MODES);
        $logistics = [
            'transport_mode' => 'sometimes|nullable|'.$transportMode,
            'carrier' => 'sometimes|nullable|string|max:255',
            'vehicle_no' => ['sometimes', 'nullable', 'string', 'max:64', 'regex:/^[\p{Han}A-Za-z0-9][\p{Han}A-Za-z0-9 ·•\-]*$/u'],
            'driver_name' => 'sometimes|nullable|string|max:100',
            'driver_phone' => ['sometimes', 'nullable', 'string', 'max:64', 'regex:/^[0-9+\-() \/,，、]+$/u'],
            'erp_outbound_no' => ['sometimes', 'nullable', 'string', 'max:128', 'regex:'.Shipment::IDENTIFIER_REGEX],
            'notes' => 'sometimes|nullable|string|max:2000',
        ];
        $focus = ['step' => $requiredId, 'cycle' => $requiredId, 'release' => $requiredId];
        $station = ['station_id' => $this->routeIs('mes-inline.*') ? $optionalId : $requiredId];
        $work = [...$serial, ...$station, 'step' => $requiredId, 'cycle' => $optionalId, 'release' => $optionalId];
        $inspection = [...$focus, ...$station, 'unit_id' => $optionalId];
        $key = ['required', 'string', 'regex:/^[a-z][a-z0-9_]{0,39}$/'];
        $action = [...$inspection, 'action_id' => $key];
        $terminalMutual = $this->routeIs('mes-inline.sign') && $this->input('role') === 'mutual';
        $file = ['original' => 'required|file|max:10240'];
        $task = ['task' => 'required|uuid'];
        $inlineTest = [...$focus, 'unit_id' => $requiredId, ...$task];
        $manual = [...$file, 'run_key' => 'required|string|max:120', 'verdict' => 'required|in:pass,fail,rework', 'ended_at' => 'required|date',
            'measurements' => 'nullable|array|list|max:50', 'measurements.*' => [function ($attribute, $value, $fail) {
                if (is_array($value)) {
                    if (array_diff(array_keys($value), ['id', 'value', 'unit']) || ! is_string($value['id'] ?? null)
                        || mb_strlen($value['id']) > 100 || ! is_scalar($value['value'] ?? null)
                        || mb_strlen((string) $value['value']) > 200) {
                        $fail('请输入有效的测试项标识与实测值。');
                    }
                } elseif (! is_scalar($value) || mb_strlen((string) $value) > 200) {
                    $fail('请输入有效的测试实测值。');
                }
            }], 'reason' => $reason];
        $interrupt = ['reason' => $reason, 'original' => 'nullable|file|max:10240'];
        $checks = ['checks' => 'present|array|list|max:100', 'checks.*' => 'required|string|max:200|distinct:strict'];
        $entries = ['records' => 'sometimes|array|max:16', 'records.*' => 'required|string|max:250', 'feeders' => 'sometimes|array|max:16',
            'feeders.*' => $text, 'stock_feeders' => 'sometimes|array|max:16', 'stock_feeders.*' => 'required|array|max:20',
            'stock_feeders.*.*' => 'required|string|max:32'];
        $packing = ['unit_id' => $requiredId, 'step' => $optionalId, 'cycle' => $optionalId, 'release' => $optionalId];
        $credentials = ['quality_challenge' => 'required|string|max:4096', 'quality_method' => 'required|in:pin,password',
            'quality_credential' => 'required|string|max:512'];
        $target = ['target_order' => 'nullable|'.$id, 'release' => 'required_with:target_order|nullable|'.$id,
            'step' => 'required_with:target_order|nullable|'.$id, 'feeder' => 'required_with:target_order|nullable|string|max:48'];
        $reinstall = ['replacement_binding_id' => $optionalId, 'replacement_identifier' => 'nullable|string|max:128',
            'quantity' => 'sometimes|'.substr($decimal, 9), 'substitute_approval_id' => $optionalId];
        $qualityUnit = [...$serial, 'station_id' => $optionalId];
        $reworkUnit = [...$qualityUnit, 'rework_id' => $optionalId, 'step' => $optionalId, 'cycle' => $optionalId, 'release' => $optionalId];
        $recheckRules = [
            'recheck_scope' => 'sometimes|nullable|in:full_downstream,targeted',
            'recheck_steps' => 'sometimes|nullable|array|list|max:50',
            'recheck_steps.*' => 'required|integer:strict|min:1|max:999999|distinct',
        ];
        $override = ['max_rework_override_reason' => 'nullable|string|max:1500'];

        $rules = match ($this->command()) {
            'station-exceptions' => [
                ...$page, 'status' => 'nullable|in:open,resolved', 'category' => 'nullable|in:'.implode(',', ExecutionStationException::CATEGORIES),
                'line_id' => $optionalId, 'workstation_id' => $optionalId, 'work_order_id' => $optionalId, 'serial_unit_id' => $optionalId,
            ],
            'orders' => [...$page, 'line' => $optionalId, 'line_id' => $optionalId, 'status' => 'sometimes|string|max:32', 'search' => 'sometimes|'.$identifier],
            'traveler' => ['unit_id' => $optionalId, 'step' => 'required_with:cycle|'.$id, 'station_id' => $optionalId,
                'tab' => 'sometimes|in:steps,materials,inspection,tests,rework,packing'],
            'launch' => [...$station, 'psn' => 'nullable|'.$identifier, 'sn' => 'nullable|'.$identifier, 'request_key' => 'nullable|uuid'],
            'batch-launch' => [
                'quantity' => 'required|integer|between:1,500',
                'station_id' => $optionalId,
                'serials' => 'sometimes|array|list|max:500',
                'serials.*' => 'required|'.$identifier.'|distinct:strict',
                'request_key' => 'nullable|uuid',
            ],
            'order-labels' => [
                'unit_ids' => ['sometimes', 'nullable', 'string', 'max:4000', 'regex:/^[1-9][0-9]*(?:,[1-9][0-9]*)*$/'],
                'scope' => 'sometimes|in:all,unconfirmed',
            ],
            'order-preparation' => [
                'release_id' => $requiredId,
                'action_id' => 'required|string|max:48',
                'station_id' => $requiredId,
            ],
            'label-confirm' => [...$station, 'scan' => 'required|'.$identifier],
            'label-reprint' => [...$station, 'mode' => 'required|in:readable,unreadable', 'scan' => 'required_if:mode,readable|nullable|'.$identifier,
                'reason' => 'required|string|max:500', 'evidence' => 'required_if:mode,unreadable|nullable|string|max:500', 'request_key' => 'required|uuid',
                ...($this->routeIs('mes-inline.label-reprint') ? [
                    'unit_id' => $requiredId,
                    'badge_code' => ['required_if:mode,unreadable', 'prohibited_unless:mode,unreadable', ...StationBadgeAccess::CODE_RULES],
                    'quality_method' => 'required_if:mode,unreadable|prohibited_unless:mode,unreadable|in:pin,password',
                    'quality_credential' => 'required_if:mode,unreadable|prohibited_unless:mode,unreadable|string|max:512',
                ] : [])],
            'bind-final-sn' => [...$work, 'serial' => 'nullable|'.$identifier, 'code' => 'required|'.$identifier, 'rescan' => 'nullable|'.$identifier,
                'psn' => 'nullable|'.$identifier, 'action_id' => 'sometimes|string|max:40'],
            'start' => [...$work, 'serial' => 'required_if:time_mode,scan|required_without:unit_id|'.$identifier,
                'unit_id' => 'required_if:time_mode,scan|'.$id, 'time_mode' => 'sometimes|in:manual,scan'],
            'bind' => [...$work, 'step' => $optionalId, 'lot' => 'required|'.$identifier, 'quantity' => $decimal, 'substitute_approval_id' => $optionalId],
            'remove' => [...$work, 'step' => $optionalId, 'component_id' => $requiredId, 'reason' => $reason, 'restore_quota' => 'sometimes|boolean'],
            'route-task' => [...$work, 'kind' => 'required|in:feeder,signer', 'key' => 'required|string|max:48', 'reference' => 'nullable|string|max:100',
                'notes' => 'nullable|string|max:500'],
            'finish' => [...$work, ...$checks, ...$entries],
            'crew-checkin', 'crew-checkout' => [...$work, ...CrewCheckinRequest::fields($this->command() === 'crew-checkin')],
            'station-actions' => [...$serial, ...$station, ...$focus, ...$checks,
                'records' => 'sometimes|array|max:16', 'records.*' => 'required|string|max:250'],
            'return-station' => [...$work, 'reason' => $reason],
            'semi-finished' => [...$page, 'q' => 'sometimes|nullable|'.$identifier, 'pending_page' => $page['page'], 'stocked_page' => $page['page']],
            'semi-finished-store' => ['location_code' => 'required|string|max:128'],
            'store-product' => [...$serial, 'station_id' => $optionalId, 'bin' => $text, ...$entries,
                'checks' => 'sometimes|array|list|max:100', 'checks.*' => 'required|string|max:200'],
            'inspection' => ['step' => $requiredId, 'cycle' => $optionalId, 'action_id' => 'sometimes|string|max:40'],
            'record' => [...$action, 'inspector_role' => 'sometimes|in:self,ipqc', 'items' => 'required|array|list|min:1|max:100', 'items.*' => 'array:item_id,value,note',
                'items.*.item_id' => [...$key, 'distinct:strict'], 'items.*.value' => ['present', InspectionDefinition::exactDecimalRule(...)],
                'items.*.note' => 'nullable|string|max:2000'],
            'evidence-upload' => [...$action, 'item_id' => $key, 'photo' => ProcessInspectionService::PHOTO_RULE],
            'evidence-delete' => [...$inspection, 'action_id' => 'sometimes|string|max:40', 'item_id' => 'sometimes|string|max:40', 'reason' => $reason],
            'mobile-token' => [...$action, 'item_id' => $key],
            'sign' => [...$action, 'role' => 'required|in:self,mutual,supervisor',
                'quality_method' => 'sometimes|in:session,badge,password,pin',
                'signer_id' => $optionalId, 'quality_credential' => 'nullable|required_if:quality_method,password,pin|string|max:512',
                'quality_challenge' => 'sometimes|string|max:4096',
                'badge_code' => 'nullable|required_if:quality_method,badge|string|max:100',
                ...($terminalMutual ? InspectionActionRequest::terminalMutualRules() : [])],
            'sign-prepare' => [...$action, 'role' => 'required|in:mutual', 'badge_code' => $text, 'signer_id' => $optionalId],
            'ng-hold' => [...$inspection, 'reason' => 'sometimes|nullable|string|max:1500', 'defect_code_id' => $optionalId],
            'mobile-upload' => ['photo' => ProcessInspectionService::PHOTO_RULE],
            'test-tasks' => [...$work, 'unit_id' => $requiredId, 'sn' => 'required|'.$identifier, 'serial' => 'nullable|'.$identifier],
            'test-start' => [],
            'test-interrupt' => $interrupt,
            'test-match' => ['run_key' => 'required|string|max:120', 'confirmed' => 'accepted'],
            'test-manual' => $manual,
            'test-upload' => [...$station, ...$file],
            'test-review' => ['reason' => $reason],
            'inline-manual' => [...$inlineTest, ...$manual],
            'inline-interrupt' => [...$inlineTest, ...$interrupt],
            'inline-upload' => [...$inlineTest, ...$file],
            'unit-packaging-unpack' => ['station_id' => $optionalId, 'reason' => $reason],
            'unit-packaging-carton-discard' => ['station_id' => $optionalId],
            'packaging' => $packing,
            'cartons', 'pallets' => [...$packing, 'code' => ['nullable', 'string', 'max:30', 'regex:/\A[A-Za-z0-9][A-Za-z0-9_.\/-]*\z/'],
                'pallet_id' => $optionalId],
            'scan-unit' => [...$packing, 'serial' => 'required|'.$identifier, 'carton_id' => $optionalId, 'pallet_id' => $optionalId],
            'carton-pallet' => [...$packing, 'pallet_id' => $requiredId],
            'unpack' => [...$packing, 'reason' => $reason],
            'carton-close', 'carton-discard', 'pallet-close' => $packing,
            'put-away' => [...$packing, 'bin' => $text, 'carton_id' => $optionalId, 'pallet_id' => $optionalId,
                'checks' => 'sometimes|array|list|max:100', 'checks.*' => 'required|string|max:200', ...$entries],
            'print-result' => ['status' => 'required|in:printed,failed', 'message' => 'nullable|string|max:500'],
            'bad-parts' => [...$page, 'status' => 'sometimes|string|max:32', 'work_order_id' => $optionalId, 'unit_id' => $optionalId],
            'bad-part-options' => ['work_order_id' => 'required_with:unit_id,step|nullable|'.$id,
                'unit_id' => $this->routeIs('mes-inline.bad-part-options') ? $optionalId : 'required_with:step|nullable|'.$id, 'step' => $optionalId],
            'bad-part-register', 'bad-part-inline' => [
                'unit_id' => $optionalId,
                'component_id' => $optionalId, 'defect_code_id' => $optionalId,
                'work_order_id' => 'required_without:unit_id|nullable|'.$id, 'material_id' => 'required_without:unit_id|nullable|'.$id,
                'material_lot_id' => 'required_without:unit_id|nullable|'.$id,
                'material_revision' => 'nullable|string|max:80', 'step' => $optionalId, 'cycle' => $optionalId, 'release' => $optionalId,
                'quantity' => 'required_without:unit_id|'.substr($decimal, 9), 'station_id' => $optionalId, 'defect_category' => 'nullable|string|max:64',
                'defective_identifier' => 'nullable|string|max:128', 'defect_reason' => 'required_without:reason|string|max:1500', 'reason' => 'sometimes|'.$reason,
                'defect_code' => 'sometimes|string|max:64', 'raise_hold' => 'sometimes|boolean', 'retest_step_no' => $optionalId, ...$override],
            'quarantine-scan' => ['bin_code' => 'required_without:bin|string|max:128', 'bin' => 'sometimes|string|max:128', 'code' => 'sometimes|string|max:128'],
            'bad-part-dispose' => ['disposition' => 'required|in:scrapped,returned_to_supplier,reinspected_ok',
                'notes' => 'nullable|string|max:1500', 'reference' => 'nullable|string|max:120'],
            'emergency-reissue' => ['notes' => 'nullable|string|max:1500', 'reason' => 'nullable|string|max:1500'],
            'reinstall' => [...$reinstall, 'station_id' => $optionalId, 'replacement_code' => 'sometimes|string|max:128',
                'replacement_source_mode' => 'sometimes|in:emergency_voucher,lineside_pool',
                'repair_notes' => 'sometimes|string|max:1500', 'rework_id' => $optionalId,
                'replacement_binding_ids' => 'sometimes|array|list|min:1|max:50', 'replacement_binding_ids.*' => $requiredId.'|distinct',
                'replacements' => 'sometimes|array|list|min:1|max:50', 'replacements.*' => 'required|array:replacement_binding_id,replacement_identifier,quantity,substitute_approval_id',
                ...collect($reinstall)->mapWithKeys(fn ($rule, $field) => ["replacements.*.$field" => $rule])->all()],
            'bad-part-close' => ['retest_id' => $optionalId, 'reinspection_id' => $optionalId, 'structured_reinspection_hold_id' => $optionalId, 'verified_pass_id' => $optionalId],
            'bad-part-cancel' => ['reason' => $reason],
            'preassembly', 'batches', 'catalog' => [...$page, 'batch' => $optionalId, 'target_order' => $optionalId, 'work_order' => $optionalId,
                'q' => $this->command() === 'batches' ? 'sometimes|nullable|'.$identifier : $page['q'],
                'status' => 'sometimes|string|max:32', 'revision_id' => $optionalId],
            'batch-create' => [...$target, 'request_id' => 'required|uuid', 'quantity' => 'required|integer|between:1,9999',
                'location' => $requiredId, 'option' => 'required_without:target_order|nullable|string|size:64'],
            'batch-receive' => ['serial' => 'required|'.$identifier],
            'batch-inspect' => ['passed' => 'required|boolean', 'note' => $reason],
            'allocation' => [...$target, 'batch' => $requiredId, 'request_id' => 'required|uuid', 'quantity' => 'required|integer|between:1,9999',
                'reason' => $reason, 'from' => 'required_without:target_order|nullable|'.$id],
            'detach' => ['serial' => 'required|'.$identifier, 'code' => 'required|string|max:32', 'station' => $requiredId, 'reason' => 'required|string|max:1000'],
            'preassembly-disposition-prepare', 'preassembly-disposition' => [
                'unit_id' => $requiredId, 'code' => 'required|string|max:32', 'decision' => 'required|in:recover,quarantine',
                'reason' => 'required|string|max:1000', ...($this->command() === 'preassembly-disposition' ? $credentials : []),
            ],
            'shipments' => [...$page, 'status' => 'sometimes|in:planned,loading,confirmed,cancelled', 'sales_order' => 'sometimes|string|max:80',
                'transport_mode' => 'sometimes|'.$transportMode],
            'dispatch-scan' => ['barcode' => 'required|'.$identifier, 'sales_order' => 'nullable|string|max:80'],
            'shipment-create' => ['shipment_no' => ['nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9][A-Za-z0-9_.\/-]*$/D'],
                'sales_order' => 'required|string|max:80', 'rows' => 'required|array|list|min:1|max:500', 'rows.*' => 'array:line,serial',
                'rows.*.line' => $text, 'rows.*.serial' => 'required|'.$identifier.'|distinct:strict', ...$logistics],
            'shipment-logistics' => $logistics,
            'shipment-scan' => ['code' => 'required|'.$identifier, 'workstation_id' => $optionalId],
            'shipment-unload' => ['workstation_id' => $optionalId],
            'shipment-confirm' => ['short_reason' => 'nullable|string|max:1000'],
            'trace-search' => ['q' => 'required|string|max:255', 'type' => 'sometimes|in:serial,unit,component,component_sn,part_sn,lot,wo,order,work_order,pallet,preassembly'],
            'trace-factory-report' => [
                'q' => 'required_without:serial|nullable|'.$identifier,
                'serial' => 'required_without:q|nullable|'.$identifier,
                'disposition' => 'sometimes|string|in:inline,attachment',
            ],
            'trace-unit', 'trace-test', 'trace-photo', 'packing-list' => ['serial' => 'required|'.$identifier],
            'ipqc-queue' => [...$page, 'line_id' => $optionalId, 'status' => 'sometimes|in:actionable,ready,ng,waiting_self,held,all'],
            'ipqc-spot-units' => [...$page, 'line_id' => $optionalId],
            'ipqc-lookup' => ['q' => 'required|'.$identifier, 'all_steps' => 'sometimes|boolean'],
            'ipqc-record' => ['defect_code_id' => $optionalId, 'unit_id' => $requiredId, 'step' => $requiredId, 'passed' => 'required|boolean', 'notes' => $reason,
                'batch_scope' => 'sometimes|boolean', 'station_id' => $optionalId],
            'ipqc-unit' => ['step' => $optionalId, 'cycle' => $optionalId, 'all_steps' => 'sometimes|boolean'],
            'iqc', 'plans' => [...$page, 'material_id' => $optionalId, 'status' => 'sometimes|string|max:32',
                'lot_number' => 'sometimes|string|max:100', 'date_from' => 'sometimes|date_format:Y-m-d', 'date_to' => 'sometimes|date_format:Y-m-d'],
            'iqc-result' => ['value_numeric' => 'nullable|numeric|required_without_all:value_boolean,value_text', 'value_boolean' => 'nullable|boolean',
                'value_text' => 'nullable|string|max:1000', 'notes' => 'nullable|string|max:1000'],
            'iqc-complete' => ['notes' => 'nullable|string|max:2000'],
            'iqc-disposition' => ['disposition' => 'required|in:accept,accept_with_deviation,rework,scrap,return_to_supplier,quarantine,reject', 'notes' => 'nullable|string|max:2000'],
            'iqc-sampling' => ['sampled_qty' => $requiredId, 'defective_qty' => 'required|integer|min:0|lte:sampled_qty',
                'defect_category' => 'nullable|string|max:100', 'notes' => 'nullable|string|max:1200',
                'photo' => 'nullable|file|mimes:jpeg,jpg,png,webp|max:8192'],
            'plan-create', 'plan-update' => ['material_id' => 'nullable|prohibits:material_type_id|'.$id,
                'material_type_id' => 'nullable|prohibits:material_id|'.$id, 'name' => 'required|string|max:150', 'description' => 'nullable|string|max:2000',
                'criteria' => 'present|array|list|max:100', 'criteria.*' => 'array:name,type,required,unit,spec_min,spec_max',
                'criteria.*.name' => 'required|string|max:150', 'criteria.*.type' => 'required|in:visual,measurement,functional,pass_fail',
                'criteria.*.required' => 'sometimes|boolean', 'criteria.*.unit' => 'nullable|string|max:30',
                'criteria.*.spec_min' => 'nullable|numeric', 'criteria.*.spec_max' => 'nullable|numeric'],
            'resolution' => ['receipt_id' => $requiredId, 'quantity' => 'required_without:batches|nullable|numeric|decimal:0,4|min:0.0001|max:999999999999.999',
                'deviation' => 'required|boolean', 'reason' => $reason, 'batches' => 'sometimes|array|list|max:100',
                'batches.*' => 'array:reference,accepted_qty', 'batches.*.reference' => 'required|string|max:100|distinct:strict',
                'batches.*.accepted_qty' => 'required|numeric|decimal:0,4|min:0|max:999999999999.999'],
            'approve-resolution' => ['receipt_id' => $requiredId, 'side' => 'required|in:engineering,purchasing'],
            'allow-return' => ['receipt_id' => $requiredId],
            'supplier-return' => ['receipt_id' => $requiredId, 'reference' => $text, 'quantity' => $decimal, 'reason' => $reason, 'supplier_batch' => 'nullable|string|max:100'],
            'holds' => [...$page, 'severity' => 'sometimes|in:minor,major,critical,severe', 'unit_id' => $optionalId, 'batch_id' => $optionalId, 'active' => 'sometimes|boolean'],
            'lot-stop' => ['lot_id' => $requiredId, 'reason' => 'required|string|max:1000'],
            'hold-impact' => [
                'lot_id' => 'required_without_all:lot_number,q|'.$id,
                'lot_number' => 'required_without_all:lot_id,q|string|max:128',
                'q' => 'required_without_all:lot_id,lot_number|string|max:128',
            ],
            'clear-hold-prepare', 'clear-hold' => [...$qualityUnit, 'serial' => 'required_without_all:unit_id,stop_id|'.$identifier,
                'stop_id' => 'sometimes|prohibits:hold_id,serial,unit_id|'.$id, 'hold_id' => 'required_without:stop_id|'.$id, 'reason' => $reason,
                'disposition' => 'sometimes|in:concession|prohibits:stop_id',
                'concession_ref' => 'required_if:disposition,concession|prohibited_unless:disposition,concession|string|max:200',
                ...($this->command() === 'clear-hold' ? $credentials : [])],
            'rework' => [...$qualityUnit, 'step' => $requiredId, 'test_step' => $requiredId, 'reason' => $reason, ...$recheckRules, ...$override],
            'claim' => [...$reworkUnit, 'scanned_unit' => 'required|'.$identifier],
            'handover', 'release-claim' => [...$reworkUnit, 'scanned_unit' => 'nullable|'.$identifier, 'reason' => 'nullable|string|max:1500'],
            'reassign' => [...$reworkUnit, 'target_user_id' => $requiredId, 'reason' => 'nullable|string|max:1500'],
            'repair' => [...$reworkUnit, 'reason' => $reason],
            'rework-claim', 'rework-handover', 'rework-repair' => StationReworkRequest::fields($this->command()),
            'authorize-retest-prepare', 'authorize-retest' => [...$qualityUnit, 'step' => $requiredId, 'report_id' => $requiredId, 'reason' => $reason,
                ...$recheckRules, ...$override, ...($this->command() === 'authorize-retest' ? $credentials : [])],
            'scrap' => [...$serial, 'order_id' => $optionalId, 'approval_reference' => 'required|string|max:150',
                'approved_by_name' => $text, 'approved_on' => 'required|date_format:Y-m-d|before_or_equal:today', 'reason' => $reason],
            'replacement' => [...$serial, 'order_id' => $optionalId],
            'salvage' => ['binding_id' => $requiredId, 'reason' => 'required|string|max:1000', 'part' => 'sometimes|string|max:255'],
            'salvage-release', 'salvage-reject', 'salvage-release-prepare', 'salvage-reject-prepare' => [
                'location' => (str_starts_with($this->command(), 'salvage-release') ? 'required' : 'nullable').'|string|max:100',
                'reason' => 'required|string|max:1000', ...(str_ends_with($this->command(), '-prepare') ? [] : $credentials)],
            'fqc-queue' => [...$page, 'status' => 'sometimes|in:ready,shortage_blocked,all'],
            'fqc-reject' => ['unit_id' => $requiredId, 'target_step' => $requiredId, 'reason' => $reason, 'retest_step' => $optionalId, ...$recheckRules, ...$override],
            'fqc-prepare', 'fqc' => [...$qualityUnit, ...$checks, ...($this->command() === 'fqc' ? $credentials : [])],
            default => [],
        };

        return [...$rules, 'operation' => 'sometimes|uuid', 'focus' => 'sometimes|array:unit,step,cycle,release'];
    }

    public function attributes(): array
    {
        return [
            'unit_id' => '整机编号', 'serial' => '整机序列号', 'station_id' => '工位编号',
            'stop_id' => '批次停用记录', 'hold_id' => '冻结记录', 'reason' => '原因',
            'disposition' => '处置方式', 'concession_ref' => '让步接收凭证编号',
            'checks' => '终检项目', 'checks.*' => '终检项目', 'target_step' => '返工工序', 'retest_step' => '复测工序',
            'recheck_scope' => '复检范围', 'recheck_steps' => '复检工序', 'recheck_steps.*' => '复检工序',
            'max_rework_override_reason' => '超出返工次数上限的原因',
            'quality_challenge' => '签字核验请求', 'quality_method' => '签字核验方式', 'quality_credential' => '签字凭据',
            'operation' => '操作标识', 'focus' => '操作对象',
        ];
    }

    public function messages(): array
    {
        return match ($this->command()) {
            'clear-hold-prepare', 'clear-hold' => [
                'concession_ref.required_if' => '选择让步接收时，请填写让步接收凭证编号。',
                'concession_ref.prohibited_unless' => '仅选择让步接收时可填写让步接收凭证编号。',
            ],
            'preassembly-disposition-prepare', 'preassembly-disposition' => [
                'unit_id.*' => '请选择拆件对应的整机。',
                'code.*' => '请扫描拆下的通用预装件码。',
                'decision.*' => '请选择回收复用或隔离处置。',
                'reason.*' => '请填写判定原因，最多 1000 个字符。',
                'quality_challenge.*' => '请重新发起本人签字核验。',
                'quality_method.*' => '请选择个人 PIN 或密码。',
                'quality_credential.*' => '请输入本人的签字凭据。',
            ],
            'bad-part-register', 'bad-part-inline', 'bad-part-options', 'ng-hold', 'ipqc-record' => [
                'defect_code_id.*' => '请选择有效的缺陷代码。',
                'work_order_id.*' => '请选择有效的工单。',
                'material_id.*' => '请选择有效的物料。',
                'material_lot_id.*' => '请选择该工单已签收的物料批次。',
                'quantity.*' => '请填写正数的坏件数量，最多保留四位小数。',
                'max_rework_override_reason.*' => '超限返工原因最多 1500 个字符。',
            ],
            'bad-part-dispose' => [
                'disposition.*' => '请选择报废、退回供应商或复检合格。',
                'notes.*' => '处置说明最多 1500 个字符。',
                'reference.*' => '处置凭证编号最多 120 个字符。',
            ],
            'reinstall' => ['replacement_source_mode.*' => '请选择紧急补发单或线边已签收物料。'],
            'reassign' => ['target_user_id.*' => '请选择接收返工单的操作人员。'],
            'rework', 'fqc-reject', 'authorize-retest-prepare', 'authorize-retest' => [
                'recheck_scope.*' => '请选择定向指定重检范围或全下游重做。',
                'recheck_steps.*.*' => '重检工序号须为 1 至 999999 之间的整数，且不能重复。',
                'recheck_steps.*' => '重检工序须为列表，最多可选择 50 道工序。',
                'max_rework_override_reason.*' => '超限返工原因最多 1500 个字符。',
            ],
            'trace-search' => ['type.in' => '请选择有效的追溯类型。'],
            'plan-create', 'plan-update' => [
                'criteria.*.spec_min.numeric' => '检验项下限须为数字。',
                'criteria.*.spec_max.numeric' => '检验项上限须为数字。',
            ],
            'batches' => ['q.*' => '查询内容最多 '.UnitSerialisation::IDENTIFIER_MAX_LENGTH.' 个字符。'],
            'semi-finished-store' => ['location_code.*' => '请扫描或输入半成品库位码，最多 128 个字符。'],
            'semi-finished' => [
                'pending_page.*' => '待入库列表页码须为正整数。',
                'stocked_page.*' => '半成品台账页码须为正整数。',
                'page.*' => '页码须为正整数。',
                'per_page.*' => '每页条数须为 1 至 100 之间的整数。',
                'q.*' => '查询内容最多 '.UnitSerialisation::IDENTIFIER_MAX_LENGTH.' 个字符。',
            ],
            'station-exceptions' => [
                'status.*' => '请选择有效的异常状态。',
                'category.*' => '请选择有效的异常停工类型。',
                'line_id.*' => '请选择有效的产线。',
                'workstation_id.*' => '请选择有效的工位。',
                'work_order_id.*' => '请选择有效的工单。',
                'serial_unit_id.*' => '请选择有效的设备。',
                'page.*' => '页码须为正整数。',
                'per_page.*' => '每页条数须为 1 至 100 之间的整数。',
                'q.*' => '查询内容最多 120 个字符。',
            ],
            'shipments', 'shipment-create', 'shipment-logistics' => [
                'transport_mode.*' => '请选择有效的运输方式。',
                'carrier.*' => '请填写承运商名称，最多 255 个字符。',
                'vehicle_no.*' => '请填写有效的车牌号，最多 64 个字符。',
                'driver_name.*' => '请填写司机姓名，最多 100 个字符。',
                'driver_phone.*' => '请填写有效的司机电话，最多 64 个字符。',
                'erp_outbound_no.*' => 'ERP 出库单号须以字母或数字开头，仅可使用字母、数字、短横线、下划线、斜杠和点，最多 128 个字符。',
                'notes.*' => '请填写发运备注，最多 2000 个字符。',
            ],
            'ipqc-lookup', 'ipqc-unit' => ['all_steps.*' => '请指定是否显示全部工序。'],
            'ipqc-spot-units' => [
                'line_id.*' => '请选择有效的产线。',
                'q.*' => '请填写整机编号或工单号，最多 120 个字符。',
                'page.*' => '页码须为正整数。',
                'per_page.*' => '每页条数须为 1 至 100 之间的整数。',
            ],
            'batch-launch' => [
                'quantity.*' => '请填写 1 到 500 之间的整数台数。',
                'station_id.*' => '请选择有效的候选工位。',
                'serials.array' => '请填写编号列表。',
                'serials.list' => '请按顺序填写编号列表。',
                'serials.max' => '单次最多提交 500 个编号。',
                'serials.*.*' => '每个编号须为非空文本且不能重复，最多 128 字符。',
                'request_key.*' => '请填写有效的发号请求 UUID。',
            ],
            'order-labels' => [
                'unit_ids.*' => '请使用英文逗号分隔有效的设备 ID，最多 4000 字符。',
                'scope.*' => '请选择全部非终态设备或待确认标签。',
            ],
            'crew-checkin' => [
                'user_id.*' => '请选择有效的协同人员。',
                'identifier.*' => '请填写协同人员工号或用户名。',
            ],
            'order-preparation' => [
                'release_id.*' => '请选择有效的工单下达版本。',
                'action_id.*' => '请选择需要完成的工单准备项。',
                'station_id.*' => '请选择有效的准备工位。',
            ],
            default => [],
        };
    }

    public function after(): array
    {
        return [
            function ($validator) {
                if ($this->command() === 'shipment-logistics' && ! array_intersect(Shipment::LOGISTICS_FIELDS, array_keys($this->all()))) {
                    $validator->errors()->add('transport_mode', '请至少填写一项发运物流信息。');
                }
                $focus = $this->input('focus');
                if (is_array($focus)) {
                    foreach (['unit' => 'unit_id', 'step' => 'step', 'cycle' => 'cycle', 'release' => 'release'] as $part => $field) {
                        if (isset($focus[$part], $this[$field]) && (string) $focus[$part] !== (string) $this[$field]) {
                            $validator->errors()->add("focus.$part", '请保持本次操作的设备、工序、周期及版本一致。');
                        }
                    }
                }
                if ($this->command() === 'bad-part-close' && count(array_filter($this->only(['retest_id', 'reinspection_id', 'structured_reinspection_hold_id', 'verified_pass_id']))) !== 1) {
                    $validator->errors()->add('retest_id', '请选择且仅选择一条合格的复验、复测或完工记录。');
                }
                if (in_array($this->command(), ['bad-part-register', 'bad-part-inline'], true) && ! $this->filled('unit_id')
                    && ($this->filled('serial_unit_id') || $this->filled('focus.unit') || $this->filled('component_id') || $this->filled('removed_component_id'))) {
                    $validator->errors()->add('unit_id', '开箱坏件不能同时指定整机或拆回件。');
                }
                if ($this->command() === 'iqc-result' && count(array_filter($this->only(['value_numeric', 'value_boolean', 'value_text']), fn ($value) => $value !== null)) !== 1) {
                    $validator->errors()->add('value_numeric', '每次请仅提交一项检验结果。');
                }
                if (in_array($this->command(), ['plan-create', 'plan-update'], true) && is_array($this->input('criteria'))) {
                    foreach ($this->input('criteria') as $index => $criterion) {
                        $specMin = $criterion['spec_min'] ?? null;
                        $specMax = $criterion['spec_max'] ?? null;
                        if (is_numeric($specMin) && is_numeric($specMax) && (float) $specMax < (float) $specMin) {
                            $validator->errors()->add("criteria.$index.spec_max", '检验项上限不能小于下限。');
                        }
                    }
                }
            },
        ];
    }

    public function perPage(): int
    {
        return (int) $this->validated('per_page', 25);
    }
}
