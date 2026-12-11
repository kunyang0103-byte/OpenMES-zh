<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('system_settings')) {
            return;
        }

        $configured = app()->bound('locale.configured')
            ? (string) app('locale.configured')
            : (string) config('app.locale', 'zh-CN');

        if (! str_starts_with(strtolower($configured), 'zh')) {
            return;
        }

        $raw = DB::table('system_settings')->where('key', 'language')->value('value');
        $decoded = json_decode((string) $raw, true);

        if ($decoded === 'en') {
            DB::table('system_settings')
                ->where('key', 'language')
                ->update([
                    'value' => json_encode('zh-CN'),
                    'description' => 'Application language (zh-CN, en, pl, tr, de, vi)',
                ]);
        }
    }

    public function down(): void
    {
        // Intentionally left empty to preserve production language configuration.
    }
};
