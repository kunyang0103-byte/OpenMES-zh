<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('execution_signatures', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('serial_unit_id')->nullable()->index();
            $table->unsignedBigInteger('card_id')->nullable();
            $table->unsignedBigInteger('hold_id')->nullable();
            $table->unsignedInteger('cycle')->nullable();
            $table->string('action', 64);
            $table->string('subject_type', 32)->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->string('method', 8);
            $table->char('payload_digest', 64);
            $table->timestamp('verified_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('execution_signatures');
    }
};
