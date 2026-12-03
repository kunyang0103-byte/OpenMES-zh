<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('execution_preassembly_bindings', function (Blueprint $table) {
            $table->foreignId('rework_id')->nullable()->constrained('execution_reworks')->restrictOnDelete();
            $table->foreignId('detached_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('detached_at')->nullable();
            $table->text('detach_reason')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('execution_preassembly_bindings', function (Blueprint $table) {
            $table->dropConstrainedForeignId('rework_id');
            $table->dropConstrainedForeignId('detached_by');
            $table->dropColumn(['detached_at', 'detach_reason']);
        });
    }
};
