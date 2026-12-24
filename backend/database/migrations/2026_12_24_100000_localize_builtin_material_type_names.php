<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('material_types')) {
            return;
        }

        $defaults = [
            'raw_material' => ['原材料', ['raw material', 'raw_material']],
            'semi_finished' => ['半成品', ['semi-finished product', 'semi_finished', 'semi-finished']],
            'packaging' => ['包装材料', ['packaging material', 'packaging']],
            'auxiliary' => ['辅料', ['auxiliary material', 'auxiliary']],
        ];

        foreach ($defaults as $code => [$name, $legacy]) {
            // Match the old name in the update itself so a concurrent rename wins.
            DB::table('material_types')->where('code', $code)
                ->whereIn(DB::raw('lower(trim(name))'), ['', ...$legacy])
                ->update(['name' => $name, 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        // A localized name may also have been chosen by the tenant.
    }
};
