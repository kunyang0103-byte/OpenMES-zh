<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Jobs\ProcessCsvImport;
use App\Models\CsvImport;
use App\Models\CsvImportMapping;
use App\Rules\VisibleToCaller;
use App\Services\CsvImport\CsvParserService;
use App\Services\CsvImport\WorkOrderImportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class CsvImportController extends Controller
{
    public function __construct(
        protected CsvParserService $csvParser,
        protected WorkOrderImportService $importService
    ) {}

    /**
     * Upload CSV file and return preview.
     */
    public function upload(Request $request): JsonResponse
    {
        $request->validate([
            'file' => 'required|file|mimes:csv,txt|max:10240', // 10MB max
        ]);

        try {
            $file = $request->file('file');
            $safeFilename = $this->csvParser->sanitizeFilename((string) $file->getClientOriginalName());
            $filePath = $this->csvParser->storeTemporary($file);

            // Parse and get preview
            $parseResult = $this->csvParser->parse($filePath, 5);

            // Generate unpredictable upload ID for tracking
            $uploadId = 'upload_'.Str::random(32);

            // Store metadata bound to user & tenant
            cache()->put("csv_upload_{$uploadId}", [
                'user_id' => $request->user()->id,
                'tenant_id' => $request->user()->tenant_id,
                'file_path' => $filePath,
                'filename' => $safeFilename,
                'headers' => $parseResult['headers'],
                'total_rows' => $parseResult['total_rows'],
            ], now()->addHours(2));

            return response()->json([
                'data' => [
                    'upload_id' => $uploadId,
                    'filename' => $safeFilename,
                    'headers' => $parseResult['headers'],
                    'preview' => $parseResult['preview'],
                    'total_rows' => $parseResult['total_rows'],
                ],
                'message' => 'CSV 文件上传成功。',
            ]);
        } catch (\Throwable $e) {
            if (isset($filePath)) {
                $this->csvParser->cleanupTemporary($filePath);
            }
            Log::error('CSV upload failed', [
                'exception' => $e::class,
            ]);

            return response()->json([
                'message' => '无法处理上传的文件，请检查格式。',
            ], 422);
        }
    }

    /**
     * Execute CSV import with mapping.
     */
    public function execute(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'upload_id' => 'required|string',
            'mapping' => 'required|array',
            'mapping.import_strategy' => 'required|in:update_or_create,skip_existing,error_on_duplicate',
            'mapping.columns' => 'required|array',
            'mapping.target_line_id' => ['bail', 'nullable', 'integer', VisibleToCaller::line()],
            'save_mapping_template' => 'boolean',
            'mapping_template_name' => 'nullable|string|max:255',
        ]);

        // Retrieve upload metadata and verify ownership + tenant
        $uploadData = cache()->get("csv_upload_{$validated['upload_id']}");

        if (
            ! $uploadData
            || (int) ($uploadData['user_id'] ?? 0) !== (int) $request->user()->id
            || ($uploadData['tenant_id'] ?? null) !== $request->user()->tenant_id
        ) {
            return response()->json([
                'message' => '上传记录已过期，请重新上传 CSV 文件。',
            ], 404);
        }

        try {
            // Claim before parsing the mapping so an exception can safely
            // discard this file without racing a second submit or a running job.
            $claimKey = 'csv_import_started_'.$validated['upload_id'];
            $claimed = cache()->add($claimKey, true, now()->addHours(2));
            if (! $claimed) {
                return response()->json(['message' => '该文件已提交导入，请查看导入记录。'], 409);
            }

            // Validate mapping (line_code becomes optional when a target line is set)
            $errors = $this->csvParser->validateMapping(
                $uploadData['headers'],
                $validated['mapping']['columns'],
                ! empty($validated['mapping']['target_line_id'])
            );

            if (! empty($errors)) {
                cache()->forget($claimKey);

                return response()->json([
                    'message' => '列映射无效。',
                    'errors' => $errors,
                ], 422);
            }

            // Save mapping template if requested
            if ($request->boolean('save_mapping_template') && $request->filled('mapping_template_name')) {
                CsvImportMapping::updateOrCreate(
                    [
                        'name' => $validated['mapping_template_name'],
                        'user_id' => $request->user()->id,
                    ],
                    [
                        'mapping_config' => $validated['mapping'],
                    ]
                );
            }

            // Create import record
            $csvImport = CsvImport::create([
                'tenant_id' => $request->user()->tenant_id,
                'user_id' => $request->user()->id,
                'filename' => $uploadData['filename'],
                'import_strategy' => $validated['mapping']['import_strategy'],
                'total_rows' => $uploadData['total_rows'],
                'status' => 'PENDING',
            ]);

            // Dispatch import job (async)
            ProcessCsvImport::dispatch(
                $csvImport->id,
                $uploadData['file_path'],
                $validated['mapping']
            );

            return response()->json([
                'data' => [
                    'import_id' => $csvImport->id,
                    'status' => 'PENDING',
                    'total_rows' => $uploadData['total_rows'],
                ],
                'message' => 'CSV 导入已开始，完成后将通知您。',
            ], 202);
        } catch (\Throwable $e) {
            Log::error('CSV import execution failed', [
                'exception' => $e::class,
            ]);
            // Only release the upload if we never created the job or atomically cancelled it
            // before a worker started. A sync worker may already have processed the file.
            if (($claimed ?? false) && (! isset($csvImport) || CsvImport::whereKey($csvImport->id)
                ->where('status', CsvImport::STATUS_PENDING)->update([
                    'status' => CsvImport::STATUS_FAILED,
                    'completed_at' => now(),
                    'error_log' => json_encode([['error' => '导入启动失败，请联系管理员查看日志。']]),
                ]) === 1)) {
                // No running job owns this file. End the upload as well so
                // a retry cannot be queued with a stale file path.
                cache()->forget("csv_upload_{$validated['upload_id']}");
                $this->csvParser->cleanupTemporary($uploadData['file_path']);
                // Keep the claim until expiry. Another request may have read
                // the upload metadata just before it was invalidated.
            }

            return response()->json([
                'message' => '导入启动失败，请联系管理员查看日志。',
            ], 422);
        }
    }

    /**
     * Get import status.
     */
    public function status(Request $request, CsvImport $csvImport): JsonResponse
    {
        abort_unless(
            $csvImport->tenant_id === $request->user()->tenant_id
            && (int) $csvImport->user_id === (int) $request->user()->id,
            403,
            '无权查看此导入记录。'
        );

        return response()->json([
            'data' => [
                'id' => $csvImport->id,
                'filename' => $csvImport->filename,
                'status' => $csvImport->status,
                'total_rows' => $csvImport->total_rows,
                'successful_rows' => $csvImport->successful_rows,
                'failed_rows' => $csvImport->failed_rows,
                'error_log' => $this->publicErrors($csvImport),
                'started_at' => $csvImport->started_at,
                'completed_at' => $csvImport->completed_at,
            ],
        ]);
    }

    /**
     * List all imports for current user.
     */
    public function index(Request $request): JsonResponse
    {
        $imports = CsvImport::where('tenant_id', $request->user()->tenant_id)->where('user_id', $request->user()->id)
            ->orderBy('created_at', 'desc')
            ->paginate(20)
            ->through(fn (CsvImport $import) => $import->makeHidden('file_path')->setAttribute('error_log', $this->publicErrors($import)));

        return response()->json([
            'data' => $imports->items(),
            'meta' => [
                'current_page' => $imports->currentPage(),
                'per_page' => $imports->perPage(),
                'total' => $imports->total(),
            ],
        ]);
    }

    private function publicErrors(CsvImport $import): ?array
    {
        if ($import->error_log === null) {
            return null;
        }

        return collect($import->error_log)->map(fn ($error) => is_array($error) && ! isset($error['trace'])
            ? array_intersect_key($error, array_flip(['row', 'field', 'error', 'message']))
            : ['error' => '导入失败，请联系管理员查看日志。'])->values()->all();
    }

    /**
     * Get saved mapping templates.
     */
    public function mappings(Request $request): JsonResponse
    {
        $mappings = CsvImportMapping::query()
            ->where(function ($query) use ($request) {
                $query->where('user_id', $request->user()->id)
                    ->orWhere(function ($defaultQuery) {
                        $defaultQuery->where('is_default', true)
                            ->whereHas('user', fn ($u) => $u->withTrashed());
                    });
            })
            ->orderBy('name')
            ->get();

        return response()->json([
            'data' => $mappings,
        ]);
    }

    /**
     * Save or update a mapping template.
     */
    public function saveMapping(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'mapping_config' => 'required|array',
            'is_default' => 'boolean',
        ]);

        $mapping = CsvImportMapping::updateOrCreate(
            [
                'name' => $validated['name'],
                'user_id' => $request->user()->id,
            ],
            [
                'mapping_config' => $validated['mapping_config'],
                'is_default' => ($validated['is_default'] ?? false) && $request->user()->hasRole('Admin'),
            ]
        );

        return response()->json([
            'data' => $mapping,
            'message' => '映射模板保存成功。',
        ]);
    }
}
