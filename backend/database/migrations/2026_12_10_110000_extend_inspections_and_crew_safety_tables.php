<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const RESULTS = 'execution_inspection_results';

    private const SIGNATURES = 'execution_inspection_signatures';

    private const ITEM_KEY = ['card_id', 'step_no', 'cycle', 'action_id', 'item_id'];

    public function up(): void
    {
        Schema::table(self::RESULTS, function (Blueprint $table) {
            $table->string('inspector_role', 16)->default('self');
            $table->boolean('spec_min_inclusive')->default(true);
            $table->boolean('spec_max_inclusive')->default(true);
            $table->string('standard_text', 500)->nullable();
            $table->string('method_tool', 200)->nullable();
            $table->string('category', 100)->nullable();
            $table->dropUnique('inspection_results_item');
            $table->unique([...self::ITEM_KEY, 'inspector_role'], 'inspection_results_item');
        });

        $this->signatureRoles(['self', 'mutual', 'supervisor']);

        Schema::create('execution_step_crew_checkins', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->nullable()->constrained();
            $table->foreignId('card_id')->constrained('execution_cards');
            $table->foreignId('serial_unit_id')->constrained();
            $table->unsignedInteger('step_no');
            $table->unsignedInteger('cycle');
            $table->foreignId('workstation_id')->constrained();
            $table->foreignId('user_id')->constrained();
            $table->string('role', 24)->default('assistant');
            $table->string('method', 16);
            $table->timestamp('checked_in_at');
            $table->timestamp('checked_out_at')->nullable();
            $table->timestamps();
            $table->index(['card_id', 'step_no', 'cycle', 'user_id'], 'execution_crew_location');
        });

        Schema::create('execution_user_certifications', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_key');
            $table->foreignId('user_id')->constrained();
            $table->string('cert_code', 64);
            $table->string('cert_name', 100);
            $table->string('cert_no', 100)->nullable();
            $table->date('valid_until');
            $table->unsignedBigInteger('verified_by')->nullable();
            $table->timestamps();
            $table->unique(['tenant_key', 'user_id', 'cert_code'], 'execution_user_certifications_key');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('execution_user_certifications');
        Schema::dropIfExists('execution_step_crew_checkins');

        DB::table(self::SIGNATURES)->where('role_type', 'supervisor')->delete();
        $this->signatureRoles(['self', 'mutual']);

        DB::table(self::RESULTS)->where('inspector_role', '!=', 'self')->delete();
        Schema::table(self::RESULTS, function (Blueprint $table) {
            $table->dropUnique('inspection_results_item');
            $table->dropColumn(['inspector_role', 'spec_min_inclusive', 'spec_max_inclusive', 'standard_text', 'method_tool', 'category']);
        });
        Schema::table(self::RESULTS, fn (Blueprint $table) => $table->unique(self::ITEM_KEY, 'inspection_results_item'));
    }

    private function signatureRoles(array $roles): void
    {
        if (DB::getDriverName() === 'pgsql') {
            $checks = DB::select(<<<'SQL'
                select c.conname from pg_constraint c
                join pg_attribute a on a.attrelid = c.conrelid and c.conkey = array[a.attnum]
                where c.conrelid = 'execution_inspection_signatures'::regclass
                  and c.contype = 'c' and a.attname = 'role_type'
                SQL);
            $grammar = DB::connection()->getQueryGrammar();
            foreach ($checks as $check) {
                DB::statement('alter table execution_inspection_signatures drop constraint '.$grammar->wrap($check->conname));
            }
            $allowed = implode(', ', array_map(fn ($role) => DB::connection()->getPdo()->quote($role), $roles));
            DB::statement('alter table execution_inspection_signatures add constraint execution_inspection_signatures_role_type_check check (role_type in ('.$allowed.'))');

            return;
        }

        // SQLite embeds enum checks in the table definition. Copy the rows with their existing IDs.
        $replacement = self::SIGNATURES.'_replacement';
        Schema::create($replacement, function (Blueprint $table) use ($roles) {
            $table->id();
            $table->foreignId('tenant_id')->nullable()->constrained();
            $table->foreignId('card_id')->constrained('execution_cards');
            $table->foreignId('serial_unit_id')->constrained();
            $table->unsignedInteger('step_no');
            $table->unsignedInteger('cycle');
            $table->string('action_id', 40);
            $table->enum('role_type', $roles);
            $table->string('role_label', 100);
            $table->unsignedBigInteger('signer_id');
            $table->foreignId('station_id')->nullable()->constrained('workstations')->nullOnDelete();
            $table->enum('method', ['badge', 'password', 'pin', 'session']);
            $table->char('payload_digest', 64);
            $table->timestamp('signed_at');
            $table->timestamp('invalidated_at')->nullable();
            $table->timestamps();
        });
        $columns = Schema::getColumnListing(self::SIGNATURES);
        DB::table($replacement)->insertUsing($columns, DB::table(self::SIGNATURES)->select($columns));
        Schema::drop(self::SIGNATURES);
        Schema::rename($replacement, self::SIGNATURES);
        Schema::table(self::SIGNATURES, fn (Blueprint $table) => $table->index(['card_id', 'step_no', 'cycle', 'action_id'], 'inspection_signatures_location'));
    }
};
