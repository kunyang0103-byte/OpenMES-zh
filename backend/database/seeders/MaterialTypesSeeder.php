<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class MaterialTypesSeeder extends Seeder
{
    public function run(): void
    {
        $now = now();
        $types = [
            ['code' => 'raw_material', 'name' => '原材料', 'legacy_defaults' => ['raw material', 'raw_material']],
            ['code' => 'semi_finished', 'name' => '半成品', 'legacy_defaults' => ['semi-finished product', 'semi_finished', 'semi-finished']],
            ['code' => 'packaging', 'name' => '包装材料', 'legacy_defaults' => ['packaging material', 'packaging']],
            ['code' => 'auxiliary', 'name' => '辅料', 'legacy_defaults' => ['auxiliary material', 'auxiliary']],
        ];

        foreach ($types as $type) {
            $existing = DB::table('material_types')
                ->where('code', $type['code'])
                ->whereNull('tenant_id')
                ->first(['id', 'name']);

            if ($existing === null) {
                DB::table('material_types')->insert([
                    'code' => $type['code'],
                    'name' => $type['name'],
                    'tenant_id' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                continue;
            }

            $normalized = strtolower(trim((string) $existing->name));
            if ($normalized === '' || in_array($normalized, $type['legacy_defaults'], true)) {
                DB::table('material_types')
                    ->where('id', $existing->id)->where('name', $existing->name)
                    ->update(['name' => $type['name'], 'updated_at' => $now]);
            }
        }
    }
}
