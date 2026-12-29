<?php

namespace App\Jobs;

use App\Models\CsvImport;
use App\Scopes\TenantScope;
use App\Services\CsvImport\CsvParserService;
use App\Services\CsvImport\WorkOrderImportService;
use App\Support\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class ProcessCsvImport implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $timeout = 600; // 10 minutes

    public $tries = 1;

    /**
     * Create a new job instance.
     */
    public function __construct(
        public int $csvImportId,
        public string $filePath,
        public array $mapping
    ) {}

    /**
     * Execute the job.
     */
    public function handle(
        CsvParserService $csvParser,
        WorkOrderImportService $importService
    ): void {
        // The persisted import owns the job. Never inherit the previous worker's tenant.
        $import = CsvImport::withoutGlobalScope(TenantScope::class)->findOrFail($this->csvImportId);
        app(TenantContext::class)->within($import->tenant_id, function () use ($import, $csvParser, $importService) {
            $claimed = CsvImport::whereKey($import->id)->where('status', CsvImport::STATUS_PENDING)
                ->update(['status' => CsvImport::STATUS_PROCESSING, 'started_at' => now()]);
            if ($claimed !== 1) {
                return;
            }

            try {
                $this->process($import, $csvParser, $importService);
            } catch (\Throwable $e) {
                Log::error('CSV import failed', ['import_id' => $import->id, 'exception' => $e]);
                $import->update([
                    'status' => CsvImport::STATUS_FAILED,
                    'error_log' => [['error' => '导入失败，请联系管理员查看日志。']],
                    'completed_at' => now(),
                ]);

                throw $e;
            } finally {
                $csvParser->cleanupTemporary($this->filePath);
            }
        });
    }

    private function process(CsvImport $csvImport, CsvParserService $csvParser, WorkOrderImportService $importService): void
    {
        // Parse CSV with mapping
        $mappedData = $csvParser->parseWithMapping(
            $this->filePath,
            $this->mapping['columns']
        );

        // Import work orders. An optional "assign all rows to this line"
        // override (mapping.target_line_id) wins over per-row line_code.
        $result = $importService->import(
            $mappedData,
            $this->mapping['import_strategy'],
            isset($this->mapping['target_line_id']) ? (int) $this->mapping['target_line_id'] : null
        );

        // Update import record
        // The unified importer's history reads the per-outcome counters, so
        // a mobile run fills them in too.
        $csvImport->update([
            'status' => 'COMPLETED',
            'total_rows' => count($mappedData),
            'processed_rows' => count($mappedData),
            'created_rows' => $result['successful'] - ($result['updated'] ?? 0),
            'updated_rows' => $result['updated'] ?? 0,
            'skipped_rows' => $result['skipped'],
            'successful_rows' => $result['successful'],
            'failed_rows' => $result['failed'],
            'error_log' => collect($result['error_log'])->take(CsvImport::MAX_STORED_ERRORS)
                ->map(fn ($error) => array_intersect_key($error, array_flip(['row', 'field', 'error'])))->values()->all(),
            'completed_at' => now(),
        ]);

        Log::info('CSV import completed', [
            'import_id' => $this->csvImportId,
            'successful' => $result['successful'],
            'failed' => $result['failed'],
            'skipped' => $result['skipped'],
        ]);
    }
}
