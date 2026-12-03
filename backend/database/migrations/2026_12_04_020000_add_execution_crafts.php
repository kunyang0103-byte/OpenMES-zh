<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('execution_crafts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_key');
            $table->string('name', 100);
            $table->foreignId('created_by')->constrained('users');
            $table->timestamp('created_at');
            $table->unique(['tenant_key', 'name']);
        });
        Schema::create('execution_qualification_crafts', function (Blueprint $table) {
            $table->foreignId('qualification_id')->constrained('execution_qualifications')->cascadeOnDelete();
            $table->foreignId('craft_id')->constrained('execution_crafts')->restrictOnDelete();
            $table->foreignId('assigned_by')->constrained('users');
            $table->timestamp('created_at');
            $table->primary(['qualification_id', 'craft_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('execution_qualification_crafts');
        Schema::dropIfExists('execution_crafts');
    }
};
