<?php

declare(strict_types=1);

namespace App\Services\Integrations\Plugins;

use App\Exceptions\BusinessException;
use App\Models\IntegrationPlugin;
use App\Support\DatabaseSchema;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Container\Container;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ServiceProvider;

class PluginProviderRegistry
{
    public const ENABLED_PROVIDERS_CACHE_KEY = 'plugins:enabled_provider_descriptors:v1';

    private const ENABLED_PROVIDERS_CACHE_TTL_SECONDS = 300;

    /**
     * @var array<string, bool>
     */
    private array $bootedProviders = [];

    public function __construct(
        private readonly Container $container,
        private readonly PluginScanner $scanner,
        private readonly PluginFileLoader $fileLoader,
    ) {}

    public static function forgetCache(): void
    {
        try {
            Cache::forget(self::ENABLED_PROVIDERS_CACHE_KEY);
        } catch (\Throwable) {
            // 缓存后端不可用时忽略，等待 TTL 自然过期
        }
    }

    public function bootEnabledProviders(): void
    {
        try {
            $descriptors = $this->resolveEnabledProviderDescriptors();
            if ($descriptors === []) {
                return;
            }
        } catch (\Throwable $exception) {
            Log::warning('[plugins] enabled provider scan skipped', [
                'message' => $exception->getMessage(),
            ]);

            return;
        }

        foreach ($descriptors as $descriptor) {
            $domain = (string) ($descriptor['domain'] ?? '');
            $slug = (string) ($descriptor['slug'] ?? '');
            if ($domain === '' || $slug === '') {
                continue;
            }

            try {
                $manifest = $this->manifestFromDescriptor($descriptor);
                if (! $manifest instanceof PluginManifest) {
                    continue;
                }

                $this->activate($manifest);
            } catch (\Throwable $exception) {
                Log::error('[plugins] provider boot failed', [
                    'domain' => $domain,
                    'slug' => $slug,
                    'message' => $exception->getMessage(),
                ]);
            }
        }
    }

    public function activate(PluginManifest $manifest, bool $enforceScheduleBoundary = false): void
    {
        $providerClass = $manifest->providerClass;
        if ($providerClass === null || isset($this->bootedProviders[$providerClass])) {
            return;
        }

        $this->fileLoader->ensureLoaded($manifest);

        if (! is_subclass_of($providerClass, ServiceProvider::class)) {
            throw new BusinessException('插件服务提供者必须继承 Laravel ServiceProvider', 42200);
        }

        /** @var ServiceProvider $provider */
        $provider = new $providerClass($this->container);

        // 基线快照：插件 register/boot 期间不允许注册系统级路由、调度或全局中间件，
        // 违反 AGENTS.md「插件不得注册系统级路由、调度或全局中间件」的边界。
        // 在启用入口（PluginInstaller::enable）调用本方法时，违规会抛异常并回滚插件为禁用。
        $router = $this->container->make(Router::class);
        // 调度注册属于系统级副作用，HTTP 引导与启用入口必须使用同一条边界校验。
        // 仅在 CLI 校验会让插件绕过 HTTP 引导路径注册全局调度。
        $schedule = $this->container->make(Schedule::class);
        $baseline = $this->captureSystemLevelRegistrations($router, $schedule);

        $provider->register();
        $this->container->call([$provider, 'boot']);

        $this->assertNoSystemLevelRegistration($manifest, $router, $schedule, $baseline);

        $this->bootedProviders[$providerClass] = true;
    }

    /**
     * 读取已启用 Provider 插件的引导元数据并缓存（TTL 300s）。
     *
     * 避免每次 HTTP 请求都查 integration_plugins、查 manifest_hash 并对磁盘 config.php 做 SHA-256。
     * 插件安装/启用/停用/卸载时通过 forgetCache() 主动失效。
     *
     * @return list<array{
     *     domain: string,
     *     slug: string,
     *     provider_class: string,
     *     base_path?: string,
     *     version?: string,
     *     key?: string,
     *     name?: string,
     *     entry_class?: string
     * }>
     */
    private function resolveEnabledProviderDescriptors(): array
    {
        try {
            $cached = Cache::get(self::ENABLED_PROVIDERS_CACHE_KEY);
            if (is_array($cached)) {
                return $cached;
            }
        } catch (\Throwable) {
            // 缓存不可用时回退查库
        }

        if (! DatabaseSchema::hasTable('integration_plugins')) {
            return [];
        }

        // 只有声明了 provider 的插件需要在框架 boot 阶段读清单并注册。
        // 不加这个过滤，每个请求都会为每个启用插件做一次 realpath + require config.php，
        // 而绝大多数插件根本没有 provider。
        $plugins = IntegrationPlugin::query()
            ->where('status', IntegrationPlugin::STATUS_ENABLED)
            ->whereNotNull('provider_class')
            ->where('provider_class', '<>', '')
            ->get(['domain', 'slug', 'provider_class']);

        $descriptors = [];
        foreach ($plugins as $plugin) {
            $domain = (string) $plugin->domain;
            $slug = (string) $plugin->slug;
            $providerClass = trim((string) $plugin->provider_class);
            if ($domain === '' || $slug === '' || $providerClass === '') {
                continue;
            }

            try {
                // 缓存未命中时做一次完整清单解析与 manifest_hash 校验，随后缓存 300 秒。
                $manifest = $this->scanner->requireManifest($domain, $slug);
                $descriptors[] = [
                    'domain' => $manifest->domain,
                    'slug' => $manifest->slug,
                    'provider_class' => (string) ($manifest->providerClass ?? ''),
                    'base_path' => $manifest->basePath,
                    'version' => $manifest->version,
                    'key' => $manifest->key,
                    'name' => $manifest->name,
                    'entry_class' => $manifest->entryClass,
                ];
            } catch (\Throwable $exception) {
                Log::error('[plugins] provider manifest resolve failed', [
                    'domain' => $domain,
                    'slug' => $slug,
                    'message' => $exception->getMessage(),
                ]);
            }
        }

        try {
            Cache::put(
                self::ENABLED_PROVIDERS_CACHE_KEY,
                $descriptors,
                now()->addSeconds(self::ENABLED_PROVIDERS_CACHE_TTL_SECONDS)
            );
        } catch (\Throwable) {
            // 缓存写入失败不影响本次启动
        }

        return $descriptors;
    }

    /**
     * @param  array<string, mixed>  $descriptor
     */
    private function manifestFromDescriptor(array $descriptor): ?PluginManifest
    {
        $domain = (string) ($descriptor['domain'] ?? '');
        $slug = (string) ($descriptor['slug'] ?? '');

        // 缓存只保存定位信息；每次引导重新读取并校验 manifest，避免插件文件
        // 在 TTL 内被替换后继续使用缓存中的 provider/base_path。
        return $this->scanner->requireManifest($domain, $slug);
    }

    /**
     * @return array{routes:int,schedules:int,middleware:int,middleware_groups:int}
     */
    private function captureSystemLevelRegistrations(Router $router, ?Schedule $schedule): array
    {
        return [
            'routes' => count($router->getRoutes()->getRoutes()),
            'schedules' => $schedule instanceof Schedule ? count($schedule->events()) : 0,
            'middleware' => count($router->getMiddleware()),
            'middleware_groups' => count($router->getMiddlewareGroups()),
        ];
    }

    /**
     * @param  array{routes:int,schedules:int,middleware:int,middleware_groups:int}  $baseline
     */
    private function assertNoSystemLevelRegistration(PluginManifest $manifest, Router $router, ?Schedule $schedule, array $baseline): void
    {
        $now = $this->captureSystemLevelRegistrations($router, $schedule);
        $violations = [];

        // addons 域插件（如 ZJMF Bridge）以提供对外扩展接口为核心能力，
        // 注册自己的路由命名空间与中间件别名属于合法边界；但系统级调度仍一律禁止。
        $isAddon = $manifest->domain === PluginDomain::ADDONS;

        if (! $isAddon && $now['routes'] > $baseline['routes']) {
            $violations[] = '系统级路由';
        }
        if ($schedule instanceof Schedule && $now['schedules'] > $baseline['schedules']) {
            $violations[] = '系统级调度';
        }
        if (! $isAddon && ($now['middleware'] > $baseline['middleware'] || $now['middleware_groups'] > $baseline['middleware_groups'])) {
            $violations[] = '全局中间件';
        }

        if ($violations === []) {
            return;
        }

        Log::error('[plugins] 插件 Provider 注册了系统级组件，已拒绝激活', [
            'domain' => $manifest->domain,
            'slug' => $manifest->slug,
            'provider' => $manifest->providerClass,
            'violations' => $violations,
        ]);

        throw new BusinessException('插件 Provider 不得注册系统级'.implode('、', $violations).'，已拒绝激活', 42200);
    }
}
