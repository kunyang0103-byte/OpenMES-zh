<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('execution_dispatch_units', function (Blueprint $table) {
            $table->text('packing_list_snapshot')->nullable();
            $table->char('packing_list_snapshot_sha256', 64)->nullable();
            $table->char('packing_list_pdf_sha256', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('execution_dispatch_units', fn (Blueprint $table) => $table->dropColumn([
            'packing_list_snapshot', 'packing_list_snapshot_sha256', 'packing_list_pdf_sha256',
        ]));
    }
};
