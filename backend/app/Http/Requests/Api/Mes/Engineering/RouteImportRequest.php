<?php

namespace App\Http\Requests\Api\Mes\Engineering;

use App\Services\Execution\Import\XlsxWorkbookReader;

class RouteImportRequest extends EngineeringRequest
{
    public function rules(): array
    {
        return [
            'file' => 'required|file|extensions:xlsx|max:'.(XlsxWorkbookReader::MAX_UPLOAD_BYTES / 1024),
            'sheet' => 'nullable|string|max:100',
        ];
    }
}
