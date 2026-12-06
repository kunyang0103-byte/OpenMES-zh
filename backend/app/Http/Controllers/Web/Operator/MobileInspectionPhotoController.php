<?php

namespace App\Http\Controllers\Web\Operator;

use App\Http\Requests\Execution\MobileInspectionPhotoRequest;
use App\Services\Execution\MobilePhotoTokenService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

class MobileInspectionPhotoController
{
    public function page(Request $request): Response
    {
        return Inertia::render('operator/MobileInspectionPhoto', ['uploadEndpoint' => route('inspection-photo.upload', absolute: false)])
            ->toResponse($request)->withHeaders(['Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer']);
    }

    public function upload(MobileInspectionPhotoRequest $request, MobilePhotoTokenService $tokens): JsonResponse
    {
        $photo = $tokens->uploadWithToken((string) $request->header('X-Inspection-Token'), $request->validated('photo'));

        return response()->json(['evidence' => ['id' => $photo->id, 'uploaded_at' => $photo->uploaded_at]], 201)->header('Cache-Control', 'no-store');
    }
}
