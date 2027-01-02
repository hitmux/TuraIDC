<?php

declare(strict_types=1);

namespace App\Services\Integrations\Plugins;

use App\Exceptions\BusinessException;
use App\Exceptions\PluginBoundaryViolationException;
use App\Models\IntegrationPlugin;
use App\Support\DatabaseSchema;
use Illuminate\Console\Scheduling\Event as ScheduleEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Container\Container as LaravelContainer;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Http\Kernel as HttpKernelContract;
use Illuminate\Routing\CompiledRouteCollection;
use Illuminate\Routing\Route;
use Illuminate\Routing\RouteCollectionInterface;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;

class PluginProviderRegistry
{
    public const ENABLED_PROVIDERS_CACHE_KEY = 'plugins:enabled_provider_descriptors:v1';

    private const ENABLED_PROVIDERS_CACHE_TTL_SECONDS = 300;

    /**
     * 官方已审核 addons 插件允许挂载的 /api/v2/admin/* 受控路由前缀白名单（按 slug 隔离）。
     * 未列入白名单的 addons 插件不得注册任何管理端或内部接口路由。
     *
     * @var array<string, list<string>>
     */
    private const ADDON_ADMIN_ROUTE_PREFIX_ALLOWLIST = [
        'auto_refund' => ['api/v2/admin/auto-refund'],
    ];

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
        } catch (\Throwable) {
            // 无数据库连接或早期引导阶段静默跳过，避免在 PHPStan/构建环境强写日志报错
            return;
        }

        foreach ($descriptors as $descriptor) {
            $domain = (string) $descriptor['domain'];
            $slug = (string) $descriptor['slug'];
            if ($domain === '' || $slug === '') {
                continue;
            }

            try {
                $manifest = $this->manifestFromDescriptor($descriptor);
                $this->activate($manifest);
            } catch (PluginBoundaryViolationException $exception) {
                $disabled = (! app()->runningInConsole() || app()->runningUnitTests())
                    && $this->disableOffendingPlugin($domain, $slug);
                $this->safeLog('error', '[plugins] 检测到插件 Provider 越界注册系统级组件，已拒绝激活', [
                    'domain' => $domain,
                    'slug' => $slug,
                    'disabled' => $disabled,
                    'message' => $exception->getMessage(),
                ]);
            } catch (\Throwable $exception) {
                $this->safeLog('error', '[plugins] provider boot failed', [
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
        // 在启用入口（PluginInstaller::enable）或启动期调用本方法时，违规会回滚状态并拒绝激活。
        $router = $this->container->make(Router::class);
        // 调度注册属于系统级副作用，HTTP 引导与启用入口必须使用同一条边界校验。
        // 仅在 CLI 校验会让插件绕过 HTTP 引导路径注册全局调度。
        $schedule = $this->container->make(Schedule::class);
        $kernel = $this->resolveHttpKernel();
        $baselineState = $this->captureSystemLevelState($router, $schedule, $kernel);
        $baseline = $this->captureSystemLevelRegistrations($router, $schedule, $kernel);

        try {
            $provider->register();
            $this->container->call([$provider, 'boot']);

            $this->assertNoSystemLevelRegistration($manifest, $router, $schedule, $kernel, $baseline);
        } catch (PluginBoundaryViolationException $exception) {
            $this->restoreSystemLevelState($router, $schedule, $kernel, $baselineState);

            throw $exception;
        } catch (\Throwable $exception) {
            $this->restoreSystemLevelState($router, $schedule, $kernel, $baselineState);

            throw $exception;
        }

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

        if (! $this->isDatabaseAvailable()) {
            return [];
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
                $this->safeLog('error', '[plugins] provider manifest resolve failed', [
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
    private function manifestFromDescriptor(array $descriptor): PluginManifest
    {
        $domain = (string) ($descriptor['domain'] ?? '');
        $slug = (string) ($descriptor['slug'] ?? '');

        // 缓存只保存定位信息；每次引导重新读取并校验 manifest，避免插件文件
        // 在 TTL 内被替换后继续使用缓存中的 provider/base_path。
        return $this->scanner->requireManifest($domain, $slug);
    }

    /**
     * 采集路由、中间件别名、中间件组、HTTP Kernel 全局中间件及定时任务的结构指纹。
     *
     * @return array{
     *     routes: array<int, string>,
     *     route_map: array<string, string>,
     *     route_uris: array<string, string>,
     *     schedules: list<string>,
     *     middleware: array<string, string>,
     *     middleware_groups: array<string, list<string>>,
     *     kernel_global_middleware: list<string>,
     *     middleware_priority: list<string>,
     *     patterns: array<string, string>
     * }
     */
    private function captureSystemLevelRegistrations(Router $router, ?Schedule $schedule, ?object $kernel = null): array
    {
        $kernel ??= $this->resolveHttpKernel();

        $routes = [];
        $routeMap = [];
        $routeUris = [];
        foreach ($router->getRoutes()->getRoutes() as $route) {
            $methods = $route->methods();
            sort($methods);
            $key = implode('|', $methods).' '.((string) ($route->getDomain() ?? '')).':'.$route->uri();
            $fingerprint = json_encode([
                'methods' => $methods,
                'domain' => $route->getDomain(),
                'uri' => $route->uri(),
                'name' => $route->getName(),
                'action' => $this->normalizeActionFingerprint($route->getAction()),
                'wheres' => $this->normalizeDescriptorValue($route->wheres),
                'defaults' => $this->normalizeDescriptorValue($route->defaults),
                // 仅读取路由声明的中间件，避免激活插件时调用 gatherMiddleware() 提前实例化并缓存控制器
                'middleware' => array_map($this->normalizeDescriptorValue(...), (array) $route->middleware()),
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: $key;

            $routes[] = $fingerprint;
            $routeMap[$key] = $fingerprint;
            $routeUris[$key] = ltrim(strtolower((string) $route->uri()), '/');
        }

        $middleware = [];
        foreach ($router->getMiddleware() as $alias => $target) {
            $middleware[(string) $alias] = $this->normalizeDescriptorValue($target);
        }
        ksort($middleware);

        $middlewareGroups = [];
        foreach ($router->getMiddlewareGroups() as $group => $entries) {
            $middlewareGroups[(string) $group] = array_values(array_map(
                $this->normalizeDescriptorValue(...),
                is_array($entries) ? $entries : [$entries],
            ));
        }
        ksort($middlewareGroups);

        $kernelGlobalMiddleware = [];
        if ($kernel !== null && method_exists($kernel, 'getGlobalMiddleware')) {
            /** @var list<mixed> $global */
            $global = $kernel->getGlobalMiddleware();
            $kernelGlobalMiddleware = array_map(
                $this->normalizeDescriptorValue(...),
                $global,
            );
        }

        $schedules = [];
        if ($schedule instanceof Schedule) {
            foreach ($schedule->events() as $event) {
                $schedules[] = $this->normalizeScheduleEventFingerprint($event);
            }
        }

        return [
            'routes' => $routes,
            'route_map' => $routeMap,
            'route_uris' => $routeUris,
            'schedules' => $schedules,
            'middleware' => $middleware,
            'middleware_groups' => $middlewareGroups,
            'kernel_global_middleware' => $kernelGlobalMiddleware,
            'middleware_priority' => $router->middlewarePriority,
            'patterns' => $router->getPatterns(),
        ];
    }

    /**
     * @param  array{
     *     routes: array<int, string>,
     *     route_map: array<string, string>,
     *     route_uris: array<string, string>,
     *     schedules: list<string>,
     *     middleware: array<string, string>,
     *     middleware_groups: array<string, list<string>>,
     *     kernel_global_middleware: list<string>,
     *     middleware_priority: list<string>,
     *     patterns: array<string, string>
     * }  $baseline
     */
    private function assertNoSystemLevelRegistration(
        PluginManifest $manifest,
        Router $router,
        ?Schedule $schedule,
        ?object $kernel,
        array $baseline,
    ): void {
        $now = $this->captureSystemLevelRegistrations($router, $schedule, $kernel);
        $violations = [];

        // addons 域插件（如 ZJMF Bridge / auto_refund）以提供对外扩展接口为核心能力，
        // 允许注册自己的新路由与中间件别名，但禁止覆盖/篡改既有核心路由或中间件别名、
        // 禁止注册未授权的 /internal/*、/api/internal/*、/install/* 或任意 /api/v2/admin/* 前缀、
        // 禁止修改任何中间件组、注册 HTTP Kernel 全局中间件或系统级调度。
        $isAddon = $manifest->domain === PluginDomain::ADDONS;

        if ($now['patterns'] !== $baseline['patterns'] || (! $isAddon && $now['routes'] !== $baseline['routes'])) {
            $violations[] = '系统级路由';
        } elseif ($isAddon) {
            $routeViolated = false;
            foreach ($baseline['route_map'] as $routeKey => $routeFingerprint) {
                if (($now['route_map'][$routeKey] ?? null) !== $routeFingerprint) {
                    $routeViolated = true;
                    break;
                }
            }

            if (! $routeViolated) {
                foreach ($now['route_uris'] as $routeKey => $routeUri) {
                    if (array_key_exists($routeKey, $baseline['route_uris'])) {
                        continue;
                    }
                    if (! $this->isAddonRouteUriAllowed($manifest->slug, $routeUri)) {
                        $routeViolated = true;
                        break;
                    }
                }
            }

            if ($routeViolated) {
                $violations[] = '系统级路由';
            }
        }

        if ($schedule instanceof Schedule && $now['schedules'] !== $baseline['schedules']) {
            $violations[] = '系统级调度';
        }

        $middlewareViolated = $now['kernel_global_middleware'] !== $baseline['kernel_global_middleware']
            || $now['middleware_groups'] !== $baseline['middleware_groups']
            || $now['middleware_priority'] !== $baseline['middleware_priority'];

        if (! $isAddon && $now['middleware'] !== $baseline['middleware']) {
            $middlewareViolated = true;
        } elseif ($isAddon) {
            foreach ($baseline['middleware'] as $alias => $target) {
                if (($now['middleware'][$alias] ?? null) !== $target) {
                    $middlewareViolated = true;
                    break;
                }
            }
        }

        if ($middlewareViolated) {
            $violations[] = '全局中间件';
        }

        if ($violations === []) {
            return;
        }

        $this->safeLog('error', '[plugins] 插件 Provider 注册了系统级组件，已拒绝激活', [
            'domain' => $manifest->domain,
            'slug' => $manifest->slug,
            'provider' => $manifest->providerClass,
            'violations' => $violations,
        ]);

        throw new PluginBoundaryViolationException('插件 Provider 不得注册系统级'.implode('、', $violations).'，已拒绝激活');
    }

    /**
     * 校验 addons 插件新注册路由的前缀边界：
     * - 严禁任何插件注册 internal/*、api/internal/*、install/* 或包含路径穿越段的路由；
     * - /api/v2/admin/* 前缀仅允许白名单内官方 addons 在声明的隔离前缀下注册。
     */
    private function isAddonRouteUriAllowed(string $slug, string $normalizedUri): bool
    {
        $uri = trim(preg_replace('#/+#', '/', strtolower(trim($normalizedUri))) ?? '', '/');
        if ($uri === '' || str_contains($uri, '..')) {
            return false;
        }

        foreach (['internal', 'api/internal', 'install'] as $forbiddenPrefix) {
            if ($uri === $forbiddenPrefix || str_starts_with($uri, $forbiddenPrefix.'/')) {
                return false;
            }
        }

        if ($uri === 'api/v2/admin' || str_starts_with($uri, 'api/v2/admin/')) {
            $allowedPrefixes = self::ADDON_ADMIN_ROUTE_PREFIX_ALLOWLIST[$slug] ?? [];
            foreach ($allowedPrefixes as $allowedPrefix) {
                $prefix = trim(strtolower($allowedPrefix), '/');
                if ($uri === $prefix || str_starts_with($uri, $prefix.'/')) {
                    return true;
                }
            }

            return false;
        }

        return true;
    }

    /**
     * @return array{
     *     route_collection: RouteCollectionInterface,
     *     route_actions: list<array{route: Route, action: array<string, mixed>, wheres: array<string, string>, defaults: array<string, mixed>, compiled: mixed}>,
     *     middleware: array<string, mixed>,
     *     middleware_groups: array<string, array<int, mixed>>,
     *     kernel_global_middleware: list<mixed>|null,
     *     kernel_groups: array<string, array<int, mixed>>|null,
     *     kernel_aliases: array<string, mixed>|null,
     *     kernel_priority: list<string>|null,
     *     middleware_priority: list<string>,
     *     patterns: array<string, string>,
     *     container: array<string, mixed>,
     *     schedule_events: list<mixed>
     * }
     */
    private function captureSystemLevelState(Router $router, ?Schedule $schedule, ?object $kernel): array
    {
        $routeActions = [];
        $routeCollection = $router->getRoutes();
        foreach ($routeCollection->getRoutes() as $route) {
            $routeActions[] = [
                'route' => $route,
                'action' => $route->getAction(),
                'wheres' => $route->wheres,
                'defaults' => $route->defaults,
                'compiled' => $route->compiled,
            ];
        }

        $routeSnapshot = clone $routeCollection;
        if ($routeCollection instanceof CompiledRouteCollection) {
            $property = new \ReflectionProperty(CompiledRouteCollection::class, 'routes');
            $property->setValue($routeSnapshot, clone $property->getValue($routeCollection));
        }

        $containerState = [];
        if ($this->container instanceof LaravelContainer) {
            foreach (['bindings', 'instances', 'resolved', 'aliases', 'abstractAliases', 'scopedInstances', 'extenders', 'contextual'] as $name) {
                $property = new \ReflectionProperty(LaravelContainer::class, $name);
                $containerState[$name] = $property->getValue($this->container);
            }
        }

        return [
            'route_collection' => $routeSnapshot,
            'route_actions' => $routeActions,
            'middleware' => $router->getMiddleware(),
            'middleware_groups' => $router->getMiddlewareGroups(),
            'kernel_global_middleware' => ($kernel !== null && method_exists($kernel, 'getGlobalMiddleware'))
                ? $kernel->getGlobalMiddleware()
                : null,
            'kernel_groups' => $kernel !== null && method_exists($kernel, 'getMiddlewareGroups') ? $kernel->getMiddlewareGroups() : null,
            'kernel_aliases' => $kernel !== null && method_exists($kernel, 'getMiddlewareAliases') ? $kernel->getMiddlewareAliases() : null,
            'kernel_priority' => $kernel !== null && method_exists($kernel, 'getMiddlewarePriority') ? $kernel->getMiddlewarePriority() : null,
            'middleware_priority' => $router->middlewarePriority,
            'patterns' => $router->getPatterns(),
            'container' => $containerState,
            'schedule_events' => $schedule instanceof Schedule ? $schedule->events() : [],
        ];
    }

    /**
     * @param  array{
     *     route_collection: RouteCollectionInterface,
     *     route_actions: list<array{route: Route, action: array<string, mixed>, wheres: array<string, string>, defaults: array<string, mixed>, compiled: mixed}>,
     *     middleware: array<string, mixed>,
     *     middleware_groups: array<string, array<int, mixed>>,
     *     kernel_global_middleware: list<mixed>|null,
     *     kernel_groups: array<string, array<int, mixed>>|null,
     *     kernel_aliases: array<string, mixed>|null,
     *     kernel_priority: list<string>|null,
     *     middleware_priority: list<string>,
     *     patterns: array<string, string>,
     *     container: array<string, mixed>,
     *     schedule_events: list<mixed>
     * }  $state
     */
    private function restoreSystemLevelState(Router $router, ?Schedule $schedule, ?object $kernel, array $state): void
    {
        foreach ($state['route_actions'] as $snapshot) {
            $snapshot['route']->setAction($snapshot['action']);
            $snapshot['route']->wheres = $snapshot['wheres'];
            $snapshot['route']->setDefaults($snapshot['defaults']);
            $snapshot['route']->compiled = $snapshot['compiled'];
        }
        (new \ReflectionProperty(Router::class, 'routes'))->setValue($router, $state['route_collection']);

        if ($kernel !== null && $state['kernel_groups'] !== null && method_exists($kernel, 'setMiddlewareGroups')) {
            $kernel->setMiddlewareGroups($state['kernel_groups']);
        }
        if ($kernel !== null && $state['kernel_aliases'] !== null && method_exists($kernel, 'setMiddlewareAliases')) {
            $kernel->setMiddlewareAliases($state['kernel_aliases']);
        }
        if ($kernel !== null && $state['kernel_priority'] !== null && method_exists($kernel, 'setMiddlewarePriority')) {
            $kernel->setMiddlewarePriority($state['kernel_priority']);
        }
        (new \ReflectionProperty(Router::class, 'middleware'))->setValue($router, $state['middleware']);
        (new \ReflectionProperty(Router::class, 'patterns'))->setValue($router, $state['patterns']);
        $router->middlewarePriority = $state['middleware_priority'];
        $router->flushMiddlewareGroups();
        foreach ($state['middleware_groups'] as $group => $entries) {
            $router->middlewareGroup($group, $entries);
        }

        if ($kernel !== null && $state['kernel_global_middleware'] !== null && method_exists($kernel, 'setGlobalMiddleware')) {
            $kernel->setGlobalMiddleware($state['kernel_global_middleware']);
        }

        if ($schedule instanceof Schedule) {
            $eventsProp = new \ReflectionProperty(Schedule::class, 'events');
            $eventsProp->setValue($schedule, $state['schedule_events']);
        }

        foreach ($state['container'] as $name => $value) {
            (new \ReflectionProperty(LaravelContainer::class, $name))->setValue($this->container, $value);
        }
        $this->container->instance('routes', $state['route_collection']);
    }

    private function disableOffendingPlugin(string $domain, string $slug): bool
    {
        if (! $this->isDatabaseAvailable()) {
            return false;
        }

        try {
            if (! DatabaseSchema::hasTable('integration_plugins')) {
                return false;
            }

            $disabled = DB::transaction(function () use ($domain, $slug): bool {
                $plugin = IntegrationPlugin::query()
                    ->where('domain', $domain)
                    ->where('slug', $slug)
                    ->first();

                if (! $plugin instanceof IntegrationPlugin) {
                    return false;
                }

                $plugin->forceFill([
                    'status' => IntegrationPlugin::STATUS_DISABLED,
                ])->save();

                if (Schema::hasTable('integration_plugin_bindings')) {
                    DB::table('integration_plugin_bindings')
                        ->where('plugin_id', (int) $plugin->id)
                        ->update([
                            'status' => 0,
                            'updated_at' => now(),
                        ]);
                }
                if (Schema::hasTable('supplier_plugin_bindings')) {
                    DB::table('supplier_plugin_bindings')->where('plugin_id', (int) $plugin->id)
                        ->update(['status' => 0, 'updated_at' => now()]);
                }

                return true;
            });

            self::forgetCache();

            return $disabled;
        } catch (\Throwable) {
            // 数据库不可用或回滚受阻时不抛出，由外层安全日志记录并拒绝对外激活
            return false;
        }
    }

    private function resolveHttpKernel(): ?object
    {
        try {
            if (! $this->container->bound(HttpKernelContract::class)) {
                return null;
            }

            $kernel = $this->container->make(HttpKernelContract::class);

            return $kernel;
        } catch (\Throwable) {
            return null;
        }
    }

    private function isDatabaseAvailable(): bool
    {
        try {
            if (! $this->container->bound('db')) {
                return false;
            }

            DB::connection()->getPdo();

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function safeLog(string $level, string $message, array $context = []): void
    {
        try {
            if (! $this->container->bound('log')) {
                return;
            }

            Log::{$level}($message, $context);
        } catch (\Throwable) {
            // 无日志通道（如早期启动或测试精简容器）时静默跳过
        }
    }

    /**
     * @param  array<string, mixed>  $action
     * @return array<string, mixed>
     */
    private function normalizeActionFingerprint(array $action): array
    {
        $normalized = [];
        foreach ($action as $key => $value) {
            $normalized[(string) $key] = $this->normalizeDescriptorValue($value);
        }
        ksort($normalized);

        return $normalized;
    }

    private function normalizeDescriptorValue(mixed $value): string
    {
        if ($value instanceof \Closure) {
            try {
                $ref = new \ReflectionFunction($value);

                return 'closure:'.$ref->getFileName().':'.$ref->getStartLine().'-'.$ref->getEndLine();
            } catch (\ReflectionException) {
                return 'closure#'.spl_object_id($value);
            }
        }

        if (is_object($value)) {
            return 'object:'.$value::class.'#'.spl_object_id($value);
        }

        if (is_array($value)) {
            $items = [];
            foreach ($value as $k => $v) {
                $items[(string) $k] = $this->normalizeDescriptorValue($v);
            }

            return json_encode($items, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: 'array';
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        return (string) ($value ?? '');
    }

    private function normalizeScheduleEventFingerprint(mixed $event): string
    {
        if ($event instanceof ScheduleEvent) {
            $parts = [
                'class' => $event::class,
                'expression' => $event->expression,
                'command' => $event->command ?? '',
                'description' => $event->description ?? '',
                'timezone' => $event->timezone instanceof \DateTimeZone
                    ? $event->timezone->getName()
                    : (string) $event->timezone,
                'mutex' => $event->mutexName(),
            ];
            if (property_exists($event, 'callback')) {
                $callbackProp = new \ReflectionProperty($event, 'callback');
                $parts['callback'] = $this->normalizeDescriptorValue($callbackProp->getValue($event));
            }

            return json_encode($parts, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: $event::class;
        }

        return $this->normalizeDescriptorValue($event);
    }
}
