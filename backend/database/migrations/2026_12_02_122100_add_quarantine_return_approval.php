<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('receiving_resolutions', function (Blueprint $t) {
            $t->foreignId('return_approved_by')->nullable()->constrained('users');
            $t->timestamp('return_approved_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('receiving_resolutions', function (Blueprint $t) {
            $t->dropConstrainedForeignId('return_approved_by');
            $t->dropColumn('return_approved_at');
        });
    }
};
