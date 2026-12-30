<?php

namespace App\Http\Requests\Api\Mes\Engineering;

use App\Models\BomItem;
use App\Services\Import\SpreadsheetReader;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class BomImportRequest extends EngineeringRequest
{
    private const LIMIT = 1000;

    protected function prepareForValidation(): void
    {
        if ($this->route()->getActionMethod() === 'commitImport') {
            $this->merge(['idempotency_key' => $this->header('Idempotency-Key')]);
        }
    }

    public function attributes(): array
    {
        return BomItemRequest::FIELDS + [
            'template_id' => '工艺模板', 'file' => '导入文件', 'token' => '预览凭证',
            'idempotency_key' => '导入请求标识', 'material_code' => '物料编码',
            'component_product_code' => '子产品编码', 'product_type_code' => '产品编码',
            'process_template_version' => '工艺模板版本', 'step_number' => '工序编号',
        ];
    }

    public function rules(): array
    {
        $nested = $this->route('template') !== null;
        $template = $nested ? 'missing' : 'required|integer|min:1';

        return $this->route()->getActionMethod() === 'previewImport'
            ? ['template_id' => $template, 'file' => 'required|file|max:10240|mimes:csv,txt,xlsx,xls|extensions:csv,xlsx,xls']
            : [
                'template_id' => $nested ? 'missing' : 'sometimes|integer|min:1',
                'token' => ['required', 'string', 'regex:/^[0-7][0-9A-HJKMNP-TV-Z]{25}$/i'],
                'idempotency_key' => ($nested ? 'required' : 'nullable').'|uuid',
            ];
    }

    public function parsedRows(SpreadsheetReader $reader): array
    {
        $file = $this->file('file');
        $extension = strtolower($file->getClientOriginalExtension());
        $path = $file->getPathname();
        // SpreadsheetReader selects the parser by extension. PHP uploads use
        // generated filenames, so only spreadsheet inputs need a temporary copy.
        $temporary = $spreadsheet = null;
        try {
            if ($extension !== 'csv') {
                $temporary = tempnam(sys_get_temp_dir(), 'mes-bom-');
                $spreadsheet = $temporary ? $temporary.'.'.$extension : null;
                if (! $spreadsheet || ! copy($path, $spreadsheet)) {
                    throw new RuntimeException('无法暂存工作簿。');
                }
                $path = $spreadsheet;
            }
            $parsed = $reader->read($path, limit: self::LIMIT);
        } catch (\Throwable) {
            throw ValidationException::withMessages(['file' => '无法读取物料清单导入文件，请检查文件格式、编码和公式，重新保存后再试。']);
        } finally {
            if ($spreadsheet && is_file($spreadsheet)) {
                unlink($spreadsheet);
            }
            if ($temporary) {
                unlink($temporary);
            }
        }
        if ($parsed['total'] === 0 || $parsed['total'] > self::LIMIT) {
            throw ValidationException::withMessages(['file' => '物料清单须包含 1 至 1000 行。']);
        }

        $columns = [];
        $rowRules = [
            ...BomItemRequest::AMOUNTS,
            'material_code' => 'nullable|required_without:component_product_code|prohibits:component_product_code|string|max:50',
            'component_product_code' => 'nullable|required_without:material_code|string|max:50',
            'product_type_code' => 'nullable|string|max:50',
            'process_template_version' => 'nullable|integer|between:1,2147483647',
            'template_step_id' => 'nullable|integer|min:1',
            'step_number' => 'nullable|integer|between:1,2147483647',
            'per' => ['nullable', Rule::in(BomItem::PER)],
            'consumed_at' => 'nullable|in:start,during,end',
            'supply_mode' => ['nullable', Rule::in(BomItem::SUPPLY_MODES)],
        ];
        foreach ($parsed['headers'] as $header) {
            // The reader appends " (2)" to a duplicate header. Resolve it to
            // the same field before rejecting duplicates of a business column.
            $column = str_replace(' ', '_', mb_strtolower(preg_replace('/ \(\d+\)$/D', '', $header)));
            $column = match ($column) {
                'qty', 'quantity', '数量', '用量', '单位用量', '单台用量', '单件用量', '单耗' => 'quantity_per_unit',
                'component_code', '物料编码', '物料代码', '物料编号', '物料号', '料号', '组件编码' => 'material_code',
                '子产品编码', '子件产品编码' => 'component_product_code',
                'product_code', '产品编码', '产品代码', '产品型号编码', '父项编码' => 'product_type_code',
                '工艺模板版本', '模板版本', '版本' => 'process_template_version',
                '工序编号', '工序号' => 'step_number',
                '损耗率', '报废率', '损耗率(%)', '报废率(%)', '损耗率（%）', '报废率（%）' => 'scrap_percentage',
                '排序', '序号', '顺序' => 'sort_order',
                '备注', '说明' => 'notes',
                '用量基准' => 'per',
                '消耗时点' => 'consumed_at',
                '供料方式' => 'supply_mode',
                default => $column,
            };
            if (! array_key_exists($column, $rowRules)) {
                continue;
            }
            if (in_array($column, $columns, true)) {
                throw ValidationException::withMessages(['file' => '存在重复的列：'.$header]);
            }
            $columns[$header] = $column;
        }
        if (! in_array('quantity_per_unit', $columns, true)
            || array_intersect(['material_code', 'component_product_code'], $columns) === []) {
            throw ValidationException::withMessages(['file' => '请提供单台用量列以及物料编码或子产品编码列。']);
        }

        return array_map(function (array $row) use ($columns, $rowRules) {
            $input = [];
            foreach ($columns as $header => $column) {
                if ($row[$header] !== '') {
                    $input[$column] = in_array($column, ['quantity_per_unit', 'scrap_percentage', 'sort_order', 'step_number', 'template_step_id', 'process_template_version'], true)
                        ? trim(mb_convert_kana($row[$header], 'as', 'UTF-8'))
                        : $row[$header];
                }
            }
            $validator = Validator::make($input, $rowRules, BomItemRequest::MESSAGES, $this->attributes());
            $errors = $validator->errors()->toArray();

            return [
                'row' => $row[SpreadsheetReader::ROW_KEY],
                'values' => $errors === [] ? $validator->validated() : [],
                'errors' => $errors,
            ];
        }, $parsed['rows']);
    }
}
