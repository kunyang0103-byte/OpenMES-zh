<?php

namespace App\Services\Execution;

use App\Models\Line;
use App\Models\ProcessTemplate;
use App\Models\ProductRevision;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\Workstation;
use App\Support\TabRegistry;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class RouteDesignService
{
    public function __construct(private RouteCompiler $compiler, private RouteBlueprintLibrary $blueprints) {}

    public static function versions(int $revisionId): Builder
    {
        return DB::table('execution_route_versions')->where('product_revision_id', $revisionId);
    }

    public static function latest(int $revisionId): ?object
    {
        return self::versions($revisionId)->where('version', '>', 0)->latest('version')->first();
    }

    public static function frozen(object $route): array
    {
        return json_decode($route->frozen, true, 512, JSON_THROW_ON_ERROR);
    }

    public static function applicable(object $route): array
    {
        return RouteGraph::applicable(self::frozen($route));
    }

    public static function definition(object $route): array
    {
        return json_decode($route->definition, true, 512, JSON_THROW_ON_ERROR);
    }

    public static function revision(int $id, User $actor): ProductRevision
    {
        return ProductRevision::whereHas('productType', fn ($q) => $q->where('tenant_id', $actor->tenant_id))
            ->findOrFail($id);
    }

    public function routeRevisions(User $actor, bool $approvalCandidates = false): EloquentBuilder
    {
        return ProductRevision::selectable()->with(['productType', 'processTemplate'])
            ->whereHas('productType', fn ($q) => $q->where('tenant_id', $actor->tenant_id)
                ->when($approvalCandidates, fn ($q) => $q->where('is_active', true)))
            ->whereHas('processTemplate', fn ($q) => $q->where('tenant_id', $actor->tenant_id)
                ->whereColumn('process_templates.product_type_id', 'product_revisions.product_type_id')
                ->when($approvalCandidates, fn ($q) => $q->where('is_active', true)))
            ->when($approvalCandidates, fn ($q) => $q->whereExists(fn ($draft) => $draft->from('execution_route_versions')
                ->whereColumn('product_revision_id', 'product_revisions.id')->where('version', 0)));
    }

    public function countPendingApprovals(User $actor): int
    {
        if (! Execution::can($actor, Execution::QUALITY)) {
            return 0;
        }

        $total = 0;
        $this->routeRevisions($actor, approvalCandidates: true)
            ->chunkById(100, function ($revisions) use ($actor, &$total) {
                $drafts = DB::table('execution_route_versions')->where('version', 0)
                    ->whereIn('product_revision_id', $revisions->modelKeys())->get()->keyBy('product_revision_id');
                foreach ($revisions as $revision) {
                    if (! ($draft = $drafts->get($revision->id))) {
                        continue;
                    }
                    // A reviewer who can publish directly can still sign a controlled draft.
                    $review = $this->inspection($revision, $draft, $actor);
                    if (! isset($review['errors']) && ($review['may_approve'] ?? false)) {
                        $total++;
                    }
                }
            });

        return $total;
    }

    public function start(ProductRevision $revision, User $actor, ?int $version, ?int $lineId = null): void
    {
        // Product quick start can seed only its newly created revision. Forking
        // an existing route and all edits still require the engineering grant.
        if (! ($revision->wasRecentlyCreated && $version === null && $actor->can(TabRegistry::permission('product_engineering')))) {
            Execution::authorize($actor, Execution::ENGINEER);
        }
        Execution::require($revision->isReleased() && (bool) $revision->process_template_id, '请先通过产品模板发布产品版本。');
        DB::transaction(function () use ($revision, $actor, $version, $lineId) {
            ProcessTemplate::whereKey($revision->process_template_id)->lockForUpdate()->firstOrFail();
            $revision = $this->lockRevision($revision, $actor);
            $query = self::versions($revision->id);
            Execution::require(! (clone $query)->where('version', 0)->exists(), '该产品已有一份草稿，请先完成或删除当前草稿。');
            $source = $version ? (clone $query)->where('version', $version)->firstOrFail() : self::latest($revision->id);
            $design = $source ? self::definition($source) : $this->seed($revision, $lineId);
            $this->insertDraft($revision, $actor, $design, $source);
        });
    }

    public function applyBlueprint(ProductRevision $revision, User $actor, string $blueprint, ?int $lineId = null, ?string $editToken = null): ?object
    {
        Execution::authorize($actor, Execution::ENGINEER);

        return DB::transaction(function () use ($revision, $actor, $blueprint, $lineId, $editToken) {
            $template = ProcessTemplate::where('tenant_id', $actor->tenant_id)->lockForUpdate()->find($revision->process_template_id);
            $revision = $this->lockRevision($revision, $actor);
            Execution::require($template && $template->id === $revision->process_template_id && $template->is_active
                && $revision->productType->is_active, 'An active product and process template are required.');
            $query = self::versions($revision->id)->where('version', 0);
            $draft = (clone $query)->lockForUpdate()->first();
            if ($draft ? ($editToken === null || ! hash_equals($draft->edit_token, $editToken)) : $editToken !== null) {
                return null;
            }
            $definition = $this->blueprints->design($blueprint, $revision, $actor, $lineId, $draft ? self::definition($draft) : []);
            if ($draft) {
                $this->save($revision, $definition, $editToken, $actor);
            } else {
                $this->insertDraft($revision, $actor, RouteDesignInput::route($definition, $actor->tenant_id));
            }

            return $query->first();
        });
    }

    private function insertDraft(ProductRevision $revision, User $actor, array $design, ?object $source = null): void
    {
        if ($source === null && $revision->productType->isSemiFinished()) {
            $design['end_mode'] ??= 'semi_finished';
        }
        DB::table('execution_route_versions')->insert([
            'product_revision_id' => $revision->id, 'version' => 0, 'line_id' => $design['line_id'],
            'source' => $design['source'], 'definition' => Execution::json($design), 'edit_token' => Str::ulid(),
            'edited_by' => $source?->edited_by ?? $actor->id, 'authored_quality_fingerprint' => $source?->quality_fingerprint,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function seed(ProductRevision $revision, ?int $preferredLineId = null): array
    {
        $template = $revision->processTemplate;
        $template->loadMissing('steps.workstation');
        $stepIds = [];
        $steps = [];
        $stationLines = [];
        foreach ($template->steps as $step) {
            $id = 'step_'.$step->step_number;
            $steps[] = [
                'id' => $id, 'number' => $step->step_number, 'name' => $step->name,
                'station_id' => $step->workstation_id, 'capability_id' => null,
                'responsible' => $step->config['traveler']['responsible'] ?? null,
                'class' => $step->config['traveler']['class'] ?? 'general',
                'depends_on' => [], 'actions' => [],
            ];
            if ($step->workstation) {
                $stationLines[$step->workstation->line_id] = true;
            }
            $stepIds[$step->step_number] = $id;
        }
        $lineId = count($stationLines) === 1 ? array_key_first($stationLines) : null;
        if ($lineId === null && $preferredLineId !== null) {
            $lineId = Line::where('tenant_id', $revision->productType->tenant_id)
                ->where('is_active', true)
                ->whereKey($preferredLineId)
                ->value('id');
        }
        if ($lineId === null && $stationLines === []) {
            $availableLines = Line::where('tenant_id', $revision->productType->tenant_id)->where('is_active', true)->limit(2)->pluck('id');
            $lineId = $availableLines->count() === 1 ? $availableLines->first() : null;
        }
        [$erpRef, $rows] = RouteCompiler::erpRows($revision);
        $presets = $template->bomItems()->whereNotNull('material_id')->pluck('supply_mode', 'material_id');
        $recipe = DB::table('execution_recipes')->where('product_revision_id', $revision->id)->first();

        return [
            'title' => $template->name, 'notes' => null, 'line_id' => $lineId,
            'source' => $erpRef === null ? 'trial' : 'erp', 'trial_ref' => null,
            'steps' => $steps, 'fqc' => $recipe ? json_decode($recipe->fqc_checks, true, 512, JSON_THROW_ON_ERROR) : [],
            'bom' => array_map(function (array $row) use ($stepIds, $presets) {
                $item = ['key' => $row['key'], 'step_id' => $stepIds[$row['step']] ?? null];
                $preset = $presets->get($row['id']);
                if ($preset !== null) {
                    $item['supply_mode'] = $preset;
                }

                return $item;
            }, $rows),
        ];
    }

    public function save(ProductRevision $revision, array $design, string $token, User $actor): string
    {
        $scopes = RouteStepCollaborationPolicy::scopes($actor);
        abort_if($scopes === [], 403);

        return DB::transaction(function () use ($revision, $design, $token, $actor, $scopes): string {
            $this->lockRevision($revision, $actor);
            $draft = $this->lockDraft($revision, $token);
            $original = self::definition($draft);
            $compile = RouteStepCollaborationPolicy::authorize($actor, $scopes, $original, $design);
            $design = RouteDesignInput::route($design, $actor->tenant_id);
            $validatedFingerprint = $compile ? RouteCompiler::qualityFingerprint($this->compiler->compile($revision, $design, $actor)) : null;
            if ($original === $design) {
                return $draft->edit_token;
            }
            RouteStepCollaborationPolicy::audit($actor, $draft->id, $scopes, $original, $design);
            $line = isset($design['line_id']) ? Line::where('tenant_id', $actor->tenant_id)->findOrFail($design['line_id']) : null;
            $savedToken = (string) Str::ulid();
            $authorship = $this->qualityAuthorship($revision, $draft, $original, $design, $actor, $validatedFingerprint);
            DB::table('execution_route_versions')->where('id', $draft->id)->update([
                'line_id' => $line?->id, 'source' => $design['source'], 'definition' => Execution::json($design),
                'edit_token' => $savedToken, 'updated_at' => now(), ...$authorship,
            ]);
            if (in_array('engineer', $scopes, true)) {
                RouteSopMedia::pruneDetached($revision->id, $actor->tenant_id);
            }

            return $savedToken;
        });
    }

    private function qualityAuthorship(ProductRevision $revision, object $draft, array $original, array $design, User $actor, ?string $validatedFingerprint): array
    {
        $before = $original;
        $after = $design;
        unset($before['title'], $before['notes'], $before['graph']['positions'], $after['title'], $after['notes'], $after['graph']['positions']);
        if ($before === $after) {
            return [];
        }

        // Keep the last compilable fingerprint through intermediate invalid
        // edits so making and undoing an invalid change cannot change its author.
        $baseline = $this->authoredFingerprint($revision, $original, $actor) ?? $draft->authored_quality_fingerprint;
        $fingerprint = $validatedFingerprint ?? $this->authoredFingerprint($revision, $design, $actor);
        $preserveAuthor = $baseline !== null && ($fingerprint === null || $baseline === $fingerprint);

        return [
            'edited_by' => $preserveAuthor ? $draft->edited_by : $actor->id,
            'authored_quality_fingerprint' => $fingerprint ?? $baseline,
        ];
    }

    private function authoredFingerprint(ProductRevision $revision, array $design, User $actor): ?string
    {
        try {
            return RouteCompiler::qualityFingerprint($this->compiler->compile($revision, $design, $actor));
        } catch (ValidationException) {
            return null;
        }
    }

    public function discard(ProductRevision $revision, string $token, User $actor): void
    {
        Execution::authorize($actor, Execution::ENGINEER);
        DB::transaction(function () use ($revision, $token, $actor) {
            $this->lockRevision($revision, $actor);
            $draft = $this->lockDraft($revision, $token);
            DB::table('execution_route_versions')->where('id', $draft->id)->delete();
            RouteSopMedia::pruneDetached($revision->id, $actor->tenant_id);
        });
    }

    public function inspection(ProductRevision $revision, object $draft, User $actor, bool $structuredErrors = false): array
    {
        try {
            $frozen = $this->compiler->compile($revision, self::definition($draft), $actor);
            $fingerprint = RouteCompiler::qualityFingerprint($frozen);
        } catch (ValidationException $exception) {
            return ['errors' => $structuredErrors ? $exception->errors() : collect($exception->errors())->flatten()->values()->all()];
        }

        $previous = self::latest($revision->id);
        $required = RouteCompiler::hasQualityControls($frozen);
        $reviewer = Execution::can($actor, Execution::QUALITY);
        $engineer = Execution::can($actor, Execution::ENGINEER);
        $approval = $required ? $this->approval($draft, $previous, $fingerprint) : null;

        return [
            // Engineers can publish directly even when they also have permission to sign.
            'requires_quality' => $required && $reviewer && ! $engineer,
            'fingerprint' => $fingerprint, 'reviewed' => $approval !== null,
            'from_previous' => $approval && $approval->id !== $draft->id,
            'may_publish' => $engineer,
            'may_approve' => $required && $approval === null && $reviewer,
            'frozen' => $frozen,
        ];
    }

    public function approve(ProductRevision $revision, string $token, string $reviewed, User $actor): void
    {
        Execution::authorize($actor, Execution::QUALITY);
        DB::transaction(function () use ($revision, $token, $reviewed, $actor) {
            $this->lockRevision($revision, $actor);
            $draft = $this->lockDraft($revision, $token);
            $frozen = $this->compiler->compile($revision, self::definition($draft), $actor);
            $previous = self::latest($revision->id);
            Execution::require(RouteCompiler::hasQualityControls($frozen), '该草稿没有需要签核的质量控制项。');
            $fingerprint = RouteCompiler::qualityFingerprint($frozen);
            Execution::require(hash_equals($fingerprint, $reviewed), '待审核路线已变更，请重新核对。');
            if ($this->approval($draft, $previous, $fingerprint)) {
                return;
            }
            DB::table('execution_route_versions')->where('id', $draft->id)->update([
                'quality_by' => $actor->id, 'quality_at' => now(),
                'quality_fingerprint' => $fingerprint, 'updated_at' => now(),
            ]);
        });
    }

    public function publish(ProductRevision $revision, string $token, User $actor): int
    {
        Execution::authorize($actor, Execution::ENGINEER);

        return DB::transaction(function () use ($revision, $token, $actor) {
            $this->lockRevision($revision, $actor);
            $draft = $this->lockDraft($revision, $token);
            $previous = self::latest($revision->id);
            $frozen = $this->compiler->compile($revision, self::definition($draft), $actor);
            $fingerprint = RouteCompiler::qualityFingerprint($frozen);
            $approval = $this->approval($draft, $previous, $fingerprint);
            $version = ($previous->version ?? 0) + 1;
            DB::table('execution_route_versions')->where('id', $draft->id)->update([
                'version' => $version, 'frozen' => Execution::json($frozen),
                'quality_by' => $approval?->quality_by, 'quality_at' => $approval?->quality_at,
                'quality_fingerprint' => $fingerprint, 'published_by' => $actor->id,
                'published_at' => now(), 'updated_at' => now(),
            ]);

            return $version;
        });
    }

    private function approval(object $draft, ?object $previous, string $fingerprint): ?object
    {
        if ($previous?->quality_by && hash_equals($previous->quality_fingerprint, $fingerprint)) {
            return $previous;
        }
        if ($draft->quality_by && $draft->quality_fingerprint && hash_equals($draft->quality_fingerprint, $fingerprint)) {
            return $draft;
        }

        return null;
    }

    private function lockRevision(ProductRevision $revision, User $actor): ProductRevision
    {
        $locked = ProductRevision::whereKey($revision->id)->lockForUpdate()->firstOrFail();
        abort_unless($locked->productType?->tenant_id === $actor->tenant_id, 404);
        $template = $locked->processTemplate;
        Execution::require($locked->isReleased() && $template && $template->product_type_id === $locked->product_type_id
            && $template->tenant_id === $actor->tenant_id, '请先通过产品模板发布产品版本。');

        return $locked;
    }

    private function lockDraft(ProductRevision $revision, string $token): object
    {
        $draft = self::versions($revision->id)->where('version', 0)->lockForUpdate()->first();
        Execution::require($draft && hash_equals($draft->edit_token, $token), '草稿已经变更，请刷新后重新操作。');

        return $draft;
    }

    public static function assign(WorkOrder $order, array $steps): array
    {
        foreach ($steps as &$step) {
            $step = array_replace($step, self::freezeStation($order, $step));
            foreach ($step['traveler']['stock_feeders'] ?? [] as $feeder) {
                Execution::require(! in_array((int) $feeder['station'], StationAssignments::stationIds($step), true),
                    '预装支线必须使用与主工序不同的工位。');
            }
            foreach ($step['actions'] as $action) {
                foreach (['parallel_preassembly' => 'feeders', 'dual_sign' => 'signers'] as $config => $list) {
                    foreach ($action[$config] as $i => $task) {
                        if ($list === 'feeders' && filled($task['item_code'] ?? null)) {
                            continue;
                        }
                        $key = $action['id'].($list === 'signers' ? '_'.($i + 1) : '');
                        $target = collect($step['traveler'][$list])->search(fn ($entry) => $entry['key'] === $key);
                        $station = $step['traveler'][$list][$target]['station'];
                        $capability = (int) ($task['capability_id'] ?? 0);
                        $resolved = self::freezeStation($order, [
                            'number' => $step['number'], 'name' => $task['label'], 'station' => $station, 'capability_id' => $capability ?: null,
                        ]);
                        $step['traveler'][$list][$target]['station'] = $resolved['station'];
                    }
                }
            }
        }

        return $steps;
    }

    private static function freezeStation(WorkOrder $order, array $requirement): array
    {
        $resolved = app(StationAssignments::class)->freeze($order, $requirement);
        if (in_array($requirement['station'], $resolved['stations'] ?? [], true)) {
            $resolved['station'] = $requirement['station'];
        }

        return $resolved;
    }

    public static function nativeSnapshot(array $snapshot, array $design, object $route, array $steps): array
    {
        $names = Workstation::whereIn('id', array_column($steps, 'station'))->pluck('name', 'id');
        $snapshot['template_name'] = $design['title'];
        $snapshot['route_version'] = (int) $route->version;
        $snapshot['route_version_id'] = (int) $route->id;
        unset($snapshot['graph']);
        if (isset($design['graph'])) {
            $snapshot['graph'] = $design['graph'];
        }
        $snapshot['steps'] = array_map(fn (array $step) => [
            'step_number' => $step['number'], 'name' => $step['name'],
            'instruction' => $step['instruction'], 'requires_confirmation' => $step['sop'],
            'workstation_id' => $step['station'], 'workstation_name' => $names->get($step['station']),
            'workstation_type_id' => $step['capability_id'],
            'config' => ['traveler' => $step['traveler'], 'actions' => $step['actions'],
                ...(! isset($step['craft_id']) ? [] : ['craft_id' => $step['craft_id'], 'craft_name' => $step['craft_name']])],
            'variant_group' => null, 'is_optional' => false, 'is_default_variant' => false,
        ], $steps);

        return $snapshot;
    }
}
