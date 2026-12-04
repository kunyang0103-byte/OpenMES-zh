<?php

namespace App\Services\Execution;

use App\Enums\RevisionLifecycle;
use App\Models\ProcessTemplate;
use App\Models\ProductRevision;
use App\Models\ProductType;
use App\Models\TemplateStep;
use App\Models\User;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class NativeProcessRouting
{
    private Collection $revisions;

    private Collection $routes;

    public function __construct(ProductType $productType)
    {
        $this->revisions = ProductRevision::where('product_type_id', $productType->id)
            ->whereNotNull('process_template_id')->orderBy('revision_code')->get()->groupBy('process_template_id');
        $this->routes = DB::table('execution_route_versions')
            ->whereIn('product_revision_id', $this->revisions->flatten()->pluck('id'))
            ->orderByDesc('version')->get()->groupBy('product_revision_id');
    }

    public static function authorizeOwner(User $actor, ProductType $product, ?ProcessTemplate $template = null): void
    {
        abort_unless($product->tenant_id === $actor->tenant_id, 404);
        abort_if($template && ($template->product_type_id !== $product->id || $template->tenant_id !== $product->tenant_id), 404);
    }

    public static function url(ProcessTemplate $template, ?int $revision = null, ?int $version = null, ?string $section = null): string
    {
        return route('admin.product-types.process-templates.show', [
            'product_type' => $template->product_type_id,
            'process_template' => $template->id,
            ...($revision === null ? [] : ['revision' => $revision]),
            ...($version === null ? [] : ['version' => $version]),
            ...($section === null ? [] : ['section' => $section]),
        ]);
    }

    public function revisions(ProcessTemplate $template): Collection
    {
        return $this->revisions->get($template->id, collect());
    }

    public function routeHistory(ProductRevision $revision): Collection
    {
        return $this->routes->get($revision->id, collect());
    }

    public function hasControlledHistory(ProcessTemplate $template): bool
    {
        return $this->revisions($template)->contains(fn (ProductRevision $revision) => $this->routeHistory($revision)->isNotEmpty());
    }

    public function select(ProcessTemplate $template, ?int $revisionId): ?ProductRevision
    {
        $revisions = $this->revisions($template);

        if ($revisionId !== null) {
            $selected = $revisions->firstWhere('id', $revisionId);
            abort_unless($selected, 404);

            return $selected;
        }

        return $revisions->count() === 1 ? $revisions->first() : null;
    }

    public function published(?ProductRevision $revision, ?int $version = null): ?object
    {
        if ($version > 0) {
            $published = $revision ? $this->routeHistory($revision)->firstWhere('version', $version) : null;
            abort_unless($published, 404);

            return $published;
        }

        return $revision ? $this->routeHistory($revision)->first(fn ($row) => $row->version > 0) : null;
    }

    public function revisionRows(ProcessTemplate $template, User $actor): Collection
    {
        $canDesign = Execution::can($actor, Execution::ENGINEER);
        $canReadDraft = $canDesign || Execution::can($actor, Execution::QUALITY);

        return $this->revisions($template)->map(function (ProductRevision $revision) use ($template, $canDesign, $canReadDraft) {
            $published = $this->published($revision);
            $steps = $this->stepSummary($template, $published);
            $draft = $canReadDraft ? $this->routeHistory($revision)->firstWhere('version', 0) : null;
            $draftSteps = $draft ? collect(RouteDesignService::definition($draft)['steps']) : null;
            $assignedDraftStations = $draftSteps?->filter(fn ($step) => isset($step['station_id']) || isset($step['capability_id']))->count();

            return [
                'id' => $revision->id,
                'revision_code' => $revision->revision_code,
                'status' => $revision->lifecycle_status->value,
                // Explicitly selected released revisions pin their own template.
                // The template's active flag controls the unversioned fallback.
                'is_effective' => $revision->isSelectable(),
                'process_template_id' => $template->id,
                'step_count' => $steps->count(),
                'assigned_station_count' => $steps->whereNotNull('workstation_id')->count(),
                'view_step_count' => (! $published ? $draftSteps?->count() : null) ?? $steps->count(),
                'view_assigned_station_count' => (! $published ? $assignedDraftStations : null) ?? $steps->whereNotNull('workstation_id')->count(),
                'has_draft' => $draft !== null,
                'draft_step_count' => $draftSteps?->count(),
                'draft_assigned_station_count' => $assignedDraftStations,
                'latest_version' => $published ? (int) $published->version : null,
                'show_url' => self::url($template, $revision->id, $published ? (int) $published->version : null),
                'release_url' => $canDesign && $revision->isDraft() ? self::url($template).'/revisions/'.$revision->id.'/release' : null,
            ];
        })->values();
    }

    public static function unassignedRevisions(ProductType $product): Collection
    {
        return ProductRevision::where('product_type_id', $product->id)->whereNull('process_template_id')
            ->where('lifecycle_status', RevisionLifecycle::Draft)->orderBy('revision_code')
            ->get(['id', 'revision_code']);
    }

    public function templateRow(ProcessTemplate $template): array
    {
        $revision = $this->select($template, null);
        $published = $this->published($revision);
        $ambiguous = ! $revision && $this->hasControlledHistory($template);
        $steps = $ambiguous ? collect() : $this->stepSummary($template, $published);

        return [
            'id' => $template->id,
            'name' => $template->name,
            'version' => $template->version,
            'is_active' => $template->is_active,
            'steps' => $steps,
            'steps_count' => $ambiguous ? null : $steps->count(),
            'assigned_station_count' => $ambiguous ? null : $steps->whereNotNull('workstation_id')->count(),
            'bom_count' => $ambiguous ? null : ($published ? count(RouteDesignService::applicable($published)['bom']) : $template->bom_items_count),
            'show_url' => self::url($template, $revision?->id, $published ? (int) $published->version : null),
            'created_at' => $template->created_at->format('Y-m-d H:i'),
        ];
    }

    private function stepSummary(ProcessTemplate $template, ?object $published): Collection
    {
        if ($published) {
            return collect(RouteDesignService::applicable($published)['steps'])->map(fn (array $step) => [
                'id' => $step['id'], 'workstation_id' => $step['station'],
            ]);
        }

        return $template->steps->map(fn (TemplateStep $step) => $step->only('id', 'workstation_id'))->values();
    }

    public static function mayEditLegacySteps(User $actor): bool
    {
        return $actor->can('tab:production') || Execution::can($actor, Execution::ENGINEER);
    }

    /** Serialize legacy writes with creation of the first controlled draft. */
    public static function editLegacySteps(ProcessTemplate $template, User $actor, Closure $edit): mixed
    {
        return DB::transaction(function () use ($template, $actor, $edit) {
            ProcessTemplate::whereKey($template->id)->lockForUpdate()->firstOrFail();
            $revisions = $template->productRevisions()->withTrashed()
                ->where('product_type_id', $template->product_type_id)->select('id');
            Execution::require(! DB::table('execution_route_versions')->whereIn('product_revision_id', $revisions)->exists(),
                '此模板已有受控工艺路线。请在对应产品版本的工艺模板中修改并发布草稿。');
            abort_unless(self::mayEditLegacySteps($actor), 403);

            return $edit();
        });
    }
}
