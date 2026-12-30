<?php

namespace App\Http\Requests\Api\Mes\Core;

use App\Services\Execution\Execution;
use Illuminate\Validation\ValidationException;
use JsonException;

class WallboardRequest extends CoreRequest
{
    public function authorize(): bool
    {
        if (! $this->user() || $this->user()->isWorkstationAccount()) {
            return false;
        }

        if (! $this->routeIs('mes.core.staffing.save', 'mes.core.staffing.preview', 'mes.core.staffing.import', 'mes.core.staffing.export')) {
            return true;
        }
        $actor = $this->user();

        return $actor && ! $actor->isWorkstationAccount()
            && (Execution::can($actor, Execution::SUPERVISE)
                || ($this->routeIs('mes.core.staffing.export') && $actor->hasAnyRole(['Admin', 'Supervisor'])));
    }

    protected function prepareForValidation(): void
    {
        if ($this->routeIs('mes.core.staffing.save', 'mes.core.staffing.import')) {
            $this->merge(['request_key' => $this->header('Idempotency-Key')]);
        }
    }

    public function rules(): array
    {
        $filters = [
            'line_id' => 'sometimes|integer|min:1',
            'business_date' => 'sometimes|date_format:Y-m-d',
            'date' => 'sometimes|date_format:Y-m-d|prohibits:business_date',
            'shift_id' => 'sometimes|integer|min:1',
            'shift' => 'sometimes|string|max:64|prohibits:shift_id',
        ];

        return match ($this->route()->getName()) {
            'mes.core.staffing.index' => [...$filters, ...$this->pageRules()],
            'mes.core.staffing.export' => [...$filters, 'locale' => 'sometimes|in:en,zh-CN'],
            'mes.core.staffing.save' => $this->manualRules($filters),
            'mes.core.staffing.preview' => $this->has('file')
                ? ['file' => 'required|file|extensions:json|mimetypes:application/json,text/plain|max:2048']
                : [],
            'mes.core.staffing.import' => ['token' => 'required|uuid', 'request_key' => 'required|uuid'],
            default => $filters,
        };
    }

    private function manualRules(array $filters): array
    {
        $multiplier = 'numeric|decimal:0,3|between:0.001,100';
        $concurrency = [
            'request_key' => 'required|uuid',
            'version' => 'sometimes|nullable|integer|between:0,9007199254740991',
        ];
        if ($this->has('entry')) {
            return [
                ...$concurrency,
                'entry' => 'required|array:business_date,line_code,shift_code,headcount,crew_multiplier,notes,target_output',
                'entry.business_date' => 'required|date_format:Y-m-d',
                'entry.line_code' => 'required|string|max:50',
                'entry.shift_code' => 'required|string|max:50',
                'entry.headcount' => 'sometimes|integer|between:0,9999',
                'entry.crew_multiplier' => 'required|'.$multiplier,
                'entry.notes' => 'nullable|string|max:500',
                'entry.target_output' => 'nullable|integer|between:0,2147483647',
            ];
        }

        return [
            ...$filters,
            ...$concurrency,
            'line_id' => 'required|integer|min:1',
            'business_date' => 'required_without:date|date_format:Y-m-d',
            'planned_headcount' => 'sometimes|integer|between:0,2147483647',
            'actual_headcount' => 'sometimes|integer|between:0,2147483647',
            'headcount' => 'sometimes|integer|between:0,9999|prohibits:actual_headcount',
            'shift_name' => 'sometimes|string|max:64|prohibits:shift',
            'crew_multiplier' => 'required|'.$multiplier,
            'target_output' => 'nullable|integer|between:0,2147483647',
            'notes' => 'nullable|string|max:500',
        ];
    }

    protected function transportFields(): array
    {
        if ($this->routeIs('mes.core.staffing.preview') && ! $this->has('file')) {
            // WallboardService validates the header and every row, including aliases.
            return array_keys($this->all());
        }

        return parent::transportFields();
    }

    public function importPayload(): array
    {
        if (! $this->hasFile('file')) {
            return $this->except('_token');
        }

        try {
            $payload = json_decode($this->file('file')->get(), true, 64, JSON_THROW_ON_ERROR);
            if (is_array($payload) && ! array_is_list($payload)) {
                return $payload;
            }
        } catch (JsonException) {
            // Report a field error for malformed JSON and non-object roots.
        }

        throw ValidationException::withMessages(['file' => 'Upload a valid staffing JSON object.']);
    }
}
