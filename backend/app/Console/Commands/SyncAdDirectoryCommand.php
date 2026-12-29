<?php

namespace App\Console\Commands;

use App\Models\AdDirectoryConfig;
use App\Models\Tenant;
use App\Scopes\TenantScope;
use App\Services\Ad\AdConfigData;
use App\Services\Ad\AdDirectoryException;
use App\Services\Ad\AdDirectoryService;
use Cron\CronExpression;
use DomainException;
use Illuminate\Console\Command;
use InvalidArgumentException;

class SyncAdDirectoryCommand extends Command
{
    protected $signature = 'mes:sync-ad {--tenant=} {--trigger=cli} {--due-only}';

    protected $description = '同步集团 AD 目录人员与登录状态';

    public function handle(AdDirectoryService $directory): int
    {
        $tenant = $this->option('tenant');
        $trigger = $this->option('trigger');
        if (! in_array($trigger, ['cli', 'schedule', 'manual'], true)
            || ($tenant !== null && (! ctype_digit($tenant) || filter_var($tenant, FILTER_VALIDATE_INT) === false
                || ((int) $tenant && ! Tenant::whereKey($tenant)->exists())))) {
            $this->error('组织或触发方式无效。');

            return self::INVALID;
        }
        $now = now();
        $due = $this->option('due-only');
        $configs = AdDirectoryConfig::withoutGlobalScope(TenantScope::class)->where('is_enabled', true)
            ->when($due, fn ($query) => $query->where('auto_sync_enabled', true))
            ->when($tenant !== null, fn ($query) => $query->where('tenant_key', (int) $tenant))
            ->orderBy('tenant_key')->get();
        if (! $due && $configs->isEmpty()) {
            $configs->push(new AdDirectoryConfig(['tenant_id' => (int) $tenant ?: null]));
        }
        $result = self::SUCCESS;
        if ($due && (int) $tenant === 0 && ! AdDirectoryConfig::withoutGlobalScope(TenantScope::class)->where('tenant_key', 0)->exists()) {
            try {
                $defaults = AdConfigData::defaults();
                if ($defaults['is_enabled'] && $defaults['auto_sync_enabled']) {
                    $configs->push(new AdDirectoryConfig(['tenant_id' => null, 'sync_cron' => $defaults['sync_cron']]));
                }
            } catch (AdDirectoryException $error) {
                $this->error($error->getMessage());
                $result = self::FAILURE;
            }
        }
        foreach ($configs as $config) {
            try {
                if ($due && ! (new CronExpression($config->sync_cron))->isDue($now, config('app.timezone'))) {
                    continue;
                }
                $run = $directory->syncDirectory($config->tenant_id, null, $trigger);
                $this->info("集团 AD 同步完成，已同步 {$run->synced_count} 人，冲突 {$run->conflict_count} 条。");
            } catch (AdDirectoryException|DomainException|InvalidArgumentException $error) {
                $this->error($error instanceof InvalidArgumentException ? '自动同步周期无效。' : $error->getMessage());
                $result = self::FAILURE;
            }
        }

        return $result;
    }
}
