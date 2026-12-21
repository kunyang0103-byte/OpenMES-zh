<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Services\Erp\ErpDispatchBridgeService;
use App\Services\Erp\ErpMaterialDispatchService;
use App\Services\Execution\Execution;
use App\Support\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;
use Throwable;

class PushErpMaterialDispatches extends Command
{
    protected $signature = 'execution:push-erp-dispatches
        {file? : 本地 JSON 或 CSV 导出，省略时使用配置的只读发料源}
        {--local : 直接导入本机 OpenMES}
        {--tenant= : 本机导入的组织编号，默认使用只读同步组织}';

    protected $description = '只读获取 ERP 发料记录，每批最多 200 行导入 OpenMES 并汇总缺少的零件 SN';

    public function handle(ErpDispatchBridgeService $bridge, ErpMaterialDispatchService $dispatches, TenantContext $context): int
    {
        $imported = $skipped = $errors = 0;
        $missing = [];
        $complete = true;
        $local = $this->option('local');
        try {
            $tenant = $this->option('tenant');
            Execution::require($local || $tenant === null, '仅本机导入可指定组织，远程组织由 OpenMES 凭据决定。');
            if ($local) {
                $tenant ??= config('execution.erp_read_tenant');
                $tenant = $tenant === '' ? null : $tenant;
                Execution::require($tenant === null || (ctype_digit((string) $tenant) && Tenant::whereKey((int) $tenant)->exists()), '组织参数无效。');
            }
            foreach ($bridge->batches($this->argument('file')) as $batch) {
                $report = $local ? $context->within($tenant === null ? null : (int) $tenant, fn () => $dispatches->import($batch))
                    : $bridge->push($batch);
                $imported += $report['imported'];
                $skipped += $report['skipped'];
                $errors += count($report['errors']);
                $complete = $complete && is_array($report['missing_serial_lots'] ?? null);
                // A later batch can supply serials for an earlier dispatch of the same lot.
                foreach ($report['results'] ?? [] as $result) {
                    if (($result['status'] ?? null) === 'imported' && isset($result['material_lot_id'])) {
                        unset($missing[$result['material_lot_id']]);
                    }
                }
                foreach ($report['missing_serial_lots'] ?? [] as $lot) {
                    $missing[$lot['lot_id']] = (int) $lot['missing_count'];
                }
            }
        } catch (ValidationException $e) {
            $errors++;
            $messages = $e->errors();
            $this->error($messages['execution'][0] ?? $messages['source'][0] ?? $messages['target'][0]
                ?? '发料记录校验失败，请核对字段与格式。');
        } catch (Throwable) {
            $errors++;
            $this->error('发料导入中断，请核对已导入记录。');
        }
        $this->info("导入 {$imported} 行，跳过 {$skipped} 行，错误 {$errors} 项。");
        if ($complete) {
            $this->info('缺 SN 批次 '.count($missing).' 个，合计缺 '.array_sum($missing).' 个零件 SN。');
        } else {
            $this->warn('目标未返回缺 SN 清单，请在 OpenMES 中核对。');
        }

        return $errors ? self::FAILURE : self::SUCCESS;
    }
}
