<?php

declare(strict_types=1);

namespace App\Services\Integrations\Plugins;

use App\Exceptions\BusinessException;
use App\Support\OutboundEndpointPolicy;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use JsonException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use ZipArchive;

/**
 * 插件市场：拉取索引、按 slug 定位条目、下载审核锁定版本的插件包并安装。
 *
 * 分发默认依赖 GitHub：索引是 raw 上的 plugins.json，插件代码是 GitHub archive。
 * 所有请求先经过 config/plugins.php 的可信主机 allowlist；包清单只接受 JSON，
 * 不在安装流程执行不可信的 config.php。
 */
class PluginMarketService
{
    private const INDEX_CACHE_KEY = 'plugin_market_signed_index_v3';

    private const INDEX_CACHE_TTL = 300;

    /** Base64 编码的 17088 字节签名长度上限（标准为 22784 字符，留少量换行余量防止超大内存解码）。 */
    private const MAX_ENCODED_SIGNATURE_LENGTH = 32768;

    /** 插件包解压后总大小上限（zip 炸弹防护）。 */
    private const MAX_EXTRACTED_BYTES = 100 * 1024 * 1024;

    /** 插件包流式下载体积硬上限（与解压上限一致，防止超大响应体耗尽内存或磁盘）。 */
    private const MAX_ARCHIVE_DOWNLOAD_BYTES = self::MAX_EXTRACTED_BYTES;

    /** 单包最多允许的文件/目录条目数。 */
    private const MAX_ARCHIVE_FILES = 2000;

    /** 流式解压每次读取字节数。 */
    private const STREAM_CHUNK_BYTES = 65536;

    /** 每一跳重定向都必须重新通过可信源校验。 */
    private const MAX_REDIRECTS = 3;

    public function __construct(
        private readonly IntegrationPluginService $pluginService,
    ) {}

    /**
     * 拉取（并缓存）市场索引。失败时抛连接/格式异常。
     *
     * @return array{schema: int, updated_at: string, plugins: list<array<string, mixed>>}
     */
    public function fetchIndex(bool $force = false): array
    {
        $payload = $force ? null : Cache::get(self::INDEX_CACHE_KEY);
        $cached = $payload !== null;
        if (! $cached) {
            $url = trim((string) config('plugins.market.index_url'));
            $mirror = (string) config('plugins.market.raw_mirror', '');
            $this->assertTrustedUrl($url, '插件市场索引');
            $requestUrl = $this->withMirror($mirror, $url, '索引下载镜像');
            $response = $this->getTrustedResponse($requestUrl, $this->timeout(), '插件市场索引');
            $payload = $response->json();
        }
        if (! is_array($payload) || ($payload['schema'] ?? null) !== 1 || ! is_array($payload['plugins'] ?? null)) {
            throw new BusinessException('插件市场索引格式非法，请检查索引仓库', 42200);
        }

        $this->assertIndexSignature($payload);

        $index = [
            'schema' => 1,
            'updated_at' => (string) ($payload['updated_at'] ?? ''),
            'plugins' => $this->normalizeEntries($payload['plugins']),
        ];

        // 保存原始签名载荷，命中缓存时也按当前公钥重验，立即生效信任根撤销。
        if (! $cached) {
            Cache::put(self::INDEX_CACHE_KEY, $payload, self::INDEX_CACHE_TTL);
        }

        return $index;
    }

    /**
     * 索引必须由固定信任根使用 NIST FIPS 205 SLH-DSA-SHA2-128f（纯哈希无格后量子算法）签名。
     * archive SHA-256 只能证明下载内容完整，不能证明索引条目的发布者身份。
     *
     * @param  array<string, mixed>  $payload
     */
    private function assertIndexSignature(array $payload): void
    {
        $rawAlgorithm = $payload['signature_algorithm'] ?? null;
        $rawSignature = $payload['signature'] ?? null;
        $rawKeyId = $payload['signature_key_id'] ?? $payload['key_id'] ?? null;

        $configured = config('plugins.market.trusted_signing_keys', []);
        if (is_string($configured)) {
            $configured = explode(',', $configured);
        }
        $keys = [];
        foreach (is_array($configured) ? $configured : [] as $item) {
            if (! is_string($item)) {
                continue;
            }
            [$configuredId, $publicKey] = array_pad(explode('=', $item, 2), 2, '');
            $configuredId = trim($configuredId);
            $publicKey = trim($publicKey);
            if ($configuredId !== '' && $publicKey !== '') {
                $keys[$configuredId] = $publicKey;
            }
        }

        $keyId = is_string($rawKeyId) ? trim($rawKeyId) : '';
        $signature = is_string($rawSignature) ? trim($rawSignature) : '';

        if ($rawSignature === null || (is_string($rawSignature) && $signature === '') || $keyId === '' || $keys === [] || ! isset($keys[$keyId])) {
            throw new BusinessException('插件市场索引缺少受信发布者签名，已拒绝使用', 42200);
        }

        if (! is_string($rawSignature)) {
            throw new BusinessException('插件市场索引签名格式非法，已拒绝使用', 42200);
        }

        if (! is_string($rawAlgorithm) || $rawAlgorithm !== SlhDsaSha2128f::ALGORITHM) {
            throw new BusinessException('插件市场索引签名算法不受支持（仅允许 SLH-DSA-SHA2-128f），已拒绝使用', 42200);
        }

        if (strlen($signature) > self::MAX_ENCODED_SIGNATURE_LENGTH) {
            throw new BusinessException('插件市场索引签名格式非法，已拒绝使用', 42200);
        }

        $decodedSignature = base64_decode($signature, true);
        $decodedKey = base64_decode($keys[$keyId], true);
        if (
            $decodedSignature === false
            || $decodedKey === false
            || strlen($decodedSignature) !== SlhDsaSha2128f::SIGNATURE_BYTES
            || strlen($decodedKey) !== SlhDsaSha2128f::PUBLIC_KEY_BYTES
        ) {
            throw new BusinessException('插件市场索引签名格式非法，已拒绝使用', 42200);
        }

        // signature_algorithm 保留在被签名载荷中，防止算法降级或跨算法替换。
        unset($payload['signature'], $payload['signature_key_id'], $payload['key_id']);
        try {
            $message = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new BusinessException('插件市场索引格式非法，请检查索引仓库', 42200);
        }
        if (! SlhDsaSha2128f::verify($message, $decodedSignature, $decodedKey)) {
            throw new BusinessException('插件市场索引签名校验失败，已拒绝使用', 42200);
        }
    }

    /**
     * 返回市场可安装插件条目列表。
     *
     * @return list<array<string, mixed>>
     */
    public function list(bool $force = false): array
    {
        return $this->fetchIndex($force)['plugins'];
    }

    /**
     * @return array<string, mixed>
     */
    public function findEntry(string $slug): array
    {
        $this->assertSlug($slug);

        foreach ($this->fetchIndex()['plugins'] as $entry) {
            if ($entry['slug'] === $slug) {
                return $entry;
            }
        }

        throw new BusinessException("市场索引中不存在插件：{$slug}", 40400);
    }

    /**
     * 安装市场插件。
     *
     * - 未传 $zipPath：从索引条目下载 commit sha 固定引用且经 SHA-256 校验的 archive 安装；
     * - 传 $zipPath：手动加载本地插件包（zip），slug 取包内 manifest 并与参数比对。
     *
     * @return array{plugin: array<string, mixed>, entry: array<string, mixed>|null}
     */
    public function install(string $slug, ?string $zipPath = null, bool $force = false): array
    {
        $this->assertSlug($slug);

        $entry = $zipPath === null ? $this->findEntry($slug) : null;
        $workDir = $this->workDir();
        $this->ensureDirectory($workDir);

        $archive = null;
        $extractDir = null;
        $registered = null;
        $destDir = null;
        $backupDir = null;
        $placed = false;

        try {
            $archive = $zipPath === null
                ? $this->downloadArchive((array) $entry, $slug, $workDir)
                : $this->copyLocalZip((string) $zipPath, $slug, $workDir);

            $extractDir = $workDir.DIRECTORY_SEPARATOR.'tmp-'.bin2hex(random_bytes(6));
            $this->extractZip($archive, $extractDir);

            if ($entry !== null && trim((string) ($entry['sha'] ?? '')) !== '') {
                $this->assertArchiveTopMatches($extractDir, (string) $entry['repo'], (string) $entry['sha'], $slug);
            }

            $pluginRoot = $this->locatePluginRoot($extractDir, (string) (($entry['path'] ?? '') ?: ''));
            $manifest = $this->readManifest($pluginRoot, $slug, $entry === null);
            $destDir = $this->pluginDestination($manifest['domain'], $slug);

            if (is_dir($destDir) && ! $force) {
                throw new BusinessException("插件目录已存在：{$destDir}（加 --force 覆盖）", 42200);
            }

            if (is_dir($destDir)) {
                // 同目录改名保留旧版，避免跨文件系统移动或后续注册失败丢失原插件。
                $backupDir = $destDir.'.backup-'.bin2hex(random_bytes(6));
                $this->assertDestinationWithinRoot($backupDir, base_path('plugins'));
                if (! @rename($destDir, $backupDir)) {
                    throw new BusinessException('无法备份现有插件目录，已停止安装', 42200);
                }
            }

            $this->moveIntoPlace($pluginRoot, $destDir);
            $placed = true;
            $registered = $this->pluginService->install($manifest['domain'], $slug);
        } catch (\Throwable $exception) {
            if ($placed) {
                $this->assertDestinationWithinRoot($destDir, base_path('plugins'));
                $this->removeDirectory($destDir);
            }
            if ($backupDir !== null && is_dir($backupDir) && ! @rename($backupDir, $destDir)) {
                throw new BusinessException("插件安装失败且旧目录恢复失败，备份保留在：{$backupDir}", 42200);
            }

            throw $exception;
        } finally {
            if ($archive !== null) {
                @unlink($archive);
            }
            if ($extractDir !== null) {
                $this->removeDirectory($extractDir);
            }
        }

        if ($backupDir !== null) {
            $this->removeDirectory($backupDir);
        }

        return [
            'plugin' => $registered,
            'entry' => $entry,
        ];
    }

    /**
     * 下载插件代码 archive。
     *
     * 两种条目形态（见索引仓库 README）：
     * - **独立仓库**：`repo` + `sha`（tag 仅作展示），archive 顶层就是插件目录；
     * - **monorepo**：`repo` + `path` + `sha`（ref 仅作展示），
     *   archive 顶层是仓库快照，插件在同名的 `path` 子目录里。
     *
     * 下载内容体量按形态差很多：独立仓库通常几百 KB，monorepo 是整仓快照
     * （几十 MB），所以两者用不同的超时配置，避免 monorepo 条目在默认 30s 上超时。
     *
     * @param  array<string, mixed>  $entry
     */
    private function downloadArchive(array $entry, string $slug, string $workDir): string
    {
        $repo = trim((string) ($entry['repo'] ?? ''));
        if ($repo === '' || preg_match('/^[A-Za-z0-9_.-]+\/[A-Za-z0-9_.-]+$/', $repo) !== 1) {
            throw new BusinessException("插件条目缺少合法的 repo：{$slug}", 42200);
        }

        // ref 的语义是「monorepo 的分支」，必须和 path 一起用：只写 ref 不写 path，
        // 下载到的是整仓快照，而 locatePluginRoot 会退回「最浅 manifest」去猜，
        // 结果可能装成仓库里的另一个插件。宁可直接拒绝。
        if (trim((string) ($entry['ref'] ?? '')) !== '' && trim((string) ($entry['path'] ?? '')) === '') {
            throw new BusinessException("插件条目 ref 必须与 path 一起使用：{$slug}", 42200);
        }

        $commit = trim((string) ($entry['sha'] ?? ''));
        if (preg_match('/^[a-f0-9]{40}$/i', $commit) !== 1) {
            throw new BusinessException("插件条目缺少合法的 commit sha：{$slug}", 42200);
        }

        $this->assertTrustedRepository($repo, $slug);

        // 远程条目只允许使用审核锁定的 commit；tag/ref 仅保留在索引中作展示或定位元数据。
        $ref = $commit;
        $url = str_replace(
            ['{repo}', '{ref}'],
            [$repo, $ref],
            (string) config('plugins.market.archive_zip_url')
        );
        $mirror = (string) config('plugins.market.download_mirror', '');

        $timeout = $this->isMonorepoEntry($entry)
            ? max($this->timeout(), (int) config('plugins.market.monorepo_timeout', 120))
            : $this->timeout();

        $sourceUrl = trim($url);
        $this->assertTrustedUrl($sourceUrl, '插件 archive');
        $requestUrl = $this->withMirror($mirror, $sourceUrl, '代码下载镜像');

        $zipPath = $workDir.DIRECTORY_SEPARATOR.$slug.'-'.preg_replace('/[^A-Za-z0-9._-]/', '-', $ref).'.zip';
        $this->getTrustedResponse(
            $requestUrl,
            $timeout,
            '插件 archive',
            $zipPath,
            self::MAX_ARCHIVE_DOWNLOAD_BYTES
        );

        try {
            $expectedDigest = (string) ($entry['sha256'] ?? $entry['archive_sha256'] ?? $entry['checksum_sha256'] ?? $entry['digest'] ?? '');
            $this->assertArchiveDigest($zipPath, $expectedDigest, $slug);
        } catch (\Throwable $exception) {
            @unlink($zipPath);

            throw $exception;
        }

        return $zipPath;
    }

    /**
     * @param  array<string, mixed>  $entry
     */
    private function isMonorepoEntry(array $entry): bool
    {
        return trim((string) ($entry['path'] ?? '')) !== '';
    }

    private function copyLocalZip(string $zipPath, string $slug, string $workDir): string
    {
        if (! is_file($zipPath)) {
            throw new BusinessException("本地插件包不存在：{$zipPath}", 40400);
        }

        $target = $workDir.DIRECTORY_SEPARATOR.$slug.'-local-'.bin2hex(random_bytes(4)).'.zip';
        if (! copy($zipPath, $target)) {
            throw new BusinessException('无法读取本地插件包', 42200);
        }

        return $target;
    }

    private function extractZip(string $zipPath, string $destDir): void
    {
        $zip = new ZipArchive;
        if ($zip->open($zipPath) !== true) {
            throw new BusinessException('插件包不是有效的 zip 文件', 42200);
        }

        try {
            try {
                if ($zip->numFiles > self::MAX_ARCHIVE_FILES) {
                    throw new BusinessException('插件包文件数量超过 2000 个上限', 42200);
                }

                $this->ensureDirectory($destDir);
                $destRealPath = realpath($destDir);
                if ($destRealPath === false) {
                    throw new BusinessException('插件解压目录不可访问', 42200);
                }

                $totalBytes = 0;

                for ($i = 0; $i < $zip->numFiles; $i++) {
                    $name = (string) $zip->getNameIndex($i);
                    $normalized = str_replace('\\', '/', $name);

                    if (
                        $normalized === ''
                        || str_contains($name, "\0")
                        || str_starts_with($normalized, '/')
                        || preg_match('/^[A-Za-z]:/', $normalized) === 1
                        || preg_match('/(^|\/)\.\.(\/|$)/', $normalized) === 1
                    ) {
                        throw new BusinessException("插件包含非法路径：{$name}", 42200);
                    }

                    // 显式拒绝 Unix 符号链接条目（zip external attributes S_IFLNK = 0120000）
                    $opsys = 0;
                    $attr = 0;
                    if (
                        $zip->getExternalAttributesIndex($i, $opsys, $attr)
                        && $opsys === ZipArchive::OPSYS_UNIX
                        && ((($attr >> 16) & 0170000) === 0120000)
                    ) {
                        throw new BusinessException("插件包禁止包含符号链接：{$name}", 42200);
                    }

                    $relative = trim($normalized, '/');
                    if ($relative === '' || $relative === '.') {
                        continue;
                    }

                    $segments = array_values(array_filter(
                        explode('/', $relative),
                        static fn (string $segment): bool => $segment !== '' && $segment !== '.',
                    ));
                    if ($segments === []) {
                        continue;
                    }

                    if (str_ends_with($normalized, '/')) {
                        $this->ensureSafeRelativeDirectory($destRealPath, $segments, $name);

                        continue;
                    }

                    $fileName = array_pop($segments);
                    $parentDir = $this->ensureSafeRelativeDirectory($destRealPath, $segments, $name);
                    $targetPath = $parentDir.DIRECTORY_SEPARATOR.$fileName;

                    if (file_exists($targetPath) || is_link($targetPath)) {
                        if (is_link($targetPath) || is_dir($targetPath)) {
                            throw new BusinessException("插件包含非法文件目标：{$name}", 42200);
                        }
                    }

                    $stream = $zip->getStream($name);
                    if (! is_resource($stream)) {
                        throw new BusinessException("插件包读取失败：{$name}", 42200);
                    }

                    $out = @fopen($targetPath, 'wb');
                    if (! is_resource($out)) {
                        fclose($stream);
                        throw new BusinessException("插件包写入失败：{$name}", 42200);
                    }

                    try {
                        while (! feof($stream)) {
                            $chunk = fread($stream, self::STREAM_CHUNK_BYTES);
                            if ($chunk === false) {
                                throw new BusinessException("插件包读取失败：{$name}", 42200);
                            }

                            if ($chunk === '') {
                                continue;
                            }

                            $totalBytes += strlen($chunk);
                            if ($totalBytes > self::MAX_EXTRACTED_BYTES) {
                                throw new BusinessException('插件包解压后体积超过 100MB 上限', 42200);
                            }

                            if (fwrite($out, $chunk) !== strlen($chunk)) {
                                throw new BusinessException("插件包写入失败：{$name}", 42200);
                            }
                        }
                    } finally {
                        fclose($stream);
                        fclose($out);
                    }
                }
            } finally {
                $zip->close();
            }
        } catch (\Throwable $exception) {
            $this->removeDirectory($destDir);

            throw $exception;
        }
    }

    /**
     * 逐段创建解压子目录并确认没有任何路径段为符号链接或越出解包根目录。
     *
     * @param  list<string>  $segments
     */
    private function ensureSafeRelativeDirectory(string $destRealPath, array $segments, string $entryName): string
    {
        $current = $destRealPath;

        foreach ($segments as $segment) {
            if ($segment === '..' || str_contains($segment, "\0")) {
                throw new BusinessException("插件包含非法路径：{$entryName}", 42200);
            }

            $current .= DIRECTORY_SEPARATOR.$segment;
            if (is_link($current)) {
                throw new BusinessException("插件包含符号链接目录：{$entryName}", 42200);
            }

            if (! is_dir($current)) {
                if (file_exists($current)) {
                    throw new BusinessException("插件目录路径冲突：{$entryName}", 42200);
                }

                if (! @mkdir($current, 0755) && ! is_dir($current)) {
                    throw new BusinessException("无法创建插件目录：{$current}", 50000);
                }
            }

            $resolved = realpath($current);
            if ($resolved === false || ! str_starts_with($resolved, $destRealPath.DIRECTORY_SEPARATOR)) {
                throw new BusinessException("插件包含非法目录越界：{$entryName}", 42200);
            }
        }

        return $current;
    }

    /**
     * sha 模式强校验：GitHub archive 顶层目录名为 {repo-basename}-{sha}，
     * 确保下载的就是审核锁定的 commit。
     */
    private function assertArchiveTopMatches(string $extractDir, string $repo, string $sha, string $slug): void
    {
        $expected = str_contains($repo, '/') ? substr($repo, (int) strrpos($repo, '/') + 1) : $repo;
        $expected .= '-'.$sha;

        $topDirs = [];
        $top = new RecursiveDirectoryIterator($extractDir, RecursiveDirectoryIterator::SKIP_DOTS);
        foreach ($top as $item) {
            /** @var SplFileInfo $item */
            if (! $item->isDir() || $item->isLink()) {
                throw new BusinessException("插件包与审核锁定的 commit（{$sha}）不一致，已拒绝安装：{$slug}", 42200);
            }

            $topDirs[] = $item->getFilename();
        }

        if ($topDirs === [$expected]) {
            return;
        }

        throw new BusinessException("插件包与审核锁定的 commit（{$sha}）不一致，已拒绝安装：{$slug}", 42200);
    }

    /**
     * 定位插件根目录（含 `plugin.json` 或 legacy `config.php` 的那一层）。
     *
     * - 独立仓库形态：archive 顶层就是插件目录，取「深度最小的 manifest 所在目录」；
     * - monorepo 形态：archive 是整仓快照，里面每个插件都有自己的 manifest 且**深度相同**，
     *   靠深度排序会随机挑中另一个插件。所以这种情况必须按条目声明的 `path` 精确落位。
     */
    private function locatePluginRoot(string $extractDir, string $path = ''): string
    {
        $path = trim($path);
        if ($path !== '') {
            return $this->locateMonorepoPluginRoot($extractDir, $path);
        }

        $candidates = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($extractDir, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::LEAVES_ONLY
        );

        foreach ($iterator as $file) {
            /** @var SplFileInfo $file */
            if (! in_array($file->getFilename(), ['config.php', 'plugin.json'], true)) {
                continue;
            }
            $candidates[] = $file->getPath();
        }

        if ($candidates === []) {
            throw new BusinessException('插件包缺少 plugin.json 清单，不是有效的插件包', 42200);
        }

        // 深度最小者作为插件根目录（GitHub archive 顶层为 {repo}-{ref}）。
        usort($candidates, fn (string $a, string $b): int => substr_count($a, DIRECTORY_SEPARATOR) <=> substr_count($b, DIRECTORY_SEPARATOR));

        return $candidates[0];
    }

    /**
     * monorepo 形态：`{解压根}/{仓库快照目录}/{条目 path}`。
     */
    private function locateMonorepoPluginRoot(string $extractDir, string $path): string
    {
        $normalized = $this->normalizeEntryPath($path);

        $top = null;
        foreach (new RecursiveDirectoryIterator($extractDir, RecursiveDirectoryIterator::SKIP_DOTS) as $item) {
            /** @var SplFileInfo $item */
            if ($item->isDir()) {
                $top = $item->getPathname();

                break;
            }
        }

        if ($top === null) {
            throw new BusinessException('插件包内没有仓库快照目录，无法按条目 path 定位插件', 42200);
        }

        $candidate = $top.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $normalized);
        if (! $this->hasManifestFile($candidate)) {
            throw new BusinessException("插件包内不存在条目声明的 path：{$path}", 42200);
        }

        return $candidate;
    }

    /**
     * 校验索引条目里的 `path`：索引是远端数据，绝不能让它把安装流程带出解压目录。
     */
    private function normalizeEntryPath(string $path): string
    {
        $normalized = trim(str_replace('\\', '/', trim($path)), '/');
        if ($normalized === '') {
            throw new BusinessException('插件条目 path 为空', 42200);
        }

        foreach (explode('/', $normalized) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..'
                || preg_match('/^[A-Za-z0-9._-]+$/', $segment) !== 1) {
                throw new BusinessException("插件条目 path 非法：{$path}", 42200);
            }
        }

        return $normalized;
    }

    private function hasManifestFile(string $pluginRoot): bool
    {
        return is_file($pluginRoot.DIRECTORY_SEPARATOR.'plugin.json')
            || is_file($pluginRoot.DIRECTORY_SEPARATOR.'config.php');
    }

    /**
     * @return array{domain: string, info: array<string, mixed>}
     */
    private function readManifest(string $pluginRoot, string $slug, bool $allowLocalPhp = false): array
    {
        $this->assertSlug($slug);

        $configPath = $pluginRoot.DIRECTORY_SEPARATOR.'config.php';
        $jsonPath = $pluginRoot.DIRECTORY_SEPARATOR.'plugin.json';

        // 远程索引包始终只接收纯数据 JSON；管理员通过 --zip 手动提供的本地包
        // 属于显式可信输入，可兼容历史 config.php（本身是可执行代码）。
        // 两者的信任边界由 install() 的 $entry 是否存在决定。
        if (is_file($configPath) && ! $allowLocalPhp) {
            throw new BusinessException('插件市场包禁止使用可执行 config.php，请改用 plugin.json', 42200);
        }
        if ($allowLocalPhp && is_file($configPath)) {
            $manifest = require $configPath;
        } else {
            if (! is_file($jsonPath)) {
                throw new BusinessException('插件市场包缺少 plugin.json 纯数据清单', 42200);
            }

            try {
                $manifest = json_decode((string) file_get_contents($jsonPath), true, 512, JSON_THROW_ON_ERROR);
            } catch (\Throwable) {
                throw new BusinessException('插件市场包 plugin.json 格式非法', 42200);
            }
        }

        if (! is_array($manifest)) {
            throw new BusinessException('插件市场包 plugin.json 必须是 JSON 对象', 42200);
        }

        $info = is_array($manifest['info'] ?? null) ? $manifest['info'] : $manifest;
        $domain = trim((string) ($info['domain'] ?? ''));
        $manifestSlug = trim((string) ($info['slug'] ?? ''));

        try {
            PluginDomain::assertValid($domain);
        } catch (InvalidArgumentException) {
            throw new BusinessException("插件 domain 非法：{$domain}", 42200);
        }

        if ($manifestSlug !== $slug) {
            throw new BusinessException("插件包 slug（{$manifestSlug}）与安装目标（{$slug}）不一致", 42200);
        }

        return [
            'domain' => $domain,
            'info' => $info,
        ];
    }

    private function pluginDestination(string $domain, string $slug): string
    {
        $this->assertSlug($slug);

        $destination = base_path(
            'plugins'.DIRECTORY_SEPARATOR.PluginDomain::directoryName($domain).DIRECTORY_SEPARATOR.$slug
        );

        $root = base_path('plugins');
        $this->assertDestinationWithinRoot($destination, $root);

        return $destination;
    }

    private function moveIntoPlace(string $pluginRoot, string $destDir): void
    {
        $this->assertDestinationWithinRoot($destDir, base_path('plugins'));

        if (file_exists($destDir) || is_link($destDir)) {
            throw new BusinessException('插件目标目录已被占用，已停止安装', 42200);
        }

        $parent = dirname($destDir);
        $this->ensureDirectory($parent);

        if (! @rename($pluginRoot, $destDir)) {
            throw new BusinessException("无法移动插件到目标目录：{$destDir}", 42200);
        }
    }

    /**
     * 校验索引条目字段并补齐默认值。
     *
     * @param  array<mixed>  $entries
     * @return list<array<string, mixed>>
     */
    private function normalizeEntries(array $entries): array
    {
        $normalized = [];
        foreach ($entries as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $slug = trim((string) ($entry['slug'] ?? ''));
            $domain = trim((string) ($entry['domain'] ?? ''));
            if ($slug === '' || $domain === '' || preg_match('/^[a-z0-9_]+$/', $slug) !== 1) {
                continue;
            }
            $normalized[] = [
                'slug' => $slug,
                'domain' => $domain,
                'name' => (string) ($entry['name'] ?? $slug),
                'description' => (string) ($entry['description'] ?? ''),
                'developer' => (string) ($entry['developer'] ?? ''),
                'repo' => (string) ($entry['repo'] ?? ''),
                'tag' => (string) ($entry['tag'] ?? ''),
                'sha' => (string) ($entry['sha'] ?? ''),
                // zip 包摘要；兼容索引中的 archive_sha256 / checksum_sha256 / digest 别名。
                'sha256' => strtolower(trim((string) ($entry['sha256'] ?? $entry['archive_sha256'] ?? $entry['checksum_sha256'] ?? $entry['digest'] ?? ''))),
                // 保留签名元数据，供后续包级 SLH-DSA-SHA2-128f 校验扩展，不把它们丢出规范化结果。
                'signature_algorithm' => (string) ($entry['signature_algorithm'] ?? ''),
                'signature' => (string) ($entry['signature'] ?? ''),
                'signature_key_id' => (string) ($entry['signature_key_id'] ?? $entry['key_id'] ?? ''),
                // monorepo 形态：插件在仓库内的子目录；ref 仅作索引展示元数据
                'path' => trim((string) ($entry['path'] ?? '')),
                'ref' => trim((string) ($entry['ref'] ?? '')),
                'released_at' => (string) ($entry['released_at'] ?? ''),
                'license' => (string) ($entry['license'] ?? ''),
                'homepage' => (string) ($entry['homepage'] ?? ''),
            ];
        }

        return $normalized;
    }

    private function assertSlug(string $slug): void
    {
        if (preg_match('/\A[a-z0-9_]+\z/', $slug) !== 1) {
            throw new BusinessException("插件 slug 非法：{$slug}", 42200);
        }
    }

    private function assertDestinationWithinRoot(string $destination, string $root): void
    {
        if (is_link($destination)) {
            throw new BusinessException('插件目标目录不能是符号链接，已拒绝安装', 42200);
        }

        $rootReal = realpath($root);
        if ($rootReal === false) {
            throw new BusinessException('插件目标根目录不存在，已拒绝安装', 42200);
        }

        $prefix = rtrim($rootReal, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR;
        $destinationReal = realpath($destination);
        if ($destinationReal !== false) {
            $candidate = $destinationReal;
        } else {
            // 目标目录通常尚未创建，先解析已存在的父目录，捕获 domain
            // 目录被符号链接到插件根之外的情况，再拼接最后一级 slug。
            $parentReal = realpath(dirname($destination));
            if ($parentReal !== false) {
                $candidate = rtrim($parentReal, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.basename($destination);
            } else {
                $candidate = rtrim($rootReal, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR
                    .basename(dirname($destination)).DIRECTORY_SEPARATOR.basename($destination);
            }
        }

        if (! str_starts_with($candidate, $prefix)) {
            throw new BusinessException('插件目标路径越出受控根目录，已拒绝安装', 42200);
        }
    }

    private function workDir(): string
    {
        $relative = trim((string) config('plugins.market.work_dir', 'plugin-market'), '/\\');

        return storage_path('app/private'.DIRECTORY_SEPARATOR.$relative);
    }

    private function timeout(): int
    {
        return max(5, (int) config('plugins.market.timeout', 30));
    }

    /**
     * 将镜像前缀与原始地址拼接，并在请求前校验最终主机。
     */
    private function withMirror(string $mirror, string $url, string $what): string
    {
        $mirror = trim($mirror);
        if ($mirror === '') {
            return $url;
        }

        $this->assertTrustedUrl($mirror, $what);

        return rtrim($mirror, '/').'/'.ltrim($url, '/');
    }

    /**
     * 手动跟随 HTTPS allowlist 内的重定向。
     *
     * Guzzle 默认会自动跟随重定向，无法在下一跳发出前复用供应链 allowlist；
     * 这里关闭自动跟随，解析 Location 后逐跳校验，避免索引或 archive 被带到
     * 未授权主机、内网地址或 HTTP 降级地址。
     * 当提供 $sinkPath / $maxBytes 时流式落盘并在下载期强制硬体积上限，超限立即中止并删临时文件。
     */
    private function getTrustedResponse(
        string $url,
        int $timeout,
        string $what,
        ?string $sinkPath = null,
        ?int $maxBytes = null,
    ): Response {
        $currentUrl = trim($url);

        for ($redirects = 0; ; $redirects++) {
            $this->assertTrustedUrl($currentUrl, $what);
            $options = OutboundEndpointPolicy::httpOptions($currentUrl, httpsOnly: true);
            $overflowed = false;

            if ($maxBytes !== null) {
                $curlOptions = is_array($options['curl'] ?? null) ? $options['curl'] : [];
                $curlOptions[CURLOPT_NOPROGRESS] = false;
                $curlOptions[CURLOPT_PROGRESSFUNCTION] = static function (
                    mixed $resource,
                    int $downloadTotal,
                    int $downloaded,
                ) use ($maxBytes, &$overflowed): int {
                    if ($downloadTotal > $maxBytes || $downloaded > $maxBytes) {
                        $overflowed = true;

                        return 1;
                    }

                    return 0;
                };
                $options['curl'] = $curlOptions;
            }

            if ($sinkPath !== null) {
                @unlink($sinkPath);
                $options['sink'] = $sinkPath;
            }

            try {
                $response = Http::timeout($timeout)
                    ->connectTimeout(10)
                    ->withOptions($options)
                    ->get($currentUrl);
            } catch (\Throwable $exception) {
                if ($sinkPath !== null) {
                    @unlink($sinkPath);
                }
                if ($overflowed) {
                    throw new BusinessException("{$what}下载体积超过上限，已中止下载", 42200);
                }

                throw $exception;
            }

            if ($overflowed) {
                if ($sinkPath !== null) {
                    @unlink($sinkPath);
                }

                throw new BusinessException("{$what}下载体积超过上限，已中止下载", 42200);
            }

            if (! $response->redirect()) {
                if ($maxBytes !== null && (int) $response->header('Content-Length') > $maxBytes) {
                    if ($sinkPath !== null) {
                        @unlink($sinkPath);
                    }

                    throw new BusinessException("{$what}下载体积超过上限，已中止下载", 42200);
                }

                try {
                    $response->throw();
                } catch (\Throwable $exception) {
                    if ($sinkPath !== null) {
                        @unlink($sinkPath);
                    }

                    throw $exception;
                }

                if ($sinkPath !== null) {
                    // 真实 cURL 通过 sink 流式落盘；Http::fake() 测试桩不会落盘时做受限回退写入。
                    if (! is_file($sinkPath) || (int) @filesize($sinkPath) === 0) {
                        $body = $response->body();
                        if ($maxBytes !== null && strlen($body) > $maxBytes) {
                            @unlink($sinkPath);

                            throw new BusinessException("{$what}下载体积超过上限，已中止下载", 42200);
                        }
                        if (file_put_contents($sinkPath, $body) === false) {
                            @unlink($sinkPath);

                            throw new BusinessException("无法保存{$what}", 42200);
                        }
                    } elseif ($maxBytes !== null && (int) @filesize($sinkPath) > $maxBytes) {
                        @unlink($sinkPath);

                        throw new BusinessException("{$what}下载体积超过上限，已中止下载", 42200);
                    }
                }

                return $response;
            }

            if ($sinkPath !== null) {
                @unlink($sinkPath);
            }

            if ($redirects >= self::MAX_REDIRECTS) {
                throw new BusinessException("{$what}重定向次数超过限制", 42200);
            }

            $location = trim((string) $response->header('Location'));
            if ($location === '') {
                throw new BusinessException("{$what}重定向缺少 Location", 42200);
            }

            try {
                $currentUrl = (string) UriResolver::resolve(new Uri($currentUrl), new Uri($location));
            } catch (\Throwable) {
                throw new BusinessException("{$what}重定向地址非法", 42200);
            }
        }
    }

    private function assertTrustedUrl(string $url, string $what): void
    {
        $parts = parse_url($url);
        if (! is_array($parts)) {
            throw new BusinessException("{$what} URL 格式非法", 42200);
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower(trim((string) ($parts['host'] ?? '')));
        if ($scheme !== 'https' || $host === '') {
            throw new BusinessException("{$what}必须使用 HTTPS 可信地址", 42200);
        }

        $trustedHosts = config('plugins.market.trusted_hosts', []);
        if (is_string($trustedHosts)) {
            $trustedHosts = explode(',', $trustedHosts);
        }
        $trustedHosts = array_values(array_filter(array_map(
            static fn (mixed $value): string => strtolower(trim((string) $value)),
            is_array($trustedHosts) ? $trustedHosts : []
        )));
        if (! in_array($host, $trustedHosts, true)) {
            throw new BusinessException("{$what}不在可信源 allowlist 内：{$host}", 42200);
        }

        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
            throw new BusinessException("{$what}包含非法 URL 部件", 42200);
        }
    }

    private function assertTrustedRepository(string $repo, string $slug): void
    {
        $trustedRepositories = config('plugins.market.trusted_repositories', []);
        if (is_string($trustedRepositories)) {
            $trustedRepositories = explode(',', $trustedRepositories);
        }
        $trustedRepositories = array_values(array_filter(array_map(
            static fn (mixed $value): string => strtolower(trim((string) $value)),
            is_array($trustedRepositories) ? $trustedRepositories : []
        )));

        if ($trustedRepositories === [] || ! in_array(strtolower($repo), $trustedRepositories, true)) {
            throw new BusinessException("插件来源仓库不在可信源 allowlist 内：{$slug}", 42200);
        }
    }

    private function assertArchiveDigest(string $archivePath, string $expectedDigest, string $slug): void
    {
        $expectedDigest = strtolower(trim($expectedDigest));
        if ($expectedDigest === '') {
            throw new BusinessException("插件条目缺少 SHA-256 摘要，已拒绝安装：{$slug}", 42200);
        }
        if (preg_match('/^[a-f0-9]{64}$/', $expectedDigest) !== 1) {
            throw new BusinessException("插件包 SHA-256 摘要格式非法：{$slug}", 42200);
        }

        $actualDigest = hash_file('sha256', $archivePath);
        if (! is_string($actualDigest) || ! hash_equals($expectedDigest, strtolower($actualDigest))) {
            throw new BusinessException("插件包 SHA-256 摘要不匹配，已拒绝安装：{$slug}", 42200);
        }
    }

    private function ensureDirectory(string $dir): void
    {
        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
    }

    private function removeDirectory(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $item) {
            /** @var SplFileInfo $item */
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($dir);
    }
}
