<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\CreateIssueRequest;
use App\Http\Requests\ResolveIssueRequest;
use App\Http\Requests\SetDispositionRequest;
use App\Http\Requests\StoreIssueActionRequest;
use App\Http\Requests\UpdateIssueActionRequest;
use App\Http\Requests\UpdateIssueRequest;
use App\Models\Issue;
use App\Models\IssueAction;
use App\Models\Line;
use App\Models\User;
use App\Models\WorkOrder;
use App\Rules\VisibleToCaller;
use App\Services\IssueService;
use App\Services\Quality\IssueActionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class IssueController extends Controller
{
    public function __construct(
        protected IssueService $issueService
    ) {}

    /**
     * Get all issues (with optional filters).
     */
    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', WorkOrder::class);

        $request->validate([
            'line_id' => ['bail', 'nullable', 'integer', VisibleToCaller::line()],
            'work_order_id' => ['bail', 'nullable', 'integer', new VisibleToCaller(fn () => WorkOrder::query())],
            'status' => ['nullable', 'string', 'in:OPEN,ACKNOWLEDGED,RESOLVED,CLOSED'],
        ]);

        if ($request->filled('line_id')) {
            $line = Line::findOrFail($request->integer('line_id'));
            $this->authorize('view', $line);
        }

        if ($request->filled('work_order_id')) {
            $workOrder = WorkOrder::findOrFail($request->integer('work_order_id'));
            $this->authorize('view', $workOrder);
        }

        $user = $request->user();
        $isManager = $user->hasAnyRole(['Admin', 'Supervisor']);

        $query = Issue::with(['issueType', 'reportedBy', 'assignedTo', 'workOrder', 'batchStep'])
            ->where(function ($q) use ($user, $isManager) {
                $q->whereHas('workOrder', function ($wo) use ($user, $isManager) {
                    if (! $isManager) {
                        $wo->whereIn('line_id', $user->lines()->pluck('lines.id'));
                    }
                });

                if ($isManager) {
                    $q->orWhere(function ($nonWo) {
                        $nonWo->whereNull('work_order_id')
                            ->where(function ($sub) {
                                $sub->whereHas('material')
                                    ->orWhereHas('productionDowntime')
                                    ->orWhere(function ($typeOnly) {
                                        $typeOnly->whereNull('material_id')
                                            ->whereNull('production_downtime_id')
                                            ->whereHas('issueType');
                                    });
                            });
                    });
                }
            })
            ->orderBy('reported_at', 'desc');

        // Filter by line_id
        if ($request->filled('line_id')) {
            $query->whereHas('workOrder', function ($q) use ($request) {
                $q->where('line_id', $request->integer('line_id'));
            });
        }

        // Filter by work_order_id
        if ($request->filled('work_order_id')) {
            $query->where('work_order_id', $request->integer('work_order_id'));
        }

        // Filter by status
        if ($request->filled('status')) {
            $query->status($request->status);
        }

        $issues = $query->paginate(20);

        return response()->json([
            'data' => $issues->items(),
            'meta' => [
                'current_page' => $issues->currentPage(),
                'per_page' => $issues->perPage(),
                'total' => $issues->total(),
                'last_page' => $issues->lastPage(),
            ],
        ]);
    }

    /**
     * Get a single issue.
     */
    public function show(Issue $issue): JsonResponse
    {
        $this->authorizeIssue($issue);

        $issue->load(['issueType', 'reportedBy', 'assignedTo', 'workOrder', 'batchStep']);

        return response()->json([
            'data' => $issue,
        ]);
    }

    /**
     * Create a new issue.
     */
    public function store(CreateIssueRequest $request): JsonResponse
    {
        $data = $request->validated();
        $workOrder = WorkOrder::findOrFail($data['work_order_id']);
        $this->authorize('view', $workOrder);

        $data['reported_by_id'] = $request->user()->id;

        $issue = $this->issueService->createIssue($data);

        return response()->json([
            'data' => $issue,
            'message' => 'Issue reported successfully',
        ], 201);
    }

    /**
     * Update an issue.
     */
    public function update(UpdateIssueRequest $request, Issue $issue): JsonResponse
    {
        $this->authorizeIssue($issue, 'update');

        $data = $request->validated();
        if (! empty($data['assigned_to_id']) && ! User::whereKey($data['assigned_to_id'])->exists()) {
            throw ValidationException::withMessages([
                'assigned_to_id' => ['The selected assignee does not exist in your tenant.'],
            ]);
        }

        $issue->update($data);

        return response()->json([
            'data' => $issue->fresh(['issueType', 'reportedBy', 'assignedTo', 'workOrder', 'batchStep']),
            'message' => 'Issue updated successfully',
        ]);
    }

    /**
     * Acknowledge an issue.
     */
    public function acknowledge(Issue $issue, Request $request): JsonResponse
    {
        $this->authorizeIssue($issue);

        try {
            $updatedIssue = $this->issueService->acknowledgeIssue($issue, $request->user()->id);

            return response()->json([
                'data' => $updatedIssue,
                'message' => 'Issue acknowledged successfully',
            ]);
        } catch (\InvalidArgumentException $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Resolve an issue.
     */
    public function resolve(ResolveIssueRequest $request, Issue $issue): JsonResponse
    {
        $this->authorizeIssue($issue);

        try {
            $updatedIssue = $this->issueService->resolveIssue(
                $issue,
                $request->validated()['resolution_notes']
            );

            return response()->json([
                'data' => $updatedIssue,
                'message' => 'Issue resolved successfully',
            ]);
        } catch (\InvalidArgumentException $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Close an issue.
     */
    public function close(Issue $issue): JsonResponse
    {
        $this->authorizeIssue($issue);

        try {
            $updatedIssue = $this->issueService->closeIssue($issue);

            return response()->json([
                'data' => $updatedIssue,
                'message' => 'Issue closed successfully',
            ]);
        } catch (\InvalidArgumentException|\DomainException $e) {
            // DomainException = closure gate (unverified corrective/preventive actions).
            return response()->json([
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Set the non-conformance disposition on an issue (#11).
     */
    public function disposition(SetDispositionRequest $request, Issue $issue): JsonResponse
    {
        $this->authorizeIssue($issue, 'view', requireSupervisorOrAdmin: true);

        $updated = $this->issueService->setDisposition($issue, $request->validated(), $request->user()->id);

        return response()->json([
            'data' => $updated,
            'message' => 'Disposition recorded',
        ]);
    }

    /**
     * List corrective/preventive/containment actions for an issue (#11).
     */
    public function actions(Issue $issue): JsonResponse
    {
        $this->authorizeIssue($issue);

        return response()->json([
            'data' => $this->serializeActions($issue),
        ]);
    }

    /**
     * Create a corrective/preventive/containment action on an issue (#11).
     */
    public function storeAction(StoreIssueActionRequest $request, Issue $issue, IssueActionService $service): JsonResponse
    {
        $this->authorizeIssue($issue, 'view', requireSupervisorOrAdmin: true);

        $data = $request->validated();
        if (! empty($data['assigned_to_id']) && ! User::whereKey($data['assigned_to_id'])->exists()) {
            throw ValidationException::withMessages([
                'assigned_to_id' => ['The selected assignee does not exist in your tenant.'],
            ]);
        }

        $service->create($issue, $data);

        return response()->json([
            'data' => $this->serializeActions($issue->fresh()),
        ], 201);
    }

    /**
     * Update an action (status/fields) (#11).
     */
    public function updateAction(UpdateIssueActionRequest $request, IssueAction $action, IssueActionService $service): JsonResponse
    {
        $issue = $action->issue;
        abort_if($issue === null, 404);
        $this->authorizeIssue($issue, 'view', requireSupervisorOrAdmin: true);

        $data = $request->validated();
        if (! empty($data['assigned_to_id']) && ! User::whereKey($data['assigned_to_id'])->exists()) {
            throw ValidationException::withMessages([
                'assigned_to_id' => ['The selected assignee does not exist in your tenant.'],
            ]);
        }

        $status = $data['status'] ?? null;
        unset($data['status']); // status is a lifecycle transition, not a free field.

        // Field edits (type/title/description/assignee/due date) apply directly.
        if ($data) {
            $action->update($data);
        }

        // A status change goes through the lifecycle service so the legal
        // open → in_progress → done → verified transitions are enforced and the
        // completed_by / verified_by audit stamps are captured.
        if ($status !== null && $status !== $action->status) {
            try {
                match ($status) {
                    IssueAction::STATUS_IN_PROGRESS => $service->start($action),
                    IssueAction::STATUS_DONE => $service->complete($action, $request->user()),
                    IssueAction::STATUS_VERIFIED => $service->verify($action, $request->user()),
                    default => throw new \DomainException("Unsupported status transition to {$status}."),
                };
            } catch (\DomainException $e) {
                return response()->json(['message' => $e->getMessage()], 422);
            }
        }

        return response()->json([
            'data' => $this->serializeActions($action->fresh()->issue),
        ]);
    }

    /** @return array<int, array<string, mixed>> */
    private function serializeActions(Issue $issue): array
    {
        return $issue->actions()
            ->with(['assignedTo:id,name', 'completedBy:id,name', 'verifiedBy:id,name'])
            ->orderBy('id')
            ->get()
            ->map(fn (IssueAction $a) => [
                'id' => $a->id,
                'type' => $a->type,
                'title' => $a->title,
                'description' => $a->description,
                'status' => $a->status,
                'is_overdue' => $a->isOverdue(),
                'assigned_to' => $a->assignedTo?->name,
                'due_date' => $a->due_date?->toDateString(),
                'completed_by' => $a->completedBy?->name,
                'verified_by' => $a->verifiedBy?->name,
                'notes' => $a->notes,
            ])
            ->all();
    }

    /**
     * Get issue statistics for a line.
     */
    public function lineStats(Request $request): JsonResponse
    {
        $request->validate([
            'line_id' => ['bail', 'required', 'integer', VisibleToCaller::line()],
        ]);

        $line = Line::findOrFail($request->integer('line_id'));
        $this->authorize('view', $line);

        $stats = $this->issueService->getLineIssueStats($line->id);

        return response()->json([
            'data' => $stats,
        ]);
    }

    /**
     * Delete an issue (Admin only — for accidental issue creation).
     */
    public function destroy(Request $request, Issue $issue): JsonResponse
    {
        $this->authorizeIssue($issue);

        if (! $request->user()->hasRole('Admin')) {
            return response()->json(['message' => 'Forbidden'], 403);
        }
        $issue->delete();

        return response()->json(['message' => 'Issue deleted']);
    }

    /**
     * Enforce tenant visibility and parent work-order/line authorization for an issue.
     */
    private function authorizeIssue(Issue $issue, string $workOrderAbility = 'view', bool $requireSupervisorOrAdmin = false): void
    {
        $user = request()->user();
        abort_if($user === null, 401);

        if ($requireSupervisorOrAdmin && ! $user->hasAnyRole(['Admin', 'Supervisor'])) {
            abort(403, 'Forbidden');
        }

        if ($issue->work_order_id !== null) {
            $workOrder = $issue->workOrder;
            abort_if($workOrder === null, 404);
            $this->authorize($workOrderAbility, $workOrder);

            return;
        }

        if ($issue->material_id !== null) {
            abort_if($issue->material === null, 404);
            abort_unless($user->hasAnyRole(['Admin', 'Supervisor']) || $user->can('view issues'), 403);

            return;
        }

        if ($issue->production_downtime_id !== null) {
            $downtime = $issue->productionDowntime;
            abort_if($downtime === null, 404);
            if ($downtime->line_id !== null && $downtime->line !== null) {
                $this->authorize('view', $downtime->line);
            } else {
                abort_unless($user->hasAnyRole(['Admin', 'Supervisor']) || $user->can('view issues'), 403);
            }

            return;
        }

        abort_if($issue->issue_type_id !== null && $issue->issueType === null, 404);
        abort_unless($user->hasAnyRole(['Admin', 'Supervisor']) || $user->can('view issues'), 403);
    }
}
