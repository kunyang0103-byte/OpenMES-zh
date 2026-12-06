<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $this->resize(128, 128);
    }

    public function down(): void
    {
        $this->resize(100, 120);
    }

    private function resize(int $serialLength, int $registryLength): void
    {
        Schema::table('serial_units', function (Blueprint $table) use ($serialLength) {
            $table->string('serial_no', $serialLength)->nullable()->change();
            $table->string('psn', $serialLength)->nullable()->change();
        });
        Schema::table('execution_unit_labels', fn (Blueprint $table) => $table->string('serial_no', $serialLength)->change());
        Schema::table('execution_identifiers', fn (Blueprint $table) => $table->string('identifier', $registryLength)->change());
    }
};
