<?php

namespace App\Http\Controllers\Web\Operator;

use App\Models\SerialUnit;
use App\Models\User;
use App\Services\Execution\Execution;
use App\Services\Execution\QualityDispositionService;
use App\Services\Execution\UnitQualityService;
use App\Support\UnitSerialisation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class UnitQualitySignatureController
{
    public function prepare(Request $request, string $action): JsonResponse
    {
        [, $challenge] = $this->run($request, $action, prepare: true);

        return response()->json($challenge)->header('Cache-Control', 'no-store');
    }

    public function store(Request $request, string $action): JsonResponse
    {
        [$unit] = $this->run($request, $action, prepare: false);

        return response()->json(['serial_unit_id' => $unit->id]);
    }

    public function submitFromWeb(Request $request, string $action): SerialUnit
    {
        [$unit] = $this->run($request, $action, prepare: false);

        return $unit;
    }

    private function run(Request $request, string $action, bool $prepare): array
    {
        $rules = match ($action) {
            'fqc' => ['checks' => 'present|array', 'checks.*' => 'string|max:200|distinct:strict', 'station_id' => 'sometimes|integer|min:1'],
            'clear-hold' => ['hold_id' => 'required|integer|min:1', 'reason' => 'required|string|max:1500'],
            QualityDispositionService::ACTION => ['number' => 'required|integer|min:1', 'report_id' => 'required|integer|min:1', 'reason' => 'required|string|max:1500'],
            default => abort(404),
        };
        $data = Validator::make($request->isJson() ? $request->json()->all() : $request->request->all(), [
            'serial' => 'required|string|max:'.UnitSerialisation::IDENTIFIER_MAX_LENGTH,
            ...$rules,
        ])->validate();

        return DB::transaction(function () use ($request, $action, $prepare, $data) {
            $actor = User::findOrFail($request->user()->id);
            abort_unless($actor->isUserAccount() && $actor->hasAnyRole(['Operator', 'Supervisor', 'Admin']), 403);
            $unit = Execution::unit($data['serial'], $actor);

            $result = $action === QualityDispositionService::ACTION
                ? app(QualityDispositionService::class)->finishSignature($request, $unit, $data, $actor, $prepare)
                : app(UnitQualityService::class)->finishSignature($request, $action, $unit, $data, $actor, $prepare);

            return [$unit, $result];
        });
    }
}
