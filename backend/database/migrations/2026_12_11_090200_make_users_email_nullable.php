<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $this->changeEmail(true);
    }

    public function down(): void
    {
        if (DB::table('users')->whereNull('email')->exists() || DB::table('registration_logs')->whereNull('email')->exists()) {
            throw new RuntimeException('请先补全用户与注册记录的空邮箱，再回滚邮箱可选迁移。');
        }

        $this->changeEmail(false);
    }

    private function changeEmail(bool $nullable): void
    {
        if (DB::getDriverName() === 'pgsql') {
            $constraint = $nullable ? 'DROP NOT NULL' : 'SET NOT NULL';
            DB::statement('ALTER TABLE users ALTER COLUMN email '.$constraint);
            DB::statement('ALTER TABLE registration_logs ALTER COLUMN email '.$constraint);

            return;
        }

        // SQLite's table rebuild loses partial-index predicates. Remove those
        // indexes before the rebuild so existing soft-deleted duplicates fit.
        $indexes = collect(DB::select("SELECT name, sql FROM sqlite_master WHERE type = 'index' AND tbl_name = 'users' AND sql IS NOT NULL"))
            ->filter(fn ($index) => $index->name === 'users_email_unique' || preg_match('/\sWHERE\s/i', $index->sql));
        foreach ($indexes as $index) {
            Schema::table('users', fn (Blueprint $table) => $table->dropIndex($index->name));
        }
        Schema::table('users', fn (Blueprint $table) => $table->string('email', 255)->nullable($nullable)->change());
        foreach ($indexes->where('name', '!=', 'users_email_unique') as $index) {
            DB::statement($index->sql);
        }
        DB::statement('CREATE UNIQUE INDEX users_email_unique ON users (email) WHERE "deleted_at" IS NULL');
        Schema::table('registration_logs', fn (Blueprint $table) => $table->string('email', 255)->nullable($nullable)->change());
    }
};
