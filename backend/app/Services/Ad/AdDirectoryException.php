<?php

namespace App\Services\Ad;

use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Http\JsonResponse;
use RuntimeException;

final class AdDirectoryException extends RuntimeException implements ShouldntReport
{
    public function __construct(
        public readonly int $status = 503,
        public readonly string $errorCode = 'AD_UNAVAILABLE',
        string $message = '集团目录连接或查询失败，请检查加密连接、证书与只读查询账号配置。',
    ) {
        parent::__construct($message, $status);
    }

    public static function unconfigured(): self
    {
        return new self(503, 'AD_UNCONFIGURED', '集团 AD 登录暂未启用或配置未完成，请联系管理员。');
    }

    public function render(): JsonResponse
    {
        return response()->json(['ok' => false, 'code' => $this->errorCode, 'message' => $this->getMessage()], $this->status);
    }
}
