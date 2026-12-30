<?php

namespace App\Http\Controllers\Api\Mes\Connectivity;

use App\Enums\ApiTokenScope;
use App\Http\Controllers\Api\Mes\Concerns\RespondsWithMesJson;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Mes\Connectivity\ConnectivityRequest;
use App\Models\BatchStep;
use App\Models\IssueType;
use App\Models\LineStatus;
use App\Models\MachineConnection;
use App\Models\MachineCounter;
use App\Models\MachineTag;
use App\Models\TopicMapping;
use App\Models\WorkOrder;
use App\Models\Workstation;
use App\Scopes\TenantScope;
use App\Services\Machine\MachineCounterService;
use App\Services\Machine\MachineMonitorService;
use App\Services\Machine\RuntimeMonitor;
use App\Services\Machine\WorkstationStateMachine;
use App\Support\MachineTime;
use App\Support\WebhookUrlGuard;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ConnectivityController extends Controller
{
    use RespondsWithMesJson;

    private const PROTOCOLS = ['mqtt', 'modbus', 'opcua'];

    private const TAG_FIELDS = ['id', 'name', 'address', 'workstation_id', 'signal_type', 'data_type', 'register_type', 'unit', 'transform', 'is_active'];

    private const TOPIC_FIELDS = ['id', 'topic_pattern', 'payload_format', 'description', 'is_active'];

    private const READING_FIELDS = ['id', 'observed_at', 'raw_value', 'delta', 'applied_qty', 'status', 'batch_step_id', 'reviewed_at', 'review_note'];

    public function __construct(private readonly MachineCounterService $counterService, private readonly RuntimeMonitor $runtime) {}

    private function lines(?int $tenant): Builder
    {
        return TenantScope::linesFor($tenant, request()->user())->where('is_active', true);
    }

    private function stations(?int $tenant): Builder
    {
        return Workstation::withoutGlobalScope(TenantScope::class)->where('tenant_id', $tenant)->where('is_active', true)
            ->whereIn('line_id', $this->lines($tenant)->select('id'));
    }

    private function orders(?int $tenant): Builder
    {
        return WorkOrder::withoutGlobalScope(TenantScope::class)->where('tenant_id', $tenant)
            ->whereIn('line_id', $this->lines($tenant)->select('id'));
    }

    private function devices(?int $tenant, array $protocols = self::PROTOCOLS): Builder
    {
        $query = MachineConnection::where('tenant_id', $tenant)->whereIn('protocol', $protocols);

        return $query->where(fn ($q) => $q->whereIn('line_id', TenantScope::linesFor($tenant, request()->user())->select('id'))
            ->when(TenantScope::unrestrictedLines(request()->user()), fn ($q) => $q->orWhereNull('line_id')));
    }

    private function steps(?int $tenant): Builder
    {
        $orders = $this->orders($tenant)->whereIn('counting_source', ['machine', 'both'])->whereNotIn('status', WorkOrder::TERMINAL_STATUSES);

        return BatchStep::whereHas('batch', fn ($q) => $q->whereIn('work_order_id', $orders->select('id')))
            ->whereIn('workstation_id', $this->stations($tenant)->select('id'))
            ->whereNotIn('status', [BatchStep::STATUS_DONE, BatchStep::STATUS_SKIPPED]);
    }

    private function tagSources(?int $tenant): Builder
    {
        return MachineTag::whereIn('machine_connection_id', $this->devices($tenant, ['modbus', 'opcua'])->select('id'))
            ->where(fn ($q) => $q->whereNull('workstation_id')->orWhereIn('workstation_id', $this->stations($tenant)->select('id')))
            ->whereIn('signal_type', ['good_count', 'reject_count', 'cycle_complete']);
    }

    private function mappingSources(?int $tenant): Builder
    {
        return TopicMapping::whereHas('topic', fn ($q) => $q->whereIn('machine_connection_id', $this->devices($tenant, ['mqtt'])->select('id')))
            ->whereIn('action_type', [TopicMapping::ACTION_COUNT_STEP, TopicMapping::ACTION_UPDATE_WORK_ORDER_QTY]);
    }

    public function options(ConnectivityRequest $request): JsonResponse
    {
        $tenant = $request->user()->tenant_id;
        $tags = $this->tagSources($tenant)->get(['id', 'name'])->map(fn ($t) => ['type' => 'tag', 'id' => $t->id, 'label' => $t->name]);
        $mappings = $this->mappingSources($tenant)->get(['id', 'description'])->map(fn ($m) => [
            'type' => 'mapping', 'id' => $m->id, 'label' => 'MQTT #'.$m->id.' '.$m->description,
        ]);

        return $this->ok([
            'can_manage' => $request->canManage(), 'is_admin' => $request->user()->hasRole('Admin'),
            'lines' => $this->lines($tenant)->orderBy('name')->get(['id', 'name']),
            'workstations' => $this->stations($tenant)->orderBy('name')->get(['id', 'name', 'line_id']),
            'sources' => $tags->concat($mappings)->values(),
            'steps' => $this->steps($tenant)->get(['id', 'workstation_id', 'batch_id', 'step_number', 'name'])->map(fn ($s) => [
                'id' => $s->id, 'workstation_id' => $s->workstation_id, 'label' => "批次 #{$s->batch_id} · 工序 {$s->step_number} · {$s->name}",
            ]),
        ]);
    }

    private function present(MachineConnection $device): array
    {
        $protocol = $device->protocol;
        $config = $device->{$protocol.'Connection'};
        $fields = match ($protocol) {
            'mqtt' => ['broker_host', 'broker_port', 'username', 'client_id', 'use_tls', 'clean_session', 'keep_alive_seconds',
                'qos_default', 'connect_timeout', 'reconnect_delay_seconds'],
            'modbus' => ['host', 'port', 'unit_id', 'poll_interval_ms', 'timeout_seconds', 'byte_order', 'word_order', 'max_registers_per_read'],
            'opcua' => ['endpoint_url', 'security_policy', 'security_mode', 'auth_mode', 'username', 'publishing_interval_ms'],
        };

        return $device->only(['id', 'protocol', 'name', 'description', 'line_id', 'is_active', 'last_connected_at', 'messages_received']) + [
            'status' => $device->liveStatus(), 'heartbeat_seconds' => $this->runtime->secondsSince($protocol, $device->id),
            'has_ca_cert' => filled($config?->ca_cert), 'has_client_cert' => filled($config?->client_cert),
            'has_password' => filled($config?->password_encrypted), 'has_client_key' => filled($config?->client_key_encrypted),
            $protocol => $config?->only($fields) ?? [],
        ];
    }

    public function connections(ConnectivityRequest $request): JsonResponse
    {
        return $this->ok($this->devices($request->user()->tenant_id)->with(['mqttConnection', 'modbusConnection', 'opcuaConnection'])
            ->latest('id')->get()->map(fn ($device) => $this->present($device)));
    }

    public function show(ConnectivityRequest $request, int $connection): JsonResponse
    {
        return $this->ok($this->present($this->devices($request->user()->tenant_id)->findOrFail($connection)));
    }

    public function saveConnection(ConnectivityRequest $request, ?int $connection = null): JsonResponse
    {
        $tenant = $request->user()->tenant_id;
        $data = $request->validated();

        return DB::transaction(function () use ($connection, $tenant, $data) {
            $device = $connection ? $this->devices($tenant)->lockForUpdate()->findOrFail($connection)
                : new MachineConnection(['tenant_id' => $tenant, 'protocol' => $data['protocol']]);
            $protocol = $device->protocol;
            if (($data['protocol'] ?? $protocol) !== $protocol || array_intersect(array_keys($data), array_diff(self::PROTOCOLS, [$protocol]))) {
                throw ValidationException::withMessages(['protocol' => '配置与设备协议不匹配，不能更换协议。']);
            }
            $device->fill(Arr::only($data, ['name', 'description', 'line_id', 'is_active']));
            if ($device->line_id === null && ! TenantScope::unrestrictedLines(request()->user())) {
                throw ValidationException::withMessages(['line_id' => '请选择有权限的设备产线。']);
            }
            if ($device->line_id !== null) {
                $this->lines($tenant)->findOrFail($device->line_id);
                if ($connection && $device->isDirty('line_id')) {
                    $stations = $this->stations($tenant)->where('line_id', $device->line_id)->select('id');
                    if ($device->tags()->whereNotNull('workstation_id')->whereNotIn('workstation_id', clone $stations)->exists()
                        || MachineCounter::where('machine_connection_id', $device->id)->whereNotNull('workstation_id')
                            ->whereNotIn('workstation_id', $stations)->exists()) {
                        throw ValidationException::withMessages(['line_id' => '已有点位或计数器关联其他产线的工位，请先调整关联工位。']);
                    }
                }
            }
            $device->save();
            if (! $connection) {
                $device = $this->devices($tenant)->lockForUpdate()->findOrFail($device->id);
            }
            $relation = $device->{$protocol.'Connection'}();
            $config = $relation->first() ?? $relation->make();
            $settings = $data[$protocol] ?? [];
            $config->fill(Arr::except($settings, [
                'password', 'clear_password', 'client_key', 'clear_client_key',
                'ca_cert', 'clear_ca_cert', 'client_cert', 'clear_client_cert',
            ]));
            $endpoint = match ($protocol) {
                'mqtt' => 'broker_host', 'modbus' => 'host', 'opcua' => 'endpoint_url',
            };
            if (blank($config->{$endpoint})) {
                throw ValidationException::withMessages([$protocol.'.'.$endpoint => '请填写设备地址。']);
            }
            foreach (['password', 'client_key', 'ca_cert', 'client_cert'] as $key) {
                $encrypted = in_array($key, ['password', 'client_key'], true);
                $column = $encrypted ? $key.'_encrypted' : $key;
                if ($settings['clear_'.$key] ?? false) {
                    if (filled($settings[$key] ?? null)) {
                        throw ValidationException::withMessages([$protocol.'.'.$key => '请勿同时填写新值并勾选清除。']);
                    }
                    $config->{$column} = null;
                } elseif (filled($settings[$key] ?? null)) {
                    $config->{$column} = $encrypted ? Crypt::encryptString($settings[$key]) : $settings[$key];
                }
            }
            $config->save();

            return $this->ok($this->present($device->refresh()), status: $connection ? 200 : 201);
        }, 3);
    }

    public function toggle(ConnectivityRequest $request, int $connection): JsonResponse
    {
        return DB::transaction(function () use ($request, $connection) {
            $device = $this->devices($request->user()->tenant_id)->lockForUpdate()->findOrFail($connection);
            $device->update(['is_active' => ! $device->is_active, 'status' => MachineConnection::STATUS_DISCONNECTED]);

            return $this->ok($this->present($device));
        }, 3);
    }

    public function destroyConnection(ConnectivityRequest $request, int $connection): JsonResponse
    {
        DB::transaction(fn () => $this->devices($request->user()->tenant_id)->lockForUpdate()->findOrFail($connection)->delete(), 3);

        return $this->ok(null);
    }

    public function messages(ConnectivityRequest $request, int $connection): JsonResponse
    {
        $device = $this->devices($request->user()->tenant_id)->findOrFail($connection);

        // Payloads, collector errors and action diagnostics may contain credentials.
        return $this->page($device->messages()->latest('id')->paginate($request->integer('per_page', 30), ['id', 'topic', 'processing_status', 'received_at']),
            fn ($message) => $message->only(['id', 'topic', 'processing_status', 'received_at']));
    }

    private function mqtt(ConnectivityRequest $request, int $connection): MachineConnection
    {
        return $this->devices($request->user()->tenant_id, ['mqtt'])->findOrFail($connection);
    }

    public function topics(ConnectivityRequest $request, int $connection): JsonResponse
    {
        return $this->ok($this->mqtt($request, $connection)->topics()->with('mappings')->get()->map(fn ($topic) => $topic->only(self::TOPIC_FIELDS) + [
            'mappings' => $topic->mappings->map(fn ($mapping) => $this->mappingData($mapping)),
        ]));
    }

    public function saveTopic(ConnectivityRequest $request, int $connection, ?int $topic = null): JsonResponse
    {
        $topics = $this->mqtt($request, $connection)->topics();
        $row = $topic ? $topics->findOrFail($topic) : $topics->make();
        $row->fill($request->validated())->save();

        return $this->ok($row->refresh()->only(self::TOPIC_FIELDS), status: $topic ? 200 : 201);
    }

    public function destroyTopic(ConnectivityRequest $request, int $connection, int $topic): JsonResponse
    {
        DB::transaction(fn () => $this->mqtt($request, $connection)->topics()->findOrFail($topic)->delete(), 3);

        return $this->ok(null);
    }

    private function mappingData(TopicMapping $mapping): array
    {
        $data = $mapping->only(['id', 'description', 'field_path', 'action_type', 'condition_expr', 'priority', 'is_active']);
        $params = $mapping->action_params ?? [];
        $data['action_params'] = Arr::only($params, ConnectivityRequest::PARAMETERS);

        return $data;
    }

    public function saveMapping(ConnectivityRequest $request, int $connection, int $topic, ?int $mapping = null): JsonResponse
    {
        $mappings = $this->mqtt($request, $connection)->topics()->findOrFail($topic)->mappings();
        $tenant = $request->user()->tenant_id;

        return DB::transaction(function () use ($request, $mappings, $mapping, $tenant) {
            $row = $mapping ? $mappings->lockForUpdate()->findOrFail($mapping) : $mappings->make();
            $row->fill($request->validated());
            $params = $row->action_params ?? [];
            if ($row->action_type === TopicMapping::ACTION_WEBHOOK_FORWARD) {
                $url = $params['url'] ?? null;
                if (! is_string($url) || WebhookUrlGuard::reason($url) !== null) {
                    throw ValidationException::withMessages(['action_params.url' => '请填写允许访问的安全回调地址。']);
                }
            }
            if (isset($params['line_id'])) {
                $this->lines($tenant)->findOrFail($params['line_id']);
            }
            if (isset($params['issue_type_id']) && ! IssueType::withoutGlobalScope(TenantScope::class)
                ->where('tenant_id', $tenant)->whereKey($params['issue_type_id'])->exists()) {
                throw ValidationException::withMessages(['action_params.issue_type_id' => '请选择当前租户可用的问题类型。']);
            }
            if (isset($params['status_id'])) {
                $lines = $this->lines($tenant);
                if (isset($params['line_id'])) {
                    $lines->whereKey($params['line_id']);
                }
                if (! LineStatus::whereKey($params['status_id'])
                    ->where(fn ($q) => $q->whereNull('line_id')->orWhereIn('line_id', $lines->select('id')))->exists()) {
                    throw ValidationException::withMessages(['action_params.status_id' => '请选择全局状态或当前产线可用的状态。']);
                }
            }
            if (isset($params['workstation_id'])) {
                $this->stations($tenant)->findOrFail($params['workstation_id']);
            }
            foreach (['order_id', 'work_order_id'] as $key) {
                if (isset($params[$key])) {
                    $this->orders($tenant)->findOrFail($params[$key]);
                }
            }
            $row->save();

            return $this->ok($this->mappingData($row->refresh()), status: $mapping ? 200 : 201);
        }, 3);
    }

    public function destroyMapping(ConnectivityRequest $request, int $connection, int $topic, int $mapping): JsonResponse
    {
        $this->mqtt($request, $connection)->topics()->findOrFail($topic)->mappings()->findOrFail($mapping)->delete();

        return $this->ok(null);
    }

    private function visibleTags(MachineConnection $device): HasMany
    {
        return $device->tags()
            ->where(fn ($q) => $q->whereNull('workstation_id')->orWhereIn('workstation_id', $this->stations($device->tenant_id)->select('id')));
    }

    public function tags(ConnectivityRequest $request, int $connection): JsonResponse
    {
        $device = $this->devices($request->user()->tenant_id, ['modbus', 'opcua'])->findOrFail($connection);

        return $this->ok($this->visibleTags($device)->get(self::TAG_FIELDS));
    }

    public function saveTag(ConnectivityRequest $request, int $connection, ?int $tag = null): JsonResponse
    {
        $tenant = $request->user()->tenant_id;

        return DB::transaction(function () use ($request, $tenant, $connection, $tag) {
            $device = $this->devices($tenant, ['modbus', 'opcua'])->lockForUpdate()->findOrFail($connection);
            $row = $tag ? $this->visibleTags($device)->lockForUpdate()->findOrFail($tag) : $device->tags()->make();
            $row->fill($request->validated());
            if ($row->workstation_id !== null) {
                $station = $this->stations($tenant)->findOrFail($row->workstation_id);
                if ($device->line_id !== null && $device->line_id !== $station->line_id) {
                    throw ValidationException::withMessages(['workstation_id' => '请选择设备所属产线的工位。']);
                }
            }
            if ($device->protocol === 'modbus') {
                $row->register_type ??= 'holding';
                if (! ctype_digit($row->address) || (int) $row->address > 65535) {
                    throw ValidationException::withMessages(['address' => '请输入 0 至 65535 的寄存器地址。']);
                }
            } elseif ($row->register_type !== null) {
                throw ValidationException::withMessages(['register_type' => '此协议不使用寄存器类型。']);
            }
            $row->save();

            return $this->ok($row->refresh()->only(self::TAG_FIELDS), status: $tag ? 200 : 201);
        }, 3);
    }

    public function destroyTag(ConnectivityRequest $request, int $connection, int $tag): JsonResponse
    {
        $device = $this->devices($request->user()->tenant_id, ['modbus', 'opcua'])->findOrFail($connection);
        $this->visibleTags($device)->findOrFail($tag)->delete();

        return $this->ok(null);
    }

    private function channels(?int $tenant): Builder
    {
        return MachineCounter::whereIn('machine_connection_id', $this->devices($tenant)->select('id'))
            ->where(fn ($q) => $q->whereNull('workstation_id')->orWhereIn('workstation_id', $this->stations($tenant)->select('id')))
            ->where(fn ($q) => $q->whereNull('batch_step_id')->orWhereHas('step.batch',
                fn ($batch) => $batch->whereIn('work_order_id', $this->orders($tenant)->select('id'))))
            ->where(fn ($q) => $q->whereNull('machine_tag_id')->orWhereHas('tag', fn ($tag) => $tag->withTrashed()
                ->whereColumn('machine_tags.machine_connection_id', 'machine_counters.machine_connection_id')
                ->where(fn ($q) => $q->whereNull('workstation_id')->orWhereIn('workstation_id', $this->stations($tenant)->select('id')))))
            ->where(fn ($q) => $q->whereNull('topic_mapping_id')->orWhereHas('mapping', fn ($mapping) => $mapping->withTrashed()
                ->whereHas('topic', fn ($topic) => $topic->withTrashed()
                    ->whereColumn('machine_topics.machine_connection_id', 'machine_counters.machine_connection_id'))));
    }

    private function channelData(MachineCounter $counter): array
    {
        $label = $counter->tag?->name ?? $counter->mapping?->description ?? ($counter->topic_mapping_id
            ? 'MQTT #'.$counter->topic_mapping_id : '已移除的点位');

        return $counter->only(['id', 'machine_connection_id', 'machine_tag_id', 'topic_mapping_id', 'workstation_id', 'batch_step_id',
            'mode', 'kind', 'last_raw', 'last_read_at', 'configured_at', 'reset_required', 'is_simulated']) + [
                'label' => $label, 'line_id' => $counter->connection?->line_id, 'tag_workstation_id' => $counter->tag?->workstation_id,
            ];
    }

    public function counters(ConnectivityRequest $request): JsonResponse
    {
        return $this->ok($this->channels($request->user()->tenant_id)->with(['connection:id,line_id', 'tag:id,name,workstation_id', 'mapping:id,description'])
            ->latest('id')->get()->map(fn ($row) => $this->channelData($row)));
    }

    public function register(ConnectivityRequest $request): JsonResponse
    {
        $tenant = $request->user()->tenant_id;
        $source = $request->validated('source_type') === 'tag'
            ? $this->tagSources($tenant)->findOrFail($request->integer('source_id'))
            : $this->mappingSources($tenant)->findOrFail($request->integer('source_id'));
        if ($source instanceof MachineTag && $source->workstation_id) {
            $this->stations($tenant)->findOrFail($source->workstation_id);
        }
        $channel = $this->counterService->forSource($source);
        $row = $this->channels($tenant)->findOrFail($channel->id);

        return $this->ok($this->channelData($row), status: $channel->wasRecentlyCreated ? 201 : 200);
    }

    public function configure(ConnectivityRequest $request, int $counter): JsonResponse
    {
        $tenant = $request->user()->tenant_id;
        $row = $this->channels($tenant)->findOrFail($counter);
        $this->stations($tenant)->findOrFail($request->integer('workstation_id'));
        if ($request->filled('batch_step_id')) {
            $this->steps($tenant)->findOrFail($request->integer('batch_step_id'));
        }
        $this->counterService->configure($row, $request->validated(), $request->user()->id);

        return $this->ok($this->channelData($row->refresh()));
    }

    public function reset(ConnectivityRequest $request, int $counter): JsonResponse
    {
        $row = $this->channels($request->user()->tenant_id)->findOrFail($counter);
        $this->counterService->rebaseline($row, $request->validated('note'), $request->user()->id);

        return $this->ok($this->channelData($row->refresh()));
    }

    public function readings(ConnectivityRequest $request, int $counter): JsonResponse
    {
        $row = $this->channels($request->user()->tenant_id)->findOrFail($counter);

        return $this->page($row->readings()->latest('id')->paginate($request->integer('per_page', 40), [...self::READING_FIELDS, 'payload']),
            fn ($reading) => $reading->only(self::READING_FIELDS) + ['kind' => $reading->payload['kind'] ?? null]);
    }

    public function review(ConnectivityRequest $request, int $counter, int $reading): JsonResponse
    {
        $tenant = $request->user()->tenant_id;
        $row = $this->channels($tenant)->findOrFail($counter);
        $entry = $row->readings()->findOrFail($reading);
        if ($request->filled('batch_step_id')) {
            $this->stations($tenant)->findOrFail($row->workstation_id);
            $this->steps($tenant)->findOrFail($request->integer('batch_step_id'));
        }
        $this->counterService->review($row, $reading, $request->validated(), $request->user()->id);

        return $this->ok($entry->refresh()->only(self::READING_FIELDS));
    }

    public function simulate(ConnectivityRequest $request, int $counter): JsonResponse
    {
        return DB::transaction(function () use ($request, $counter) {
            $tenant = $request->user()->tenant_id;
            $row = $this->channels($tenant)->lockForUpdate()->findOrFail($counter);
            abort_unless($row->is_simulated === true, 404);
            if ($row->workstation_id) {
                $this->stations($tenant)->findOrFail($row->workstation_id);
            }
            $at = MachineTime::parse($request->validated('timestamp')) ?? now();
            $reading = $this->counterService->ingest($row, $request->validated('value'), $at, $request->validated('event_id'));

            return $this->ok($reading->only(self::READING_FIELDS));
        }, 3);
    }

    public function monitor(ConnectivityRequest $request, MachineMonitorService $monitor): JsonResponse
    {
        $stations = $this->stations($request->user()->tenant_id)->orderBy('line_id')->orderBy('name')->get();

        return $this->ok($monitor->statuses($stations)->map(fn ($status) => $status['workstation']->only(['id', 'line_id', 'name', 'code'])
            + Arr::only($status, ['state', 'since', 'availability', 'quality', 'good', 'reject', 'is_live'])));
    }

    public function state(ConnectivityRequest $request, int $workstation, WorkstationStateMachine $machine): JsonResponse
    {
        return DB::transaction(function () use ($request, $workstation, $machine) {
            $actor = $request->user();
            $station = $this->stations($actor->tenant_id)->lockForUpdate()->findOrFail($workstation);
            $state = $machine->transition($station, $request->validated('state'), [
                'user_id' => $actor->id, 'note' => $request->validated('note'),
            ], source: 'manual');

            return $this->ok($state->only(['workstation_id', 'state', 'started_at']));
        }, 3);
    }

    public function gatewayTokens(ConnectivityRequest $request): JsonResponse
    {
        $tokens = $request->user()->tokens()->latest('id')->get(['id', 'name', 'abilities', 'created_at', 'last_used_at', 'expires_at']);

        return $this->ok($tokens->filter(fn ($token) => $token->can(ApiTokenScope::GATEWAY_ABILITY) && ! $token->can('*'))
            ->map(fn ($token) => $token->only(['id', 'name', 'created_at', 'last_used_at', 'expires_at']))->values());
    }

    public function storeGatewayToken(ConnectivityRequest $request): JsonResponse
    {
        $issued = $request->user()->createToken($request->validated('name'), ApiTokenScope::MachineGateway->abilities());

        return $this->ok($issued->accessToken->only(['id', 'name', 'created_at']) + [
            'plain_text_token' => $issued->plainTextToken,
        ], status: 201)->header('Cache-Control', 'private, no-store');
    }

    public function destroyGatewayToken(ConnectivityRequest $request, int $token): JsonResponse
    {
        $actor = $request->user();
        $token = $actor->tokens()->findOrFail($token);
        abort_unless($token->tokenable_id === $actor->id && $token->tokenable_type === $actor::class
            && $token->can(ApiTokenScope::GATEWAY_ABILITY) && ! $token->can('*'), 404);
        $token->delete();

        return $this->ok(null);
    }
}
