<?php

namespace Database\Seeders;

use App\Models\ExecutionDefectCode;
use App\Models\Tenant;
use App\Support\TenantContext;
use Illuminate\Database\Seeder;

class ExecutionDefectCodesSeeder extends Seeder
{
    private const CODES = [
        ['ASM-MISSING', '紧固件漏装', 'assembly', 'major'],
        ['ASM-TORQUE', '紧固扭矩超差', 'assembly', 'major'],
        ['ELE-WIRING', '线束接错', 'electrical', 'major'],
        ['ELE-INSULATION', '绝缘电阻不合格', 'electrical', 'critical'],
        ['PIPE-ROUTING', '管路走向错误', 'piping', 'major'],
        ['PIPE-CLAMP', '管夹松动', 'piping', 'major'],
        ['LEAK-JOINT', '接头泄漏', 'leak_test', 'critical'],
        ['LEAK-PRESSURE', '保压压降超限', 'leak_test', 'critical'],
        ['APP-SCRATCH', '表面划伤', 'appearance', 'minor'],
        ['APP-COATING', '涂层脱落', 'appearance', 'major'],
        ['IN-DAMAGE', '来料破损', 'incoming', 'major'],
        ['IN-SPEC', '来料规格不符', 'incoming', 'major'],
    ];

    public function run(): void
    {
        $context = app(TenantContext::class);
        if ($context->isEstablished() || auth()->hasUser()) {
            $this->seedFor($context->isEstablished() ? $context->id() : auth()->user()->tenant_id);

            return;
        }

        $this->seedFor(null);
        foreach (Tenant::query()->pluck('id') as $tenantId) {
            $this->seedFor($tenantId);
        }
    }

    private function seedFor(?int $tenantId): void
    {
        foreach (self::CODES as $index => [$code, $name, $category, $severity]) {
            // Respect codes a tenant has edited, deactivated or deliberately deleted.
            ExecutionDefectCode::withTrashed()->firstOrCreate(
                ['tenant_id' => $tenantId, 'code' => $code],
                [
                    'name' => $name,
                    'category' => $category,
                    'severity' => $severity,
                    'sort_order' => $index + 1,
                ]
            );
        }
    }
}
