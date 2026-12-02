<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('execution_extra_requests', fn (Blueprint $t) => $t->string('material_revision', 80)->nullable());
        $rows = DB::table('execution_extra_requests as e')->join('work_orders as w', 'w.id', '=', 'e.work_order_id')
            ->join('execution_releases as r', 'r.id', '=', 'w.execution_release_id')->get(['e.id', 'e.material_id', 'r.plan']);
        foreach ($rows as $row) {
            $revs = collect(json_decode($row->plan, true)['bom'])->where('id', $row->material_id)->pluck('revision')->unique();
            if ($revs->count() === 1) {
                DB::table('execution_extra_requests')->where('id', $row->id)->update(['material_revision' => $revs->first()]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('execution_extra_requests', fn (Blueprint $t) => $t->dropColumn('material_revision'));
    }
};
