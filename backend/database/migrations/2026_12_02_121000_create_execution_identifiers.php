<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('execution_identifiers', function (Blueprint $t) {
            $t->unsignedBigInteger('tenant_key');
            $t->string('identifier', 120);
            $t->foreignId('serial_unit_id')->constrained();
            $t->primary(['tenant_key', 'identifier']);
        });
        DB::table('serial_units')->where(function ($q) {
            $q->whereIn('id', DB::table('execution_cards')->select('serial_unit_id'))->orWhereNotNull('extra_data->purchase_receipt_id');
        })->orderBy('id')->chunkById(500, function ($units) {
            foreach ($units as $u) {
                foreach (array_unique(array_filter([$u->psn, $u->serial_no])) as $code) {
                    DB::table('execution_identifiers')->insert(['tenant_key' => $u->tenant_id ?? 0, 'identifier' => $code, 'serial_unit_id' => $u->id]);
                }
            }
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('execution_identifiers');
    }
};
