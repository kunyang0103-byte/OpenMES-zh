<?php

namespace App\Http\Controllers\Api\Mes\Engineering;

use App\Http\Requests\Api\Mes\Engineering\EngineeringEndpoint as Api;
use App\Models\ProductRevision;
use App\Services\Execution\Execution;
use App\Services\Execution\RouteDesignInput;
use App\Services\Execution\RouteDesignService;
use App\Services\Execution\RouteSopMedia;
use App\Services\Media\ImageSanitizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class RouteSopMediaController
{
    public function index(Request $request, ProductRevision $revision): JsonResponse
    {
        $data = $request->validate(['step_id' => ['sometimes', 'required', RouteDesignInput::KEY]]);
        $rows = RouteSopMedia::forRevision($revision->id, $request->user()->tenant_id)
            ->when(isset($data['step_id']), fn ($query) => $query->where('step_id', $data['step_id']))
            ->orderBy('sort_order')->orderBy('id')->get();

        return Api::ok($rows->map($this->metadata(...)));
    }

    public function store(Request $request, ProductRevision $revision, ImageSanitizer $sanitizer): JsonResponse
    {
        $data = $request->validate([
            'photo' => 'required|file|mimetypes:image/jpeg,image/png,image/webp|max:10240',
            'step_id' => ['required', RouteDesignInput::KEY],
            'caption' => 'nullable|string|max:200',
            'sort_order' => 'nullable|integer|min:0|max:999',
        ]);
        $photo = $data['photo'];
        try {
            $image = $sanitizer->sanitize($photo->getRealPath());
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['photo' => $exception->getMessage()]);
        }
        $actor = $request->user();
        $disk = Storage::disk('local');
        $tenantKey = $actor->tenant_id ?? 0;
        $path = "execution-sop-media/{$tenantKey}/{$revision->id}/".Str::ulid().'.'.$image['extension'];
        abort_unless($disk->put($path, $image['bytes']), 500);
        try {
            $query = RouteSopMedia::forRevision($revision->id, $actor->tenant_id);
            $id = $query->insertGetId([
                'tenant_id' => $actor->tenant_id, 'product_revision_id' => $revision->id, 'step_id' => $data['step_id'],
                'caption' => $data['caption'] ?? null, 'sort_order' => $data['sort_order'] ?? 0, 'disk' => 'local', 'path' => $path,
                'mime_type' => $image['mime'], 'size_bytes' => strlen($image['bytes']), 'sha256' => hash('sha256', $image['bytes']),
                'original_name' => Str::limit($photo->getClientOriginalName(), 255, ''), 'uploaded_by' => $actor->id,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        } catch (Throwable $exception) {
            $disk->delete($path);
            throw $exception;
        }

        return Api::ok($this->metadata($query->find($id)), 201);
    }

    public function show(Request $request, ProductRevision $revision, int $media): StreamedResponse
    {
        $row = RouteSopMedia::forRevision($revision->id, $request->user()->tenant_id)->where('id', $media)->firstOrFail();

        return RouteSopMedia::stream($row);
    }

    public function destroy(Request $request, ProductRevision $revision, int $media): JsonResponse
    {
        DB::transaction(function () use ($request, $revision, $media) {
            ProductRevision::lockForUpdate()->findOrFail($revision->id);
            $query = RouteSopMedia::forRevision($revision->id, $request->user()->tenant_id)->where('id', $media);
            $row = (clone $query)->firstOrFail();
            $published = RouteDesignService::versions($revision->id)->where('version', '>', 0)->select('frozen as plan');
            $plans = DB::table('execution_releases')->where('product_revision_id', $revision->id)->select('plan')->unionAll($published);
            foreach ($plans->cursor() as $record) {
                $plan = json_decode($record->plan, true, flags: JSON_THROW_ON_ERROR);
                Execution::require(! in_array($media, RouteSopMedia::ids($plan['steps']), true), '已发布路线或下达工单引用的作业指导图片不能删除。');
            }
            $query->delete();
            if (! DB::table('execution_route_sop_media')->where(['disk' => $row->disk, 'path' => $row->path])->exists()) {
                DB::afterCommit(fn () => Storage::disk($row->disk)->delete($row->path));
            }
        });

        return Api::ok(['id' => $media, 'deleted' => true]);
    }

    private function metadata(object $row): array
    {
        $metadata = (array) $row;
        unset($metadata['disk'], $metadata['path'], $metadata['tenant_id']);

        return $metadata + ['download_url' => route('mes.engineering.sop-media.show', [
            'revision' => $row->product_revision_id, 'media' => $row->id,
        ], false)];
    }
}
