<?php

namespace App\Console\Commands;

use App\Services\Execution\MobilePhotoTokenService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Deletes expired or revoked mobile QR photo upload tokens.
 */
class PruneExpiredPhotoTokensCommand extends Command
{
    protected $signature = 'mes:prune-photo-tokens
        {--hours=0 : Only delete tokens expired or revoked at least this many hours ago}';

    protected $description = 'Prune expired or revoked execution mobile photo upload tokens';

    private const CHUNK = 1000;

    public function handle(): int
    {
        $hours = $this->option('hours');
        if (! is_numeric($hours) || (int) $hours < 0 || (float) $hours != (int) $hours) {
            $this->error('--hours must be a non-negative whole number.');

            return self::INVALID;
        }

        if (! Schema::hasTable(MobilePhotoTokenService::TABLE)) {
            $this->info('Photo token table does not exist yet; skipping.');

            return self::SUCCESS;
        }

        $cutoff = now()->subHours((int) $hours);
        $deleted = 0;

        do {
            $ids = DB::table(MobilePhotoTokenService::TABLE)
                ->where(function ($query) use ($cutoff) {
                    $query->where('expires_at', '<=', $cutoff)
                        ->orWhere(function ($q) use ($cutoff) {
                            $q->whereNotNull('revoked_at')->where('revoked_at', '<=', $cutoff);
                        });
                })
                ->limit(self::CHUNK)
                ->pluck('id');

            if ($ids->isNotEmpty()) {
                $deleted += DB::table(MobilePhotoTokenService::TABLE)->whereIn('id', $ids)->delete();
            }
        } while ($ids->count() === self::CHUNK);

        $this->info("Pruned {$deleted} expired or revoked photo upload token(s).");

        return self::SUCCESS;
    }
}
