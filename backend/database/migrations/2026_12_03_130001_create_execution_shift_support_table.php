<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('execution_shift_support', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('line_id')->constrained()->cascadeOnDelete();
            $table->foreignId('shift_id')->constrained()->restrictOnDelete();
            $table->foreignId('granted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('revoked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('shift_started_at');
            $table->timestamp('expires_at');
            $table->timestamp('granted_at');
            $table->timestamp('revoked_at')->nullable();
            $table->string('reason', 250);
            $table->index(['user_id', 'expires_at', 'revoked_at']);
            $table->index(['line_id', 'granted_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('execution_shift_support');
    }
};
