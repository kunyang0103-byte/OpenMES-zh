<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Batch;
use App\Models\BatchStep;
use App\Models\ProcessConfirmation;
use App\Services\Lot\BatchReleaseService;
use App\Services\Production\ProcessConfirmationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ProcessConfirmationController extends Controller
{
    public function __construct(private ProcessConfirmationService $service) {}

    public function index(Batch $batch): JsonResponse
    {
        $this->authorize('view', BatchReleaseService::workOrderFor($batch, request()->user()));

        $confirmations = $batch->processConfirmations()->with('confirmedBy')->get();

        return response()->json(['data' => $confirmations]);
    }

    public function store(Request $request, Batch $batch): JsonResponse
    {
        $this->authorize('view', BatchReleaseService::workOrderFor($batch, request()->user()));

        $validated = $request->validate([
            'confirmation_type' => 'required|string|in:parameters,drying,custom',
            'batch_step_id' => ['bail', 'nullable', 'integer', Rule::exists('batch_steps', 'id')->where('batch_id', $batch->id)->withoutTrashed()],
            'notes' => 'nullable|string',
            'value' => 'nullable|string|max:100',
        ]);

        $step = isset($validated['batch_step_id']) ? BatchStep::where('batch_id', $batch->id)->findOrFail($validated['batch_step_id']) : null;

        if ($validated['confirmation_type'] === ProcessConfirmation::TYPE_DRYING) {
            if (! is_numeric($validated['value'] ?? null)) {
                return response()->json(['message' => 'Drying hours value is required.'], 422);
            }

            try {
                $confirmation = $this->service->confirmDrying($batch, $request->user(), (int) $validated['value'], $step);
            } catch (\RuntimeException $e) {
                return response()->json(['message' => $e->getMessage()], 422);
            }
        } else {
            $confirmation = $this->service->confirm(
                $batch,
                $request->user(),
                $validated['confirmation_type'],
                $step,
                $validated['notes'] ?? null,
                $validated['value'] ?? null,
            );
        }

        return response()->json([
            'message' => 'Process confirmed',
            'data' => $confirmation->load('confirmedBy'),
        ], 201);
    }

    public function status(Batch $batch): JsonResponse
    {
        $this->authorize('view', BatchReleaseService::workOrderFor($batch, request()->user()));

        return response()->json([
            'data' => [
                'confirmed_today' => $this->service->isConfirmedToday($batch),
                'total_confirmations' => $this->service->getConfirmationsCount($batch),
            ],
        ]);
    }
}
