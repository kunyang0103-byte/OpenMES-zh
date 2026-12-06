<?php

namespace App\Http\Requests\Execution;

use App\Services\Execution\ProcessInspectionService;
use Illuminate\Foundation\Http\FormRequest;

class MobileInspectionPhotoRequest extends FormRequest
{
    public function rules(): array
    {
        return ['photo' => ProcessInspectionService::PHOTO_RULE];
    }
}
