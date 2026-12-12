<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('station_terminal_step_state', function (Blueprint $table) {
            $table->foreignId('owner_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('owner_session', 64)->nullable();
            $table->unsignedInteger('ownership_version')->default(0);
            $table->index(['workstation_id', 'owner_user_id', 'owner_session'], 'station_terminal_step_owner_idx');
        });
        // A scan made before the upgrade must never complete a later action silently.
        DB::table('station_terminal_step_state')->update(['finish_requested_by' => null, 'finish_session' => null]);

        Schema::create('station_terminal_presentations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workstation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('card_id')->constrained('execution_cards')->cascadeOnDelete();
            $table->unsignedInteger('step_no');
            $table->unsignedInteger('cycle');
            $table->string('session_hash', 64);
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamp('scanned_at', 6);
            $table->timestamps();
            $table->unique(['workstation_id', 'card_id', 'step_no', 'cycle', 'session_hash'], 'station_terminal_present_pk');
            $table->index(['workstation_id', 'card_id', 'session_hash'], 'station_terminal_present_session');
            $table->index(['card_id', 'step_no', 'cycle'], 'station_terminal_present_card_idx');
            $table->index(['workstation_id', 'session_hash'], 'station_terminal_present_ws_session_idx');
        });
        Schema::table('station_badges', function (Blueprint $table) {
            $table->unsignedInteger('issued_version')->default(1);
        });
        Schema::table('execution_inspection_signatures', function (Blueprint $table) {
            $table->unsignedBigInteger('badge_id')->nullable();
            $table->unsignedInteger('badge_issued_version')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('execution_inspection_signatures', function (Blueprint $table) {
            $table->dropColumn(['badge_id', 'badge_issued_version']);
        });
        Schema::table('station_badges', fn (Blueprint $table) => $table->dropColumn('issued_version'));
        Schema::dropIfExists('station_terminal_presentations');
        Schema::table('station_terminal_step_state', function (Blueprint $table) {
            $table->dropIndex('station_terminal_step_owner_idx');
            $table->dropForeign(['owner_user_id']);
            $table->dropColumn(['owner_user_id', 'owner_session', 'ownership_version']);
        });
    }
};
