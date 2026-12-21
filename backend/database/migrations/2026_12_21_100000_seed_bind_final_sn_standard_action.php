<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Provision a default "贴最终 SN" (bind_final_sn) standard action version for the
 * standalone scope (tenant_id NULL) and every existing tenant that already has
 * users and does not yet have an active bind_final_sn standard action.
 *
 * Self-contained and idempotent: fresh databases with no users skip cleanly and
 * obtain the default via StandardActionsSeeder / RouteBlueprintLibrary.
 */
return new class extends Migration
{
    private const DEFAULT_CODE = 'STD-BIND-FINAL-SN';

    private const NAME = '贴最终 SN';

    private const DESCRIPTION = '临时追溯码转为正式出厂序列号，扫描正式铭牌 SN 并与整机码自动关联。';

    public function up(): void
    {
        $scopes = [null, ...DB::table('tenants')->pluck('id')->all()];
        $now = now();

        foreach ($scopes as $tenantId) {
            $creatorId = DB::table('users')
                ->when($tenantId === null, fn ($q) => $q->whereNull('tenant_id'), fn ($q) => $q->where('tenant_id', $tenantId))
                ->whereNull('deleted_at')
                ->orderByRaw("CASE WHEN account_type = 'user' THEN 0 ELSE 1 END")
                ->orderBy('id')
                ->value('id');

            if ($creatorId === null) {
                continue;
            }

            $alreadyConfigured = DB::table('execution_action_versions as v')
                ->join('process_segments as s', 's.id', '=', 'v.process_segment_id')
                ->when($tenantId === null, fn ($q) => $q->whereNull('s.tenant_id'), fn ($q) => $q->where('s.tenant_id', $tenantId))
                ->whereNull('s.deleted_at')
                ->where('s.is_active', true)
                ->pluck('v.definition')
                ->contains(function (mixed $definition): bool {
                    $decoded = is_string($definition) ? json_decode($definition, true) : null;

                    return is_array($decoded) && ($decoded['kind'] ?? null) === 'bind_final_sn';
                });

            if ($alreadyConfigured) {
                continue;
            }

            $code = self::DEFAULT_CODE;
            $suffix = 2;
            while (DB::table('process_segments')
                ->when($tenantId === null, fn ($q) => $q->whereNull('tenant_id'), fn ($q) => $q->where('tenant_id', $tenantId))
                ->where('code', $code)
                ->exists()) {
                $code = self::DEFAULT_CODE.'-'.$suffix;
                $suffix++;
            }

            $segmentId = DB::table('process_segments')->insertGetId([
                'tenant_id' => $tenantId,
                'code' => $code,
                'name' => self::NAME,
                'description' => self::DESCRIPTION,
                'segment_type' => 'production',
                'is_active' => true,
                'created_by_id' => $creatorId,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $definition = json_encode([
                'code' => $code,
                'name' => self::NAME,
                'description' => self::DESCRIPTION,
                'kind' => 'bind_final_sn',
                'parameters' => ['rescan' => true],
                'requires_unit_trace' => true,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

            DB::table('execution_action_versions')->insert([
                'process_segment_id' => $segmentId,
                'version' => 1,
                'definition' => $definition,
                'created_by' => $creatorId,
                'created_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        // Keep seeded standard actions intact on rollback so routes referencing them remain valid.
    }
};
