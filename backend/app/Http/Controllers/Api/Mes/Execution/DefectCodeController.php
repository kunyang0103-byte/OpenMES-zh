<?php

namespace App\Http\Controllers\Api\Mes\Execution;

use App\Http\Requests\Api\Mes\Execution\DefectCodeRequest;
use App\Http\Requests\Api\Mes\Execution\ExecutionJson;
use App\Models\ExecutionDefectCode;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class DefectCodeController
{
    private const FIELDS = ['id', 'code', 'name', 'category', 'severity', 'is_active', 'sort_order'];

    public function index(DefectCodeRequest $request): JsonResponse
    {
        $filters = $request->validated();
        if ($request->routeIs('mes-inline.defect-codes')) {
            $filters['is_active'] = true;
        }
        $codes = ExecutionDefectCode::where('tenant_id', $request->user()->tenant_id)
            ->where(array_intersect_key($filters, array_flip(['is_active', 'category', 'severity'])))
            ->when(filled($filters['q'] ?? null), fn ($query) => $query->where(fn ($match) => $match
                ->whereLike('code', '%'.$filters['q'].'%')->orWhereLike('name', '%'.$filters['q'].'%')))
            ->orderBy('sort_order')->orderBy('code')->get(self::FIELDS);

        return ExecutionJson::success($codes);
    }

    public function store(DefectCodeRequest $request): JsonResponse
    {
        return $this->save($request);
    }

    public function update(DefectCodeRequest $request, int $defectCode): JsonResponse
    {
        return $this->save($request, $defectCode);
    }

    private function save(DefectCodeRequest $request, ?int $id = null): JsonResponse
    {
        try {
            return DB::transaction(function () use ($request, $id) {
                $tenant = $request->user()->tenant_id;
                $code = $id === null ? new ExecutionDefectCode(['tenant_id' => $tenant])
                    : ExecutionDefectCode::where('tenant_id', $tenant)->lockForUpdate()->findOrFail($id);
                $code->fill($request->validated())->save();

                return ExecutionJson::success($code->only(self::FIELDS), $id === null ? 201 : 200);
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['code' => '该缺陷编码已存在。']);
        }
    }

    public function destroy(DefectCodeRequest $request, int $defectCode): JsonResponse
    {
        return DB::transaction(function () use ($request, $defectCode) {
            $code = ExecutionDefectCode::where('tenant_id', $request->user()->tenant_id)->lockForUpdate()->findOrFail($defectCode);
            $code->delete();

            return ExecutionJson::success(['id' => $code->id]);
        }, 3);
    }
}
