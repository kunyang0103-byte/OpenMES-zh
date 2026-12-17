<?php

namespace App\Http\Requests\Api\Mes\Engineering;

use App\Services\Execution\Import\XlsxWorkbookReader;

class RouteImportRequest extends EngineeringRequest
{
    public function attributes(): array
    {
        return [
            'file' => '工作簿文件', 'sheet' => '工作表名称',
        ];
    }

    public function rules(): array
    {
        return [
            'file' => 'required|file|extensions:xlsx|max:'.(XlsxWorkbookReader::MAX_UPLOAD_BYTES / 1024),
            'sheet' => 'nullable|string|max:100',
        ];
    }
}
