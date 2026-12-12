<?php

namespace App\Http\Controllers\Api\Mes\Core;

use App\Http\Controllers\Api\Mes\Concerns\RespondsWithMesJson;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Mes\Core\WorkerSettingsRequest;
use App\Models\Line;
use App\Services\Execution\PersonnelCapabilities;
use App\Services\Execution\StationCrafts;
use App\Services\Execution\WorkerProvisioning;
use App\Services\Execution\WorkerRoster;
use App\Support\WorkbenchPermissions;
use Illuminate\Http\JsonResponse;

class WorkerSettingsController extends Controller
{
    use RespondsWithMesJson;

    public function __construct(private WorkerRoster $roster, private WorkerProvisioning $workers) {}

    public function workers(WorkerSettingsRequest $request): JsonResponse
    {
        $actor = $request->user();
        $signers = $this->roster->materialSignerCounts($actor);
        $page = $this->roster->paginate($actor, $request->validated());

        return $this->ok([
            'items' => $this->roster->items($actor, $page->getCollection()),
            'lines' => Line::where('tenant_id', $actor->tenant_id)->where('is_active', true)
                ->orderBy('code')->orderBy('id')->get(['id', 'code', 'name'])
                ->map(fn (Line $line) => $line->only('id', 'code', 'name') + ['material_signer_count' => (int) $signers->get($line->id, 0)]),
            'crafts' => StationCrafts::options($actor),
            'can_manage_workers' => $actor->hasRole('Admin'),
        ], meta: [
            'page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage(),
        ]);
    }

    public function createWorker(WorkerSettingsRequest $request): JsonResponse
    {
        $actor = $request->user();
        $users = $this->workers->create($actor, $request->validated());

        return $this->ok($this->roster->items($actor, $users)->first(), status: 201);
    }

    public function batchCreateWorkers(WorkerSettingsRequest $request): JsonResponse
    {
        $actor = $request->user();
        $users = $this->workers->create($actor, $request->validated());

        return $this->ok(['created_count' => $users->count(), 'items' => $this->roster->items($actor, $users)], status: 201);
    }

    public function updateWorker(WorkerSettingsRequest $request, int $user): JsonResponse
    {
        $actor = $request->user();
        $person = $this->workers->update($actor, $user, $request->validated());

        return $this->ok($this->roster->items($actor, $person->newCollection([$person]))->first());
    }

    public function batchUpdateWorkers(WorkerSettingsRequest $request): JsonResponse
    {
        $actor = $request->user();
        $users = $this->workers->batchUpdate($actor, $request->validated());

        return $this->ok(['updated_count' => $users->count(), 'items' => $this->roster->items($actor, $users)]);
    }

    public function enableWorkbenchLogin(WorkerSettingsRequest $request, int $user): JsonResponse
    {
        $actor = $request->user();
        $person = $this->workers->enableWorkbench($actor, $user, $request->validated());
        $worker = $this->roster->items($actor, $person->newCollection([$person]))->first();

        return $this->ok($worker + [
            'email' => $person->email, 'force_password_change' => $person->force_password_change,
            'role_ids' => $person->roles->modelKeys(),
            'workbench_permissions' => $person->getDirectPermissions()->pluck('name')->intersect(WorkbenchPermissions::ALL)->sort()->values(),
        ]);
    }

    public function seedCraftPresets(WorkerSettingsRequest $request, PersonnelCapabilities $capabilities): JsonResponse
    {
        return $this->ok($capabilities->seedCraftPresets($request->user()));
    }
}
