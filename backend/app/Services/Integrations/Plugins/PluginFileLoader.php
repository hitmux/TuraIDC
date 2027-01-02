<?php

declare(strict_types=1);

namespace App\Services\Integrations\Plugins;

use Illuminate\Support\Facades\Cache;

class PluginFileLoader
{
    private const FILE_MAP_CACHE_TTL_SECONDS = 3600;

    /**
     * @var array<string, bool>
     */
    private array $loaded = [];

    public function ensureLoaded(PluginManifest $manifest): void
    {
        if (isset($this->loaded[$manifest->basePath])) {
            return;
        }

        $orderedFiles = $this->resolveOrderedFiles($manifest);

        foreach ($orderedFiles as $file) {
            require_once $file;
        }

        $this->loaded[$manifest->basePath] = true;
    }

    /**
     * 从持久化缓存读取插件 PHP 文件加载顺序，未命中或文件变动时重新扫描并写回缓存。
     *
     * 避免每次请求对插件目录递归 RecursiveDirectoryIterator + file_get_contents + preg_match。
     *
     * @return list<string>
     */
    private function resolveOrderedFiles(PluginManifest $manifest): array
    {
        $cacheKey = $this->fileMapCacheKey($manifest);

        try {
            $cached = Cache::get($cacheKey);
            if (is_array($cached) && isset($cached['files'], $cached['mtimes'])
                && is_array($cached['files']) && is_array($cached['mtimes'])) {
                if ($this->cachedFilesAreCurrent($cached['files'], $cached['mtimes'], $manifest)) {
                    /** @var list<string> $files */
                    $files = $cached['files'];

                    return $files;
                }

                // 缓存中存在失效、越界或符号链接路径时立即主动清除缓存并重扫磁盘。
                Cache::forget($cacheKey);
            }
        } catch (\Throwable) {
            // 缓存后端不可用时回退磁盘扫描
        }

        $orderedFiles = $this->scanOrderedFiles($manifest);

        try {
            Cache::put($cacheKey, [
                'files' => $orderedFiles,
                'mtimes' => $this->fileMtimes($orderedFiles),
            ], now()->addSeconds(self::FILE_MAP_CACHE_TTL_SECONDS));
        } catch (\Throwable) {
            // 缓存写入失败不影响加载
        }

        return $orderedFiles;
    }

    /**
     * @return list<string>
     */
    private function scanOrderedFiles(PluginManifest $manifest): array
    {
        $ordered = [];

        foreach (['lib', 'logic', 'controller'] as $directory) {
            foreach ($this->collectPhpFilesIn($manifest->basePath.DIRECTORY_SEPARATOR.$directory) as $file) {
                $ordered[] = $file;
            }
        }

        $vendorAutoload = $manifest->basePath.DIRECTORY_SEPARATOR.'vendor'.DIRECTORY_SEPARATOR.'autoload.php';
        if (! is_link($vendorAutoload) && is_file($vendorAutoload)) {
            $ordered[] = $vendorAutoload;
        }

        foreach (glob($manifest->basePath.DIRECTORY_SEPARATOR.'*.php') ?: [] as $pluginFile) {
            if (basename($pluginFile) === 'config.php' || is_link($pluginFile)) {
                continue;
            }

            $ordered[] = $pluginFile;
        }

        foreach ($this->collectPhpFilesIn($manifest->basePath.DIRECTORY_SEPARATOR.'src') as $file) {
            $ordered[] = $file;
        }

        return array_values(array_unique($ordered));
    }

    /**
     * 按「被依赖的声明优先」收集目录下的 PHP 文件顺序。
     *
     * 文件系统返回顺序不可依赖：NTFS 大体按文件名，ext4 走目录哈希，同一份插件代码
     * 在本地不报错、在 Linux 上随机 `Interface "..." not found`。所以这里先排一次序，
     * 再把声明了接口 / trait / enum 的文件整批提前：`implements`、`use` 与
     * `interface A extends B` 都在**声明期**就要求目标已存在。
     *
     * @return list<string>
     */
    private function collectPhpFilesIn(string $path): array
    {
        if (! is_dir($path)) {
            return [];
        }

        $files = [];

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS)
        );

        /** @var \SplFileInfo $file */
        foreach ($iterator as $file) {
            if (! $file->isLink() && $file->isFile() && strtolower($file->getExtension()) === 'php') {
                $files[] = $file->getPathname();
            }
        }

        sort($files);

        $early = [];
        $rest = [];

        foreach ($files as $file) {
            if ($this->declaresLateBoundType($file)) {
                $early[] = $file;
            } else {
                $rest[] = $file;
            }
        }

        return array_merge($early, $rest);
    }

    /**
     * 文件是否声明了接口 / trait / enum（不排除它同时声明了类）。
     *
     * 误判只会让这个文件提前装载一次，`require_once` 天然去重，装载结果不变；
     * 因此用正则而不是 `token_get_all`，避免每个请求都做一次完整词法分析。
     */
    private function declaresLateBoundType(string $file): bool
    {
        $source = file_get_contents($file);

        if (! is_string($source) || $source === '') {
            return false;
        }

        return preg_match(
            '/^[ \t]*(?:(?:final|abstract|readonly)[ \t]+)*(?:interface|trait|enum)[ \t]+[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*/m',
            $source
        ) === 1;
    }

    private function fileMapCacheKey(PluginManifest $manifest): string
    {
        clearstatcache(true, $manifest->basePath);
        $mtimes = [(int) (@filemtime($manifest->basePath) ?: 0)];
        foreach (['lib', 'logic', 'controller', 'src', 'vendor'] as $sub) {
            $dir = $manifest->basePath.DIRECTORY_SEPARATOR.$sub;
            clearstatcache(true, $dir);
            if (is_dir($dir)) {
                $mtimes[] = (int) (@filemtime($dir) ?: 0);
            }
        }

        $fingerprint = md5($manifest->domain.'|'.$manifest->basePath.'|'.$manifest->version.'|'.implode(':', $mtimes));

        return 'plugins:file_map:'.$manifest->slug.':'.$fingerprint.':v1';
    }

    /**
     * 校验缓存文件清单的归属边界与时效：拒绝符号链接、非 .php 文件及插件根目录之外的路径。
     *
     * @param  array<mixed>  $files
     * @param  array<mixed>  $mtimes
     */
    private function cachedFilesAreCurrent(array $files, array $mtimes, PluginManifest $manifest): bool
    {
        if (count($files) !== count($mtimes)) {
            return false;
        }

        $baseRealPath = realpath($manifest->basePath);
        if ($baseRealPath === false) {
            return false;
        }
        $allowedPrefix = rtrim($baseRealPath, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR;

        foreach ($files as $index => $file) {
            if (! is_string($file) || $file === '') {
                return false;
            }
            clearstatcache(true, $file);
            if (is_link($file) || ! is_file($file)) {
                return false;
            }
            if (strtolower(pathinfo($file, PATHINFO_EXTENSION)) !== 'php') {
                return false;
            }
            $realFile = realpath($file);
            if ($realFile === false || ! str_starts_with($realFile, $allowedPrefix)) {
                return false;
            }
            if ((int) ($mtimes[$index] ?? -1) !== (int) (@filemtime($realFile) ?: 0)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  list<string>  $files
     * @return list<int>
     */
    private function fileMtimes(array $files): array
    {
        return array_map(static function (string $file): int {
            clearstatcache(true, $file);

            return (int) (@filemtime($file) ?: 0);
        }, $files);
    }
}
