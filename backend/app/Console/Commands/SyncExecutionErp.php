<?php

namespace App\Console\Commands;

use App\Services\Erp\ErpReadSyncService;
use App\Services\Execution\Execution;
use DomainException;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

class SyncExecutionErp extends Command
{
    protected $signature = 'execution:sync-erp {file? : Local JSON export; omit to GET the configured read-only feed} {--tenant=} {--sha256=} {--source=all} {--trigger=cli} {--strict}';

    protected $description = '只读同步 ERP 采购、物料、库存、销售及出入库记录';

    public function handle(ErpReadSyncService $sync): int
    {
        try {
            $tenant = $this->option('tenant');
            Execution::require($tenant === null || ctype_digit((string) $tenant), '组织参数无效。');
            $run = $sync->sync(
                tenant: $tenant === null ? null : (int) $tenant,
                scope: $this->option('source'),
                trigger: $this->option('trigger'),
                file: $this->argument('file'),
                sha256: $this->option('sha256'),
            );
        } catch (ValidationException|DomainException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        if ($run->status === 'failed' || ($run->status === 'partial' && $this->option('strict'))) {
            $this->error($run->error_message);

            return self::FAILURE;
        }
        if ($run->status === 'partial') {
            $this->warn('部分记录同步失败，请查看同步任务详情。');
        }
        $this->info('已核对并接收 ERP 只读快照，SHA-256 '.$run->sha256);

        return self::SUCCESS;
    }
}
