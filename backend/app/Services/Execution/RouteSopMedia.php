<?php

namespace App\Services\Execution;

use App\Services\Media\ImageSanitizer;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class RouteSopMedia
{
    public static function forRevision(int $revision, ?int $tenantId): Builder
    {
        return DB::table('execution_route_sop_media')->where('tenant_id', $tenantId)->where('product_revision_id', $revision);
    }

    public static function validateSteps(int $revision, ?int $tenantId, array $steps): void
    {
        $ids = self::ids($steps);
        if ($ids !== []) {
            Execution::require(self::forRevision($revision, $tenantId)->whereIn('id', $ids)->count() === count($ids),
                '作业指导图片不存在，或不属于当前组织的产品版本。');
        }
    }

    public static function ids(array $steps): array
    {
        $raw = array_merge(...array_values(array_filter(array_column($steps, 'sop_media_ids'), 'is_array')));

        return array_values(array_unique(array_map('intval', $raw)));
    }

    public static function referencedIds(int $revision): array
    {
        $referenced = [];
        foreach (RouteDesignService::versions($revision)->get(['version', 'definition', 'frozen']) as $route) {
            $plan = (int) $route->version > 0 && $route->frozen !== null
                ? RouteDesignService::frozen($route)
                : RouteDesignService::definition($route);
            $referenced += array_fill_keys(self::ids($plan['steps'] ?? []), true);
        }
        $releases = DB::table('execution_releases')->where('product_revision_id', $revision)->select('plan');
        foreach ($releases->cursor() as $release) {
            $plan = json_decode($release->plan, true, flags: JSON_THROW_ON_ERROR);
            $referenced += array_fill_keys(self::ids($plan['steps'] ?? []), true);
        }

        return array_keys($referenced);
    }

    public static function pruneDetached(int $revision, ?int $tenantId, bool $includeAttached = false): void
    {
        // Keep step uploads available for undo until the draft is published or discarded.
        $candidates = self::forRevision($revision, $tenantId)
            ->unless($includeAttached, fn ($q) => $q->where('step_id', ''))->get(['id', 'disk', 'path']);
        if ($candidates->isEmpty()) {
            return;
        }

        $referenced = array_flip(self::referencedIds($revision));
        $unused = $candidates->reject(fn ($row) => isset($referenced[(int) $row->id]));
        if ($unused->isEmpty()) {
            return;
        }

        DB::table('execution_route_sop_media')->whereIn('id', $unused->pluck('id'))->delete();
        $files = $unused->map(fn ($row) => ['disk' => $row->disk, 'path' => $row->path])->uniqueStrict();
        foreach ($files as $file) {
            if (! DB::table('execution_route_sop_media')->where($file)->exists()) {
                DB::afterCommit(fn () => Storage::disk($file['disk'])->delete($file['path']));
            }
        }
    }

    public static function forRelease(int $release, ?int $tenantId, array $steps): Collection
    {
        $ids = self::ids($steps);
        if ($ids === []) {
            return collect();
        }

        $revision = DB::table('execution_releases')->where('id', $release)->value('product_revision_id');
        if ($revision === null) {
            return collect();
        }

        return self::forRevision($revision, $tenantId)->whereIn('id', $ids)->orderBy('sort_order')->orderBy('id')->get()->keyBy('id');
    }

    public static function references(array $step, Collection $media, Closure $url): array
    {
        return $media->only($step['sop_media_ids'] ?? [])->map(fn ($row) => [
            'id' => $row->id, 'caption' => $row->caption, 'url' => $url($row->id),
        ])->values()->all();
    }

    public static function stream(object $media, bool $thumb = false): StreamedResponse
    {
        $bytes = Storage::disk($media->disk)->get($media->path);
        abort_unless(is_string($bytes) && strlen($bytes) === (int) $media->size_bytes
            && hash_equals($media->sha256, hash('sha256', $bytes)), 404);

        $mime = $media->mime_type;
        if ($thumb && in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)
            && function_exists('imagecreatefromstring') && function_exists('imagepng')) {
            $key = 'sop-thumb:320:'.($media->tenant_id ?? 0).':'.$media->sha256;
            $thumbnail = Cache::remember($key, now()->addDay(), fn () => self::thumbnail($bytes));
            if (is_string($thumbnail)) {
                $bytes = $thumbnail;
                $mime = 'image/png';
            }
        }

        return response()->stream(fn () => print ($bytes), 200, [
            'Content-Type' => $mime,
            'Content-Length' => (string) strlen($bytes),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private static function thumbnail(string $bytes): ?string
    {
        $dimensions = @getimagesizefromstring($bytes);
        if ($dimensions && $dimensions[0] > 0 && $dimensions[1] > 0
            && max($dimensions[0], $dimensions[1]) > 320 && max($dimensions[0], $dimensions[1]) <= ImageSanitizer::MAX_DIMENSION
            && $dimensions[0] * $dimensions[1] <= ImageSanitizer::MAX_PIXELS) {
            $scale = 320 / max($dimensions[0], $dimensions[1]);
            $width = max(1, (int) round($dimensions[0] * $scale));
            $height = max(1, (int) round($dimensions[1] * $scale));
            if (($source = @imagecreatefromstring($bytes)) !== false && ($image = @imagecreatetruecolor($width, $height)) !== false) {
                imagealphablending($image, false);
                imagesavealpha($image, true);
                imagecopyresampled($image, $source, 0, 0, 0, 0, $width, $height, $dimensions[0], $dimensions[1]);
                ob_start();
                try {
                    if (imagepng($image) && ob_get_length() > 0) {
                        return ob_get_contents();
                    }
                } finally {
                    ob_end_clean();
                }
            }
        }

        return null;
    }
}
