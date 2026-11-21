<?php

declare(strict_types=1);

namespace App\Support;

// 仅在独立测试进程中替换 PHP 报告的 libcurl 能力。
function curl_version(): array
{
    return [
        'version_number' => config('testing.libcurl_version_number', 0x073B00),
        'features' => config('testing.libcurl_features', CURL_VERSION_IPV6),
    ];
}
