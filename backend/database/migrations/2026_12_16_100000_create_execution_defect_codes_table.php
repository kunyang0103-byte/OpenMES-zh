<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const CHOICES = [
        'category' => ['assembly', 'electrical', 'piping', 'leak_test', 'appearance', 'incoming', 'other'],
        'severity' => ['minor', 'major', 'critical'],
    ];

    public function up(): void
    {
        $pgsql = DB::getDriverName() === 'pgsql';

        Schema::create('execution_defect_codes', function (Blueprint $table) use ($pgsql) {
            $table->id();
            $table->foreignId('tenant_id')->nullable()->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('tenant_key')->default(0);
            $table->string('code', 40);
            $table->string('name', 120);
            if ($pgsql) {
                $table->string('category', 40);
                $table->string('severity', 20)->default('major');
            } else {
                $table->enum('category', self::CHOICES['category']);
                $table->enum('severity', self::CHOICES['severity'])->default('major');
            }
            $table->boolean('is_active')->default(true);
            $table->integer('sort_order')->default(0);
            $table->softDeletes();
            $table->foreignId('deleted_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['tenant_id', 'is_active', 'category']);
        });

        // SQLite needs inline checks. PostgreSQL's enum grammar would widen both strings to 255.
        if ($pgsql) {
            foreach (self::CHOICES as $column => $choices) {
                $values = implode("','", $choices);
                DB::statement("ALTER TABLE execution_defect_codes ADD CHECK ($column IN ('$values'))");
            }
        }
        DB::statement('CREATE UNIQUE INDEX execution_defect_codes_tenant_code_unique ON execution_defect_codes (tenant_key, code) WHERE deleted_at IS NULL');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS execution_defect_codes_tenant_code_unique');
        Schema::dropIfExists('execution_defect_codes');
    }
};
