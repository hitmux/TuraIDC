<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Str;

final class RequestId
{
    private const VALID_PATTERN = '/\A[A-Za-z0-9._:-]{1,64}\z/';

    /**
     * 解析并校验当前请求的追踪编号。
     *
     * 仅接受安全字符集且长度不超过 64 的请求编号；缺失或包含非法字符时
     * 重新生成 ULID，避免伪造头引发日志伪造或异常文案污染。
     */
    public static function resolve(Request $request): string
    {
        $candidate = trim((string) (
            $request->attributes->get('request_id')
            ?: $request->headers->get('X-Request-Id', '')
        ));

        $requestId = self::isValid($candidate) ? $candidate : (string) Str::ulid();

        $request->headers->set('X-Request-Id', $requestId);
        $request->attributes->set('request_id', $requestId);

        return $requestId;
    }

    public static function isValid(string $value): bool
    {
        return $value !== '' && preg_match(self::VALID_PATTERN, $value) === 1;
    }
}
