<?php

declare(strict_types=1);
use Composer\Autoload\ClassLoader;

/**
 * TuraIDC PHP 8.6 OPcache Preloading 入口。
 *
 * 仅在 PHP-FPM 启用 `opcache.preload` 时由引擎启动阶段加载一次：
 * 直接注册 Composer ClassLoader（不加载 autoload_files.php，避免引入匿名类/未链接 trait
 * 或开发期辅助函数导致的预加载告警），使用确定性路径排序并经由自动加载解析继承链
 * （`require_once` 仅限无副作用的纯类声明目录：Constants / Enums / ValueObjects / Exceptions / 精选 Support），
 * 避免 `opcache_compile_file()` 因父类未先链接而静默跳过预加载。
 */
$composerDir = __DIR__.'/vendor/composer';
$classLoaderFile = $composerDir.'/ClassLoader.php';
if (! is_file($classLoaderFile)) {
    return;
}

require_once $classLoaderFile;

$loader = new ClassLoader(__DIR__.'/vendor');

$psr4File = $composerDir.'/autoload_psr4.php';
if (is_file($psr4File)) {
    $psr4Map = require $psr4File;
    if (is_array($psr4Map)) {
        foreach ($psr4Map as $namespace => $paths) {
            $loader->setPsr4($namespace, $paths);
        }
    }
}

$namespacesFile = $composerDir.'/autoload_namespaces.php';
if (is_file($namespacesFile)) {
    $namespacesMap = require $namespacesFile;
    if (is_array($namespacesMap)) {
        foreach ($namespacesMap as $namespace => $paths) {
            $loader->set($namespace, $paths);
        }
    }
}

$classmapFile = $composerDir.'/autoload_classmap.php';
if (is_file($classmapFile)) {
    $classMap = require $classmapFile;
    if (is_array($classMap)) {
        $loader->addClassMap($classMap);
    }
}

$loader->register(true);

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

$loader->unregister();
