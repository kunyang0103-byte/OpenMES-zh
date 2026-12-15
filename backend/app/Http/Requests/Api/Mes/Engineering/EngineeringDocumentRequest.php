<?php

namespace App\Http\Requests\Api\Mes\Engineering;

use App\Models\EngineeringDocument;
use App\Models\User;
use App\Services\Execution\Execution;
use App\Services\Traceability\ShippedUnitTrace;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;

class EngineeringDocumentRequest extends FormRequest
{
    public static function permissions(bool $read): array
    {
        $manage = [Execution::ENGINEER, 'manage engineering documents'];

        return $read ? [...$manage, Execution::QUALITY, 'view engineering documents', 'view work orders'] : $manage;
    }

    public static function permitted(User $actor, bool $read): bool
    {
        return $actor->hasAnyRole(['Admin', 'Supervisor']) || $actor->hasAnyPermission(self::permissions($read));
    }

    public function authorize(): bool
    {
        $terminal = $this->routeIs('mes-inline.engineering-documents.*');
        $actor = $terminal ? $this->attributes->get('stationBadgeUser') : $this->user('web');
        if (! $actor || $actor->isWorkstationAccount() || $actor->force_password_change || $actor->hasRole(ShippedUnitTrace::ROLE)) {
            return false;
        }

        if ($terminal) {
            $binding = $this->attributes->get('stationTerminal');

            abort_unless(filled($binding?->session_id) && $binding->session_id === $this->header('X-Station-Session'),
                409, '工位人员已变化，请重新确认当前作业。');

            return $binding->active_user_id === $actor->id && $binding->tenant_id === $actor->tenant_id;
        }

        if ($this->routeIs('mes.orders.engineering-documents.*')) {
            return self::permitted($actor, true) || Execution::can($actor, Execution::OPERATE);
        }

        // EngineeringEndpoint checks the remaining document routes.
        return true;
    }

    public function rules(): array
    {
        if (! $this->routeIs('mes.engineering.documents.index', 'mes.engineering.documents.store')) {
            return [];
        }

        $owner = [
            'entity_type' => ['required', 'string', Rule::in(array_keys(EngineeringDocument::ENTITY_TYPES))],
            'entity_id' => 'required|integer|min:1',
        ];
        if ($this->isMethodSafe()) {
            return $owner;
        }

        return [
            ...$owner,
            'file' => ['bail', 'required', 'file', function ($attribute, UploadedFile $file, $fail) {
                $ext = strtolower($file->getClientOriginalExtension());
                if (! isset(config('engineering.extensions')[$ext])) {
                    $fail('不支持该工程文件格式。');
                }
                $limit = (int) config('engineering.max_upload_bytes');
                if ($ext === 'html') {
                    $limit = min($limit, (int) config('engineering.max_extracted_file_bytes'));
                }
                if ($file->getSize() > $limit) {
                    $fail('文件大小超过限制，最多允许 '.round($limit / 1048576, 2).' MB。');
                }
                if (mb_strlen($file->getClientOriginalName()) > 255) {
                    $fail('文件名不能超过 255 个字符。');
                }
            }],
            'revision' => 'required|string|max:40',
            'document_type' => 'nullable|string|max:64',
            'effective_from' => 'nullable|date_format:Y-m-d',
            'effective_to' => 'nullable|date_format:Y-m-d|after_or_equal:effective_from',
            'entry_point' => ['nullable', 'string', 'max:255', 'regex:/\.html?\z/i'],
        ];
    }

    public function attributes(): array
    {
        return [
            'entity_type' => '归属类型', 'entity_id' => '归属编号', 'revision' => '版本号',
            'file' => '工程文件', 'document_type' => '文档类型', 'entry_point' => '入口文件',
            'effective_from' => '生效日期', 'effective_to' => '失效日期',
        ];
    }

    public function messages(): array
    {
        return [
            'entry_point.regex' => '入口文件必须以 .html 或 .htm 结尾。',
            'effective_to.after_or_equal' => '失效日期不能早于生效日期。',
            'entity_type.in' => '不支持该归属类型。',
            'revision.max' => '版本号不能超过 40 个字符。',
        ];
    }
}
