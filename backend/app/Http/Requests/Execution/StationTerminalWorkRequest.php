<?php

namespace App\Http\Requests\Execution;

use App\Support\UnitSerialisation;
use Illuminate\Foundation\Http\FormRequest;

class StationTerminalWorkRequest extends FormRequest
{
    public function rules(): array
    {
        return match ($this->route()->getName()) {
            'station-terminal.work' => [
                'unit' => 'required_with:step,cycle,release|integer|min:1',
                'step' => 'required_with:cycle,release|integer|min:1',
                'cycle' => 'required_with:step,release|integer|min:1',
                'release' => 'required_with:step,cycle|integer|min:1',
                'order_id' => 'nullable|integer|min:1',
            ],
            default => $this->actionRules(),
        };
    }

    private function actionRules(): array
    {
        $kind = $this->input('kind');
        abort_unless(is_string($kind), 404);
        $id = 'required|integer|min:1';
        $context = ['unit' => $id, 'step' => $id, 'cycle' => $id, 'release' => $id];
        $checks = ['checks' => 'present|array|list|max:100', 'checks.*' => 'required|string|max:200|distinct:strict'];
        $reason = 'required|string|max:1500';
        $inspection = InspectionActionRequest::actionRules($kind);
        if ($kind === 'inspection_sign' && $this->input('role') === 'mutual') {
            $inspection = [...$inspection, ...InspectionActionRequest::terminalMutualRules()];
        }
        $rules = $inspection !== null ? [...$context, ...$inspection] : match ($kind) {
            'preparation' => ['order_id' => $id, 'release' => $id, 'preparation' => 'required|string|max:48'],
            'issue_label', 'launch_process' => ['order_id' => $id, 'release' => $id,
                'code' => ['sometimes', 'nullable', 'string', 'max:'.UnitSerialisation::IDENTIFIER_MAX_LENGTH]],
            'material' => [...$context, 'code' => 'required|string|max:100', 'quantity' => 'required|numeric|decimal:0,3|gt:0|max:999999999'],
            'store' => [...$context, 'code' => 'required|string|max:100'],
            'manual', 'legacy_manual' => [...$context, ...$checks, 'records' => 'sometimes|array|max:16', 'records.*' => 'required|string|max:250'],
            'legacy_feeders' => [...$context, 'feeders' => 'required|array|max:16', 'feeders.*' => 'required|string|max:100'],
            'stock_feeders' => [...$context, 'stock_feeders' => 'required|array|max:16', 'stock_feeders.*' => 'required|array|max:20',
                'stock_feeders.*.*' => 'required|string|max:32'],
            'ipqc' => [...$context, 'passed' => 'required|boolean', 'reason' => $reason],
            'test_match' => [...$context, 'run_key' => 'required|string|max:120'],
            'test_review' => [...$context, 'report' => $id, 'reason' => $reason],
            'fqc_prepare', 'fqc' => [...$context, ...$checks],
            'timed', 'sign', 'test_open', 'test_start', 'continue', 'cancel_finish' => $context,
            default => abort(404),
        };

        return ['operation' => 'required|uuid', ...$rules, 'kind' => 'required|string'];
    }
}
