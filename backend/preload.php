<?php

declare(strict_types=1);

/**
 * TuraIDC PHP 8.6 OPcache Preloading 入口。
 *
 * 仅在 PHP-FPM 启用 `opcache.preload` 时由引擎启动阶段加载一次：
 * 使用确定性路径排序并经由 Composer 自动加载解析继承链（`require_once` 仅限无副作用的
 * 纯类声明目录：Constants / Enums / ValueObjects / Exceptions / 精选 Support），
 * 避免 `opcache_compile_file()` 因父类未先链接而静默跳过预加载。
 */
$autoload = __DIR__.'/vendor/autoload.php';
if (! is_file($autoload)) {
    return;
}

require_once $autoload;

$preloadDirectories = [
    __DIR__.'/app/Constants',
    __DIR__.'/app/Enums',
    __DIR__.'/app/ValueObjects',
    __DIR__.'/app/Exceptions',
];

$preloadFiles = [
    __DIR__.'/app/Support/ApiResponseBuilder.php',
    __DIR__.'/app/Support/InternalHmacSigner.php',
    __DIR__.'/app/Support/OutboundEndpointPolicy.php',
    __DIR__.'/app/Support/PublicIpPolicy.php',
    __DIR__.'/app/Support/SecretLogData.php',
    __DIR__.'/app/Support/SecretSigner.php',
    __DIR__.'/app/Support/UpstreamJwt.php',
];

foreach ($preloadDirectories as $directory) {
    if (! is_dir($directory)) {
        continue;
    }

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)
    );

    $collected = [];
    foreach ($iterator as $file) {
        if (! $file instanceof SplFileInfo || ! $file->isFile() || $file->getExtension() !== 'php') {
            continue;
        }
        $collected[] = $file->getPathname();
    }

    sort($collected);
    foreach ($collected as $path) {
        $preloadFiles[] = $path;
    }
}

foreach (array_values(array_unique($preloadFiles)) as $path) {
    if (is_file($path)) {
        require_once $path;
    }
}
